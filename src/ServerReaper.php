<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

use Phlix\Shared\Database\MysqlError;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Workerman\Timer;

/**
 * Periodic maintenance task that:
 *
 *  - B2: marks servers as `offline` when they have not sent a heartbeat within
 *    the threshold AND have no live relay session.  This makes `servers.status`
 *    authoritative (the durable/last-known view for the dashboard) rather than
 *    a value that is written but never read.
 *
 *  - P2: purges heartbeat rows older than the retention window so the table
 *    does not grow unboundedly (only the latest ~20 rows are ever read, so
 *    retention can be aggressive).
 *
 *  - R19-11: purges `audit_logs` rows older than the retention window. The
 *    table is INSERT-only in every code path — before this sweeper it grew
 *    without bound forever. Same two-phase keyed delete as the heartbeat
 *    sweep, on the same timer (no second periodic worker, no new fork-time
 *    scheduling surface).
 *
 *  - M-HUB-26: purges CLOSED federation session rows (`federation_sessions`
 *    with `alive = 0`) older than the retention window. The federation
 *    session reaper marks rows dead; nothing deleted them, so every
 *    handshake-then-drop cycle left a permanent row. Same two-phase keyed
 *    delete as the heartbeat sweep.
 *
 * S-hub-once-057: the four sweeps run as INDEPENDENT time-sliced Timer slots
 * armed by {@see start()} — one guarded slot per job in {@see sweepJobs()},
 * staggered across the interval — so a slow or throwing sweep can no longer
 * starve its siblings the way the old single sequential tick callback did.
 * The aggregate pass ({@see tick()}, wrapped by {@see runTickGuarded()})
 * stays public for manual operation and tests. The reaper is started from
 * {@see HubServicesProvider::boot()}.
 *
 * @package Phlix\Hub\Hub
 */
final class ServerReaper
{
    /**
     * How long a server must be silent before being marked offline.
     *
     * Default 180 s = 3 × the 60 s heartbeat interval.
     *
     * @var int
     */
    public const DEFAULT_OFFLINE_THRESHOLD_SECONDS = 180;

    /**
     * Default heartbeat retention in days.
     *
     * Only the latest ~20 rows per server are ever read, so 7 days is safe.
     *
     * @var int
     */
    public const DEFAULT_HEARTBEAT_RETENTION_DAYS = 7;

    /**
     * Default interval between reaper scans in seconds.
     *
     * @var int
     */
    public const DEFAULT_INTERVAL_SECONDS = 60;

    /**
     * Default audit-log retention in days (R19-11).
     *
     * A year keeps a full incident-investigation window while capping the
     * previously unbounded, INSERT-only `audit_logs` table. Override via
     * `config/server.php['audit_retention_days']` (env
     * HUB_AUDIT_RETENTION_DAYS).
     *
     * @var int
     */
    public const DEFAULT_AUDIT_RETENTION_DAYS = 365;

    /**
     * Maximum heartbeat rows purged per {@see sweepHeartbeats()} call.
     *
     * Bounds the lock footprint of a single sweep; the leftover backlog (if
     * any) is caught by the next tick.
     *
     * @var int
     */
    private const HEARTBEAT_SWEEP_BATCH_SIZE = 1000;

    /**
     * Maximum audit rows purged per {@see sweepAuditLogs()} call (R19-11).
     *
     * Same lock-footprint bound as the heartbeat sweep.
     *
     * @var int
     */
    private const AUDIT_SWEEP_BATCH_SIZE = 1000;

    /**
     * Federation session rows (alive = 0) are deleted once their
     * `last_heartbeat_at` is older than this many days (M-HUB-26).
     *
     * Not a config dial on purpose: the value only has to comfortably exceed
     * the longest incident-investigation lookback for "when did this peer
     * last talk to us", and 7 days is what the heartbeat sweep already ships
     * with. A dial invites the zero-retention mass-delete footgun
     * {@see normalizeRetentionDays()} exists to defuse.
     *
     * @var int
     */
    public const DEFAULT_FEDERATION_SESSION_RETENTION_DAYS = 7;

    /**
     * Maximum closed-session rows purged per {@see sweepDeadFederationSessions()} call.
     *
     * @var int
     */
    private const FEDERATION_SESSION_SWEEP_BATCH_SIZE = 1000;

    /**
     * Maximum stale servers flipped per {@see markStaleServersOffline()} call.
     *
     * Same lock-footprint bound as the delete sweeps: the phase-1 read is
     * non-locking, but every per-PK UPDATE in phase 2 still queues behind
     * whatever lock that `servers` row already holds (the heartbeat writer),
     * so bounding the batch bounds the row locks one pass can accumulate.
     * The leftover backlog (if any) is caught by the next tick.
     *
     * @var int
     */
    private const STALE_SERVER_SWEEP_BATCH_SIZE = 1000;

    /**
     * Attempts (initial pass + retries) allowed for one deadlock-prone sweep.
     *
     * @var int
     */
    private const DEADLOCK_MAX_ATTEMPTS = 3;

    /**
     * Hard ceiling (~100 years) for any retention window in days.
     *
     * Mirrors phlix-server's StatsCollector::retentionDays() cap idiom: a
     * fat-fingered huge value must not turn the sweep predicate into an
     * effectively-never-true no-op via integer overflow on other engines.
     *
     * @var int
     */
    public const RETENTION_DAYS_CAP = 36500;

    /** Days of heartbeat history to retain (normalized, never < 1). */
    private readonly int $heartbeatRetentionDays;

    /** Days of audit-log history to retain (normalized, never < 1). */
    private readonly int $auditRetentionDays;

    /**
     * Worst failure seen in the current sweep cycle, carried by
     * {@see runSweepGuarded()} to every later slot's report.
     *
     * `MaintenanceHeartbeat::recordSweep()` is per-task last-write-wins, so
     * naive per-slot success reporting would let a sibling's clean stamp mask
     * a failing sweep (a permanently-failing first slot would show healthy
     * every interval — worse liveness than the old single chain). The
     * cycle's first job resets this; every later slot re-reports it until the
     * next cycle begins, so the cycle's final stamp always carries its worst
     * outcome.
     */
    private ?\Throwable $sweepCycleFailure = null;

    /**
     * Every Timer id armed by {@see start()} (persistent slots plus un-fired
     * stagger one-shots); cancelled together by {@see stop()}.
     *
     * @var list<int>
     */
    private array $sweepTimerIds = [];

    /**
     * Normalize a raw retention value into a safe day count.
     *
     * The mass-delete footgun this kills: `HUB_AUDIT_RETENTION_DAYS=0` used
     * to survive both the config `$envInt` (is_numeric accepts 0) and the
     * provider `is_int` gate, reaching the sweep SQL as
     * `created_at < NOW() - INTERVAL 0 DAY` — which matches EVERY audit row,
     * so each 60 s tick deleted `audit_logs` 1000 rows at a time. A retention
     * window of zero or fewer days is not "keep nothing", it is "wipe the
     * table"; the honest reading of a non-positive dial is "the operator
     * mis-typed it", so it falls back to the safe default (loudly, at the
     * constructor). Same shape as phlix-server StatsCollector::retentionDays().
     *
     * @param mixed $raw     Raw config/env value (int, numeric string, null, garbage).
     * @param int   $default Default applied when $raw is non-numeric or < 1.
     */
    public static function normalizeRetentionDays(mixed $raw, int $default): int
    {
        if (!is_numeric($raw)) {
            return $default;
        }

        $days = (int) $raw;
        if ($days < 1) {
            return $default;
        }

        return min($days, self::RETENTION_DAYS_CAP);
    }

    /**
     * @param \Workerman\MySQL\Connection $db                       Database connection.
     * @param StructuredLogger             $logger                  Structured logger.
     * @param int                          $intervalSeconds         Interval between scans.
     * @param int                          $offlineThresholdSeconds Seconds after last_seen_at before a
     *                                                                server is considered offline.
     * @param int                          $heartbeatRetentionDays  Days of heartbeat history to retain;
     *                                                                normalized via {@see normalizeRetentionDays()}
     *                                                                — non-positive falls back to the default.
     * @param int                          $auditRetentionDays      Days of audit-log history to retain
     *                                                                (R19-11); normalized the same way.
     */
    public function __construct(
        private readonly \Workerman\MySQL\Connection $db,
        private readonly StructuredLogger $logger,
        private readonly int $intervalSeconds = self::DEFAULT_INTERVAL_SECONDS,
        private readonly int $offlineThresholdSeconds = self::DEFAULT_OFFLINE_THRESHOLD_SECONDS,
        int $heartbeatRetentionDays = self::DEFAULT_HEARTBEAT_RETENTION_DAYS,
        int $auditRetentionDays = self::DEFAULT_AUDIT_RETENTION_DAYS,
    ) {
        $this->heartbeatRetentionDays = self::normalizeRetentionDays(
            $heartbeatRetentionDays,
            self::DEFAULT_HEARTBEAT_RETENTION_DAYS,
        );
        $this->auditRetentionDays = self::normalizeRetentionDays(
            $auditRetentionDays,
            self::DEFAULT_AUDIT_RETENTION_DAYS,
        );

        if ($this->heartbeatRetentionDays !== $heartbeatRetentionDays) {
            $this->logger->warning('ServerReaper: rejected heartbeat retention window, falling back to default', [
                'provided_days' => $heartbeatRetentionDays,
                'effective_days' => $this->heartbeatRetentionDays,
                'reason' => 'retention window must be between 1 and ' . self::RETENTION_DAYS_CAP . ' days',
            ]);
        }

        if ($this->auditRetentionDays !== $auditRetentionDays) {
            $this->logger->warning('ServerReaper: rejected audit-log retention window, falling back to default', [
                'provided_days' => $auditRetentionDays,
                'effective_days' => $this->auditRetentionDays,
                'reason' => 'retention window must be between 1 and ' . self::RETENTION_DAYS_CAP . ' days',
            ]);
        }
    }

    /**
     * The four maintenance sweeps as named, independently schedulable jobs.
     *
     * Insertion order IS the cycle order: {@see start()} arms one guarded
     * Timer slot per entry (S-hub-once-057), and {@see runSweepGuarded()}
     * treats the first key as the start of a new sweep cycle. The keys appear
     * verbatim in the per-sweep failure log context, which is what the
     * maintenance heartbeat operator reads when a sweep is broken.
     *
     * @return array<string, callable(): int> job label => sweep closure
     */
    public function sweepJobs(): array
    {
        return [
            'mark_stale_servers_offline' => fn (): int => $this->markStaleServersOffline(),
            'heartbeat_sweep' => fn (): int => $this->sweepHeartbeats(),
            'audit_sweep' => fn (): int => $this->sweepAuditLogs(),
            'federation_session_sweep' => fn (): int => $this->sweepDeadFederationSessions(),
        ];
    }

    /**
     * Run exactly one named sweep so that NOTHING escapes to the event loop.
     *
     * This is what each Timer slot armed by {@see start()} actually holds
     * (S-hub-once-057). Public so a test can invoke exactly what a slot holds
     * without going through Workerman. See {@see start()} for why per-sweep
     * guarding is not optional.
     *
     * The failure passed to `$onSweep` is the cycle's STICKY-WORST outcome,
     * not just this job's own: within one interval window every slot re-reports
     * the first failure seen since the cycle's first slot ran, so the
     * maintenance heartbeat stays DEGRADED across the whole window even when
     * the failing sweep's siblings stamp success after it.
     *
     * @param string                           $job      One of the {@see sweepJobs()} keys.
     * @param (\Closure(?\Throwable): void)|null $onSweep Cycle reporter, or null.
     *
     * @return void
     *
     * @throws \InvalidArgumentException On an unknown job label — a wiring
     *                                   mistake, fail-fast, never swallowed
     *                                   (the label can only come from code,
     *                                   never from a timer payload).
     */
    public function runSweepGuarded(string $job, ?\Closure $onSweep = null): void
    {
        $jobs = $this->sweepJobs();

        if (!isset($jobs[$job])) {
            throw new \InvalidArgumentException('Unknown ServerReaper sweep job: ' . $job);
        }

        if ($job === array_key_first($jobs)) {
            $this->sweepCycleFailure = null;
        }

        try {
            $jobs[$job]();
        } catch (\Throwable $e) {
            $this->sweepCycleFailure ??= $e;
            $this->logger->error('ServerReaper: ' . $job . ' sweep failed', [
                'job' => $job,
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        if ($onSweep !== null) {
            $onSweep($this->sweepCycleFailure);
        }
    }

    /**
     * Start the periodic reaper as independent time-sliced timer slots.
     *
     * ## S312 — every slot callback is GUARDED, and that is load-bearing
     *
     * `[$this, 'tick']` used to be the callback. {@see markStaleServersOffline()}
     * was then a bare `$this->db->query(...)` and the connection is lazy, so with
     * no reachable database the first tick threw `PDOException: SQLSTATE[HY000]
     * [2002] Connection refused` into the event loop. Workerman hands an
     * exception that escapes a callback to the error handler installed in
     * `Worker::run()` — `Worker::stopAll(250, $exception)` — which kills the
     * whole maintenance worker; the master then re-forks it, once per interval,
     * silently (the child exits **0**, and the master only logs a NON-zero
     * status). See {@see \Phlix\Hub\Health\MaintenanceHeartbeat} for the
     * measurements.
     *
     * ## S-hub-once-057 — one slot per sweep, not one sequential chain
     *
     * Even guarded, the single callback ran the four sweeps back-to-back: a
     * throw inside the first one starved the other three until the next tick,
     * and one slow sweep (two-phase keyed deletes, deadlock ladder retries)
     * pushed every later one — and the liveness stamp — out behind it. Now
     * every job in {@see sweepJobs()} owns a persistent guarded slot of its
     * own: slot 0 arms immediately and starts each cycle, the rest stagger
     * their first fire across the interval so one interval's work time-slices
     * evenly instead of queueing. A failing sweep costs exactly its own slot;
     * siblings keep running on schedule, each reporting the cycle's
     * sticky-worst outcome through {@see runSweepGuarded()}.
     *
     * @param (\Closure(?\Throwable): void)|null $onSweep Called after every completed sweep slot with the
     *                                                    cycle's sticky-worst failure, or null when the
     *                                                    cycle has been clean so far — the maintenance
     *                                                    worker's liveness record.
     *
     * @return int Timer ID of the first slot (pass to Timer::del() to cancel
     *             that slot alone; {@see stop()} cancels the whole set).
     */
    public function start(?\Closure $onSweep = null): int
    {
        $jobs = array_keys($this->sweepJobs());
        $count = count($jobs);

        $firstTimerId = $this->armSweepSlot($jobs[0], $onSweep);

        // array_slice preserves the keys, so $index is the job's real slot
        // number (1..count-1) and the first fires fire evenly spaced.
        foreach (array_slice($jobs, 1) as $index => $job) {
            $offset = max(1, intdiv($index * $this->intervalSeconds, $count));
            $this->sweepTimerIds[] = Timer::add($offset, function () use ($job, $onSweep): void {
                $this->armSweepSlot($job, $onSweep);
            }, [], false);
        }

        $this->logger->debug('ServerReaper: started', [
            'interval_seconds' => $this->intervalSeconds,
            'offline_threshold_seconds' => $this->offlineThresholdSeconds,
            'heartbeat_retention_days' => $this->heartbeatRetentionDays,
            'audit_retention_days' => $this->auditRetentionDays,
            'sweep_slots' => $count,
        ]);

        return $firstTimerId;
    }

    /**
     * Arm one persistent guarded Timer slot for a sweep job and record its id.
     *
     * The callback shape below is pinned by a source-regex test: the scheduled
     * path must route through {@see runSweepGuarded()}, never through a bare
     * sweep call or {@see runTickGuarded()}.
     *
     * @param (\Closure(?\Throwable): void)|null $onSweep forwarded verbatim to
     *        {@see self::runSweepGuarded()}; the shape is that method's contract.
     */
    private function armSweepSlot(string $job, ?\Closure $onSweep): int
    {
        $timerId = Timer::add(
            $this->intervalSeconds,
            function () use ($job, $onSweep): void {
                $this->runSweepGuarded($job, $onSweep);
            },
        );

        $this->sweepTimerIds[] = $timerId;

        return $timerId;
    }

    /**
     * Cancel every timer slot armed by {@see start()}.
     *
     * The provider ignores start()'s return value, so this is the owner-side
     * handle for tests and manual operation. Deleting an already-fired
     * non-persistent stagger one-shot is a harmless Workerman no-op.
     */
    public function stop(): void
    {
        foreach ($this->sweepTimerIds as $timerId) {
            Timer::del($timerId);
        }

        $this->sweepTimerIds = [];
    }

    /**
     * Run one full aggregate reaper pass so that NOTHING escapes to the event loop.
     *
     * Since S-hub-once-057 the SCHEDULED path is the per-job slots armed by
     * {@see start()}; this aggregate wrapper stays for manual operation and
     * tests (it is the last-resort guard around {@see tick()}).
     *
     * Public so a test can invoke exactly what it holds without going
     * through Workerman. See {@see start()} for why the guard is not optional.
     *
     * @param (\Closure(?\Throwable): void)|null $onSweep Sweep-outcome reporter, or null.
     *
     * @return void
     */
    public function runTickGuarded(?\Closure $onSweep = null): void
    {
        $failure = null;

        try {
            $this->tick();
        } catch (\Throwable $e) {
            $failure = $e;
            $this->logger->error('ServerReaper: tick failed', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        if ($onSweep !== null) {
            $onSweep($failure);
        }
    }

    /**
     * Perform a single aggregate reaper scan — every maintenance sweep, back
     * to back, in {@see sweepJobs()} order.
     *
     * Deliberately UNGUARDED and sequential: this is the one-shot manual pass
     * (and what {@see runTickGuarded()} wraps). The scheduled, starvation-
     * proof path is the per-job guarded slots from {@see start()} — see
     * S-hub-once-057. Iterating the job list keeps the two paths from ever
     * drifting apart.
     *
     * Public so it can be called directly by tests or manually.
     *
     * @return void
     */
    public function tick(): void
    {
        foreach ($this->sweepJobs() as $sweep) {
            $sweep();
        }
    }

    /**
     * Mark servers as `offline` when they have no live relay session and their
     * last heartbeat is older than the configured threshold.
     *
     * Only flips servers that are not already `offline` to avoid unnecessary
     * writes on every tick.
     *
     * Two-phase keyed write (deadlock avoidance), the same shape as
     * {@see sweepHeartbeats()} and its siblings:
     *
     *  1. A plain, non-locking consistent SELECT picks the primary keys of up
     *     to {@see STALE_SERVER_SWEEP_BATCH_SIZE} stale servers, ordered by
     *     `id`. This read takes no row/gap locks at all — which is why the
     *     anti-join against `relay_sessions` lives HERE: an `id NOT IN
     *     (SELECT ... FROM relay_sessions ...)` predicate inside the write is
     *     what made the old single UPDATE take a broad lock set across the
     *     subquery's probe range and deadlock/starve against concurrent
     *     session churn (every tunnel open/close touches `relay_sessions`).
     *     On the read side the same predicate is a lock-free consistent read.
     *  2. `UPDATE ... WHERE id = :id AND status != 'offline'` — one statement
     *     per PRIMARY KEY, issued in PK order — flips exactly those rows. Each
     *     statement locks one `servers` row, never a range and never the
     *     session table. The `status != 'offline'` arm is re-checked per write
     *     so a server whose heartbeat landed between the two phases is not
     *     falsely flipped, and a ladder retry (phase 1 re-runs after a
     *     deadlock) can never double-flip a row the aborted pass had already
     *     committed.
     *
     * The bounded deadlock-retry ladder ({@see runWithDeadlockRetry()}) wraps
     * both phases. Observable outcome is unchanged from the single UPDATE:
     * the same rows go offline, the return value is still the number of rows
     * actually flipped, and the same info line is logged when it is non-zero.
     * At most one batch of {@see STALE_SERVER_SWEEP_BATCH_SIZE} ids is
     * processed per call; any leftover backlog is drained by the next tick.
     *
     * @return int Number of servers marked offline.
     */
    public function markStaleServersOffline(): int
    {
        return $this->runWithDeadlockRetry(
            function (): int {
                // Phase 1: non-locking read of the stale PKs, PK-ordered so
                // phase 2 acquires row locks in a deterministic order.
                /** @var mixed $rows */
                $rows = $this->db->query(
                    "SELECT id FROM servers
                     WHERE status != 'offline'
                       AND last_seen_at < NOW() - INTERVAL :threshold SECOND
                       AND id NOT IN (
                           SELECT DISTINCT server_id
                           FROM relay_sessions
                           WHERE closed_at IS NULL
                       )
                     ORDER BY id
                     LIMIT " . self::STALE_SERVER_SWEEP_BATCH_SIZE,
                    ['threshold' => $this->offlineThresholdSeconds],
                );

                $ids = [];
                if (is_array($rows)) {
                    /** @var list<array<string, mixed>> $rows */
                    foreach ($rows as $row) {
                        /** @var mixed $rawId */
                        $rawId = $row['id'] ?? null;
                        if (is_string($rawId) && $rawId !== '') {
                            $ids[] = $rawId;
                        }
                    }
                }

                // Nothing stale — no lock-taking UPDATE needed.
                if ($ids === []) {
                    return 0;
                }

                // Phase 2: flip exactly those rows by PRIMARY KEY, one
                // statement per id. Colon-free named placeholder
                // (workerman/mysql prepends `:`).
                $count = 0;
                foreach ($ids as $id) {
                    /** @var mixed $result */
                    $result = $this->db->query(
                        "UPDATE servers SET status = 'offline' WHERE id = :id AND status != 'offline'",
                        ['id' => $id],
                    );
                    $count += is_numeric($result) ? (int) $result : 0;
                }

                if ($count > 0) {
                    $this->logger->info('ServerReaper: marked servers offline', [
                        'count' => $count,
                        'threshold_seconds' => $this->offlineThresholdSeconds,
                    ]);
                }

                return $count;
            },
            'stale server sweep',
        );
    }

    /**
     * Delete heartbeat rows older than the retention window.
     *
     * Only the latest ~20 rows per server are ever read (see
     * {@see HeartbeatHandler::getHeartbeatHistory()}), so aggressive retention
     * is safe.
     *
     * Two-phase keyed delete (deadlock avoidance):
     *
     *  1. A plain, non-locking consistent SELECT picks the primary keys of up
     *     to {@see HEARTBEAT_SWEEP_BATCH_SIZE} expired rows, ordered by `id`.
     *     This read takes no row/gap locks at all. The index
     *     `idx_server_heartbeats_received_at` (migration 034) keeps it a tight
     *     range scan.
     *  2. `DELETE ... WHERE id IN (:id_0, …)` removes exactly those rows by
     *     PRIMARY KEY. Locking only the specific PK rows (in PK order) avoids
     *     the next-key/gap locks that a single `DELETE ... WHERE received_at <
     *     :cutoff LIMIT 1000` takes across the whole expired range — which is
     *     what deadlocked against concurrent heartbeat INSERTs (each inserting
     *     a fresh row + touching the same `received_at` index) and the
     *     `servers` UPDATE in {@see markStaleServersOffline()}.
     *
     * Retention semantics are unchanged: at most one batch of
     * {@see HEARTBEAT_SWEEP_BATCH_SIZE} rows older than the cutoff is deleted
     * per call; any leftover backlog is drained by the next tick. The bounded
     * deadlock-retry ladder ({@see runWithDeadlockRetry()}) is retained as a
     * backstop.
     *
     * @return int Number of rows deleted.
     */
    public function sweepHeartbeats(): int
    {
        return $this->runWithDeadlockRetry(
            function (): int {
                // Phase 1: non-locking read of the expired PKs, PK-ordered so
                // phase 2 acquires row locks in a deterministic order.
                /** @var mixed $rows */
                $rows = $this->db->query(
                    'SELECT id FROM server_heartbeats
                     WHERE received_at < NOW() - INTERVAL :retention DAY
                     ORDER BY id
                     LIMIT ' . self::HEARTBEAT_SWEEP_BATCH_SIZE,
                    ['retention' => $this->heartbeatRetentionDays],
                );

                $ids = [];
                if (is_array($rows)) {
                    /** @var list<array<string, mixed>> $rows */
                    foreach ($rows as $row) {
                        /** @var mixed $rawId */
                        $rawId = $row['id'] ?? null;
                        if (is_string($rawId) && $rawId !== '') {
                            $ids[] = $rawId;
                        }
                    }
                }

                // Nothing expired — no lock-taking DELETE needed.
                if ($ids === []) {
                    return 0;
                }

                // Phase 2: delete exactly those rows by PRIMARY KEY. Colon-free
                // named placeholders (workerman/mysql prepends `:`).
                $placeholders = [];
                $params = [];
                foreach ($ids as $i => $id) {
                    $key = 'id_' . $i;
                    $placeholders[] = ':' . $key;
                    $params[$key] = $id;
                }

                /** @var mixed $result */
                $result = $this->db->query(
                    'DELETE FROM server_heartbeats WHERE id IN (' . implode(', ', $placeholders) . ')',
                    $params,
                );
                $count = is_numeric($result) ? (int) $result : 0;

                if ($count > 0) {
                    $this->logger->info('ServerReaper: heartbeat sweep complete', [
                        'deleted' => $count,
                        'retention_days' => $this->heartbeatRetentionDays,
                    ]);
                }

                return $count;
            },
            'heartbeat sweep',
        );
    }

    /**
     * Delete audit-log rows older than the retention window (R19-11).
     *
     * `audit_logs` is INSERT-only everywhere in the codebase, so without this
     * sweep the table grows unboundedly. Same two-phase keyed delete as
     * {@see sweepHeartbeats()} — non-locking PK SELECT (bounded batch,
     * PK-ordered) followed by `DELETE ... WHERE id IN (...)` on the primary
     * key — to avoid the next-key/gap-lock storm a ranged
     * `DELETE ... WHERE created_at < ... LIMIT n` would take against the
     * concurrent audit writers. The cutoff is DB-clock (`NOW()`), matching how
     * `created_at` defaults are stamped.
     *
     * @return int Number of rows deleted.
     */
    public function sweepAuditLogs(): int
    {
        return $this->runWithDeadlockRetry(
            function (): int {
                // Phase 1: non-locking read of the expired PKs, PK-ordered so
                // phase 2 acquires row locks in a deterministic order.
                // idx_created_at (migration 029) keeps it a tight range scan.
                /** @var mixed $rows */
                $rows = $this->db->query(
                    'SELECT id FROM audit_logs
                     WHERE created_at < NOW() - INTERVAL :retention DAY
                     ORDER BY id
                     LIMIT ' . self::AUDIT_SWEEP_BATCH_SIZE,
                    ['retention' => $this->auditRetentionDays],
                );

                $ids = [];
                if (is_array($rows)) {
                    /** @var list<array<string, mixed>> $rows */
                    foreach ($rows as $row) {
                        /** @var mixed $rawId */
                        $rawId = $row['id'] ?? null;
                        if (is_string($rawId) && $rawId !== '') {
                            $ids[] = $rawId;
                        }
                    }
                }

                // Nothing expired — no lock-taking DELETE needed.
                if ($ids === []) {
                    return 0;
                }

                // Phase 2: delete exactly those rows by PRIMARY KEY. Colon-free
                // named placeholders (workerman/mysql prepends `:`).
                $placeholders = [];
                $params = [];
                foreach ($ids as $i => $id) {
                    $key = 'id_' . $i;
                    $placeholders[] = ':' . $key;
                    $params[$key] = $id;
                }

                /** @var mixed $result */
                $result = $this->db->query(
                    'DELETE FROM audit_logs WHERE id IN (' . implode(', ', $placeholders) . ')',
                    $params,
                );
                $count = is_numeric($result) ? (int) $result : 0;

                if ($count > 0) {
                    $this->logger->info('ServerReaper: audit sweep complete', [
                        'deleted' => $count,
                        'retention_days' => $this->auditRetentionDays,
                    ]);
                }

                return $count;
            },
            'audit sweep',
        );
    }

    /**
     * Delete CLOSED federation session rows older than the retention window
     * (M-HUB-26).
     *
     * {@see \Phlix\Hub\Federation\FederationSessionManager::reapDeadSessions()}
     * marks stale sessions `alive = 0`; nothing ever removed them. On a hub
     * with flapping federation peers that is one permanent row per
     * handshake-then-drop cycle. Rows with `alive = 1` are NEVER touched by
     * this sweep — a live session's `last_heartbeat_at` is old only when the
     * reaper itself is behind, and purging a live row would erase the
     * session the peer manager still counts on.
     *
     * Two-phase keyed delete (deadlock avoidance), exactly as in
     * {@see sweepHeartbeats()}: a non-locking SELECT of expired ids ordered by
     * `last_heartbeat_at` — the indexed scan column, so the batch drains the
     * oldest-dead rows first without a filesort (hub-tunnel-050) — then
     * `DELETE ... WHERE id IN (...)` by PRIMARY KEY. The predicate
     * rides `idx_last_heartbeat`; the `alive = 0` filter is checked per row.
     * `last_heartbeat_at` is never rewritten once a row is dead, so the
     * cutoff is stable — no row re-enters the window.
     *
     * @return int Number of rows deleted.
     */
    public function sweepDeadFederationSessions(): int
    {
        return $this->runWithDeadlockRetry(
            function (): int {
                /** @var mixed $rows */
                $rows = $this->db->query(
                    'SELECT id FROM federation_sessions
                     WHERE alive = 0
                       AND last_heartbeat_at < NOW() - INTERVAL :retention DAY
                     ORDER BY last_heartbeat_at
                     LIMIT ' . self::FEDERATION_SESSION_SWEEP_BATCH_SIZE,
                    ['retention' => self::DEFAULT_FEDERATION_SESSION_RETENTION_DAYS],
                );

                $ids = [];
                if (is_array($rows)) {
                    /** @var list<array<string, mixed>> $rows */
                    foreach ($rows as $row) {
                        /** @var mixed $rawId */
                        $rawId = $row['id'] ?? null;
                        if (is_string($rawId) && $rawId !== '') {
                            $ids[] = $rawId;
                        }
                    }
                }

                // Nothing expired — no lock-taking DELETE needed.
                if ($ids === []) {
                    return 0;
                }

                // Phase 2: delete exactly those rows by PRIMARY KEY. Colon-free
                // named placeholders (workerman/mysql prepends `:`).
                $placeholders = [];
                $params = [];
                foreach ($ids as $i => $id) {
                    $key = 'id_' . $i;
                    $placeholders[] = ':' . $key;
                    $params[$key] = $id;
                }

                /** @var mixed $result */
                $result = $this->db->query(
                    'DELETE FROM federation_sessions WHERE id IN (' . implode(', ', $placeholders) . ')',
                    $params,
                );
                $count = is_numeric($result) ? (int) $result : 0;

                if ($count > 0) {
                    $this->logger->info('ServerReaper: federation session sweep complete', [
                        'deleted' => $count,
                        'retention_days' => self::DEFAULT_FEDERATION_SESSION_RETENTION_DAYS,
                    ]);
                }

                return $count;
            },
            'federation session sweep',
        );
    }

    /**
     * Run one sweep through the bounded deadlock-retry ladder.
     *
     * HUB-m56 [review hub__srphp]: the three sweeps used to carry three
     * verbatim copies of the same retry loop, and the retry-vs-abort decision
     * in each copy hinged on `strpos($e->getMessage(), 'Deadlock')` — English
     * error text. MySQL renders error 1213 in the CONNECTION's language
     * (`lc_messages`), so a hub talking to a non-English server would silently
     * lose every deadlock retry and start throwing at the caller instead. The
     * decision now runs off the error's wire identity — driver errno 1213 in
     * {@see \PDOException::$errorInfo}, or the SQLSTATE serialization-failure
     * class '40001' — and the message text is consulted nowhere.
     *
     * Preserved ladder semantics: {@see DEADLOCK_MAX_ATTEMPTS} attempts total,
     * linear backoff (50 ms x attempt), one debug line per retry carrying the
     * sweep label plus the `attempt`/`max_retries` context keys, and the final
     * PDOException re-thrown untouched when the ladder is exhausted — or when
     * the error is not a deadlock at all.
     *
     * @param callable(): int $sweep One sweep pass; returns the deleted-row count.
     * @param string          $what  Human label for the retry log line, e.g. 'heartbeat sweep'.
     *
     * @return int Number of rows deleted by the first pass that did not deadlock.
     */
    private function runWithDeadlockRetry(callable $sweep, string $what): int
    {
        for ($attempt = 1; $attempt <= self::DEADLOCK_MAX_ATTEMPTS; $attempt++) {
            try {
                return $sweep();
            } catch (\PDOException $e) {
                if ($attempt === self::DEADLOCK_MAX_ATTEMPTS || !self::isDeadlockError($e)) {
                    throw $e;
                }

                $this->logger->debug('ServerReaper: ' . $what . ' deadlock, retrying', [
                    'attempt' => $attempt,
                    'max_retries' => self::DEADLOCK_MAX_ATTEMPTS,
                    'error' => $e->getMessage(),
                ]);
                usleep(50000 * $attempt);
            }
        }

        return 0;
    }

    /**
     * Is this PDOException a MySQL deadlock (driver errno 1213 / SQLSTATE 40001)?
     *
     * Only machine-visible fields are read: a hand-rolled `new PDOException(...)`
     * (tests, or a driver that never populated `errorInfo`) carries neither, and
     * a localized "Deadlock found" sentence alone is deliberately NOT treated as
     * a deadlock — the old substring check retried on English text the server
     * never promised to speak.
     */
    private static function isDeadlockError(\PDOException $e): bool
    {
        // D-16 (refactor): the canonical detector's array arm — wire identity
        // only, per the HUB-m56 sweep law quoted above. The old hand-rolled
        // strict `=== 1213` comparison additionally missed numeric-string
        // error codes; MysqlError::driverCode normalises that shape.
        $code = MysqlError::driverCode($e->errorInfo);
        if ($code !== null) {
            return MysqlError::isDeadlock($code);
        }

        return (string) $e->getCode() === MysqlError::SQLSTATE_SERIALIZATION_FAILURE;
    }

    /**
     * Get the scan interval in seconds.
     */
    public function getIntervalSeconds(): int
    {
        return $this->intervalSeconds;
    }

    /**
     * Get the offline threshold in seconds.
     */
    public function getOfflineThresholdSeconds(): int
    {
        return $this->offlineThresholdSeconds;
    }

    /**
     * Get the heartbeat retention window in days.
     */
    public function getHeartbeatRetentionDays(): int
    {
        return $this->heartbeatRetentionDays;
    }

    /**
     * Get the audit-log retention window in days (R19-11).
     */
    public function getAuditRetentionDays(): int
    {
        return $this->auditRetentionDays;
    }
}
