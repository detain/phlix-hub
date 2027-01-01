<?php

/**
 * Phlix hub component: Metrics.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Stats\Metrics;

use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Common\Database\KeySweeper;
use Workerman\MySQL\Connection;

/**
 * Persists the hub's {@see MetricsRegistry} state to MySQL.
 *
 * Uses named `:param` placeholders (hub convention). The UPSERTs
 * (`INSERT ... ON DUPLICATE KEY UPDATE col = <table>.col + new_row.col`) all target a
 * shared `worker_id` of `'hub-relay'` — and every hub process that arms a
 * flush timer (the HTTP worker in `Application`, `RelayWorker`, and
 * `ClientRelayWorker` each do) writes into that one row. The ODKU additivity
 * is by design, but capacity reasoning must count one writer PER PROCESS on
 * the ~5 s cadence — the row name is a label, not a claim of a single
 * relay process. Rates for the live-connection panel are derived from the
 * delta between successive flushes divided by the flush interval.
 *
 * @package Phlix\Hub\Stats\Metrics
 * @since S4
 */
final class MetricsFlushService
{
    /**
     * Named {@see \Phlix\Hub\Common\Database\ConnectionPool} connection the flush
     * uses — deliberately its OWN, isolated from the shared 'mysql' connection.
     * The flush runs from a Workerman Timer with no coroutine context, so its
     * query() bypasses the per-connection coroutine mutex; sharing 'mysql' let it
     * barge into request coroutines' in-flight queries and trip SQLSTATE[HY000]
     * 2014 ("unbuffered queries active"). See config/database.php.
     */
    private const CONNECTION = 'metrics';

    /**
     * Upper bound on rows ONE prune statement may delete ([H-E35]) — the same
     * batch ceiling the token pruners carry (ClientRelayTokenService /
     * McpTokenService PRUNE_BATCH_SIZE family law), so no prune wave ever owns
     * an unbounded index-range lock regardless of accumulated backlog.
     *
     * @var int
     */
    private const int PRUNE_BATCH_SIZE = 1000;

    /**
     * Upper bound on rows ONE multi-`VALUES` route upsert carries
     * ([H-edge-012], server-parity FLUSH_BATCH_ROWS law): the route arm's
     * per-bucket round trips become ceil(n/50) statements per tick. The
     * registry caps route cardinality at 200 distinct routes per bucket, so
     * a flush never exceeds a handful of chunk statements regardless of a
     * scanner-traffic spike.
     *
     * @var int
     */
    private const int ROUTE_BATCH_ROWS = 50;

    /** @var MetricsCollector Owns the registry this service drains. */
    private MetricsCollector $collector;

    /** @var int Days of rollup history to retain before pruning. */
    private int $retentionDays;

    /**
     * LIVE `server.metrics.retention_days` reader — answers an int already
     * clamped 1..3650 upstream by HubSettingsResolvers::int; null keeps the
     * boot value. Plain `\Closure` is the honest stored shape (what
     * `Closure::fromCallable` yields); the int-return law is enforced at the
     * call site's cast, not by a docblock signature the factory cannot speak.
     */
    private ?\Closure $retentionResolver = null;

    /** @var int Seconds of connection inactivity before a row is pruned. */
    private int $connectionTtlSeconds;

    /** @var int Flush cadence in seconds (rate denominator). */
    private int $flushIntervalSeconds;

    /**
     * Previous cumulative byte counts per connection id, for rate computation.
     *
     * @var array<string, array{in: int, out: int}>
     */
    private array $previousBytes = [];

    /** @var int Flush counter used to throttle pruning to ~once/minute. */
    private int $flushTick = 0;

    /**
     * @param MetricsCollector     $collector Provides the registry to drain.
     * @param array<string, mixed> $config    config/metrics.php array (reads
     *        retention_days, connection_ttl_seconds, flush_interval_seconds).
     */
    public function __construct(MetricsCollector $collector, array $config, mixed $retentionResolver = null)
    {
        $this->collector            = $collector;
        $this->retentionDays        = $this->cfgInt($config, 'retention_days', 7);
        $this->connectionTtlSeconds = $this->cfgInt($config, 'connection_ttl_seconds', 15);
        $this->flushIntervalSeconds = max(1, $this->cfgInt($config, 'flush_interval_seconds', 5));
        // server.metrics.retention_days (W5): LIVE reader of the effective
        // override (HubSettingsResolvers::int, clamped 1..3650, fail-safe to
        // the boot config value). Null (tests) keeps the boot value forever.
        $this->retentionResolver = is_callable($retentionResolver)
            ? \Closure::fromCallable($retentionResolver)
            : null;
    }

    /**
     * The flush cadence in seconds — also the per-connection rate denominator.
     *
     * Producing workers arm their flush {@see \Workerman\Timer} at exactly this
     * interval so the timer cadence matches the rate maths inside
     * {@see flushConnections()} (otherwise per-connection byte rates would be
     * scaled wrong when `flush_interval_seconds` is overridden from its default).
     *
     * @return int Seconds between flushes (>= 1).
     */
    public function flushIntervalSeconds(): int
    {
        return $this->flushIntervalSeconds;
    }

    /**
     * Drain the registry and persist rollups + live connections for the hub relay.
     *
     * Upserts overall + per-route rollups (accumulating VALUES into existing rows)
     * and the active-connection snapshot (computing per-connection byte rates from
     * the delta since the previous flush). Pruning is invoked but internally
     * throttled so old rows are cleaned up without a DELETE on every 5s tick.
     * If a rollup section fails to persist, the rows it did NOT deliver are
     * handed back to the registry before the error is rethrown, so the next
     * tick retries them exactly once (delivered rows stay acked).
     *
     * @param int  $workerId    Unused; retained for API symmetry with the server
     *                          flush service. The hub always uses 'hub-relay'.
     * @param int  $nowTs       Unix timestamp of the flush.
     * @param bool $shouldPrune When true, this worker ALSO runs the retention
     *                          DELETEs on the throttled prune tick. Only ONE
     *                          worker may pass true: every hub process arms its
     *                          own flush timer (2 HTTP workers + relay +
     *                          client-relay ≈ 4 procs), and the retention DELETEs
     *                          target shared/global tables, so leaving prune
     *                          ungated made every process issue the same three
     *                          DELETEs each minute — N× retention churn ([H-W3]).
     *                          Defaults to false so a worker never prunes unless
     *                          it is the designated single pruner (the count=1
     *                          relay worker). Registry flushing + the per-worker
     *                          in-RAM connection eviction happen regardless.
     *
     * @return void
     */
    public function flush(int $workerId, int $nowTs, bool $shouldPrune = false): void
    {
        if (!$this->collector->isEnabled()) {
            return;
        }

        $registry = $this->collector->registry();
        $drained  = $registry->drainRollups($nowTs);

        // Write-then-drain (server parity): the registry was reset by
        // drainRollups(), so rows that fail to persist are merged back via
        // restoreRollups() and retried on the next tick rather than silently
        // lost. The hand-back is SECTION-GRANULAR — flushOverall()/
        // flushRoutes() consume their argument by reference, so after a
        // failure it holds only the undelivered remainder. The ODKU
        // persistence below is ADDITIVE, so handing an already-persisted
        // section back (the whole-window shape this replaced) would
        // double-count it on every retry, forever (S-hub-once-07 review
        // MAJOR-1). The failure is rethrown so the worker flush-timer
        // barrier logs it; the catch arms there are pure log barriers.
        $overall = array_values($drained['overall']);
        $routes  = $drained['routes'];
        try {
            $this->flushOverall($overall);
        } catch (\Throwable $e) {
            $registry->restoreRollups($overall, $routes);
            throw $e;
        }
        try {
            $this->flushRoutes($routes);
        } catch (\Throwable $e) {
            $registry->restoreRollups([], $routes);
            throw $e;
        }
        $this->flushConnections($registry->snapshotConnections(), $nowTs);
        $this->flushRelay($registry->drainRelayMetrics($nowTs), $registry->bucketStart($nowTs));

        // Run maintenance roughly once per minute rather than every flush.
        $this->flushTick++;
        $ticksPerMinute = max(1, (int) round(60 / $this->flushIntervalSeconds));
        if ($this->flushTick % $ticksPerMinute === 0) {
            // Retention DELETEs on the shared metrics tables. These are NOT
            // per-worker: every hub process running them multiplies the DELETE
            // churn by worker count ([H-W3]), so they are gated to exactly ONE
            // worker via $shouldPrune (the count=1 relay worker passes true; the
            // HTTP and client-relay workers pass false).
            if ($shouldPrune) {
                $this->prune($nowTs);
            }

            // Evict connections from the in-RAM map once they age past the same
            // TTL the persisted rows use, so the registry stays bounded after a
            // relay tunnel closes (the close hook leaves a FINAL touch rather
            // than an immediate delete, mirroring the server). This is per-worker
            // registry hygiene — every worker owns a DISTINCT registry — so it
            // runs on EVERY worker regardless of $shouldPrune (gating it off
            // would leak the client-relay worker's connection map).
            $registry->pruneStaleConnections($nowTs - $this->connectionTtlSeconds);
        }
    }

    /**
     * Delete stale connection rows and rollups older than the retention window.
     *
     * Every arm is batched ([H-E35]): the old shape was three wide
     * `DELETE … WHERE <cutoff>` statements, each locking the entire swept span
     * of the secondary index in one statement (InnoDB next-key locks) and
     * fighting the concurrent ODKU touches/upserts on the same tables.
     *
     * @param int $nowTs Unix timestamp used as the "now" reference.
     *
     * @return void
     */
    public function prune(int $nowTs): void
    {
        $db            = ConnectionPool::getConnection(self::CONNECTION);
        $connCutoff    = $this->datetime($nowTs - $this->connectionTtlSeconds);
        // LIVE retention: re-read every prune tick (count=1 relay worker,
        // flush-interval cadence — never a hot path). An admin shrinking the
        // window sees the first DELETE wave within one tick.
        $retentionDays = $this->retentionResolver !== null
            ? (int) ($this->retentionResolver)()
            : $this->retentionDays;
        $rollupCutoff  = $this->datetime($nowTs - ($retentionDays * 86400));

        // metrics_connections is PK-keyed by connection_id (VARCHAR(64)), so
        // the stale-arm rides the estate's two-phase KeySweeper: a non-locking
        // `SELECT connection_id … ORDER BY connection_id LIMIT n` over
        // idx_metrics_connections_last_seen, then `DELETE … WHERE
        // connection_id IN (:id_0, …)` locking exactly the named PK rows. The
        // predicate stays on last_seen_at — touches are ODKU upserts and a late
        // frame can rewrite last_seen_at backwards, so the reap law is
        // value-based, never monotonic-position based.
        $sweeper = new KeySweeper($db, 'metrics_connections', self::PRUNE_BATCH_SIZE, 'connection_id');
        do {
            $swept = $sweeper->sweep('last_seen_at < :cutoff', ['cutoff' => $connCutoff]);
        } while ($swept === self::PRUNE_BATCH_SIZE);

        // The rollup tables lead their composite PRIMARY KEYs with
        // bucket_started_at; a single-column KeySweeper phase-2 IN-list cannot
        // express those keys, so these arms use the MySQL-side bounded form:
        // `DELETE … LIMIT n` waves (see pruneRollupsBounded()).
        $this->pruneRollupsBounded($db, 'metrics_rollup', $rollupCutoff);
        $this->pruneRollupsBounded($db, 'metrics_route_rollup', $rollupCutoff);
    }

    /**
     * Drain one rollup arm in LIMIT-bounded DELETE waves ([H-E35]).
     *
     * Each wave deletes at most {@see PRUNE_BATCH_SIZE} rows — the statement
     * locks no more than the rows it scans for that batch — and advances
     * because the previous wave removed its rows. The loop ends on a short or
     * empty wave, so the whole retention sweep still lands within one prune
     * tick while no single statement owns an unbounded lock range.
     *
     * $table is a code literal from the two call sites in {@see prune()} — the
     * concatenation never receives input, KeySweeper's identifier law noted.
     *
     * @param Connection $db     The borrowed metrics connection.
     * @param string     $table  Rollup table (code literal).
     * @param string     $cutoff Pre-formatted datetime boundary.
     *
     * @return void
     */
    private function pruneRollupsBounded(Connection $db, string $table, string $cutoff): void
    {
        do {
            /** @var mixed $deleted */
            $deleted = $db->query(
                'DELETE FROM ' . $table . ' WHERE bucket_started_at < :cutoff LIMIT ' . self::PRUNE_BATCH_SIZE,
                ['cutoff' => $cutoff]
            );
        } while (is_numeric($deleted) && (int) $deleted === self::PRUNE_BATCH_SIZE);
    }

    /**
     * Upsert the drained overall buckets.
     *
     * Consumed by reference: written rows are removed so a failure leaves only
     * the undelivered remainder for the caller's restoreRollups() hand-back.
     *
     * @param array<int, array{
     *     bucket_started_at: int,
     *     request_count: int,
     *     error_count: int,
     *     duration_ms_sum: int,
     *     duration_ms_max: int,
     *     bytes_in: int,
     *     bytes_out: int,
     *     histogram: array<int, int>
     * }> $buckets
     *
     * @return void
     */
    private function flushOverall(array &$buckets): void
    {
        if ($buckets === []) {
            return;
        }

        $db = ConnectionPool::getConnection(self::CONNECTION);

        while ($buckets !== []) {
            $key = array_key_first($buckets);
            $b   = $buckets[$key];
            $h = $b['histogram'];
            // The histogram bind placeholders are :h0..:h8, NOT :h_le_10..:h_gt_5000
            // (the columns keep their names). Numeric-suffixed names collide by
            // prefix — :h_le_10 ⊂ :h_le_100 ⊂ :h_le_1000, :h_le_50 ⊂ :h_le_500 ⊂
            // :h_le_5000, :h_le_250 ⊂ :h_le_2500 — which PDO mis-rewrites under
            // emulated prepares (SQLSTATE[HY093]). Keep no placeholder a prefix of
            // another. See flushConnections() for the same trap.
            $db->query(
                UpsertSyntax::adapt("INSERT INTO metrics_rollup
                 (bucket_started_at, worker_id, request_count, error_count,
                  duration_ms_sum, duration_ms_max, bytes_in, bytes_out,
                  h_le_10, h_le_50, h_le_100, h_le_250, h_le_500,
                  h_le_1000, h_le_2500, h_le_5000, h_gt_5000)
                 VALUES (:bucket, :worker_id, :request_count, :error_count,
                         :duration_ms_sum, :duration_ms_max, :bytes_in, :bytes_out,
                         :h0, :h1, :h2, :h3, :h4,
                         :h5, :h6, :h7, :h8)
                 AS new_row
                 ON DUPLICATE KEY UPDATE
                     request_count   = metrics_rollup.request_count + new_row.request_count,
                     error_count     = metrics_rollup.error_count + new_row.error_count,
                     duration_ms_sum = metrics_rollup.duration_ms_sum + new_row.duration_ms_sum,
                     duration_ms_max = GREATEST(metrics_rollup.duration_ms_max, new_row.duration_ms_max),
                     bytes_in        = metrics_rollup.bytes_in + new_row.bytes_in,
                     bytes_out       = metrics_rollup.bytes_out + new_row.bytes_out,
                     h_le_10         = metrics_rollup.h_le_10 + new_row.h_le_10,
                     h_le_50         = metrics_rollup.h_le_50 + new_row.h_le_50,
                     h_le_100        = metrics_rollup.h_le_100 + new_row.h_le_100,
                     h_le_250        = metrics_rollup.h_le_250 + new_row.h_le_250,
                     h_le_500        = metrics_rollup.h_le_500 + new_row.h_le_500,
                     h_le_1000       = metrics_rollup.h_le_1000 + new_row.h_le_1000,
                     h_le_2500       = metrics_rollup.h_le_2500 + new_row.h_le_2500,
                     h_le_5000       = metrics_rollup.h_le_5000 + new_row.h_le_5000,
                     h_gt_5000       = metrics_rollup.h_gt_5000 + new_row.h_gt_5000"),
                [
                    'bucket'          => $this->datetime($b['bucket_started_at']),
                    'worker_id'       => 'hub-relay',
                    'request_count'   => $b['request_count'],
                    'error_count'     => $b['error_count'],
                    'duration_ms_sum' => $b['duration_ms_sum'],
                    'duration_ms_max' => $b['duration_ms_max'],
                    'bytes_in'        => $b['bytes_in'],
                    'bytes_out'       => $b['bytes_out'],
                    'h0'              => $h[10] ?? 0,
                    'h1'              => $h[50] ?? 0,
                    'h2'              => $h[100] ?? 0,
                    'h3'              => $h[250] ?? 0,
                    'h4'              => $h[500] ?? 0,
                    'h5'              => $h[1000] ?? 0,
                    'h6'              => $h[2500] ?? 0,
                    'h7'              => $h[5000] ?? 0,
                    'h8'              => $h[-1] ?? 0,
                ]
            );
            unset($buckets[$key]);
        }
    }

    /**
     * Upsert the drained per-route buckets in chunked multi-`VALUES` batches.
     *
     * One statement per {@see ROUTE_BATCH_ROWS}-row chunk replaces the old
     * one-round-trip-per-bucket while-loop ([H-edge-012]): a route-cardinality
     * spike (up to the registry's 200-route cap, scanner traffic) no longer
     * stretches the flush across 200 serial statements per 5s tick. The ODKU
     * accumulate expressions are byte-identical to the single-row form — a
     * batch changes no row's outcome, because the drained set is already
     * unique on the PRIMARY KEY (bucket+method+route; worker_id is the
     * constant 'hub-relay' per tick).
     *
     * Bind names carry a FIXED-WIDTH zero-padded row suffix (`:bucket_00`,
     * `:route_49`, …): under emulated prepares a placeholder that is a strict
     * prefix of another mis-rewrites and throws HY093, and unpadded `:x_1`
     * would be a prefix of `:x_10` (see {@see flushOverall()} for the same
     * trap). Equal-width suffixes keep every name prefix-free of every other.
     *
     * Consumed by reference: a chunk is spliced out only AFTER its statement
     * returns, so a failure leaves the whole undelivered tail (including the
     * failed chunk) for the caller's restoreRollups() hand-back — the same
     * merge-back law the single-row loop enforced.
     *
     * @param array<int, array{
     *     bucket_started_at: int,
     *     method: string,
     *     route: string,
     *     request_count: int,
     *     error_count: int,
     *     duration_ms_sum: int,
     *     duration_ms_max: int
     * }> $routes
     *
     * @return void
     */
    private function flushRoutes(array &$routes): void
    {
        if ($routes === []) {
            return;
        }

        $db = ConnectionPool::getConnection(self::CONNECTION);

        while ($routes !== []) {
            $chunk = array_slice($routes, 0, self::ROUTE_BATCH_ROWS);

            $rowTuples = [];
            $params    = [];
            foreach ($chunk as $i => $r) {
                $s = sprintf('%02d', $i);
                $rowTuples[] = "(:bucket_$s, :worker_id_$s, :method_$s, :route_$s,"
                    . " :request_count_$s, :error_count_$s, :duration_ms_sum_$s, :duration_ms_max_$s)";
                $params["bucket_$s"]          = $this->datetime($r['bucket_started_at']);
                $params["worker_id_$s"]       = 'hub-relay';
                $params["method_$s"]          = $r['method'];
                $params["route_$s"]           = $r['route'];
                $params["request_count_$s"]   = $r['request_count'];
                $params["error_count_$s"]     = $r['error_count'];
                $params["duration_ms_sum_$s"] = $r['duration_ms_sum'];
                $params["duration_ms_max_$s"] = $r['duration_ms_max'];
            }

            $db->query(
                UpsertSyntax::adapt("INSERT INTO metrics_route_rollup
                 (bucket_started_at, worker_id, method, route,
                  request_count, error_count, duration_ms_sum, duration_ms_max)
                 VALUES " . implode(', ', $rowTuples) . "
                 AS new_row
                 ON DUPLICATE KEY UPDATE
                     request_count   = metrics_route_rollup.request_count + new_row.request_count,
                     error_count     = metrics_route_rollup.error_count + new_row.error_count,
                     duration_ms_sum = metrics_route_rollup.duration_ms_sum + new_row.duration_ms_sum,
                     duration_ms_max = GREATEST(metrics_route_rollup.duration_ms_max, new_row.duration_ms_max)"),
                $params
            );

            // Consume only after the statement returned: a throw leaves this
            // chunk in $routes for the restoreRollups() redelivery path.
            array_splice($routes, 0, self::ROUTE_BATCH_ROWS);
        }
    }

    /**
     * Upsert the active-connection snapshot with computed byte rates.
     *
     * @param array<string, array{
     *     kind: string,
     *     user_id: ?string,
     *     remote_ip: ?string,
     *     session_id: ?string,
     *     media_item_id: ?string,
     *     bytes_in: int,
     *     bytes_out: int,
     *     opened_at: int,
     *     last_seen_at: int
     * }> $connections
     * @param int $nowTs Unix timestamp of the flush.
     *
     * @return void
     */
    private function flushConnections(array $connections, int $nowTs): void
    {
        $db = ConnectionPool::getConnection(self::CONNECTION);

        foreach ($connections as $id => $c) {
            $prev    = $this->previousBytes[$id] ?? ['in' => $c['bytes_in'], 'out' => $c['bytes_out']];
            $inRate  = max(0, intdiv($c['bytes_in'] - $prev['in'], $this->flushIntervalSeconds));
            $outRate = max(0, intdiv($c['bytes_out'] - $prev['out'], $this->flushIntervalSeconds));
            $this->previousBytes[$id] = ['in' => $c['bytes_in'], 'out' => $c['bytes_out']];

            // NOTE: the byte placeholders are :bytes_in_val / :bytes_out_val, NOT
            // :bytes_in / :bytes_out. Under emulated prepares (which this hub's
            // PhlixMySQLConnection requires — native prepares corrupt across
            // coroutine yields) a named placeholder that is a strict PREFIX of
            // another in the same statement (:bytes_in ⊂ :bytes_in_rate) makes PDO
            // rewrite the wrong token and throw SQLSTATE[HY093] "parameter was not
            // defined". Keep no placeholder name a prefix of another here.
            $db->query(
                UpsertSyntax::adapt("INSERT INTO metrics_connections
                 (connection_id, worker_id, kind, user_id, remote_ip, session_id,
                  media_item_id, bytes_in, bytes_out, bytes_in_rate, bytes_out_rate,
                  opened_at, last_seen_at)
                 VALUES (:id, :worker_id, :kind, :user_id, :remote_ip, :session_id,
                         :media_item_id, :bytes_in_val, :bytes_out_val, :bytes_in_rate, :bytes_out_rate,
                         :opened_at, :last_seen_at)
                 AS new_row
                 ON DUPLICATE KEY UPDATE
                     kind           = new_row.kind,
                     user_id        = new_row.user_id,
                     remote_ip      = new_row.remote_ip,
                     session_id     = new_row.session_id,
                     media_item_id  = new_row.media_item_id,
                     bytes_in       = new_row.bytes_in,
                     bytes_out      = new_row.bytes_out,
                     bytes_in_rate  = new_row.bytes_in_rate,
                     bytes_out_rate = new_row.bytes_out_rate,
                     last_seen_at   = new_row.last_seen_at"),
                [
                    'id'             => $id,
                    'worker_id'      => 'hub-relay',
                    'kind'           => $c['kind'],
                    'user_id'        => $c['user_id'],
                    'remote_ip'      => $c['remote_ip'],
                    'session_id'     => $c['session_id'],
                    'media_item_id'  => $c['media_item_id'],
                    'bytes_in_val'   => $c['bytes_in'],
                    'bytes_out_val'  => $c['bytes_out'],
                    'bytes_in_rate'  => $inRate,
                    'bytes_out_rate' => $outRate,
                    'opened_at'     => $this->datetime($c['opened_at']),
                    'last_seen_at'  => $this->datetime($c['last_seen_at']),
                ]
            );
        }

        // Forget rate-tracking state for connections that have gone away.
        foreach (array_keys($this->previousBytes) as $trackedId) {
            if (!isset($connections[$trackedId])) {
                unset($this->previousBytes[$trackedId]);
            }
        }
    }

    /**
     * Upsert the drained relay-observability metrics into the migration-036
     * relay columns of `metrics_rollup`.
     *
     * The latency histogram is already time-bucketed by the registry, so each
     * bucket's histogram is written into that bucket's row. The scalar
     * counters/gauges (pending gauge, reply-drops, 503/504 counters, decode
     * buffer gauge) are window totals with no per-observation bucket, so they
     * go into the current flush bucket. Counters accumulate
     * (`col = <table>.col + new_row.col`); gauges take the window high-water mark
     * (`GREATEST(<table>.col, new_row.col)`), matching the migration-036 semantics
     * ("pending requests gauge — high-water mark across the flush window").
     * An all-zero window is skipped so idle flushes never churn empty rows.
     *
     * Bind names are deliberately non-prefixing (`:rl0..:rl8`, `:re503`,
     * `:re504`, …) — under emulated prepares a placeholder that is a strict
     * prefix of another in the same statement mis-rewrites and throws HY093
     * (see {@see flushOverall()} / {@see flushConnections()}).
     *
     * @param array{
     *     pending_requests: int,
     *     reply_drops: int,
     *     cancels: int,
     *     latency_histogram: array<int, array<int, int>>,
     *     error_503: int,
     *     error_504: int,
     *     decode_buffer_bytes: int
     * } $relay          The drained relay metrics.
     * @param int $scalarBucketTs Bucket start for the scalar counters/gauges.
     *
     * @return void
     */
    private function flushRelay(array $relay, int $scalarBucketTs): void
    {
        // Per-bucket relay column values. Latency buckets carry only the
        // histogram; the scalar bucket also carries the counters/gauges.
        /**
         * @var array<int, array{
         *     pending: int, drops: int, cancels: int, e503: int, e504: int, buffer: int,
         *     hist: array<int, int>
         * }> $rows
         */
        $rows = [];

        foreach ($relay['latency_histogram'] as $bucketTs => $hist) {
            $rows[$bucketTs] = [
                'pending' => 0, 'drops' => 0, 'cancels' => 0, 'e503' => 0, 'e504' => 0, 'buffer' => 0,
                'hist' => $hist,
            ];
        }

        if (!isset($rows[$scalarBucketTs])) {
            $rows[$scalarBucketTs] = [
                'pending' => 0, 'drops' => 0, 'cancels' => 0, 'e503' => 0, 'e504' => 0, 'buffer' => 0,
                'hist' => [],
            ];
        }
        $rows[$scalarBucketTs]['pending'] = $relay['pending_requests'];
        $rows[$scalarBucketTs]['drops']   = $relay['reply_drops'];
        $rows[$scalarBucketTs]['cancels'] = $relay['cancels'];
        $rows[$scalarBucketTs]['e503']    = $relay['error_503'];
        $rows[$scalarBucketTs]['e504']    = $relay['error_504'];
        $rows[$scalarBucketTs]['buffer']  = $relay['decode_buffer_bytes'];

        $db = ConnectionPool::getConnection(self::CONNECTION);

        foreach ($rows as $bucketTs => $row) {
            $h = $row['hist'];
            // Skip an all-zero window so idle flushes don't churn empty rows.
            if (
                $row['pending'] === 0 && $row['drops'] === 0 && $row['cancels'] === 0
                && $row['e503'] === 0 && $row['e504'] === 0 && $row['buffer'] === 0
                && array_sum($h) === 0
            ) {
                continue;
            }

            $db->query(
                UpsertSyntax::adapt("INSERT INTO metrics_rollup
                 (bucket_started_at, worker_id,
                  relay_pending_requests, relay_reply_drops,
                  relay_latency_h_le_10, relay_latency_h_le_50, relay_latency_h_le_100,
                  relay_latency_h_le_250, relay_latency_h_le_500, relay_latency_h_le_1000,
                  relay_latency_h_le_2500, relay_latency_h_le_5000, relay_latency_h_gt_5000,
                  relay_error_503, relay_error_504, relay_decode_buffer_bytes, relay_cancels)
                 VALUES (:bucket, :worker_id,
                         :rpending, :rdrops,
                         :rl0, :rl1, :rl2, :rl3, :rl4, :rl5, :rl6, :rl7, :rl8,
                         :re503, :re504, :rbuffer, :rcancels)
                 AS new_row
                 ON DUPLICATE KEY UPDATE
                     relay_pending_requests =
                         GREATEST(metrics_rollup.relay_pending_requests, new_row.relay_pending_requests),
                     relay_reply_drops         = metrics_rollup.relay_reply_drops + new_row.relay_reply_drops,
                     relay_latency_h_le_10     = metrics_rollup.relay_latency_h_le_10 + new_row.relay_latency_h_le_10,
                     relay_latency_h_le_50     = metrics_rollup.relay_latency_h_le_50 + new_row.relay_latency_h_le_50,
                     relay_latency_h_le_100    = metrics_rollup.relay_latency_h_le_100 + new_row.relay_latency_h_le_100,
                     relay_latency_h_le_250    = metrics_rollup.relay_latency_h_le_250 + new_row.relay_latency_h_le_250,
                     relay_latency_h_le_500    = metrics_rollup.relay_latency_h_le_500 + new_row.relay_latency_h_le_500,
                     relay_latency_h_le_1000 =
                         metrics_rollup.relay_latency_h_le_1000 + new_row.relay_latency_h_le_1000,
                     relay_latency_h_le_2500 =
                         metrics_rollup.relay_latency_h_le_2500 + new_row.relay_latency_h_le_2500,
                     relay_latency_h_le_5000 =
                         metrics_rollup.relay_latency_h_le_5000 + new_row.relay_latency_h_le_5000,
                     relay_latency_h_gt_5000 =
                         metrics_rollup.relay_latency_h_gt_5000 + new_row.relay_latency_h_gt_5000,
                     relay_error_503           = metrics_rollup.relay_error_503 + new_row.relay_error_503,
                     relay_error_504           = metrics_rollup.relay_error_504 + new_row.relay_error_504,
                     relay_decode_buffer_bytes =
                         GREATEST(metrics_rollup.relay_decode_buffer_bytes, new_row.relay_decode_buffer_bytes),
                     relay_cancels             = metrics_rollup.relay_cancels + new_row.relay_cancels"),
                [
                    'bucket'    => $this->datetime($bucketTs),
                    'worker_id' => 'hub-relay',
                    'rpending'  => $row['pending'],
                    'rdrops'    => $row['drops'],
                    'rl0'       => $h[10] ?? 0,
                    'rl1'       => $h[50] ?? 0,
                    'rl2'       => $h[100] ?? 0,
                    'rl3'       => $h[250] ?? 0,
                    'rl4'       => $h[500] ?? 0,
                    'rl5'       => $h[1000] ?? 0,
                    'rl6'       => $h[2500] ?? 0,
                    'rl7'       => $h[5000] ?? 0,
                    'rl8'       => $h[-1] ?? 0,
                    're503'     => $row['e503'],
                    're504'     => $row['e504'],
                    'rbuffer'   => $row['buffer'],
                    'rcancels'  => $row['cancels'],
                ]
            );
        }
    }

    /**
     * Format a Unix timestamp as a MySQL DATETIME string.
     *
     * @param int $ts Unix timestamp.
     *
     * @return string `Y-m-d H:i:s`.
     */
    private function datetime(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * Read an int config value with a default.
     *
     * @param array<string, mixed> $config
     * @param string               $key
     * @param int                  $default
     *
     * @return int
     */
    private function cfgInt(array $config, string $key, int $default): int
    {
        /** @var mixed $v */
        $v = $config[$key] ?? null;
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && is_numeric($v)) {
            return (int) $v;
        }
        return $default;
    }
}
