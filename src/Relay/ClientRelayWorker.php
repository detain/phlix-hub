<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use Phlix\Hub\Common\Http\TrustedProxyResolver;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Common\Support\ProcessLocalTopology;
use Phlix\Hub\Http\Controllers\ClientMountController;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsFlushService;
use Psr\Container\ContainerInterface;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Timer;
use Workerman\Worker;

use function count;
use function explode;
use function intdiv;
use function is_string;
use function max;
use function preg_match;
use function rawurldecode;
use function spl_object_id;
use function str_starts_with;
use function substr;
use function time;
use function trim;
use function array_column;
use function array_key_exists;
use function array_unique;
use function array_values;

/**
 * WebSocket worker that handles inbound client relay connections.
 *
 * Remote clients connect via WSS to `ws://hub:8803/client/{server_id}` to
 * reach a NAT'd media server through the hub. This worker is the
 * client-facing counterpart to {@see RelayWorker} (which accepts the
 * server's outbound tunnel on port 8802).
 *
 * Connection lifecycle:
 *   1. WS upgrade — parse `server_id` from the request path and extract the
 *      per-user hub relay token (Authorization: Bearer or
 *      Sec-WebSocket-Protocol; the legacy `?token=` query path was REMOVED in
 *      step S2b so credentials never land in access logs).
 *   2. Validate the relay token via {@see ClientRelayTokenService::validate()},
 *      confirm it is scoped to the path-derived `server_id`, and re-confirm the
 *      resolved user OWNS that server via {@see ServerInfoHandler} — mirroring
 *      the HTTP relay proxy's ownership gate. The server's long-lived 7-day
 *      enrollment JWT is NO LONGER accepted as a client credential. On failure,
 *      close with WS code 4401 (application "unauthorized").
 *   3. On success, delegate to {@see ClientMountController::onWebSocketConnect()}.
 *      ⚠ M2 (review hub__asphp): that mount path is DECLARED UNAVAILABLE — the
 *      controller refuses every mount with a real close frame 1011 and an
 *      explicit `client_mount_bridge_unavailable` relay-log reason. A tunnel
 *      can only be bound in the process that owns it (the :8802 relay worker,
 *      count=1); this :8803 worker's per-process TunnelManager registry is
 *      structurally empty, so the bind could never succeed here. Steps 1-2
 *      still run (cheap limiter, then auth + ownership re-confirmation) so the
 *      refusal is attributed to an authenticated user and a mount flood stays
 *      throttled. See the controller class docblock for the full topology
 *      evidence and the owner-level rebuild options.
 *   4. Post-upgrade frames dispatch to {@see ClientMountController::onClientMessage()}
 *      and close events to {@see ClientMountController::onClientClose()}; since
 *      M2 the bookkeeping maps they read are never populated, so frames on a
 *      refused socket meet the defensive 1011 path.
 *
 * @package Phlix\Hub\Relay
 */
final class ClientRelayWorker
{
    /**
     * Default client-facing relay WS port (parallel to RelayWorker's 8802).
     */
    public const DEFAULT_PORT = 8803;

    /**
     * WS close code used when client enrollment-JWT auth fails.
     *
     * 4000-4999 is the RFC 6455 range reserved for private/application use.
     * 4401 mirrors HTTP 401 (Unauthorized) for relay clients.
     */
    public const CLOSE_UNAUTHORIZED = 4401;

    /**
     * WS close code used when an inbound client mount is rate-limited.
     *
     * 1013 ("Try Again Later") is the RFC 6455 code for a transient server-side
     * refusal — the client should back off and retry. This is distinct from the
     * auth-failure {@see CLOSE_UNAUTHORIZED} (4401): it throttles the mount rate
     * itself (HB-4.6f), closing the client-mount DoS surface on :8803.
     */
    public const CLOSE_TRY_AGAIN_LATER = 1013;

    /**
     * Per-listener max-connections default for :8803
     * (phlix-hub__tunnel::S-tunnel-043, finding hub-tunnel-033; config
     * `client_relay.max_connections` / HUB_CLIENT_RELAY_MAX_CONNECTIONS).
     * Honest against the shipped shape: this is the client-facing mount
     * surface, so it is sized above the server-tunnel listener — 512 is
     * ~25 devices per server across the :8802 default's 256 servers, and
     * the 30/60s mount limiter already starves any flood well below it.
     */
    public const DEFAULT_MAX_CONNECTIONS = 512;

    /**
     * Live-mount revalidation cadence on :8803, in seconds (S-tunnel-16,
     * finding phlix-hub-tunnel-009).
     *
     * Authentication here was CONNECT-TIME-ONLY: {@see validateClientAuth()}
     * runs once in the upgrade hook, and the only existing eviction timer is
     * the silent-client IdleReaper math — but heartbeat frames are traffic, so
     * an actively-used mount whose token was rotated/revoked/expired (or whose
     * server ownership was transferred) never ages out and keeps its access
     * INDEFINITELY. This timer re-runs the same validation over every live
     * mount in ONE batched read per tick and closes what has fallen out with
     * the already-bundled {@see CLOSE_UNAUTHORIZED} (4401) — no finer reason
     * ever reaches the wire, per the no-discriminating-oracle law both this
     * surface's and :8804's close-code docblocks carry.
     *
     * 60s is the IdleReaper cadence family ({@see IdleReaper::DEFAULT_INTERVAL_SECONDS}),
     * mirrored on the :8804 twin ({@see \Phlix\Hub\SyncPlay\SyncPlayRelayWorker::REVALIDATION_INTERVAL_SECONDS}):
     * the bound it puts on revocation propagation is "at most one sweep", not
     * "forever". The sweep is DB-driven and metrics-independent, so it works
     * on mounts that predate/outside the optional metrics bookkeeping.
     */
    public const REVALIDATION_INTERVAL_SECONDS = 60;

    /**
     * Map of connection ID => requested server_id, set at WS-connect time so
     * later message/close callbacks know which server the connection targets.
     *
     * @var array<int, string>
     */
    private static array $connServerIds = [];

    /**
     * Live client connections keyed by {@see spl_object_id()}, so the metrics
     * touch timer (armed in {@see onWorkerStart()}) can iterate them and push
     * each one's cumulative `bytesRead`/`bytesWritten` into the registry between
     * flushes. The worker previously kept only {@see $connServerIds}; the touch
     * timer needs the live {@see TcpConnection} objects themselves. Populated
     * only while metrics is enabled, and cleared on close.
     *
     * @var array<int, TcpConnection>
     */
    private static array $liveConnections = [];

    /**
     * Map of connection ID ({@see spl_object_id()}) => stable metrics
     * connection id (a per-connection UUID).
     *
     * `spl_object_id()` is reused once a connection object is destroyed, so it
     * is unsafe as the registry key across a connection's whole lifetime (a new
     * connection could reuse a departed one's id and collide its metrics row).
     * A UUID minted at open time keeps each `metrics_connections` row stable
     * from {@see openConnection} through the final {@see onClose()} touch.
     *
     * @var array<int, string>
     */
    private static array $connMetricsIds = [];

    /**
     * Authenticated mounts keyed by connection ID ({@see spl_object_id()}) —
     * the S-tunnel-16 revalidation sweep's working set.
     *
     * Deliberately NOT {@see $liveConnections}: that map exists only while
     * metrics is enabled, and a security timer must not inherit an optional
     * subsystem's population rules. Entry shape carries what the sweep needs
     * to re-decide the SAME three-fold check the upgrade hook ran — the
     * token's SHA-256 hash (never the plaintext), the path server_id, the
     * authenticated user_id — plus the live connection to reject. Populated
     * only after {@see validateClientAuth()} passes, dropped in
     * {@see onClose()} (and directly on sever) so a closed socket is never
     * reaped twice; cleared by {@see reset()} for test isolation.
     *
     * @var array<int, array{conn: TcpConnection, hash: string, server_id: string, user_id: string}>
     */
    private static array $authMounts = [];

    /**
     * Per-listener live-socket map backing the max-connections cap
     * (phlix-hub__tunnel::S-tunnel-043, finding hub-tunnel-033): every
     * socket that PASSED the cap + budget admission in
     * {@see onWebSocketConnect()}, keyed by `spl_object_id`.
     *
     * Deliberately NOT {@see $liveConnections} — that map exists only while
     * metrics is enabled (its own docblock's law, which the S-tunnel-16
     * revalidation sweep cites for the same reason) — and a cap that
     * disappears when metrics is off is no cap. Released in
     * {@see onClose()} and {@see reset()}.
     *
     * @var array<int, TcpConnection>
     */
    private static array $liveSockets = [];

    /**
     * This worker's metrics collector, resolved in {@see onWorkerStart()} when
     * metrics is enabled. Null keeps every connection hook a no-op (so a
     * disabled subsystem carries zero per-connection bookkeeping).
     *
     * @var MetricsCollector|null
     */
    private ?MetricsCollector $metrics = null;

    /**
     * Per-worker client-mount rate limiter (`rate_limiter.client_mount`,
     * 30/60s), resolved in {@see onWorkerStart()} and memoized. Keyed by the
     * connecting client's remote IP in {@see onWebSocketConnect()}. Null keeps
     * the mount hook unlimited (limiter unavailable / not registered). The
     * client-relay worker is `count=1` by default, so this per-worker limit is a
     * true global limit.
     *
     * @var RateLimiterInterface|null
     */
    private ?RateLimiterInterface $clientMountLimiter = null;

    /**
     * Warn-once latch (finding hub-once-010): an unresolvable limiter fails
     * the mount hook OPEN; announce the outage once, never silently per call.
     */
    private bool $limiterFailureAnnounced = false;

    /**
     * Trusted-proxy-aware resolver used to derive the REAL client IP for the
     * per-IP client-mount rate-limit key. The `:8803` WS surface is fronted by
     * HAProxy over loopback, so `$connection->getRemoteIp()` is ALWAYS the
     * proxy's loopback address — keying on it alone would collapse every client
     * into ONE bucket. Lazily created in {@see onWebSocketConnect()}.
     */
    private ?TrustedProxyResolver $trustedProxyResolver = null;

    /**
     * @param ContainerInterface $container PSR-11 container for resolving services.
     * @param int                $port      Client-facing WS port (default 8803).
     * @param int                $count     Number of worker processes.
     * @param string             $bindHost  SH-064 listen host (HUB_WS_BIND;
     *        default 0.0.0.0 = the historical literal, deliberately NOT
     *        flipped — a bind-default change is an estate-wide owner call).
     * @param bool               $useTls    Serve native wss:// (HUB_CLIENT_RELAY_TLS).
     * @param string|null        $tlsCert   local_cert PEM (HUB_CLIENT_RELAY_TLS_CERT).
     * @param string|null        $tlsKey    local_pk PEM (HUB_CLIENT_RELAY_TLS_KEY).
     * @param bool               $requireTls Fail-closed mandate (HUB_CLIENT_RELAY_REQUIRE_TLS):
     *        plaintext + mandate = start() throws before any socket exists.
     * @param RelayOriginGate    $originGate S-tunnel-044 pre-auth Origin allowlist
     *        (config `relay.allowed_origins` / HUB_RELAY_ALLOWED_ORIGINS), the
     *        same gate instance the :8802 door gets. The refuse-every-present-
     *        origin default is deliberate: a forgotten gate fails CLOSED for
     *        browsers, never open.
     * @param int $maxConnections S-tunnel-043 per-listener cap on
     *        concurrently upgraded sockets (config
     *        `client_relay.max_connections` / HUB_CLIENT_RELAY_MAX_CONNECTIONS).
     *        The worker is count=1, so this per-process limit is a true
     *        global limit for :8803.
     * @param int $inFlightByteBudget S-tunnel-043 aggregate outbound
     *        queued-bytes budget (config `relay.inflight_byte_budget` /
     *        HUB_RELAY_INFLIGHT_BYTE_BUDGET), installed process-globally via
     *        {@see InFlightByteBudget}; all four listeners pass the one dial.
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly int $port = self::DEFAULT_PORT,
        private readonly int $count = 1,
        // HOST-3 H3-3: pre-upgrade deadline (relay.ws_handshake_timeout_seconds,
        // <= 0 disables); see InboundHandshakeGuard.
        private readonly float $handshakeTimeoutSeconds = InboundHandshakeGuard::DEFAULT_TIMEOUT_SECONDS,
        // SH-064 (hub__secnet#1): the M21 posture trio + bind host, trailing
        // and defaulted so every existing positional call site keeps compiling.
        private readonly string $bindHost = '0.0.0.0',
        private readonly bool $useTls = false,
        private readonly ?string $tlsCert = null,
        private readonly ?string $tlsKey = null,
        private readonly bool $requireTls = false,
        private readonly RelayOriginGate $originGate = new RelayOriginGate([]),
        private readonly int $maxConnections = self::DEFAULT_MAX_CONNECTIONS,
        private readonly int $inFlightByteBudget = InFlightByteBudget::DEFAULT_BUDGET_BYTES,
    ) {
        ProcessLocalTopology::assertSingleProcess($count, 'phlix-hub-client-relay-ws (:8803)');
        InFlightByteBudget::setBudgetBytes($this->inFlightByteBudget);
    }

    /**
     * Bind-time TLS posture for the :8803 listener (SH-064, M21 pattern).
     *
     *  - `secure`   — TLS configured; bind wss:// (opt-in path).
     *  - `advisory` — mandate pinned false; bind ws:// after ONE loud boot
     *    warning (the opt-out path plus the announcement).
     *  - `refused`  — `require_tls` armed (the shipped default) without TLS;
     *    never bind.
     *
     * The mandate default flipped false->true at S-tunnel-003: a FRESH config
     * arms it, so :8803 never binds a bearer-bearing cleartext listener by
     * accident. Warn-only is now the conscious OPT-OUT (HUB_CLIENT_RELAY_REQUIRE_TLS=0
     * or the key false; pre-flip operator files keep working untouched) and
     * speaks once per boot on the dated [phlix-hub] TLS-MANDATE-OPT-OUT line
     * (src/Runtime/BootPosture.php).
     *
     * @param bool $useTls     TLS configured on this listener (client_relay_tls).
     * @param bool $requireTls Operator mandate (client_relay_require_tls, default ON).
     *
     * @return 'secure'|'advisory'|'refused'
     */
    public static function tlsBootPosture(bool $useTls, bool $requireTls): string
    {
        if ($useTls) {
            return 'secure';
        }

        return $requireTls ? 'refused' : 'advisory';
    }

    /**
     * The one-per-boot cleartext advisory text (SH-064).
     *
     * Wording duty: name WHAT travels in the clear (client relay bearer
     * tokens + every relayed request/response), the topology assumption it
     * breaks when the bind is host-reachable (HAProxy fronting over
     * loopback), and ALL THREE cures (native TLS, the mandate, and pinning
     * the bind host to the proxy-facing address).
     *
     * @param int $port Bound client relay port.
     *
     * @return string Warning text for the relay log channel.
     */
    public static function plaintextAdvisory(int $port): string
    {
        return 'SECURITY — client relay listener :' . $port . ' is binding PLAINTEXT ws:// '
            . '(client_relay_tls not enabled). Browsers present their client relay '
            . 'bearer token on this socket (sec-websocket-protocol bearer handshake, '
            . 'see ClientRelayTokenService) and every relayed request/response rides '
            . 'it in the clear. The managed install fronts :8803 through HAProxy over '
            . 'loopback — if that proxy is not LOCAL to this exact bind, on-path '
            . 'capturers get durable bearer traffic. Set HUB_CLIENT_RELAY_TLS=true '
            . '(+ HUB_CLIENT_RELAY_TLS_CERT/KEY) to serve wss:// natively, pin the '
            . 'bind to the proxy-facing address with HUB_WS_BIND (e.g. 127.0.0.1), '
            . 'and/or HUB_CLIENT_RELAY_REQUIRE_TLS=1 to turn this advisory into a '
            . 'fail-closed boot refusal.';
    }

    /**
     * The fail-closed refusal text (SH-064): require_tls + plaintext = no bind.
     *
     * @param int $port Requested client relay port.
     *
     * @return string RuntimeException message.
     */
    public static function plaintextRefusal(int $port): string
    {
        return 'Refusing to bind client relay listener :' . $port . ' as PLAINTEXT ws:// '
            . 'because client_relay_require_tls is enabled (HUB_CLIENT_RELAY_REQUIRE_TLS=1; the '
            . 'shipped default since S-tunnel-003). '
            . 'The :8803 surface carries client relay bearer tokens and relayed HTTP '
            . 'in the clear; under the mandate the hub will not start a credential-'
            . 'bearing cleartext listener. Enable TLS (HUB_CLIENT_RELAY_TLS=true + '
            . 'HUB_CLIENT_RELAY_TLS_CERT/KEY) or pin HUB_CLIENT_RELAY_REQUIRE_TLS=0 to '
            . 'return to warn-only behaviour (the opt-out says so on the dated TLS-MANDATE-OPT-OUT line).';
    }


    /**
     * Start the client relay WebSocket worker.
     *
     * Creates the Workerman Worker instance. The worker is not actually
     * started until Worker::runAll() is called (by Application::boot()).
     *
     * @return Worker The configured worker instance.
     */
    public function start(): Worker
    {
        // SH-064 (hub__secnet#1): bind-time TLS posture, mirroring the shipped
        // :8802 (M21) law. 'refused' throws before any socket exists (the
        // exception propagates out of Application::boot — no try/catch wraps
        // this construction site); 'advisory' is today's default bind path
        // plus the loud announcement it never had.
        $posture = self::tlsBootPosture($this->useTls, $this->requireTls);
        if ($posture === 'refused') {
            throw new \RuntimeException(self::plaintextRefusal($this->port));
        }
        if ($posture === 'advisory') {
            LoggerFactory::get(LogChannels::RELAY)->warning(self::plaintextAdvisory($this->port));
        }

        // F-12: boot material decision collapsed into the shared seam (law +
        // audit §3.2 policy documented in WsTlsBoot; F-11: bind context from
        // WsTlsContext::forListener via that seam — byte-ident to this
        // surface's historical value).
        [$sslContext, $materialWatch] = WsTlsBoot::forListener(
            $this->useTls,
            $this->tlsCert,
            $this->tlsKey,
            'client relay worker',
            'HUB_CLIENT_RELAY_TLS',
            'client-relay-ws',
            $this->port,
        );

        $worker = new Worker(WsTlsContext::listenString($this->bindHost, $this->port), $sslContext);
        $worker->name = 'phlix-hub-client-relay-ws';
        $worker->count = $this->count;

        if ($this->useTls) {
            $worker->transport = 'ssl';
        }

        $worker->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        // Minor 57: declared inbound package cap pinned at TCP-accept (law in
        // InboundPackageCap) — this surface no longer inherits it from vendor.
        // HOST-3 H3-3: wrapped in the repo-owned handshake deadline (silent
        // pre-upgrade sockets are closed, not held).
        // SH-064: under TLS the guard is wrapped once more so every accept
        // re-checks the TLS material (rate-gated ERROR on transitions) and
        // enable_crypto failures reach onError instead of vendor's silent close.
        $handshakeGuard = InboundHandshakeGuard::compose(
            InboundPackageCap::onConnect(),
            $this->handshakeTimeoutSeconds,
            'client-relay-ws :' . $this->port,
        );
        if ($materialWatch !== null) {
            $watch = $materialWatch;
            $worker->onConnect = static function (TcpConnection $connection) use ($handshakeGuard, $watch): void {
                $notice = $watch->materialNotice(time());
                if ($notice !== null) {
                    LoggerFactory::get(LogChannels::RELAY)->error($notice);
                }

                $handshakeGuard($connection);
            };
            $worker->onError = static function (
                TcpConnection $connection,
                int $code,
                string $message
            ) use ($watch): void {
                $notice = $watch->handshakeFailureNotice(time(), $message);
                if ($notice !== null) {
                    LoggerFactory::get(LogChannels::RELAY)->error($notice);
                }
            };
        } else {
            $worker->onConnect = $handshakeGuard;
        }
        $worker->onMessage = [$this, 'onMessage'];
        $worker->onClose = [$this, 'onClose'];
        // Per-worker metrics wiring: resolve this worker's collector and arm the
        // flush + live-connection touch timers (see onWorkerStart()).
        $worker->onWorkerStart = [$this, 'onWorkerStart'];

        // Close DB connections in onWorkerStop (still in coroutine context) so
        // hooked PDO sockets aren't destroyed at RSHUTDOWN outside a coroutine.
        \Phlix\Hub\Common\Database\ConnectionPool::armWorkerStopCleanup($worker);

        return $worker;
    }

    /**
     * Worker-start hook: resolve this worker's metrics collector and arm its
     * flush + live-connection touch timers.
     *
     * Must be per-worker here (NOT in the master via a service provider) so the
     * connection hooks feed the SAME {@see \Phlix\Hub\Stats\Metrics\MetricsRegistry}
     * instance the flush drains. Unlike {@see RelayWorker::onWorkerStart()} the
     * client worker owns no tunnels and joins no channel broker — that is
     * precisely why the client-mount path it serves is DECLARED UNAVAILABLE and
     * refuses every mount (M2, review hub__asphp; see
     * {@see \Phlix\Hub\Http\Controllers\ClientMountController}'s class
     * docblock) — so this hook is metrics-only. Guarded end-to-end so a metrics
     * failure never breaks the client relay worker; when metrics is disabled
     * {@see $metrics} stays null and every connection hook no-ops.
     *
     * @return void
     */
    public function onWorkerStart(): void
    {
        // HB-4.6f: resolve this worker's client-mount limiter into a field so the
        // WS-upgrade hook (onWebSocketConnect) can throttle inbound mounts by
        // remote IP. Resolved HERE (onWorkerStart, coroutine context) rather than
        // in the constructor; the limiter is a pure in-memory object (no I/O), so
        // onWebSocketConnect also lazily resolves it if this priming was skipped.
        // Kept OUTSIDE the metrics try/catch below so a metrics-disabled worker
        // still gets the mount limiter primed.
        $this->clientMountLimiter = $this->resolveClientMountLimiter();

        // S-tunnel-16: arm the live-mount revalidation sweep for this worker's
        // authenticated mounts. Its own try/catch (mirroring the metrics block
        // below): a failure to arm must be logged loudly but must never eat
        // the metrics subsystem's own boot, and the tick itself is a total
        // log-barrier (S312/C07 law — nothing escapes to the resident count=1
        // event loop).
        try {
            Timer::add(self::REVALIDATION_INTERVAL_SECONDS, function (): void {
                $this->revalidationTick();
            });
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay: client mount revalidation timer init failed',
                ['error' => $e->getMessage()],
            );
        }

        try {
            /** @var mixed $collector */
            $collector = $this->container->get(MetricsCollector::class);
            if (!$collector instanceof MetricsCollector || !$collector->isEnabled()) {
                return;
            }

            $this->metrics = $collector;

            /** @var mixed $flushService */
            $flushService = $this->container->get(MetricsFlushService::class);
            if (!$flushService instanceof MetricsFlushService) {
                return;
            }

            $flushInterval = $flushService->flushIntervalSeconds();
            Timer::add($flushInterval, static function () use ($flushService): void {
                // Best-effort: a transient DB error on a flush tick must never
                // escape the timer and crash the client-relay worker.
                try {
                    // $shouldPrune=false: the client-relay worker flushes + evicts
                    // its own registry but must NOT run the shared-table retention
                    // DELETEs — only the count=1 relay worker prunes, so the
                    // DELETEs aren't multiplied by worker count ([H-W3]).
                    $flushService->flush(0, time(), false);
                } catch (Throwable $e) {
                    // Pure log barrier: MetricsFlushService::flush() already
                    // handed the undelivered rows back to the registry
                    // section-granularly before rethrowing (write-then-drain).
                    // A caller-level whole-window restore here would re-add
                    // the sections that persisted, and the additive ODKU
                    // columns would double-count them every retry
                    // (S-hub-once-07 review MAJOR-1).
                    LoggerFactory::get(LogChannels::RELAY)->warning(
                        'Metrics: client-relay flush tick failed',
                        ['error' => $e->getMessage()],
                    );
                }
            });

            // Push each live client connection's current cumulative bytes into
            // the registry between flushes so the live-connection panel shows
            // real throughput for the whole connection lifetime (not a zero row
            // until it closes). Touch at least twice per flush window. spl_object_id
            // maps to the stable metrics id via self::$connMetricsIds so a reused
            // object id can never write to a departed connection's row.
            //
            // S-tunnel-040 (finding hub-tunnel-073): the same guard idiom as the
            // flush arm above. Verified throw-free today, so this is the latent
            // class, not a live defect — the asymmetry with the guarded flush
            // sibling was the inconsistency the finding names, and an unguarded
            // timer body on this count=1 worker is one future throw vector away
            // from ending it.
            $touchInterval = max(1, intdiv($flushInterval, 2));
            Timer::add($touchInterval, static function () use ($collector): void {
                try {
                    foreach (self::$liveConnections as $connId => $conn) {
                        $metricsId = self::$connMetricsIds[$connId] ?? null;
                        if ($metricsId === null) {
                            continue;
                        }
                        $collector->touchConnection($metricsId, $conn->bytesRead, $conn->bytesWritten);
                    }
                } catch (Throwable $e) {
                    // Log-only: the gauge is observability, and a missed touch
                    // window costs a stale panel row, never a worker.
                    LoggerFactory::get(LogChannels::RELAY)->warning(
                        'Metrics: client-relay touch tick failed',
                        ['error' => $e->getMessage()],
                    );
                }
            });
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error('Metrics: client relay worker timer init failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle the WebSocket upgrade for an inbound client connection.
     *
     * Fired by the Workerman WebSocket protocol during the handshake. The
     * upgrade {@see WorkermanRequest} carries the path (for `server_id`) and
     * the authentication material (JWT).
     *
     * @param TcpConnection    $connection Client connection being upgraded.
     * @param WorkermanRequest $request    The WS upgrade HTTP request.
     *
     * @return void
     */
    public function onWebSocketConnect(TcpConnection $connection, WorkermanRequest $request): void
    {
        // HOST-3 H3-3: upgrade arrived — disarm the handshake deadline before
        // any refuse branch below (see RelayWorker::onWebSocketConnect).
        InboundHandshakeGuard::cancel($connection);

        $logger = LoggerFactory::get(LogChannels::RELAY);

        // S-tunnel-044 (hub-tunnel-034): PRE-AUTH Origin gate, the :8803 twin
        // of the one on :8802 — one guarded door and one open door is the
        // classic partial fix, and this is the door a browser CAN dial (the
        // remote-client UI mounts here). Runs ahead of the server_id parse,
        // the rate limiter and every token/auth branch, so a refused origin
        // touches no path state, no limiter bucket and no auth material; the
        // refusal is a raw HTTP 403 before the `101` ({@see
        // RelayOriginGate}). An ABSENT Origin — a native client — passes.
        if (!$this->originGate->allowsUpgradeOrigin(self::upgradeHeader($request, 'origin'))) {
            $refusalOrigin = self::upgradeHeader($request, 'origin') ?? '';
            $logger->warning('Relay: client WS upgrade refused, Origin not allowlisted', [
                'origin' => $refusalOrigin,
            ]);
            // r1 minor cure (S-tunnel-044): the estate's R2/R3 containment law
            // (WebSocketCloseFrame::reject(), both arms) applies to this close
            // too — it runs on a resident worker's callback funnel, and a
            // dead-socket throw escaping here reaches ConnectionInterface::error
            // → Worker::stopAll(250) and takes the worker, and every connection
            // it serves, down. A peer already gone mid-handshake is the COMMON
            // case for a refused origin. Contain it: attribute one error line,
            // swallow; the connection is dying either way.
            try {
                $connection->close(RelayOriginGate::REFUSAL_RESPONSE, true);
            } catch (Throwable $e) {
                $logger->error(
                    'Relay: client Origin refusal close failed — contained',
                    ['origin' => $refusalOrigin, 'error' => $e->getMessage()],
                );
            }

            return;
        }

        $connId = spl_object_id($connection);

        $serverId = self::parseServerId($request->path());
        if ($serverId === null) {
            $logger->warning('Relay: client WS rejected, missing server_id in path', [
                'path' => $request->path(),
            ]);
            $connection->close('', true);
            return;
        }

        // HB-4.6f: throttle inbound client mounts by remote IP EARLY — before any
        // token extraction / auth / tunnel bind — so a mount flood on :8803 is
        // rejected cheaply and cannot exhaust the auth path. Runs BEFORE
        // validateClientAuth by construction.
        $limiter = $this->clientMountLimiter ??= $this->resolveClientMountLimiter();
        if ($limiter !== null) {
            // Derive the REAL client from the trusted upgrade-request headers
            // (HAProxy sets X-Forwarded-For / X-Real-IP), using the SAME
            // trusted-proxy-aware resolution as the HTTP limiters. Keying on the
            // raw loopback peer would collapse every client into ONE bucket
            // (mirrors SV-4.15 for the WS surface). If the peer is not a trusted
            // proxy the resolver safely falls back to the peer address.
            $this->trustedProxyResolver ??= new TrustedProxyResolver();
            $ip = $this->trustedProxyResolver->resolve(
                $connection->getRemoteIp(),
                self::upgradeHeader($request, 'x-forwarded-for'),
                self::upgradeHeader($request, 'x-real-ip'),
            );
            $state = $limiter->hit('client_mount:' . $ip);
            if ($state->limited) {
                $logger->warning('Relay: client mount rate-limited', [
                    'remote_ip' => $ip,
                    'server_id' => $serverId,
                    'reset_at' => $state->resetAt,
                ]);
                // WS≠HTTP: no HTTP 429 envelope after the upgrade hook — reject by
                // closing with WS code 1013 (try again later). The 429 mapping
                // (HB-4.6g) is HTTP-only. Real close frame via rejectUnauthorized's
                // pattern (L-4) so the client observes the code.
                WebSocketCloseFrame::reject($connection, self::CLOSE_TRY_AGAIN_LATER);
                return;
            }
        }

        // S-tunnel-043 (hub-tunnel-033): per-listener max-connections cap.
        // Checked AFTER the origin gate + rate limiter and BEFORE the token
        // extraction / auth DB read below: a socket refused here burns no
        // auth round-trip, enters no map, and never registers with the
        // in-flight byte budget. Workerman must accept-then-close, so the
        // refusal is a real WS close frame with 1013 — the N+1-th peer
        // OBSERVES the code and is NOT counted as active. LOUD by seat law:
        // names the listener and the cap.
        if (count(self::$liveSockets) >= $this->maxConnections) {
            $logger->warning('Relay: client WS upgrade refused at max-connections cap', [
                'listener' => 'client-relay-ws :' . $this->port,
                'max_connections' => $this->maxConnections,
                'live' => count(self::$liveSockets),
                'remote_addr' => $connection->getRemoteAddress() ?: 'unknown',
            ]);
            WebSocketCloseFrame::reject($connection, self::CLOSE_TRY_AGAIN_LATER);

            return;
        }

        // S-tunnel-043: aggregate in-flight byte admission — a connect
        // arriving while the process-wide unflushed-send total is over
        // budget is refused and the worst offender is shed to relieve the
        // pressure ({@see InFlightByteBudget} for the shedding law).
        // register() runs only after BOTH gates pass.
        if (InFlightByteBudget::overBudget()) {
            $logger->warning('Relay: client WS upgrade refused, aggregate in-flight byte budget exceeded', [
                'listener' => 'client-relay-ws :' . $this->port,
                'in_flight_bytes' => InFlightByteBudget::inFlightBytes(),
                'budget_bytes' => InFlightByteBudget::budgetBytes(),
                'remote_addr' => $connection->getRemoteAddress() ?: 'unknown',
            ]);
            InFlightByteBudget::shedIfOverBudget('client-relay-ws :' . $this->port);
            WebSocketCloseFrame::reject($connection, self::CLOSE_TRY_AGAIN_LATER);

            return;
        }

        self::$liveSockets[$connId] = $connection;
        InFlightByteBudget::register($connection);

        $token = self::extractClientToken($request);
        if ($token === null) {
            $logger->warning('Relay: client WS rejected, missing relay token', [
                'server_id' => $serverId,
            ]);
            $this->rejectUnauthorized($connection);
            return;
        }

        try {
            $userId = $this->validateClientAuth($token, $serverId);
            if ($userId === null) {
                $logger->warning('Relay: client WS rejected, invalid relay token or ownership', [
                    'server_id' => $serverId,
                ]);
                $this->rejectUnauthorized($connection);
                return;
            }

            $controller = $this->resolveController();
            if ($controller === null) {
                $logger->error('Relay: client WS internal error, controller unavailable', [
                    'server_id' => $serverId,
                ]);
                $connection->close('', true);
                return;
            }

            self::$connServerIds[$connId] = $serverId;

            // S-tunnel-16: record the authenticated mount for the revalidation
            // sweep — hash only, never the plaintext credential, and held
            // outside the optional metrics bookkeeping so the security timer
            // sees every live mount.
            self::$authMounts[$connId] = [
                'conn' => $connection,
                'hash' => ClientRelayTokenService::tokenHash($token),
                'server_id' => $serverId,
                'user_id' => $userId,
            ];

            // S4 metrics: register this client connection as a live connection so
            // the touch timer can push its cumulative byte counts into the
            // registry between flushes, and record the opening row now. Guarded on
            // the collector (resolved in onWorkerStart) so a disabled subsystem
            // mints no id and populates no maps — zero per-connection overhead.
            // Copied to a local so the null-narrowing survives the intervening
            // getRemoteIp() call under strict static analysis.
            $metrics = $this->metrics;
            if ($metrics !== null) {
                $metricsId = Ids::uuidV4();
                self::$connMetricsIds[$connId] = $metricsId;
                self::$liveConnections[$connId] = $connection;
                // kind 'stream': a client relay connection WAS designed as the
                // media playback path (the fallback when a direct signed URL is
                // unavailable). Since M2 the mount is refused before any byte
                // flows, so in the deployed topology these rows record REFUSED
                // mount attempts, not delivered media — the honest reading until
                // the surface is rebuilt (unlike the server tunnel (RelayWorker
                // uses 'websocket' — a control-plane frame multiplexer)).
                // sessionId is null (the client relay keeps no relay_sessions
                // row); mediaItemId carries the server_id being reached — the
                // best per-connection correlator available at mount time.
                $metrics->openConnection(
                    $metricsId,
                    'stream',
                    $userId,
                    $connection->getRemoteIp(),
                    null,
                    $serverId,
                );
            }

            // M2 (review hub__asphp): the mount is refused LOUDLY by the
            // controller — real close frame 1011 + `client_mount_bridge_
            // unavailable` relay-log reason — because the tunnel registry lives
            // in the separate :8802 process and this worker's own registry can
            // never hold an entry (its own onWorkerStart docblock states it).
            // The connection's metrics row (opened just above) is left for
            // onClose's final touch + the flush TTL to reap, exactly as the old
            // server_offline path did. $userId is forwarded for attribution.
            $controller->onWebSocketConnect($connection, $request, $serverId, $userId);
        } catch (Throwable $e) {
            $logger->error('Relay: client WS connect error', [
                'server_id' => $serverId,
                'error' => $e->getMessage(),
            ]);
            unset(
                self::$connServerIds[$connId],
                self::$liveConnections[$connId],
                self::$connMetricsIds[$connId],
                self::$authMounts[$connId],
            );
            // S-tunnel-043: the cap slot + budget registration are released
            // here too, mirroring the maps above; onClose is the belt.
            unset(self::$liveSockets[$connId]);
            InFlightByteBudget::unregister($connection);
            $connection->close('', true);
        }
    }

    /**
     * Handle an inbound binary frame from a connected client.
     *
     * @param TcpConnection $connection Client connection.
     * @param string        $data       Raw WebSocket frame payload.
     *
     * @return void
     */
    public function onMessage(TcpConnection $connection, string $data): void
    {
        // S-tunnel-043: budget shed sample — inbound traffic is when the
        // hub is actively reading to write, so it is when pressure gets
        // checked. O(registered connections), and the registry is bounded by
        // the four listener caps. The sender may itself be the shed victim:
        // reject() puts it on its closing path and onClose releases the
        // maps; this frame is already paid for, so it is still dispatched.
        InFlightByteBudget::shedIfOverBudget('client-relay-ws :' . $this->port);

        $controller = $this->resolveController();
        if ($controller === null) {
            $connection->close();
            return;
        }

        // HUB-S31 (HUB-56) caller-side barrier, mirroring the S312 law on
        // :8805: this :8803 worker is count=1, so a Throwable escaping the
        // callback would stop the sole process and every client link with it.
        // Contain per dispatch: one error line, drop the poisoned socket.
        try {
            $controller->onClientMessage($connection, $data);
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Client relay worker: dispatch threw; kept alive',
                [
                    'direction' => 'message',
                    'error'     => $e->getMessage(),
                    'class'     => get_class($e),
                ],
            );
            $connection->close('handler_error');
        }
    }

    /**
     * Handle a client connection close.
     *
     * @param TcpConnection $connection Client connection.
     *
     * @return void
     */
    public function onClose(TcpConnection $connection): void
    {
        // HOST-3 H3-3: never leave a deadline armed for a dead connection
        // (idempotent; see RelayWorker::onClose).
        InboundHandshakeGuard::cancel($connection);

        $connId = spl_object_id($connection);
        // S-tunnel-043: give the cap slot back FIRST — every refusal above
        // the admission point never took one, and every socket that took one
        // must hand it back here regardless of how far auth got. Both
        // releases are idempotent (refused sockets were never registered).
        unset(self::$connServerIds[$connId], self::$authMounts[$connId], self::$liveSockets[$connId]);
        InFlightByteBudget::unregister($connection);

        // S4 metrics: record the FINAL cumulative byte counts. Deliberately NOT
        // closeConnection() — that would drop the registry row before the next
        // flush persists it; the flush service TTL-prunes the now-idle row
        // afterwards (mirrors RelayWorker::onClose + the server's WS close hook).
        $metricsId = self::$connMetricsIds[$connId] ?? null;
        if ($metricsId !== null) {
            $this->metrics?->touchConnection($metricsId, $connection->bytesRead, $connection->bytesWritten);
        }
        unset(self::$liveConnections[$connId], self::$connMetricsIds[$connId]);

        $controller = $this->resolveController();
        if ($controller === null) {
            return;
        }

        $controller->onClientClose($connection);
    }

    /**
     * Validate a client's per-user hub relay token for the requested server.
     *
     * This is the security boundary closed by step S2b. The client must
     * present a short-lived, revocable, per-user relay token minted by
     * {@see \Phlix\Hub\Http\Controllers\ClientRelayTokenController} — NOT the
     * server's long-lived 7-day enrollment JWT. The check is three-fold and
     * fails closed at every step:
     *
     *   1. {@see ClientRelayTokenService::validate()} hashes the presented
     *      token and looks up an active (non-expired, non-revoked) row,
     *      returning the bound `user_id` + `server_id` (null on any failure).
     *   2. The token's bound `server_id` must equal the path-derived
     *      `$serverId`, so a token minted for server A cannot mount server B.
     *   3. The resolved user must still OWN that server right now
     *      (`server.user_id === token.user_id`), resolved via
     *      {@see ServerInfoHandler::getServerInfo()} — mirroring the HTTP relay
     *      proxy's ownership gate in
     *      {@see \Phlix\Hub\Http\Controllers\ServerProxyController::proxy()}.
     *
     * Re-confirming ownership at mount (rather than trusting only the token's
     * stored binding) means revoking ownership/transfer of the server cuts
     * relay access immediately, even before the token expires.
     *
     * @param string $token    The per-user relay token presented by the client.
     * @param string $serverId The server ID parsed from the request path.
     *
     * @return string|null The authenticated (owning) user id when the token is
     *                     valid, scoped to $serverId, and the bound user still
     *                     owns that server; null otherwise (fail-closed). The id
     *                     is surfaced so {@see onWebSocketConnect()} can attribute
     *                     the metrics connection row to the user.
     */
    public function validateClientAuth(string $token, string $serverId): ?string
    {
        $tokenService = $this->container->get(ClientRelayTokenService::class);
        if (!$tokenService instanceof ClientRelayTokenService) {
            return null;
        }

        $bound = $tokenService->validate($token);
        if ($bound === null) {
            return null;
        }

        // The token must be scoped to exactly the server being mounted.
        if ($bound['server_id'] !== $serverId) {
            return null;
        }

        $serverInfo = $this->container->get(ServerInfoHandler::class);
        if (!$serverInfo instanceof ServerInfoHandler) {
            return null;
        }

        // Re-confirm current ownership: the bound user must still own the
        // target server (mirrors ServerProxyController::proxy()).  Use the
        // lean getOwnerAndStatus() query to avoid the COUNT(server_libraries)
        // correlated subquery that getServerInfo() runs.
        $owner = $serverInfo->getOwnerAndStatus($serverId);
        if ($owner === null) {
            return null;
        }

        if ($owner['userId'] !== $bound['user_id']) {
            return null;
        }

        return $bound['user_id'];
    }

    /**
     * Parse the `server_id` segment out of a `/client/{server_id}` path.
     *
     * @param string $path Request path (e.g. `/client/abc-123`).
     *
     * @return string|null The decoded server ID, or null if the path does not
     *                      match the client mount shape.
     */
    public static function parseServerId(string $path): ?string
    {
        // Workerman's Request::path() strips any query string, but tolerate a
        // trailing "?..." or "#..." here too in case a full path is passed.
        // Use ~ as the delimiter so the # inside the character classes is literal.
        if (preg_match('~^/client/([^/?#]+)/?(?:[?#].*)?$~', $path, $matches) !== 1) {
            return null;
        }

        $serverId = rawurldecode($matches[1]);
        $serverId = trim($serverId);

        return $serverId !== '' ? $serverId : null;
    }

    /**
     * Extract the per-user hub relay token from the WS upgrade request.
     *
     * Accepts the token in (priority order):
     *   1. `Authorization: Bearer <token>`
     *   2. `Sec-WebSocket-Protocol: bearer, <token>` (browser-friendly — browser
     *      WebSocket APIs cannot set arbitrary headers but can send subprotocols)
     *
     * The legacy `?token=<…>` query-string path was REMOVED in step S2b: query
     * strings routinely land in access/proxy logs and request histories, so a
     * bearer credential must never travel there. Clients must use a header or
     * the WebSocket subprotocol instead.
     *
     * @param WorkermanRequest $request The WS upgrade request.
     *
     * @return string|null The raw relay token, or null when absent.
     */
    public static function extractClientToken(WorkermanRequest $request): ?string
    {
        /** @var mixed $auth */
        $auth = $request->header('authorization');
        if (is_string($auth) && str_starts_with($auth, 'Bearer ')) {
            $token = trim(substr($auth, 7));
            if ($token !== '') {
                return $token;
            }
        }

        /** @var mixed $proto */
        $proto = $request->header('sec-websocket-protocol');
        if (is_string($proto) && $proto !== '') {
            $parts = explode(',', $proto);
            // Format: "bearer, <token>" — pick the segment that is not the marker.
            foreach ($parts as $part) {
                $candidate = trim($part);
                if ($candidate !== '' && $candidate !== 'bearer') {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Get the count of active client connections (diagnostics).
     *
     * @return int Active connection count.
     */
    public static function getActiveConnectionCount(): int
    {
        return count(self::$connServerIds);
    }

    /**
     * Get the count of upgraded-but-unclosed sockets — the number the
     * max-connections cap compares against (S-tunnel-043). Includes
     * pre-auth connections {@see getActiveConnectionCount()} cannot see.
     */
    public static function getLiveConnectionCount(): int
    {
        return count(self::$liveSockets);
    }

    /**
     * Clear all static per-worker connection maps.
     *
     * Intended for test isolation only — the maps are process-global, so tests
     * that assert {@see getActiveConnectionCount()} or the metrics open/close
     * bookkeeping must reset them between cases. Production never needs this
     * (entries are removed on close).
     *
     * @return void
     */
    public static function reset(): void
    {
        // S-tunnel-043: hand back every cap slot AND its registration in the
        // process-global in-flight byte registry before clearing the maps.
        foreach (self::$liveSockets as $connection) {
            InFlightByteBudget::unregister($connection);
        }

        self::$liveSockets = [];
        self::$connServerIds = [];
        self::$liveConnections = [];
        self::$connMetricsIds = [];
        self::$authMounts = [];
    }

    /**
     * S-tunnel-16: the live-mount revalidation sweep tick for :8803.
     *
     * Total log-barrier (S312/C07 law): this runs on the count=1 client-relay
     * worker's resident event loop, so NOTHING may escape it — every
     * throwable is contained with one attributed warning line and a zero
     * closed-count return. Fail-OPEN by design for infrastructure trouble:
     * an unresolvable token service or a throwing DB read is not evidence of
     * revocation, so the sweep skips the tick rather than mass-evicting live
     * mounts; the genuine revocation signal is the ACTIVE SET the batched
     * read returns (absent hash => rotated/revoked/expired, exactly what
     * {@see ClientRelayTokenService::validate()} refuses at connect).
     *
     * Public for the unit harness (mirrors {@see \Phlix\Hub\SyncPlay\SyncPlayRelayWorker::livenessTick()}
     * being callable with fake clocks); production invokes it only from the
     * {@see self::REVALIDATION_INTERVAL_SECONDS} timer armed in
     * {@see onWorkerStart()}.
     *
     * @return int Number of mounts closed by this tick (diagnostics/tests).
     */
    public function revalidationTick(): int
    {
        try {
            return $this->runRevalidation();
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'Relay: client mount revalidation tick failed',
                ['error' => $e->getMessage()],
            );

            return 0;
        }
    }

    /**
     * Re-run the connect-time three-fold check over every authenticated
     * mount in one batched read; close the fallen ones with 4401.
     *
     * The SAME law {@see validateClientAuth()} applies at the upgrade hook:
     * the token hash must still have an ACTIVE row, that row's binding must
     * still name this mount's server and user, and that user must STILL OWN
     * the server (ownership transfer / server deletion cuts relay access,
     * mirroring the ServerProxyController HTTP gate). The wire signal is one
     * bundled code — {@see CLOSE_UNAUTHORIZED} — never a reason split
     * (no-discriminating-oracle law); the discriminating detail is logged
     * server-side only.
     *
     * @throws Throwable from the batched read on purpose: {@see revalidationTick()}
     *                   contains it as the fail-open skip.
     */
    private function runRevalidation(): int
    {
        if (self::$authMounts === []) {
            return 0;
        }

        $tokenService = $this->container->get(ClientRelayTokenService::class);
        if (!$tokenService instanceof ClientRelayTokenService) {
            return 0;
        }

        $serverInfo = $this->container->get(ServerInfoHandler::class);
        if (!$serverInfo instanceof ServerInfoHandler) {
            return 0;
        }

        /** @var list<string> $hashes */
        $hashes = array_values(array_unique(array_column(self::$authMounts, 'hash')));
        $active = $tokenService->validateActiveHashes($hashes);

        // One ownership read per distinct server per tick (the same lean
        // getOwnerAndStatus leg the connect path uses), cached tick-local.
        /** @var array<string, array{userId: string, status: string, relayActive: bool}|null> $ownerCache */
        $ownerCache = [];

        $logger = LoggerFactory::get(LogChannels::RELAY);
        $closed = 0;

        foreach (self::$authMounts as $connId => $mount) {
            $bound = $active[$mount['hash']] ?? null;

            $reason = null;
            if ($bound === null) {
                $reason = 'token rotated, revoked or expired';
            } elseif ($bound['server_id'] !== $mount['server_id'] || $bound['user_id'] !== $mount['user_id']) {
                $reason = 'token binding drifted';
            } else {
                if (!array_key_exists($mount['server_id'], $ownerCache)) {
                    $ownerCache[$mount['server_id']] = $serverInfo->getOwnerAndStatus($mount['server_id']);
                }
                $owner = $ownerCache[$mount['server_id']];
                if ($owner === null) {
                    $reason = 'server gone';
                } elseif ($owner['userId'] !== $bound['user_id']) {
                    $reason = 'ownership transferred';
                }
            }

            if ($reason === null) {
                continue;
            }

            // Server-side attribution is fine; the peer sees only 4401 via the
            // two-phase real-close-frame path (reject()'s arms are themselves
            // close-throw-contained — R3 law).
            $logger->warning('Relay: closing live client mount at revalidation — ' . $reason, [
                'server_id' => $mount['server_id'],
                'user_id'   => $mount['user_id'],
            ]);

            unset(self::$authMounts[$connId]);
            WebSocketCloseFrame::reject($mount['conn'], self::CLOSE_UNAUTHORIZED);
            $closed++;
        }

        return $closed;
    }

    /**
     * Resolve the client-mount rate limiter (`rate_limiter.client_mount`) from
     * the container.
     *
     * Best-effort: returns null (unlimited mount hook) if the limiter is not
     * registered or cannot be resolved, so a container hiccup never breaks the
     * client-relay worker's mount path.
     *
     * @return RateLimiterInterface|null The client-mount limiter, or null.
     */
    private function resolveClientMountLimiter(): ?RateLimiterInterface
    {
        try {
            /** @var mixed $limiter */
            $limiter = $this->container->get(RateLimitProfiles::CLIENT_MOUNT);
        } catch (Throwable $e) {
            if (!$this->limiterFailureAnnounced) {
                $this->limiterFailureAnnounced = true;
                LoggerFactory::get(LogChannels::RELAY)->warning(
                    'Client mount rate limiter unresolvable — failing OPEN (unlimited mount hook)',
                    ['profile' => RateLimitProfiles::CLIENT_MOUNT, 'error' => $e->getMessage()],
                );
            }

            return null;
        }

        return $limiter instanceof RateLimiterInterface ? $limiter : null;
    }

    /**
     * Read a single header value from the parsed WS upgrade request as a string,
     * or null when absent/non-scalar. {@see WorkermanRequest::header()} returns
     * `mixed`, so we coerce defensively for the {@see TrustedProxyResolver}.
     *
     * @param WorkermanRequest $request The WS upgrade HTTP request.
     * @param string           $name    Lower-case header name to read.
     */
    private static function upgradeHeader(WorkermanRequest $request, string $name): ?string
    {
        /** @var mixed $value */
        $value = $request->header($name);
        return is_string($value) ? $value : null;
    }

    /**
     * Reject a connection with the application "unauthorized" close code.
     *
     * L-4: goes through {@see WebSocketCloseFrame::reject()} so the peer
     * actually observes WS code 4401. The old
     * `$connection->close((string) 4401, true)` wrote the literal ASCII digits
     * "4401" onto a socket still mid-HTTP-handshake (`onWebSocketConnect` runs
     * before Workerman emits the `101`), which suppressed the upgrade and gave
     * the client an unparseable response — never a real close code.
     *
     * @param TcpConnection $connection Connection to close.
     *
     * @return void
     */
    private function rejectUnauthorized(TcpConnection $connection): void
    {
        WebSocketCloseFrame::reject($connection, self::CLOSE_UNAUTHORIZED);
    }

    /**
     * Resolve the ClientMountController from the container.
     *
     * @return ClientMountController|null The controller, or null if unresolvable.
     */
    private function resolveController(): ?ClientMountController
    {
        try {
            /** @var mixed $controller */
            $controller = $this->container->get(ClientMountController::class);
        } catch (Throwable) {
            return null;
        }

        return $controller instanceof ClientMountController ? $controller : null;
    }
}
