<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\ServerReaper;
use InvalidArgumentException;
use RuntimeException;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Workerman\MySQL\Connection;
use Phlix\Shared\Database\RowMap;

/**
 * Manages relay sessions between the hub and enrolled servers.
 *
 * Responsibilities:
 *   - Register a new relay session when a server connects
 *   - Track bytes sent/received per session (batched in-memory, flushed on timer or close)
 *   - Close a relay session when the server disconnects
 *   - Mark superseded-at-promotion sessions 'superseding' and stamp their
 *     closed_at only at the true close, finalizing provenance to 'superseded'
 *   - Prune closed session history beyond the retention window (idle-reaper tick)
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class RelaySessionManager
{
    /**
     * Internal sentinel: the InvalidArgumentException message registerServer()
     * raises when the servers row is gone (deregistered or never created).
     * Tunnel::handleHelloFrame() keys its structured HELLO refusal on this
     * const — change both sites together. NOT a new wire code; the value must
     * stay 'SERVER_NOT_FOUND' (HTTP controllers map that message to 404
     * envelopes independently of this class).
     */
    public const string ROW_GONE_SENTINEL = 'SERVER_NOT_FOUND';

    /**
     * close_reason marker a prior session row carries while its tunnel is still
     * legitimately draining after a newer session for the same server was
     * promoted (S-tunnel-26). The row stays OPEN — closed_at is honestly NULL —
     * until {@see closeSession()} stamps it at the true end-of-drain, at which
     * point the marker finalizes to {@see CLOSE_REASON_SUPERSEDED}. Current-
     * session reads exclude superseding rows ({@see getActiveSession()}).
     */
    public const string CLOSE_REASON_SUPERSEDING = 'superseding';

    /**
     * Final provenance of a row that carried {@see CLOSE_REASON_SUPERSEDING}
     * when any close path (drain completion, stale reap, orphan reconcile)
     * stamped its closed_at: the supersede intent survives even though the
     * close itself arrives with a technical reason (tunnel-016).
     */
    public const string CLOSE_REASON_SUPERSEDED = 'superseded';

    /**
     * close_reason assignment shared by every session-close write. A row marked
     * 'superseding' finalizes to 'superseded'; any other row takes the caller's
     * reason verbatim. Single atomic SQL — no read-then-write window. The `%s`
     * hole is filled with the reason expression: a `:reason` placeholder or the
     * literal `'stale'`.
     */
    private const string CLOSE_REASON_FINALIZE_SQL =
        "close_reason = CASE WHEN close_reason = '" . self::CLOSE_REASON_SUPERSEDING
        . "' THEN '" . self::CLOSE_REASON_SUPERSEDED . "' ELSE %s END";

    /**
     * Retention window for CLOSED relay-session history rows (prune machinery
     * tunnel-029; window policy S-hub-edge-29, finding phlix-hub-edge-036).
     *
     * This is the owner-policy question migration 057 deferred. S-hub-edge-29
     * re-grounds the shipped default from 7 days (which merely mirrored
     * heartbeat retention {@see \Phlix\Hub\ServerReaper::DEFAULT_HEARTBEAT_RETENTION_DAYS})
     * to the plan's conservative keep-90-days: `relay_sessions` rows carry
     * per-session byte-accounting (bytes_in/bytes_out) that survives a
     * month+ of billing-audit interest, so one week was the aggressive end of
     * the spectrum for a DELETE-without-archive sweeper.
     *
     * The owner's FINAL window is a config flip, not a code change:
     * `config/server.php['relay_session_retention_days']` (env
     * HUB_RELAY_SESSION_RETENTION_DAYS), forwarded verbatim through
     * HubServicesProvider into the constructor and clamped here via the
     * shared {@see \Phlix\Hub\ServerReaper::normalizeRetentionDays()} belt
     * (non-positive → this default; oversized → capped at
     * {@see \Phlix\Hub\ServerReaper::RETENTION_DAYS_CAP} — never a zero-day
     * mass-delete).
     *
     * Closed rows are pruned in bounded batches on every
     * {@see reapStaleSessions()} tick; the range scan rides migration 057's
     * `idx_relay_sessions_closed_at` index, which exists for exactly this.
     * Rows with `closed_at IS NULL` (live sessions) are structurally never
     * touched by the prune.
     */
    public const int DEFAULT_RELAY_SESSION_RETENTION_DAYS = 90;

    /**
     * Maximum expired closed rows pruned per {@see reapStaleSessions()} call.
     * Two-phase keyed delete mirrors the heartbeat pruner
     * ({@see \Phlix\Hub\ServerReaper::sweepHeartbeats()}): a non-locking SELECT
     * picks the expired PKs in `closed_at` order — the order of the index it
     * scans — then a `DELETE ... WHERE id IN (...)` locks exactly those rows by
     * PK, in PK order — avoiding the next-key/gap
     * locks a range `DELETE ... WHERE closed_at < cutoff LIMIT n` would take on
     * `idx_relay_sessions_closed_at` against concurrent session-close writes.
     */
    private const int RELAY_SESSION_PRUNE_BATCH_SIZE = 1000;

    /**
     * Default per-user relay throttle in bits/sec (3 Mbps) — the value a user
     * carries until an admin sets one, and the value read back when the user has
     * no row in the durable per-user settings store (S41 stored this on the
     * per-period usage rollup; the S42 review moved it to the durable
     * `relay_user_settings` table, migration 043). 0 = Unlimited. Mirrors the
     * migration-043 column DEFAULT so the "no row" read and the stored default
     * agree.
     */
    public const int DEFAULT_THROTTLE_BPS = 3000000;

    /**
     * SQL expression deriving the quota period boundary — the first day of the
     * current calendar month as a `YYYY-MM-DD` string — from the MySQL SERVER
     * clock (hub-tunnel-044/053/064, S-tunnel-028).
     *
     * `relay_user_quotas` rows are bucketed by `period_start`, so the boundary
     * must come from the SAME clock as the rows it buckets. A PHP-side
     * date('Y-m-01') read the PROCESS clock instead: whenever the two clocks
     * disagree across a month boundary (the hub process runs in its host TZ
     * while MySQL answers in its own — measured on this fleet's deploy engine,
     * the host date and CURRENT_DATE already differ day-to-day), the write
     * buckets usage into a period the quota reads then never match, silently
     * under- or over-counting the month. Every statement that writes or reads
     * a quota row therefore embeds this expression itself, evaluated in the
     * same round-trip as the row it buckets: no separate clock query, no
     * second round-trip on the per-segment admission path (the HB-3.4
     * single-row-read law), and no clock-vs-write window at the month roll.
     *
     * NOT `FIRST_DAY(CURRENT_DATE)` despite the plan's parenthetical:
     * FIRST_DAY() is MariaDB-only — the MySQL 8 deploy target rejects it
     * (measured on the fleet's throwaway MySQL 8.0.46: `ERROR 1305: FUNCTION
     * phlix_hub_test.FIRST_DAY does not exist`), the exact engine class the
     * migration rules in AGENTS.md warn about. DATE_FORMAT() is the portable
     * DB-clock form both MySQL 8 and MariaDB understand.
     */
    private const string QUOTA_PERIOD_START_SQL = "DATE_FORMAT(CURRENT_DATE, '%Y-%m-01')";

    /**
     * In-memory accumulator: sessionId => bytes to add to bytes_out.
     *
     * @var array<string, int>
     */
    private array $pendingBytesOut = [];

    /**
     * In-memory accumulator: sessionId => bytes to add to bytes_in.
     *
     * @var array<string, int>
     */
    private array $pendingBytesIn = [];

    /**
     * In-memory accumulator: sessionId => UNIX timestamp for last_frame_at.
     *
     * @var array<string, int>
     */
    private array $pendingLastFrameAt = [];

    /**
     * In-memory count of a user's currently-active relay streams, keyed by user
     * id. Used by the per-user concurrent-stream cap (HB-3.4 G3).
     *
     * This lives in memory ON PURPOSE and is NOT persisted: the live count is a
     * property of THIS worker process (it owns the browser connections it is
     * streaming), so a DB round-trip would neither be authoritative nor cheap.
     * The map is BOUNDED — a user's entry is removed the moment their count
     * returns to zero ({@see self::endUserStream()}) — so it can never grow
     * without limit in the resident Workerman worker (§0.4).
     *
     * @var array<string, int>
     */
    private array $activeStreams = [];

    /**
     * Effective retention window (days) for closed relay-session history.
     *
     * Normalized ONCE at construction from the forwarded config dial
     * (S-hub-edge-29): non-positive raw values fall back to
     * {@see self::DEFAULT_RELAY_SESSION_RETENTION_DAYS} and oversized ones
     * clamp to {@see \Phlix\Hub\ServerReaper::RETENTION_DAYS_CAP}, each with
     * a boot-time warning, mirroring the ServerReaper retention posture
     * exactly.
     */
    private readonly int $relaySessionRetentionDays;

    /**
     * @param Connection       $db                       MySQL connection.
     * @param StructuredLogger $logger                   Application logger.
     * @param int              $relaySessionRetentionDays Days of CLOSED relay-session
     *                                                    history to retain before the
     *                                                    bounded prune; normalized via
     *                                                    {@see ServerReaper::normalizeRetentionDays()}
     *                                                    — non-positive falls back to the default.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly StructuredLogger $logger,
        int $relaySessionRetentionDays = self::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
    ) {
        $this->relaySessionRetentionDays = ServerReaper::normalizeRetentionDays(
            $relaySessionRetentionDays,
            self::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
        );

        if ($this->relaySessionRetentionDays !== $relaySessionRetentionDays) {
            $this->logger->warning('Relay: rejected relay-session retention window, falling back to default', [
                'provided_days' => $relaySessionRetentionDays,
                'effective_days' => $this->relaySessionRetentionDays,
                'reason' => 'retention window must be between 1 and ' . ServerReaper::RETENTION_DAYS_CAP . ' days',
            ]);
        }
    }

    /**
     * Register a new relay session for a connected server.
     *
     * Any prior open session(s) for the server are marked superseding — they
     * stay open until their own close path runs (see the invariant note below).
     *
     * @param string $serverId Hub-assigned server UUID.
     * @param string $workerNode Identifier of the Workerman worker handling this connection.
     *
     * @return string The relay session UUID.
     *
     * @throws InvalidArgumentException When server is not found (404).
     *
     */
    public function registerServer(string $serverId, string $workerNode): string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM servers WHERE id = :id LIMIT 1',
            ['id' => $serverId],
        );

        if (empty($rows)) {
            // Sentinel consumed via RelaySessionManager::ROW_GONE_SENTINEL
            // in Tunnel::handleHelloFrame() — change both sites together.
            throw new InvalidArgumentException(self::ROW_GONE_SENTINEL);
        }

        // Wrap UPDATE + INSERT in an explicit transaction so they are atomic.
        // Without it, a crash after the UPDATE but before the INSERT would leave
        // the server with no current session (the UPDATE had already marked the
        // old ones superseding and the INSERT never happened), causing the relay
        // to be unreachable.
        $this->db->beginTrans();
        try {
            // Mark any prior open session(s) for this server 'superseding'
            // before opening a new one — WITHOUT stamping closed_at. The prior
            // tunnel may legitimately still be draining frames (H-R6 grace
            // window, TunnelManager::beginDrain); stamping it closed at
            // promotion made the closed_at a lie and dropped the dashboard's
            // active-relay count mid-drain, and a later closeSession() then
            // re-stamped the row, erasing the supersede provenance
            // (tunnel-016). The honest closed_at now arrives at the true
            // close: closeSession() at end-of-drain/disconnect, backstopped by
            // reapStaleSessions()/closeOrphanedSessions() on crash — every one
            // of which finalizes 'superseding' to 'superseded' via the shared
            // CASE in CLOSE_REASON_FINALIZE_SQL. Invariant: at most one open,
            // NON-superseding row per server — its current session (reads that
            // want "the" session filter the marker; see getActiveSession()).
            $this->db->query(
                "UPDATE relay_sessions SET close_reason = '" . self::CLOSE_REASON_SUPERSEDING . "'
                 WHERE server_id = :server_id AND closed_at IS NULL",
                [
                    'server_id' => $serverId,
                ],
            );

            $sessionId = Ids::uuidV4();

            $this->db->query(
                'INSERT INTO relay_sessions (id, server_id, worker_node, opened_at, bytes_in, bytes_out)
                 VALUES (:id, :server_id, :worker_node, NOW(), 0, 0)',
                [
                    'id' => $sessionId,
                    'server_id' => $serverId,
                    'worker_node' => $workerNode,
                ],
            );

            $this->db->commitTrans();
        } catch (\Throwable $e) {
            // hub-tunnel-006: when the pooled connection died first (MySQL
            // 2006/2013) rollBackTrans() itself throws — that secondary
            // failure must not mask the original, diagnosable error. Roll
            // back best-effort, announce the rollback failure, and rethrow
            // $e (mirrors AuthManager::register()'s rollback shape).
            try {
                $this->db->rollBackTrans();
            } catch (\Throwable $rollbackError) {
                $this->logger->error('Failed to roll back failed relay session registration', [
                    'server_id'      => $serverId,
                    'rollback_error' => $rollbackError->getMessage(),
                ]);
            }

            throw $e;
        }

        $this->logger->info('Relay session registered', [
            'session_id' => $sessionId,
            'server_id' => $serverId,
            'worker_node' => $workerNode,
        ]);

        return $sessionId;
    }

    /**
     * Record bytes sent to a server over its relay session.
     *
     * Accumulates in memory and flushes to the DB on the next periodic tick
     * (via {@see flushAll}) or on session close (via {@see flushSession}).
     * This replaces a per-frame UPDATE and eliminates the dominant relay-path
     * DB write under high frame rates.
     *
     * @param string $sessionId Relay session UUID.
     * @param int    $bytes     Number of bytes sent.
     *
     * @return void
     *
     */
    public function recordBytesOut(string $sessionId, int $bytes): void
    {
        $this->pendingBytesOut[$sessionId] = ($this->pendingBytesOut[$sessionId] ?? 0) + $bytes;
        $this->pendingLastFrameAt[$sessionId] = time();
    }

    /**
     * Close a relay session.
     *
     * Flushes any pending byte counts for this session before closing so that
     * final accounting is not lost. This is where an honest closed_at lands:
     * a row left open by registerServer()'s supersede marking stays open until
     * its tunnel actually ends, and if it carried the 'superseding' marker the
     * shared finalize CASE settles its close_reason to 'superseded' — the
     * supersede provenance survives the technical drain/disconnect reason.
     *
     * @param string $sessionId   Relay session UUID.
     * @param string $reason       Human-readable close reason.
     *
     * @return void
     *
     */
    public function closeSession(string $sessionId, string $reason): void
    {
        $this->flushSession($sessionId);

        $this->db->query(
            'UPDATE relay_sessions SET closed_at = NOW(),
                    ' . sprintf(self::CLOSE_REASON_FINALIZE_SQL, ':reason') . '
             WHERE id = :id',
            [
                'reason' => $reason,
                'id' => $sessionId,
            ],
        );

        $this->logger->info('Relay session closed', [
            'session_id' => $sessionId,
            'reason' => $reason,
        ]);
    }

    /**
     * Close open relay sessions that have had no recent frame activity, then
     * prune closed rows past the retention window.
     *
     * A live tunnel refreshes `last_frame_at` (via touchLastFrame, recordBytesIn/recordBytesOut,
     * and the 30s heartbeat timer) well within this threshold,
     * so genuinely connected servers are never reaped. This sweeps up orphaned
     * open rows left behind when closeSession() was not reached (worker
     * restart, dropped connection), keeping the dashboard's "active relays"
     * count accurate. Multi-worker-safe: the single relay worker owns sessions
     * and the UPDATE is idempotent. Sessions carrying the 'superseding' marker
     * are finalized to 'superseded' by the shared CASE (tunnel-016) rather than
     * being mislabeled stale.
     *
     * `last_frame_at` is stored as unix seconds; `opened_at` is a DATETIME, so
     * it is wrapped in UNIX_TIMESTAMP() for sessions that never sent a frame.
     *
     * The retention prune (tunnel-029) runs every tick after the reap: closed
     * rows older than the effective window are deleted in one bounded batch,
     * mirroring the heartbeat pruner's two-phase keyed delete
     * ({@see \Phlix\Hub\ServerReaper::sweepHeartbeats()}). The idle-reaper cadence
     * drains any backlog across successive ticks; open rows (including
     * superseding ones) are never deleted.
     *
     * The window resolves (S-hub-edge-29): explicit `$retentionDays` argument
     * if given, else the constructor-configured `relay_session_retention_days`
     * (the owner knob), and the raw result is passed through the shared
     * retention clamp either way, so neither dial path can reach the DELETE
     * with a non-positive window.
     *
     * S-tunnel-26 r1: the prune tick is GUARDED. A failing prune (e.g. a lost
     * 1213/1205 race against concurrent close stamps updating the secondary
     * index) is logged and simply re-selects the same expired batch on the
     * next reap tick — the tick cadence is the recovery, so ServerReaper's
     * private in-tick deadlock-retry ladder is deliberately NOT duplicated
     * here. The guard keeps a prune throw from swallowing the already-
     * committed reap count from this method's return and its log line.
     *
     * @param int  $thresholdSeconds Sessions idle longer than this are closed.
     * @param ?int $retentionDays    Closed rows older than this many days are
     *                               pruned; null (the wired default) uses the
     *                               instance-configured window.
     *
     * @return int Number of sessions closed (best-effort; 0 if not obtainable).
     *             The prune count is logged separately, not folded in.
     */
    public function reapStaleSessions(
        int $thresholdSeconds = 180,
        ?int $retentionDays = null,
    ): int {
        /** @var mixed $result */
        $result = $this->db->query(
            "UPDATE relay_sessions SET closed_at = NOW(),
                    " . sprintf(self::CLOSE_REASON_FINALIZE_SQL, "'stale'") . "
             WHERE closed_at IS NULL
               AND COALESCE(last_frame_at, UNIX_TIMESTAMP(opened_at)) < (UNIX_TIMESTAMP() - :threshold)",
            ['threshold' => $thresholdSeconds],
        );

        $closed = is_numeric($result) ? (int) $result : 0;

        if ($closed > 0) {
            $this->logger->info('Relay: reaped stale sessions', [
                'closed' => $closed,
                'threshold_seconds' => $thresholdSeconds,
            ]);
        }

        $this->pruneClosedSessionsGuarded(ServerReaper::normalizeRetentionDays(
            $retentionDays ?? $this->relaySessionRetentionDays,
            self::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
        ));

        return $closed;
    }

    /**
     * Prune wrapper owning the failure policy (S-tunnel-26 r1, review Minor 1).
     *
     * Mirrors the {@see \Phlix\Hub\ServerReaper} guard-catch belt around its
     * sweep jobs: the prune is the only best-effort phase of the reap tick, so
     * a throw there must not escape {@see reapStaleSessions()} — the stale-
     * close UPDATE has already committed and its count is the method's
     * documented return. Recovery is cadence, not retry: the next reap tick
     * (~60s) re-runs the phase-1 SELECT and re-picks the same expired batch.
     * Duplicating ServerReaper's private in-tick deadlock-retry ladder here
     * was considered and rejected (it is private, and this caller context — a
     * single relay/maintenance worker whose tick is itself guarded upstream —
     * re-selects the batch anyway).
     */
    private function pruneClosedSessionsGuarded(int $retentionDays): void
    {
        try {
            $this->pruneClosedSessions($retentionDays);
        } catch (\Throwable $e) {
            $this->logger->error('Relay: relay-session retention prune failed', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
                'retention_days' => $retentionDays,
            ]);
        }
    }

    /**
     * Delete closed relay-session rows older than the retention window.
     *
     * Two-phase keyed delete (deadlock avoidance), mirroring
     * {@see \Phlix\Hub\ServerReaper::sweepHeartbeats()}:
     *
     *  1. A plain, non-locking consistent SELECT picks the primary keys of up
     *     to {@see RELAY_SESSION_PRUNE_BATCH_SIZE} expired rows, ordered by
     *     `closed_at` — the column the scan rides, so the batch drains oldest
     *     history first without a filesort. The
     *     `idx_relay_sessions_closed_at` index (migration 057) —
     *     added for exactly this range scan — keeps it tight.
     *  2. `DELETE ... WHERE id IN (:id_0, …)` removes exactly those rows by
     *     PRIMARY KEY (colon-free named placeholders; workerman/mysql prepends
     *     `:`), locking only the specific PK rows in PK order instead of
     *     next-key/gap-locking the whole expired range against concurrent
     *     session-close writes.
     *
     * @param int $retentionDays Age past which closed rows are removed.
     *
     * @return int Number of rows deleted.
     */
    private function pruneClosedSessions(int $retentionDays): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id FROM relay_sessions
             WHERE closed_at IS NOT NULL
               AND closed_at < NOW() - INTERVAL :retention DAY
             ORDER BY closed_at
             LIMIT ' . self::RELAY_SESSION_PRUNE_BATCH_SIZE,
            ['retention' => $retentionDays],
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

        $placeholders = [];
        $params = [];
        foreach ($ids as $i => $id) {
            $key = 'id_' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'DELETE FROM relay_sessions WHERE id IN (' . implode(', ', $placeholders) . ')',
            $params,
        );
        $deleted = is_numeric($result) ? (int) $result : 0;

        if ($deleted > 0) {
            $this->logger->info('Relay: pruned closed relay sessions', [
                'deleted' => $deleted,
                'retention_days' => $retentionDays,
            ]);
        }

        return $deleted;
    }

    /**
     * Reconcile open relay sessions against the live in-memory tunnel registry.
     *
     * The `relay_sessions` table (and the `relay_active` flag derived from it)
     * is only a display/bookkeeping mirror of the authoritative signal — the
     * in-memory tunnel registry owned by the single relay worker. When the relay
     * worker crashes/restarts, {@see closeSession()} is never reached, so the
     * open rows it left behind are orphans: a stale `relay_active=1` with no live
     * tunnel behind it. Calling this on relay-worker start (when the registry is
     * the source of truth) closes every open session whose `server_id` is NOT
     * currently backed by a live tunnel, so the DB flag stops authorizing a
     * forward that would only 504.
     *
     * `$liveServerIds` is the set of server UUIDs with a live tunnel right now
     * (empty at a fresh worker start, where every open row is therefore an
     * orphan). The DELETE-free UPDATE marks rows closed with `close_reason`,
     * preserving byte-accounting history; rows still carrying the 'superseding'
     * marker finalize to 'superseded' via the shared CASE. Colon-free named
     * placeholders are used for the IN-list (workerman/mysql prepends `:`).
     *
     * @param list<string> $liveServerIds Server UUIDs with a live tunnel.
     * @param string       $reason        Close reason recorded on each orphan.
     *
     * @return int Number of orphan sessions closed (0 if not obtainable).
     */
    public function closeOrphanedSessions(array $liveServerIds, string $reason = 'orphaned'): int
    {
        $params = ['reason' => $reason];
        $exclusion = '';

        if ($liveServerIds !== []) {
            $placeholders = [];
            foreach (array_values(array_unique($liveServerIds)) as $i => $serverId) {
                $key = 'live_' . $i;
                $placeholders[] = ':' . $key;
                $params[$key] = $serverId;
            }
            $exclusion = ' AND server_id NOT IN (' . implode(', ', $placeholders) . ')';
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE relay_sessions SET closed_at = NOW(),
                    ' . sprintf(self::CLOSE_REASON_FINALIZE_SQL, ':reason') . '
             WHERE closed_at IS NULL' . $exclusion,
            $params,
        );

        $closed = is_numeric($result) ? (int) $result : 0;

        if ($closed > 0) {
            $this->logger->info('Relay: reconciled orphaned sessions on worker start', [
                'closed' => $closed,
                'live_tunnels' => count($liveServerIds),
                'reason' => $reason,
            ]);
        }

        return $closed;
    }

    /**
     * Get the active relay session for a server, if any.
     *
     * M-HUB-19 encoding law: `opened_at` (a DATETIME column) is converted
     * SQL-side to unix seconds — the same idiom the idle probe below this
     * class already uses (`UNIX_TIMESTAMP(opened_at)`) — so the sole wire
     * consumer, ServerDetailController's `relay_session.opened_at`, never
     * ships a zone-implied DATETIME string. `last_frame_at` is already an
     * INT UNSIGNED unix timestamp (migration 012). `closed_at` is carried
     * for completeness but is always NULL: the WHERE filter admits only
     * open sessions.
     *
     * S-tunnel-26: superseding rows are excluded as well. During the H-R6
     * drain window a prior session is open but no longer CURRENT — the caller
     * wants the one non-superseding open row (registerServer()'s invariant).
     *
     * @param string $serverId Server UUID.
     *
     * @return array<string, mixed>|null Session record or null.
     *
     */
    public function getActiveSession(string $serverId): ?array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT id, server_id, worker_node,
                    UNIX_TIMESTAMP(opened_at) AS opened_at,
                    closed_at, bytes_in, bytes_out, close_reason, last_frame_at
             FROM relay_sessions
             WHERE server_id = :server_id AND closed_at IS NULL
               AND (close_reason IS NULL OR close_reason <> '" . self::CLOSE_REASON_SUPERSEDING . "')
             LIMIT 1",
            ['server_id' => $serverId],
        );

        return $rows[0] ?? null;
    }

    /**
     * Record bytes sent from a client to the server through the tunnel.
     *
     * Accumulates in memory and flushes to the DB on the next periodic tick
     * (via {@see flushAll}) or on session close (via {@see flushSession}).
     *
     * @param string $sessionId Relay session UUID.
     * @param int    $bytes     Number of bytes received.
     *
     * @return void
     *
     */
    public function recordBytesIn(string $sessionId, int $bytes): void
    {
        $this->pendingBytesIn[$sessionId] = ($this->pendingBytesIn[$sessionId] ?? 0) + $bytes;
        $this->pendingLastFrameAt[$sessionId] = time();
    }

    /**
     * Touch the last_frame_at timestamp without changing byte counts.
     *
     * Used for HEARTBEAT frames where we want to update activity but
     * not count the heartbeat as data traffic.
     *
     * Accumulates in memory and flushes to the DB on the next periodic tick
     * (via {@see flushAll}) or on session close (via {@see flushSession}).
     *
     * @param string $sessionId Relay session UUID.
     *
     * @return void
     *
     */
    public function touchLastFrame(string $sessionId): void
    {
        $this->pendingLastFrameAt[$sessionId] = time();
    }

    /**
     * Flush accumulated byte counters and last-frame timestamps for a session
     * to the database with a single atomic UPDATE.
     *
     * Uses `bytes_out = bytes_out + :delta` and `bytes_in = bytes_in + :delta`
     * so concurrent increments from other coroutines are not clobbered.
     * Clears the session's entries from all three accumulator maps after the
     * flush so they are never double-counted.
     *
     * Idempotent: if there is nothing to flush for this session, the UPDATE
     * touches zero rows and the maps are cleared regardless.
     *
     * @param string $sessionId Relay session UUID.
     *
     * @return void
     */
    public function flushSession(string $sessionId): void
    {
        $deltaOut = $this->pendingBytesOut[$sessionId] ?? 0;
        $deltaIn = $this->pendingBytesIn[$sessionId] ?? 0;
        $lastFrameAt = $this->pendingLastFrameAt[$sessionId] ?? null;

        // Clear accumulators before the DB write so any subsequent accumulate
        // between this write and the return is not lost (it will be in the
        // next flush).
        unset(
            $this->pendingBytesOut[$sessionId],
            $this->pendingBytesIn[$sessionId],
            $this->pendingLastFrameAt[$sessionId],
        );

        // Nothing to do — skip the query entirely.
        if ($deltaOut === 0 && $deltaIn === 0 && $lastFrameAt === null) {
            return;
        }

        // Build a minimal UPDATE that covers whatever is present.
        $sets = [];
        $params = ['id' => $sessionId];

        if ($deltaOut > 0) {
            $sets[] = 'bytes_out = bytes_out + :bytes_out';
            $params['bytes_out'] = $deltaOut;
        }

        if ($deltaIn > 0) {
            $sets[] = 'bytes_in = bytes_in + :bytes_in';
            $params['bytes_in'] = $deltaIn;
        }

        if ($lastFrameAt !== null) {
            $sets[] = 'last_frame_at = :last_frame_at';
            $params['last_frame_at'] = $lastFrameAt;
        }

        if ($sets === []) {
            return;
        }

        $this->db->query(
            'UPDATE relay_sessions SET ' . implode(', ', $sets) . ' WHERE id = :id',
            $params,
        );
    }

    /**
     * Flush all pending (in-memory) byte counters and timestamps for every
     * active session to the database.
     *
     * Called by the periodic timer (e.g. from {@see \Phlix\Hub\Relay\IdleReaper})
     * so that pending counts do not grow unboundedly even for sessions that
     * have not been closed.
     *
     * @return void
     */
    public function flushAll(): void
    {
        // Flush every session that has accumulated data.
        $sessionIds = array_unique(array_merge(
            array_keys($this->pendingBytesOut),
            array_keys($this->pendingBytesIn),
            array_keys($this->pendingLastFrameAt),
        ));

        foreach ($sessionIds as $sessionId) {
            $this->flushSession($sessionId);
        }
    }

    /**
     * Record per-user bandwidth usage for the current calendar month.
     *
     * Uses INSERT ... ON DUPLICATE KEY UPDATE so the row is created on the
     * first write of the period and subsequently updated in-place.
     *
     * The `period_start` bucket key is written from the DB clock
     * ({@see self::QUOTA_PERIOD_START_SQL}), never from a PHP-computed date:
     * this statement accumulates onto the row the SAME clock's usage stamps
     * select, so the boundary must be evaluated by the server that owns the
     * rows (S-tunnel-028, hub-tunnel-044).
     *
     * @param string $userId   Hub user UUID.
     * @param int    $bytesIn  Bytes received from the server (downloaded by user).
     * @param int    $bytesOut Bytes sent to the server (uploaded by user).
     *
     * @return void
     */
    public function recordUserBandwidth(string $userId, int $bytesIn, int $bytesOut): void
    {
        $this->db->query(
            UpsertSyntax::adapt('INSERT INTO relay_user_quotas (user_id, period_start, bytes_in, bytes_out)
             VALUES (:user_id, ' . self::QUOTA_PERIOD_START_SQL . ', :bytes_in, :bytes_out)
             AS new_row
             ON DUPLICATE KEY UPDATE
                 bytes_in = relay_user_quotas.bytes_in + new_row.bytes_in,
                 bytes_out = relay_user_quotas.bytes_out + new_row.bytes_out'),
            [
                'user_id' => $userId,
                'bytes_in' => $bytesIn,
                'bytes_out' => $bytesOut,
            ],
        );
    }

    /**
     * Get the current month's bandwidth record for a user.
     *
     * The period filter is the DB-clock boundary
     * ({@see self::QUOTA_PERIOD_START_SQL}) — the same clock the accumulate
     * write in {@see self::recordUserBandwidth()} buckets rows with, so a
     * host/DB timezone skew can never make this read a different period than
     * the writes landed in.
     *
     * @param string $userId Hub user UUID.
     *
     * @return array{bytes_in: int, bytes_out: int, quota_bytes_in: int, quota_bytes_out: int}|null
     *                      Null when no record exists for the current period.
     */
    public function getUserBandwidth(string $userId): ?array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT bytes_in, bytes_out, quota_bytes_in, quota_bytes_out
             FROM relay_user_quotas
             WHERE user_id = :user_id AND period_start = ' . self::QUOTA_PERIOD_START_SQL . '
             LIMIT 1',
            [
                'user_id' => $userId,
            ],
        );

        if ($rows === []) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];

        return [
            'bytes_in' => RowMap::intFromNumeric($row, 'bytes_in', 0),
            'bytes_out' => RowMap::intFromNumeric($row, 'bytes_out', 0),
            'quota_bytes_in' => RowMap::intFromNumeric($row, 'quota_bytes_in', 0),
            'quota_bytes_out' => RowMap::intFromNumeric($row, 'quota_bytes_out', 0),
        ];
    }

    /**
     * Set or update the bandwidth quota for a user for the current month.
     *
     * When {@see $maxConcurrentStreams} is supplied it is written to the
     * migration-038 `max_concurrent_streams` column in the SAME upsert (0 =
     * unlimited). When it is left null the column is untouched, so existing
     * three-argument callers keep their original behaviour unchanged — the
     * concurrent cap is only ever mutated when a caller explicitly provides one
     * (the HB-3.4 G5 admin quota endpoint sets all three caps together).
     *
     * The `period_start` key of both upsert arms is the DB-clock boundary
     * ({@see self::QUOTA_PERIOD_START_SQL}), matching the accumulate and read
     * paths so the cap row lands in the period the usage rows bucket into.
     *
     * @param string   $userId               Hub user UUID.
     * @param int      $quotaBytesIn         Monthly download cap (0 = unlimited).
     * @param int      $quotaBytesOut        Monthly upload cap (0 = unlimited).
     * @param int|null $maxConcurrentStreams Concurrent-stream cap (0 = unlimited);
     *                                        null leaves the stored value unchanged.
     *
     * @return void
     */
    public function setUserQuota(
        string $userId,
        int $quotaBytesIn,
        int $quotaBytesOut,
        ?int $maxConcurrentStreams = null,
    ): void {
        if ($maxConcurrentStreams === null) {
            $this->db->query(
                UpsertSyntax::adapt('INSERT INTO relay_user_quotas
                     (user_id, period_start, bytes_in, bytes_out, quota_bytes_in, quota_bytes_out)
                 VALUES (:user_id, ' . self::QUOTA_PERIOD_START_SQL . ', 0, 0, :quota_bytes_in, :quota_bytes_out)
                 AS new_row
                 ON DUPLICATE KEY UPDATE
                     quota_bytes_in = new_row.quota_bytes_in,
                     quota_bytes_out = new_row.quota_bytes_out'),
                [
                    'user_id' => $userId,
                    'quota_bytes_in' => $quotaBytesIn,
                    'quota_bytes_out' => $quotaBytesOut,
                ],
            );

            return;
        }

        $this->db->query(
            UpsertSyntax::adapt('INSERT INTO relay_user_quotas
                 (user_id, period_start, bytes_in, bytes_out, quota_bytes_in, quota_bytes_out, max_concurrent_streams)
             VALUES (:user_id, ' . self::QUOTA_PERIOD_START_SQL . ', 0, 0,
                     :quota_bytes_in, :quota_bytes_out, :max_concurrent_streams)
             AS new_row
             ON DUPLICATE KEY UPDATE
                 quota_bytes_in = new_row.quota_bytes_in,
                 quota_bytes_out = new_row.quota_bytes_out,
                 max_concurrent_streams = new_row.max_concurrent_streams'),
            [
                'user_id' => $userId,
                'quota_bytes_in' => $quotaBytesIn,
                'quota_bytes_out' => $quotaBytesOut,
                'max_concurrent_streams' => $maxConcurrentStreams,
            ],
        );
    }

    /**
     * Check whether a user is currently within their bandwidth quota AND read
     * their configured concurrent-stream cap from the SAME row (HB-3.4).
     *
     * Enforces BOTH monthly caps recorded for the period (HB-3.4 G2):
     *   - the DOWNLOAD cap `quota_bytes_in` against `bytes_in` (bytes the user
     *     has DOWNLOADED from the server — the dimension a media stream grows),
     *   - the UPLOAD cap `quota_bytes_out` against `bytes_out` (bytes the user
     *     has UPLOADED to the server).
     * (See the column semantics documented on {@see self::recordUserBandwidth()}:
     * `bytes_in` = downloaded-by-user, `bytes_out` = uploaded-by-user.) A cap of
     * 0 on either dimension means "unlimited" for that dimension and is skipped.
     * Denial fires when a set cap has been reached (`used >= quota`).
     *
     * The `max_concurrent_streams` column (migration 038, 0 = unlimited) is
     * folded into this single row read and returned as `maxConcurrentStreams` so
     * the streaming hot path ({@see \Phlix\Hub\Http\Controllers\ServerProxyController::proxy()})
     * consumes the allow/deny verdict AND the concurrent cap from ONE round-trip
     * to `relay_user_quotas` instead of re-reading the identical row via
     * {@see self::getUserMaxConcurrentStreams()}.
     *
     * Best-effort: if the user has no quota row for the current period, they are
     * allowed and the concurrent cap is 0 (unlimited).
     *
     * On DENIAL `retryAt` carries the epoch second the monthly period rolls
     * ({@see self::quotaPeriodEnd()}) — the machine-readable recovery time the
     * relay-proxy refusal rides as a `Retry-After` header + `retry_at` envelope
     * field (M-HUB-16) so a TV can render "resumes Nov 1" instead of spinning on
     * the verdict. The roll is derived from the boundary the DENIED row itself
     * carries (the DB clock), never from a PHP-computed month, so the advertised
     * recovery instant names the period the usage actually landed in.
     * On ALLOW (including the no-row best-effort pass) it is null:
     * there is nothing to wait for, and the refusal shape never fabricates a
     * recovery instant it does not know.
     *
     * @param string $userId Hub user UUID.
     *
     * @return array{allowed: bool, reason: string|null, maxConcurrentStreams: int, retryAt: int|null}
     */
    public function checkUserQuota(string $userId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT period_start, bytes_in, bytes_out, quota_bytes_in, quota_bytes_out, max_concurrent_streams
             FROM relay_user_quotas
             WHERE user_id = :user_id AND period_start = ' . self::QUOTA_PERIOD_START_SQL . '
             LIMIT 1',
            [
                'user_id' => $userId,
            ],
        );

        // No record means no quota set — allow, with the concurrent cap unlimited.
        if ($rows === []) {
            return ['allowed' => true, 'reason' => null, 'maxConcurrentStreams' => 0, 'retryAt' => null];
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];

        $bytesIn = RowMap::intFromNumeric($row, 'bytes_in', 0);
        $bytesOut = RowMap::intFromNumeric($row, 'bytes_out', 0);
        $quotaBytesIn = RowMap::intFromNumeric($row, 'quota_bytes_in', 0);
        $quotaBytesOut = RowMap::intFromNumeric($row, 'quota_bytes_out', 0);
        $maxConcurrentStreams = RowMap::intFromNumeric($row, 'max_concurrent_streams', 0);

        // DOWNLOAD cap: bytes_in is what the user has downloaded from the server;
        // this is the dimension a media stream grows, so it is the cap that
        // actually bites for playback over the relay.
        if ($quotaBytesIn > 0 && $bytesIn >= $quotaBytesIn) {
            return [
                'allowed' => false,
                'reason' => 'You have reached your monthly download bandwidth quota',
                'maxConcurrentStreams' => $maxConcurrentStreams,
                'retryAt' => $this->denialRetryAt($row),
            ];
        }

        // UPLOAD cap: bytes_out is what the user has uploaded to the server.
        if ($quotaBytesOut > 0 && $bytesOut >= $quotaBytesOut) {
            return [
                'allowed' => false,
                'reason' => 'You have reached your monthly upload bandwidth quota',
                'maxConcurrentStreams' => $maxConcurrentStreams,
                'retryAt' => $this->denialRetryAt($row),
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'maxConcurrentStreams' => $maxConcurrentStreams,
            'retryAt' => null,
        ];
    }

    /**
     * Read a user's operator-configured maximum number of concurrent relay
     * streams for the current period (HB-3.4 G3).
     *
     * Stored on the {@see relay_user_quotas} rollup row (migration 038,
     * `max_concurrent_streams`). 0 (the default, and the value returned when no
     * row exists for the period) means UNLIMITED, so the caller skips the
     * admission check.
     *
     * NOTE: the streaming admission hot path no longer calls this — it reads the
     * concurrent cap from {@see self::checkUserQuota()}'s single folded row read
     * (HB-3.4 fix) to avoid a second identical SELECT per HLS/DASH segment. This
     * standalone accessor is retained for callers that need only the cap (e.g.
     * the forthcoming admin quota-management endpoints, HB-3.4 G5).
     *
     * @param string $userId Hub user UUID.
     *
     * @return int Max concurrent streams (0 = unlimited).
     */
    public function getUserMaxConcurrentStreams(string $userId): int
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT max_concurrent_streams FROM relay_user_quotas
             WHERE user_id = :user_id AND period_start = ' . self::QUOTA_PERIOD_START_SQL . '
             LIMIT 1',
            [
                'user_id' => $userId,
            ],
        );

        if ($rows === []) {
            return 0;
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];

        return RowMap::intFromNumeric($row, 'max_concurrent_streams', 0);
    }

    /**
     * Set or update a user's per-user relay THROTTLE (sustained rate cap in
     * bits/sec) — a DURABLE per-user admin setting (S41, phlix-docs docs/old/updates.md #50).
     *
     * Persisted in the dedicated {@see relay_user_settings} store (migration 043)
     * as an INSERT ... ON DUPLICATE KEY UPDATE upsert keyed on `user_id` ALONE —
     * NOT period-scoped. An admin-configured setting must survive every calendar-
     * month rollover: the S41 original stored it on the per-period usage rollup
     * (`relay_user_quotas`, PK `(user_id, period_start)`), so on the 1st of each
     * month the value was absent for the new period and the read reverted to the
     * 3 Mbps default. Storing it keyed by user id alone fixes that.
     *
     * The monthly BYTE-CAP quota and the concurrent-stream cap stay period-scoped
     * on `relay_user_quotas` and are untouched by this method. 0 = Unlimited.
     *
     * @param string $userId      Hub user UUID.
     * @param int    $throttleBps Sustained rate cap in bits/sec (0 = unlimited).
     *
     * @return void
     */
    public function setUserThrottle(string $userId, int $throttleBps): void
    {
        $this->db->query(
            UpsertSyntax::adapt('INSERT INTO relay_user_settings (user_id, throttle_bps)
             VALUES (:user_id, :throttle_bps)
             AS new_row
             ON DUPLICATE KEY UPDATE
                 throttle_bps = new_row.throttle_bps'),
            [
                'user_id' => $userId,
                'throttle_bps' => $throttleBps,
            ],
        );
    }

    /**
     * Read a user's operator-configured relay throttle (bits/sec) — a DURABLE
     * per-user admin setting (S41, phlix-docs docs/old/updates.md #50).
     *
     * Read from the dedicated {@see relay_user_settings} store (migration 043),
     * keyed by `user_id` ALONE with NO period scoping, so the value is stable
     * across calendar-month rollovers. The "no row" (and non-numeric) fallback is
     * {@see self::DEFAULT_THROTTLE_BPS} (3 Mbps) rather than 0 — an unconfigured
     * user carries the 3 Mbps default, not "unlimited". A stored value of 0 means
     * Unlimited and is returned verbatim.
     *
     * @param string $userId Hub user UUID.
     *
     * @return int Throttle in bits/sec (0 = unlimited).
     */
    public function getUserThrottleBps(string $userId): int
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT throttle_bps FROM relay_user_settings
             WHERE user_id = :user_id
             LIMIT 1',
            [
                'user_id' => $userId,
            ],
        );

        if ($rows === []) {
            return self::DEFAULT_THROTTLE_BPS;
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];

        return RowMap::intFromNumeric($row, 'throttle_bps', self::DEFAULT_THROTTLE_BPS);
    }

    /**
     * Number of relay streams currently active for a user in THIS worker
     * (HB-3.4 G3). In-memory, per-worker.
     *
     * @param string $userId Hub user UUID.
     *
     * @return int
     */
    public function activeUserStreams(string $userId): int
    {
        return $this->activeStreams[$userId] ?? 0;
    }

    /**
     * Mark that a user has begun one relay stream (HB-3.4 G3).
     *
     * Called when a streaming response is admitted. Pairs 1:1 with
     * {@see self::endUserStream()} on stream completion/close/error.
     *
     * @param string $userId Hub user UUID.
     *
     * @return void
     */
    public function beginUserStream(string $userId): void
    {
        $this->activeStreams[$userId] = ($this->activeStreams[$userId] ?? 0) + 1;
    }

    /**
     * Mark that one of a user's relay streams has ended (HB-3.4 G3).
     *
     * Decrements the in-memory active count and REMOVES the key entirely once it
     * reaches zero, so {@see self::$activeStreams} stays bounded by the number of
     * users with a live stream right now (never accumulates dead entries).
     * Clamps at zero so a spurious/double end can never drive the count negative.
     *
     * @param string $userId Hub user UUID.
     *
     * @return void
     */
    public function endUserStream(string $userId): void
    {
        $current = $this->activeStreams[$userId] ?? 0;
        if ($current <= 1) {
            unset($this->activeStreams[$userId]);
            return;
        }
        $this->activeStreams[$userId] = $current - 1;
    }

    /**
     * The recovery instant a bandwidth denial advertises: the roll of the
     * period the DENIED row itself belongs to.
     *
     * The boundary is read off the row ({@see self::quotaPeriodEnd()}), i.e.
     * from the DB clock that bucketed the usage, NOT from a PHP-computed
     * month (S-tunnel-028, hub-tunnel-044): under a host/DB timezone skew the
     * advertised "resumes" instant must name the period the bytes actually
     * landed in, or a client would spin until the wrong boundary.
     *
     * @param array<string, mixed> $row The quota row checkUserQuota denied on.
     */
    private function denialRetryAt(array $row): int
    {
        // nullableStr() (not the newer nullableStrictString() alias): the
        // installed vendor pin of phlix-shared predates the alias mint, and a
        // lane may not composer-update the lock to chase it.
        $periodStart = RowMap::nullableStr($row, 'period_start');
        if ($periodStart === null) {
            // Fail loud: the SELECT projects period_start, so a row without it
            // means the read path drifted — never fall back to a PHP-side
            // boundary, which is exactly the skew this step removes.
            throw new RuntimeException('Quota row carries no DB-clock period_start boundary');
        }

        return $this->quotaPeriodEnd($periodStart);
    }

    /**
     * The epoch second at which the monthly quota period that started on
     * `$periodStart` rolls over — the instant a bandwidth-quota denial recovers.
     *
     * `relay_user_quotas` rows are keyed by the first day of a calendar month
     * in the DB clock ({@see self::QUOTA_PERIOD_START_SQL}); the row for the
     * NEW period does not exist until usage lands after the roll and
     * {@see self::checkUserQuota()}'s no-row pass then allows, so recovery is
     * exactly the first second of the next month. The `Y-m-01` anchor makes
     * `+1 month` overflow-free (every month has a day 1). The boundary string
     * is DB-clock; rendering it to an epoch is the hub process's own calendar
     * reading of that date (Retry-After is consumed against time()).
     */
    private function quotaPeriodEnd(string $periodStart): int
    {
        $epoch = strtotime($periodStart . ' +1 month');
        if ($epoch === false) {
            // Fail loud: a corrupt period key is a bug, never a runtime state
            // to reason around.
            throw new RuntimeException('Malformed quota period key: ' . $periodStart);
        }

        return $epoch;
    }
}
