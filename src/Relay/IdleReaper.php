<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthTokenService;
use Workerman\Timer;

/**
 * Periodically scans all tunnels and closes stale ones that have exceeded
 * the idle threshold without receiving any frames.
 *
 * The reaper runs on a configurable interval (default 60 seconds) and
 * checks each tunnel's lastFrameAt timestamp. Tunnels idle for longer
 * than the stale threshold (default 90 seconds) are closed with reason
 * "timeout" and removed from the TunnelManager.
 *
 * @package Phlix\Hub\Relay
 */
final class IdleReaper
{
    /**
     * Default interval between reaper scans in seconds.
     */
    public const DEFAULT_INTERVAL_SECONDS = 60;

    /**
     * Default stale threshold in seconds (tunnels idle longer are reaped).
     *
     * HB-0.1 COUPLING: this window MUST stay strictly greater than the server's
     * relay ping interval (`PHLIX_RELAY_PING_INTERVAL`, server default 30s) or a
     * healthy-but-quiet tunnel is false-reaped. The server sends a HEARTBEAT
     * every ping interval and also echoes hub pings, and only INBOUND frames
     * refresh `lastFrameAt` (`sendHeartbeat` no longer self-refreshes), so as
     * long as reap window > ping interval every live tunnel receives at least
     * one inbound frame per window and stays alive. The default 90s ≫ 30s gives
     * ~3 heartbeats of headroom; keep that margin if either value is tuned.
     */
    public const DEFAULT_STALE_THRESHOLD_SECONDS = 90;

    /**
     * @param TunnelManagerInterface      $tunnelManager        Manager owning the tunnels to scan.
     * @param StructuredLogger            $logger               Structured logger for relay events.
     * @param int                         $intervalSeconds      Interval between scans in seconds.
     * @param int                         $staleThresholdSeconds Seconds before a tunnel is considered stale.
     * @param RelaySessionManager|null     $sessionManager       Optional session manager: its in-memory
     *                                                            accumulators are flushed on each
     *                                                            {@see tick()} (relay worker) and its
     *                                                            orphaned open DB rows are reaped on each
     *                                                            {@see reapDbMaintenance()} (maintenance
     *                                                            worker).
     * @param ClientRelayTokenService|null $clientRelayTokenService Optional token service whose
     *                                                            expired-or-revoked tokens are pruned
     *                                                            on each {@see reapDbMaintenance()}
     *                                                            (HB-4.2).
     * @param HeartbeatHandler|null        $heartbeatHandler     Optional heartbeat handler whose
     *                                                            server_heartbeats table is pruned
     *                                                            on each {@see reapDbMaintenance()}
     *                                                            (HB-4.3).
     * @param Ed25519KeyManager|null       $keyManager           Optional Ed25519 key manager whose
     *                                                            expired previous-key sidecar is
     *                                                            purged on each
     *                                                            {@see reapDbMaintenance()} (HB-4.7 /
     *                                                            H-A1) — the low-frequency filesystem
     *                                                            unlink kept off the JWT-verify path.
     * @param McpTokenService|null         $mcpTokenService      Optional MCP personal-access-token
     *                                                            service whose expired-or-revoked
     *                                                            rows are pruned on each
     *                                                            {@see reapDbMaintenance()} (S62).
     * @param OAuthTokenService|null       $oauthTokenService    Optional OAuth 2.0 access/refresh
     *                                                            token store, pruned on each
     *                                                            {@see reapDbMaintenance()} (S286).
     * @param AuthorizationCodeService|null $oauthCodeService    Optional OAuth authorization-code
     *                                                            store, pruned on each
     *                                                            {@see reapDbMaintenance()} (S286).
     * @param ConsentTicketService|null    $oauthTicketService   Optional OAuth consent-ticket /
     *                                                            pending-authorization store, pruned
     *                                                            on each {@see reapDbMaintenance()}
     *                                                            (S286).
     * @param TokenSessionRepository|null  $tokenSessions        Optional session-family store whose
     *                                                            revoked rows past the 90-day
     *                                                            retention are swept on each
     *                                                            {@see reapDbMaintenance()}
     *                                                            (phlix-hub-identity-004).
     */
    public function __construct(
        private readonly TunnelManagerInterface $tunnelManager,
        private readonly StructuredLogger $logger,
        private readonly int $intervalSeconds = self::DEFAULT_INTERVAL_SECONDS,
        private readonly int $staleThresholdSeconds = self::DEFAULT_STALE_THRESHOLD_SECONDS,
        private readonly ?RelaySessionManager $sessionManager = null,
        private readonly ?HeartbeatHandler $heartbeatHandler = null,
        private readonly ?ClientRelayTokenService $clientRelayTokenService = null,
        private readonly ?Ed25519KeyManager $keyManager = null,
        private readonly ?McpTokenService $mcpTokenService = null,
        private readonly ?OAuthTokenService $oauthTokenService = null,
        private readonly ?AuthorizationCodeService $oauthCodeService = null,
        private readonly ?ConsentTicketService $oauthTicketService = null,
        private readonly ?TokenSessionRepository $tokenSessions = null,
    ) {
    }

    /**
     * Start the periodic idle reaper timer (IN-MEMORY work).
     *
     * Registers a Workerman Timer that calls {@see tick()} every
     * $intervalSeconds. The timer persists until the worker stops.
     *
     * HB-2.6 DATA-LOCALITY: this MUST be armed on the RELAY worker
     * ({@see \Phlix\Hub\Relay\RelayWorker::onWorkerStart()}), because {@see tick()}
     * scans the live {@see TunnelManager} registry and flushes the in-memory
     * per-session byte/last-frame accumulators — both of which live ONLY in the
     * relay-worker process that owns the {@see Tunnel} objects. Arming it on the
     * dedicated maintenance worker (a separate fork with its own, EMPTY
     * TunnelManager) would scan zero tunnels and flush an empty accumulator, so
     * the idle/half-open reaper (HB-0.1) and the byte/last-frame persistence
     * would silently do nothing. The DB-only pruners live in
     * {@see startDbMaintenance()} and run on the maintenance worker instead.
     *
     * ## S312 / C07 — the callback is GUARDED through {@see runTickGuarded()},
     * and that is load-bearing here more than anywhere else in the hub
     *
     * {@see tick()} reaches the database twice — once per stale tunnel through
     * `TunnelManager::closeTunnel()` → `Tunnel::close()` →
     * `RelaySessionManager::closeSession()` (an UPDATE of the `relay_sessions`
     * row), and once at the end through `RelaySessionManager::flushAll()` (one
     * UPDATE per session with pending byte/last-frame accumulators). Arming the
     * callback as a bare `[$this, 'tick']` meant a transient MySQL failure
     * (restart, lock-wait timeout, pool-borrow exhaustion) with any stale
     * tunnel or non-empty accumulator threw out of the timer into the event
     * loop, where Workerman's installed error handler turns it into
     * `Worker::stopAll(250, $exception)` — the same silent-zombie mechanism
     * S312 measured for the maintenance sweep (see
     * {@see startDbMaintenance()} and HubServicesProvider's federation-reaper
     * comment). The difference is blast radius: this timer lives on the
     * count=1 :8802 relay worker, so one DB blip killed it, dropped EVERY
     * server tunnel estate-wide, and the master's immediate silent re-fork
     * crash-cycled the worker once per interval for as long as the DB stayed
     * sick.
     *
     * So the callback catches, reports and returns. The sweep is idempotent
     * and periodic: a failed tick costs one reap window and the next tick
     * $intervalSeconds later retries, with per-section catches inside
     * {@see tick()} keeping as much of each pass effective as possible.
     *
     * @return int Timer ID (can be passed to Timer::del() to cancel).
     */
    public function start(): int
    {
        $timerId = Timer::add(
            $this->intervalSeconds,
            function (): void {
                $this->runTickGuarded();
            },
        );

        $this->logger->debug('Relay: idle reaper started', [
            'interval_seconds' => $this->intervalSeconds,
            'stale_threshold_seconds' => $this->staleThresholdSeconds,
        ]);

        return $timerId;
    }

    /**
     * Run one in-memory reaper tick so that NOTHING escapes to the event loop.
     *
     * This is what the timer armed by {@see start()} actually holds.
     * {@see tick()} already guards each DB section itself; this wrapper is the
     * last-resort catch for any other throw (a registry bug, a future call
     * site added to the scan) so the count=1 relay worker can never be killed
     * by its own reap pass — see {@see start()} for the S312/C07 law. The
     * sweep is idempotent and periodic: an escaped failure costs one reap
     * window and the next tick retries.
     *
     * Public so a test can invoke exactly what the timer holds without going
     * through Workerman.
     *
     * @return int Number of tunnels that were reaped (0 when the tick failed
     *             before completing; the failure is logged, never swallowed).
     */
    public function runTickGuarded(): int
    {
        try {
            return $this->tick();
        } catch (\Throwable $e) {
            $this->logger->error('Relay: idle reaper tick failed', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);

            return 0;
        }
    }

    /**
     * Start the periodic DB-maintenance timer (DB-ONLY work).
     *
     * Registers a Workerman Timer that calls {@see reapDbMaintenance()} every
     * $intervalSeconds. Unlike {@see start()}, this touches NO in-memory tunnel
     * state — it only runs off-worker DB reapers/pruners — so it is armed on the
     * dedicated maintenance worker ({@see \Phlix\Hub\MaintenanceWorker}) to keep
     * that DB latency off the relay worker's frame-processing loop (HB-2.6
     * intent, H-A3/H-A4/H-D5). It is safe to run against the maintenance worker's
     * own DB connection because none of its work depends on the live tunnel
     * registry.
     *
     * ## S312 — the callback is GUARDED, and that is load-bearing
     *
     * The timer callback used to be `[$this, 'reapDbMaintenance']`, i.e. the
     * sweep itself. Every statement in that sweep goes through
     * {@see \Phlix\Hub\Common\Database\PooledMySQLConnection}, which connects
     * lazily, so with no reachable database the FIRST tick threw
     * `PDOException: SQLSTATE[HY000] [2002] Connection refused` straight into
     * the event loop. Workerman routes an exception escaping a callback to the
     * event-loop error handler it installs in `Worker::run()`, which is
     * `Worker::stopAll(250, $exception)` — so the whole maintenance worker died
     * and was re-forked, once per interval, for ever. Measured on master under
     * `docker run --network none`: the worker's `etime` was 0:39 against the
     * container master's 4:41, while `docker inspect` said `healthy` and
     * `RestartCount=0`.
     *
     * So the callback below catches, reports and returns. The sweep is
     * idempotent and periodic: a failed sweep costs nothing and the next tick
     * `$intervalSeconds` later retries, which is a backoff the process cannot
     * give itself (Workerman's master re-forks immediately, with none).
     *
     * ## S-hub-once-057 — per-job guards inside the slot
     *
     * The callback used to be the aggregate {@see reapDbMaintenance()} chain
     * under ONE guard: a throw in the first section (e.g. the session reap)
     * starved the other seven for the rest of the cycle — dead rows,
     * unbounded heartbeat/token tables and an un-purged previous-key sidecar
     * all waited on their least reliable neighbour. It now dispatches every
     * {@see dbMaintenanceJobs()} section through its OWN Throwable guard
     * ({@see runDbMaintenanceJobsGuarded()}): one failure is logged per job,
     * captured as the cycle's worst outcome, and the remaining jobs still
     * run. The single Timer slot is deliberate — the integration guard in
     * tests/Integration/OAuth/OAuthPruneTimerTest.php pins "exactly one
     * maintenance task armed" (boot-catch-up + no-prune-at-arm-time laws),
     * so the independence lives in the per-job guards, not in extra timers.
     *
     * @param (\Closure(?\Throwable): void)|null $onSweep Called after every completed sweep with the
     *                                                    cycle's worst failure, or null on an
     *                                                    all-clean sweep. This is how the
     *                                                    maintenance worker's liveness record advances —
     *                                                    see {@see \Phlix\Hub\Health\MaintenanceHeartbeat}
     *                                                    for why it must be stamped HERE and not on a
     *                                                    timer of its own.
     *
     * @return int Timer ID (can be passed to Timer::del() to cancel).
     */
    public function startDbMaintenance(?\Closure $onSweep = null): int
    {
        $timerId = Timer::add(
            $this->intervalSeconds,
            function () use ($onSweep): void {
                $this->runDbMaintenanceJobsGuarded($onSweep);
            },
        );

        $this->logger->debug('Relay: idle reaper DB-maintenance started', [
            'interval_seconds' => $this->intervalSeconds,
        ]);

        return $timerId;
    }

    /**
     * Run one DB-maintenance sweep so that NOTHING escapes to the event loop.
     *
     * Public so a test can invoke exactly what the timer holds without going
     * through Workerman. See {@see startDbMaintenance()} for why the guard is
     * not optional.
     *
     * @param (\Closure(?\Throwable): void)|null $onSweep Sweep-outcome reporter, or null.
     *
     * @return void
     */
    public function runDbMaintenanceGuarded(?\Closure $onSweep = null): void
    {
        $failure = null;

        try {
            $this->reapDbMaintenance();
        } catch (\Throwable $e) {
            $failure = $e;
            $this->logger->error('Relay: idle reaper DB-maintenance sweep failed', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        if ($onSweep !== null) {
            $onSweep($failure);
        }
    }

    /**
     * The DB-maintenance sections as named, independently guarded jobs.
     *
     * THE single source of truth for what a maintenance cycle does:
     * {@see reapDbMaintenance()} runs the list unguarded (manual/aggregate
     * pass) and {@see runDbMaintenanceJobsGuarded()} runs it section-guarded
     * (the scheduled timer callback) — the two can never drift. Insertion
     * order is the historical order. Each closure wraps one `?->` null-safe
     * section call, so an unwired service no-ops its job exactly as it always
     * did (the S62 wiring gate in HubServicesProviderTest guards the wiring,
     * not this list).
     *
     * @return array<string, callable(): void> job label => section closure
     */
    public function dbMaintenanceJobs(): array
    {
        return [
            // Reap orphaned open relay_sessions DB rows. This keeps the
            // dashboard "active relays" count accurate even for rows that no
            // longer have a live in-memory tunnel. Also carries the closed-row
            // retention prune on the manager's instance-configured window
            // (owner knob: config/server.php['relay_session_retention_days'],
            // env HUB_RELAY_SESSION_RETENTION_DAYS — S-hub-edge-29; called
            // with no argument so the wired window is the one in effect).
            'reap_stale_sessions' => function (): void {
                $this->sessionManager?->reapStaleSessions();
            },

            // HB-4.3 / hub-tunnel-016: Prune server_heartbeats rows, keeping
            // only the most recent ~100 rows per server to prevent unbounded
            // table growth. Set-based since S-tunnel-016: one stale-id
            // discovery SELECT + one PK-keyed batch DELETE per tick, fixed
            // regardless of server count (the old sweep was 1 + 2N).
            'prune_server_heartbeats' => function (): void {
                $this->heartbeatHandler?->pruneAllServerHeartbeats(100);
            },

            // HB-4.2: Prune client relay tokens that expired more than 1 day
            // ago OR were revoked (H-D2). Expired-never-revoked tokens are the
            // common case (~1 h TTL, rarely revoked), so the OR is what
            // actually bounds growth. Review hub Minor 42: the OR is now two
            // indexed batch arms behind KeySweeper (PK-keyed deletes, ≤1000
            // rows per arm per tick), not one unbounded full-scan DELETE
            // statement.
            'prune_client_relay_tokens' => function (): void {
                $this->clientRelayTokenService?->pruneExpiredTokens();
            },

            // HB-4.7 (H-A1): Purge the rotated-out Ed25519 previous-key
            // sidecar once its overlap window has lapsed. Kept OFF the
            // JWT-verify path (loadPreviousKey does not unlink on expiry);
            // this low-frequency maintenance-worker filesystem unlink is where
            // it is reclaimed.
            'purge_previous_key' => function (): void {
                $this->keyManager?->purgeExpiredPreviousKey();
            },

            // S62: Prune MCP personal access tokens that expired more than 30
            // days ago OR were revoked. Same OR-not-AND reasoning as HB-4.2
            // above; the grace window is wider because MCP PATs are long-lived
            // and an operator debugging "why did my agent stop working" wants
            // to still see the row.
            'prune_mcp_tokens' => function (): void {
                $this->mcpTokenService?->pruneExpiredTokens();
            },

            // S286: prune the three OAuth 2.0 stores. Each owns one table and
            // one lifetime rule, so each prunes itself — the alternative, one
            // DELETE reaching across four tables from here, would put the
            // retention policy of `oauth_authorization_codes` (60-second
            // codes, purge after an hour) in the same statement as that of
            // `oauth_tokens` (30-day refresh tokens, purge a day after
            // expiry), where changing one would silently change the other.
            'prune_oauth_tokens' => function (): void {
                $this->oauthTokenService?->pruneExpired();
            },
            'prune_oauth_codes' => function (): void {
                $this->oauthCodeService?->pruneExpired();
            },
            'prune_oauth_tickets' => function (): void {
                $this->oauthTicketService?->pruneExpired();
            },

            // phlix-hub-identity-004: sweep revoked auth_token_sessions rows
            // past the 90-day retention. Same NOT-the-mint-path law as every
            // entry above — session rows are not per-request writes, and the
            // predicate (DB clock, batched keyed deletes) lives in the
            // repository; this job only schedules it.
            'prune_revoked_token_sessions' => function (): void {
                $this->tokenSessions?->pruneRevokedSessions();
            },
        ];
    }

    /**
     * Run every DB-maintenance job, each under its OWN Throwable guard.
     *
     * This is what the timer armed by {@see startDbMaintenance()} actually
     * holds since S-hub-once-057 — previously the slot callback ran the whole
     * aggregate sweep under a single guard, so the first throwing section
     * starved the remaining seven until the next cycle. Each job now fails
     * alone: the failure is logged naming the job, remembered as the cycle's
     * worst outcome, and the later jobs still run.
     *
     * Public so a test can invoke exactly what the timer holds without going
     * through Workerman. See {@see startDbMaintenance()} for why guarding is
     * not optional (S312).
     *
     * @param (\Closure(?\Throwable): void)|null $onSweep Called once per completed cycle with the
     *                                                    cycle's worst failure, or null when every
     *                                                    job completed cleanly.
     *
     * @return void
     */
    public function runDbMaintenanceJobsGuarded(?\Closure $onSweep = null): void
    {
        $failure = null;

        foreach ($this->dbMaintenanceJobs() as $job => $sweep) {
            try {
                $sweep();
            } catch (\Throwable $e) {
                $failure ??= $e;
                $this->logger->error('Relay: idle reaper DB-maintenance sweep failed', [
                    'job' => $job,
                    'error' => $e->getMessage(),
                    'exception' => $e::class,
                ]);
            }
        }

        if ($onSweep !== null) {
            $onSweep($failure);
        }
    }

    /**
     * Perform a single IN-MEMORY reaper scan (relay-worker only).
     *
     * Iterates all active tunnels and closes any that have been idle
     * (no frames received) for longer than the configured stale threshold,
     * then flushes the in-memory per-session byte/last-frame accumulators to
     * the DB. Both operate on state that lives ONLY in the relay-worker process
     * (the live {@see Tunnel} registry + the {@see RelaySessionManager}
     * accumulators populated by `recordBytesIn/Out`), so this must run there and
     * NOT on the maintenance worker (whose registry/accumulators are empty).
     *
     * The DB-only reapers/pruners (stale-session reap, heartbeat + token prune)
     * were split out to {@see reapDbMaintenance()} which the maintenance worker
     * runs off the relay loop.
     *
     * This method is public so it can be called directly by tests or
     * manually triggered. Normally it is called automatically by the timer.
     *
     * @return int Number of tunnels that were reaped.
     */
    public function tick(): int
    {
        // H-1 safety net: drop any CLOSED tunnels the WS close-path eviction
        // missed. The ACTIVE-only allTunnels() scan below can NEVER see them —
        // that is exactly why they leaked — so the prune reads the raw maps.
        $this->tunnelManager->pruneDeadTunnels();

        $reapedCount = 0;

        // Collect stale tunnels first to avoid concurrent modification
        // when closeTunnel() is called (which modifies the tunnel collection).
        $staleTunnels = [];
        foreach ($this->tunnelManager->allTunnels() as $serverId => $tunnel) {
            if ($tunnel->isStale($this->staleThresholdSeconds)) {
                $staleTunnels[$serverId] = $tunnel;
            }
        }

        // Close stale tunnels after iteration is complete. Each close is
        // individually guarded (S312/C07): closeTunnel() reaches the DB
        // through Tunnel::close() -> RelaySessionManager::closeSession(), and
        // one transient DB failure must neither kill the relay worker (an
        // escaped throw becomes Worker::stopAll(250)) nor skip the REST of
        // this pass. A failed close leaves that tunnel registered but no
        // longer ACTIVE, and allTunnels() yields ACTIVE only — so the next
        // tick never re-closes it (no double-delete) while the maintenance
        // worker's reapStaleSessions() backstops the orphaned open DB row.
        //
        // hub-tunnel-042: the close carries the SNAPSHOTTED tunnel instance
        // as identity guard. A validated re-attach can promote a fresh tunnel
        // into the same serverId between this snapshot and the close (the DB
        // I/O of each prior close is an await point); without the guard the
        // close-by-serverId would evict the NEW tunnel. The manager refuses
        // the close when the routing entry is no longer this exact instance.
        foreach ($staleTunnels as $serverId => $tunnel) {
            $this->logger->info('Relay: reaping stale tunnel', [
                'server_id' => $serverId,
                'tunnel_id' => $tunnel->getTunnelId(),
                'last_frame_at' => $tunnel->getLastFrameAt(),
                'stale_threshold_seconds' => $this->staleThresholdSeconds,
                'reason' => 'timeout',
            ]);

            try {
                $this->tunnelManager->closeTunnel($serverId, 'timeout', $tunnel);
                $reapedCount++;
            } catch (\Throwable $e) {
                $this->logger->error('Relay: idle reaper failed to close stale tunnel', [
                    'server_id' => $serverId,
                    'tunnel_id' => $tunnel->getTunnelId(),
                    'error' => $e->getMessage(),
                    'exception' => $e::class,
                ]);
            }
        }

        if ($reapedCount > 0) {
            $this->logger->info('Relay: idle reaper scan complete', [
                'reaped_count' => $reapedCount,
            ]);
        }

        // Flush all pending byte counters and last-frame timestamps from the
        // in-memory accumulators to the database.  This runs on the same
        // 60-second tick so the relay-path DB write is bounded to one flush
        // per session per tick instead of one UPDATE per frame.
        //
        // HB-2.6: this MUST stay on the relay worker — the accumulators
        // (populated by RelaySessionManager::recordBytesIn/Out on the tunnel
        // data plane) live only in this process. Running it on the maintenance
        // worker's separate RelaySessionManager instance would flush an empty
        // accumulator and the relay_sessions bytes_in/out + last_frame_at writes
        // would be lost.
        //
        // S312/C07: guarded, because the flush is DB I/O. flushSession()
        // clears each accumulator BEFORE its UPDATE, so a failed flush loses
        // at most that one bounded delta — never a double-count — and the
        // sessions whose accumulators survived are retried by the next tick.
        try {
            $this->sessionManager?->flushAll();
        } catch (\Throwable $e) {
            $this->logger->error('Relay: idle reaper accumulator flush failed', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
            ]);
        }

        return $reapedCount;
    }

    /**
     * Perform a single DB-ONLY maintenance sweep (maintenance-worker only).
     *
     * Runs the reapers/pruners whose work is entirely in the database and does
     * NOT depend on the live tunnel registry or the in-memory accumulators, so
     * they can safely execute on the dedicated maintenance worker's own DB
     * connection, off the relay worker's frame-processing loop (HB-2.6):
     *
     *  - {@see RelaySessionManager::reapStaleSessions()}: close orphaned open
     *    `relay_sessions` rows left behind when a session's close path was never
     *    reached (worker restart, dropped connection). It reads `last_frame_at`,
     *    which the relay worker keeps fresh via {@see tick()}'s `flushAll()`, so
     *    a healthy session is not falsely reaped across the worker boundary.
     *  - HB-4.3 {@see HeartbeatHandler::pruneAllServerHeartbeats()}: keep only
     *    the most recent ~100 `server_heartbeats` rows per server. Since
     *    hub-tunnel-016 the retain-k window rides inside ONE set-based
     *    discovery statement (per-server ROW_NUMBER ranking) feeding the
     *    shared KeySweeper's PK-keyed batch DELETE — a fixed two statements
     *    per tick, no per-server COUNT/anti-join storm.
     *  - HB-4.2 {@see ClientRelayTokenService::pruneExpiredTokens()}: prune
     *    client relay tokens that expired more than 1 day ago OR were revoked.
     *  - HB-4.7 (H-A1) {@see Ed25519KeyManager::purgeExpiredPreviousKey()}: unlink
     *    the rotated-out previous-key sidecar once its overlap window has lapsed.
     *    The verify path (`loadPreviousKey`) intentionally does NOT unlink on
     *    expiry (no filesystem I/O on the hot JWT-verify path); this periodic
     *    maintenance pass is where the stale sidecar is actually reclaimed
     *    instead of lingering until the next {@see Ed25519KeyManager::rotate()}.
     *  - S62 {@see McpTokenService::pruneExpiredTokens()}: prune MCP personal
     *    access tokens that expired more than 30 days ago OR were revoked more
     *    than 30 days ago (hub-identity-032: the revoked arm carries the same
     *    grace as the expired arm, so a freshly revoked PAT stays listable for
     *    post-incident review). This
     *    pruner lives HERE rather than on a timer of its own deliberately: a
     *    bare `Timer::add(86400, …)` never fires on a box that restarts more
     *    often than once a day, so a daily self-armed timer would silently never
     *    run. This reaper's timer is already armed at
     *    {@see self::DEFAULT_INTERVAL_SECONDS} (60s) on the maintenance worker,
     *    so the first sweep happens within a minute of every boot — no separate
     *    boot catch-up is needed.
     *  - S286 {@see OAuthTokenService::pruneExpired()},
     *    {@see AuthorizationCodeService::pruneExpired()} and
     *    {@see ConsentTicketService::pruneExpired()}: prune the three OAuth 2.0
     *    stores S92 left growing forever. Same placement, for the same reason
     *    written out one line above — and this time the reason is the ONLY
     *    reason, because these three are the exact case
     *    [[project_backup_timer_needs_boot_catchup_2026_07_21]] describes. A
     *    `Timer::add(86400, …)` armed at boot fires its first tick a day later,
     *    so on a hub that is restarted (deploy, update, reboot) more often than
     *    once a day it fires NEVER, and the tables it was supposed to bound grow
     *    exactly as if the timer had not been written. Attaching them to this
     *    already-armed 60-second sweep means the boot catch-up is structural:
     *    there is no first-tick gap to miss, because the first tick is a minute
     *    after every start. Nothing prunes `oauth_clients` — a disabled client is
     *    operator state an audit needs to keep, not garbage.
     *
     * This method is public so it can be called directly by tests or manually
     * triggered. The scheduled path does NOT use it since S-hub-once-057: the
     * timer armed by {@see startDbMaintenance()} dispatches the same
     * {@see dbMaintenanceJobs()} list through
     * {@see runDbMaintenanceJobsGuarded()}, one guard per section, so a
     * throwing job cannot starve the rest of the cycle. This aggregate remains
     * the intentionally unguarded one-shot pass ("first failure aborts") for
     * callers that want it that way.
     *
     * @return void
     */
    public function reapDbMaintenance(): void
    {
        foreach ($this->dbMaintenanceJobs() as $sweep) {
            $sweep();
        }
    }

    /**
     * Get the interval in seconds between reaper scans.
     *
     * @return int Interval in seconds.
     */
    public function getIntervalSeconds(): int
    {
        return $this->intervalSeconds;
    }

    /**
     * Get the stale threshold in seconds.
     *
     * @return int Threshold in seconds.
     */
    public function getStaleThresholdSeconds(): int
    {
        return $this->staleThresholdSeconds;
    }
}
