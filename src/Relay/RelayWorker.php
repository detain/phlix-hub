<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use Channel\Client as ChannelClient;
use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\Http\TrustedProxyResolver;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Common\Support\ProcessLocalTopology;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsFlushService;
use Phlix\Shared\Support\Json;
use Psr\Container\ContainerInterface;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Timer;
use Workerman\Worker;

use function count;
use function is_array;
use function is_file;
use function is_readable;
use function is_string;
use function spl_object_id;
use function time;

/**
 * WebSocket worker that handles server-to-hub relay tunnel connections.
 *
 * Servers connect to ws://hub:8802 (wss:// when `relay_tls` is enabled —
 * see {@see self::tlsBootPosture()} for the bind-time TLS law) and send a
 * JSON HELLO message as their first message. The worker then registers the
 * connection with TunnelManager and hands off message handling to the
 * appropriate Tunnel.
 *
 * @package Phlix\Hub\Relay
 */
final class RelayWorker
{
    /**
     * WS close code used when an inbound server relay-connect is rate-limited.
     *
     * 1013 ("Try Again Later") is the RFC 6455 code for a transient server-side
     * refusal — the media server should back off and reconnect. This is NOT an
     * auth failure (that stays HELLO-time, code 'unauthorized'); it throttles the
     * connect rate itself to close the H-H1 tunnel-displacement DoS surface.
     */
    public const CLOSE_TRY_AGAIN_LATER = 1013;

    /**
     * Per-listener max-connections default for :8802
     * (phlix-hub__tunnel::S-tunnel-043, finding hub-tunnel-033; config
     * `relay.max_connections` / HUB_RELAY_MAX_CONNECTIONS). Honest against
     * the shipped shape: every media server holds ONE tunnel and the
     * 10/60s connect limiter already starves any flood, so 256 concurrent
     * upgraded sockets is far above any real hub's server count while
     * bounding the per-socket memory (10 MiB inbound package + send queue)
     * this listener can pin at once.
     */
    public const DEFAULT_MAX_CONNECTIONS = 256;

    /**
     * Internal map of connection ID => Tunnel for active server connections.
     *
     * @var array<int, Tunnel>
     */
    private static array $connTunnels = [];

    /**
     * Per-listener live-socket map backing the max-connections cap
     * (finding hub-tunnel-033): every socket that PASSED the cap + budget
     * admission in {@see onWebSocketConnect()}, keyed by `spl_object_id`.
     *
     * Deliberately NOT `$connTunnels` — that map only fills at HELLO time
     * (post-auth), so a pre-auth flood would blow straight through a cap
     * counted on it. The cap counts UPGRADED sockets; holding a slot while
     * slow to HELLO is exactly the resource the cap exists to bound.
     * Released in {@see onClose()} and {@see reset()}.
     *
     * @var array<int, TcpConnection>
     */
    private static array $liveSockets = [];

    /**
     * Per-worker relay-connect rate limiter (`rate_limiter.relay_connect`,
     * 10/60s), resolved in {@see onWorkerStart()} and memoized. Keyed by the
     * RESOLVED client IP (trusted-proxy-aware, phlix-hub-tunnel-040) in
     * {@see onWebSocketConnect()}. Null keeps the connect hook unlimited
     * (limiter unavailable / not registered). The relay worker is `count=1`,
     * so this per-worker limit is a true global limit.
     *
     * @var RateLimiterInterface|null
     */
    private ?RateLimiterInterface $relayConnectLimiter = null;

    /**
     * Trusted-proxy-aware client-IP resolver for the relay-connect limiter key
     * (phlix-hub-tunnel-040), memoized per worker and sourced from the
     * `TRUSTED_PROXIES` env — the same object the :8803/:8804/:8805 upgrade
     * hooks use. On the shipped topology `:8802` is a DIRECT listener, so the
     * default loopback-only trust set makes every real server peer untrusted
     * and the resolver falls back to the raw peer verbatim (today's behavior);
     * an operator who fronts the port (TLS terminator etc.) names that front
     * in `TRUSTED_PROXIES` and the buckets follow the real clients instead of
     * collapsing into the front's single address.
     *
     * @var TrustedProxyResolver|null
     */
    private ?TrustedProxyResolver $trustedProxyResolver = null;

    /**
     * Warn-once latch (finding hub-once-010): a limiter that cannot be
     * resolved fails the connect hook OPEN forever for this worker, so the
     * outage is announced exactly once instead of silently each call.
     */
    private bool $limiterFailureAnnounced = false;

    /**
     * This worker's metrics collector, resolved in {@see onWorkerStart()} when
     * metrics is enabled. Null keeps every connection hook a no-op.
     *
     * @var MetricsCollector|null
     */
    private ?MetricsCollector $metrics = null;

    /**
     * @param ContainerInterface $container   PSR-11 container for resolving TunnelManager.
     * @param int                 $port        Internal WS port for relay connections.
     * @param int                 $count       Number of worker processes (default 1 for relay ordering).
     * @param string              $channelHost Host of the workerman/channel broker (cross-process proxy).
     * @param int                 $channelPort Port of the workerman/channel broker.
     * @param bool                $useTls      Enable TLS (wss://) on the relay WebSocket.
     * @param string|null         $tlsCert     Path to TLS certificate file (PEM); a missing
     *                                         file fails the boot pre-bind via
     *                                         {@see WsTlsBoot::forListener()} (the shared
     *                                         {@see TlsMaterialWatch} decision seam), an
     *                                         unreadable one degrades to a loud boot warning
     *                                         plus the per-connection watch (audit §3.2).
     * @param string|null         $tlsKey      Path to TLS private key file (PEM), same law.
     * @param bool                $requireTls  M21 fail-closed posture: refuse to bind
     *                                         plaintext ws:// when true and TLS is off
     *                                         (config `relay_require_tls` /
     *                                         HUB_RELAY_REQUIRE_TLS, mirroring the
     *                                         server's PHLIX_RELAY_REQUIRE_TLS).
     * @param float              $handshakeTimeoutSeconds TCP-accept → WS-upgrade
     *                                         deadline from
     *                                         `relay.ws_handshake_timeout_seconds`
     *                                         ({@see InboundHandshakeGuard});
     *                                         <= 0 disables the guard.
     * @param string             $bindHost    Listen host (config `relay_bind_host` /
     *                                         HUB_RELAY_BIND); default 0.0.0.0 preserved.
     * @param RelayOriginGate    $originGate  S-tunnel-044 pre-auth Origin allowlist
     *                                         (config `relay.allowed_origins` /
     *                                         HUB_RELAY_ALLOWED_ORIGINS). The
     *                                         refuse-every-present-origin default is
     *                                         deliberate: a construction site that
     *                                         forgets the gate fails CLOSED for
     *                                         browsers, never open.
     * @param int               $maxConnections  S-tunnel-043 per-listener cap
     *                                         on concurrently upgraded sockets
     *                                         (config `relay.max_connections`
     *                                         / HUB_RELAY_MAX_CONNECTIONS).
     *                                         The worker is count=1, so this
     *                                         per-process limit is a true
     *                                         global limit for :8802.
     * @param int               $inFlightByteBudget S-tunnel-043 aggregate
     *                                         outbound queued-bytes budget
     *                                         (config `relay.inflight_byte_budget`
     *                                         / HUB_RELAY_INFLIGHT_BYTE_BUDGET),
     *                                         installed process-globally via
     *                                         {@see InFlightByteBudget}; all
     *                                         four listeners pass the one
     *                                         dial, last writer wins and all
     *                                         writers write the same key.
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly int $port = 8802,
        private readonly int $count = 1,
        private readonly string $channelHost = '127.0.0.1',
        private readonly int $channelPort = RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
        private readonly bool $useTls = false,
        private readonly ?string $tlsCert = null,
        private readonly ?string $tlsKey = null,
        private readonly bool $requireTls = false,
        private readonly float $handshakeTimeoutSeconds = InboundHandshakeGuard::DEFAULT_TIMEOUT_SECONDS,
        private readonly string $bindHost = '0.0.0.0',
        private readonly RelayOriginGate $originGate = new RelayOriginGate([]),
        private readonly int $maxConnections = self::DEFAULT_MAX_CONNECTIONS,
        private readonly int $inFlightByteBudget = InFlightByteBudget::DEFAULT_BUDGET_BYTES,
    ) {
        ProcessLocalTopology::assertSingleProcess($count, 'phlix-hub-relay-ws (:8802)');
        InFlightByteBudget::setBudgetBytes($this->inFlightByteBudget);
    }

    /**
     * Bind-time TLS posture for the :8802 listener (M21).
     *
     * Mirrors the server-side R17-01 tri-state (warn-only by default,
     * fail-closed when the operator mandates TLS) on the LISTEN end of the
     * same tunnel:
     *
     *  - `secure`   — TLS configured; bind wss:// (today's opt-in path).
     *  - `advisory` — plaintext default; bind ws:// after ONE loud boot
     *    warning (the shipped bind behavior plus the missing announcement).
     *  - `refused`  — `require_tls` set without TLS; never bind. The HELLO
     *    carries each media server's Ed25519 enrollment JWT — a durable
     *    bearer credential for its tunnel — and every relayed HTTP byte
     *    rides the same socket, so a mandated-secure posture must not stand
     *    up a credential-bearing cleartext listener at all.
     *
     * The shipped default flipped false->true at S-tunnel-003 (findings
     * hub-tunnel-003/hub-tunnel-021): a FRESH config arms the mandate, so a
     * hub without TLS material never binds a credential-bearing cleartext
     * :8802. Warn-only remains the OPT-OUT path — HUB_RELAY_REQUIRE_TLS=0, or
     * the key pinned false in an operator file (every pre-flip install keeps
     * working untouched) — and the opt-out speaks once per boot on the dated
     * [phlix-hub] TLS-MANDATE-OPT-OUT line (src/Runtime/BootPosture.php).
     *
     * @param bool $useTls     TLS configured on this listener (`relay_tls`).
     * @param bool $requireTls Operator mandate (`relay_require_tls`, default ON).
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
     * The one-per-boot cleartext advisory text (M21).
     *
     * Wording duty: it must name WHAT travels in the clear (enrollment JWT +
     * relayed HTTP), WHY it matters (JWT = durable tunnel bearer; this
     * listener is NOT HAProxy-fronted), and BOTH cures (HUB_RELAY_TLS to
     * secure the listener; HUB_RELAY_REQUIRE_TLS here or
     * PHLIX_RELAY_REQUIRE_TLS on servers to make plaintext fail closed).
     *
     * @param int $port Bound relay port.
     *
     * @return string Warning text for the relay log channel.
     */
    public static function plaintextAdvisory(int $port): string
    {
        return 'SECURITY — relay listener :' . $port . ' is binding PLAINTEXT ws:// '
            . '(relay_tls not enabled). The HELLO carries each media server\'s Ed25519 '
            . 'enrollment JWT — a durable bearer credential for that server\'s tunnel — '
            . 'and every relayed request/response afterwards, in the clear; an on-path '
            . 'capturer can re-play it to displace the incumbent. Unlike :8803 this '
            . 'listener is NOT fronted by HAProxy. Set HUB_RELAY_TLS=true '
            . '(+ HUB_RELAY_TLS_CERT/KEY) to serve wss://, and/or PHLIX_RELAY_REQUIRE_TLS=1 '
            . 'on the servers so they refuse plaintext dials. HUB_RELAY_REQUIRE_TLS=1 here '
            . 'turns this advisory into a fail-closed boot refusal.';
    }

    /**
     * The fail-closed refusal text (M21): require_tls + plaintext = no bind.
     *
     * @param int $port Requested relay port.
     *
     * @return string RuntimeException message.
     */
    public static function plaintextRefusal(int $port): string
    {
        return 'Refusing to bind relay listener :' . $port . ' as PLAINTEXT ws:// because '
            . 'relay_require_tls is enabled (HUB_RELAY_REQUIRE_TLS=1; the shipped default since '
            . 'S-tunnel-003). The :8802 tunnel '
            . 'carries enrollment JWTs and relayed HTTP in the clear and is not '
            . 'proxy-fronted; under require_tls the hub will not start a '
            . 'credential-bearing cleartext listener. Enable TLS (HUB_RELAY_TLS=true + '
            . 'HUB_RELAY_TLS_CERT/KEY) or pin HUB_RELAY_REQUIRE_TLS=0 to return to '
            . 'warn-only behaviour (the opt-out says so on the dated TLS-MANDATE-OPT-OUT line).';
    }

    /**
     * Strict pre-bind guard: throws on ANY non-readable TLS material.
     *
     * Kept as the exact fail-fast contract (message wording pinned by
     * RelayWorkerTlsMaterialTest) for direct callers. RelayWorker::start()
     * itself now routes the boot through {@see WsTlsBoot::forListener()}
     * (F-12 — the ONE decision shared by all four inbound listeners), which
     * preserves this throw for MISSING files but downgrades the
     * exists-but-unreadable case to a loud boot warning + per-connection
     * runtime guard (audit §3.2: an off-pipeline rotation must never kill
     * the hub's boot, and must never go silent either).
     *
     * Without any check a configured-but-missing PEM surfaces only when
     * Workerman's `stream_socket_server()` rejects the ssl context mid-boot —
     * possibly after other listeners already bound (a half-started hub) and
     * with an error text that never names the operator knob at fault. The
     * message must name the failing env var, the resolved path, the failed
     * condition, and both ways out (fix the path, or go back to plaintext
     * with the boot advisory). Red-first law: the parent happily built the
     * ssl context from nonexistent paths.
     *
     * @param string $certPath HUB_RELAY_TLS_CERT value.
     * @param string $keyPath  HUB_RELAY_TLS_KEY value.
     *
     * @return void
     *
     * @throws \InvalidArgumentException When either path is not a readable file.
     */
    public static function assertTlsMaterialReadable(string $certPath, string $keyPath): void
    {
        $checks = ['HUB_RELAY_TLS_CERT' => $certPath, 'HUB_RELAY_TLS_KEY' => $keyPath];
        foreach ($checks as $envName => $path) {
            if (is_file($path) && is_readable($path)) {
                continue;
            }

            $state = is_file($path) ? 'exists but is not readable' : 'does not exist';
            throw new \InvalidArgumentException(
                'TLS enabled for relay worker but ' . $envName . ' (' . $path . ') ' . $state
                    . '. Point HUB_RELAY_TLS_CERT/HUB_RELAY_TLS_KEY at existing PEM files, '
                    . 'or set HUB_RELAY_TLS=false to bind plaintext ws:// with the boot advisory.',
            );
        }
    }

    /**
     * Start the relay WebSocket worker.
     *
     * Creates the Workerman Worker instance. The worker is not actually
     * started until Worker::runAll() is called (by Application::boot()).
     *
     * The `websocket://` scheme makes Workerman bind the
     * {@see \Workerman\Protocols\Websocket} application protocol to the
     * connection. That protocol performs the HTTP `Upgrade` handshake and
     * deframes inbound WebSocket frames, so {@see onMessage()} receives clean,
     * already-deframed payloads (text payloads for the JSON HELLO/HELLO_ACK
     * handshake, binary payloads for the relay frames). The protocol MUST NOT
     * be nulled — doing so disables both the handshake and deframing, leaving
     * onMessage with raw HTTP/WS bytes and the tunnel unable to establish. This
     * mirrors the working {@see ClientRelayWorker} (port 8803) pattern.
     *
     * @return Worker The configured worker instance.
     */
    public function start(): Worker
    {
        // M21: bind-time TLS posture. 'refused' throws before any socket
        // exists (the exception propagates out of Application::boot — no
        // try/catch wraps this construction site); 'advisory' is today's
        // default bind path plus the loud announcement it never had.
        $posture = self::tlsBootPosture($this->useTls, $this->requireTls);
        if ($posture === 'refused') {
            throw new \RuntimeException(self::plaintextRefusal($this->port));
        }
        if ($posture === 'advisory') {
            LoggerFactory::get(LogChannels::RELAY)->warning(self::plaintextAdvisory($this->port));
        }

        // F-11 + F-12: the boot material decision — null-material throw, the
        // audit §3.2 MISSING-fails-fast / exists-but-UNREADABLE-degrades split,
        // the RELAY-channel warning, the armed watch, and the hardened listen
        // context — is ONE seam now, shared with the other three inbound
        // listeners. It returns Workerman's non-nullable empty context on the
        // plaintext path (a null there TypeError'd the Worker ctor) and, under
        // TLS, the context from WsTlsContext::forListener() — the SSOT this
        // worker's relayTlsContext() copy duplicated until this migration.
        [$sslContext, $materialWatch] = WsTlsBoot::forListener(
            $this->useTls,
            $this->tlsCert,
            $this->tlsKey,
            'relay worker',
            'HUB_RELAY_TLS',
            'relay-ws',
            $this->port,
        );

        $worker = new Worker(WsTlsContext::listenString($this->bindHost, $this->port), $sslContext);
        $worker->name = 'phlix-hub-relay-ws';
        $worker->count = $this->count;

        if ($this->useTls) {
            $worker->transport = 'ssl';
        }

        // Fired during the WS upgrade handshake (before any frames arrive).
        $worker->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        // Minor 57: declared inbound package cap pinned at TCP-accept (law in
        // InboundPackageCap) — this surface no longer inherits it from vendor.
        // HOST-3 H3-3: the cap handler is wrapped in the repo-owned handshake
        // deadline — a socket that never completes its WS upgrade is closed
        // after relay.ws_handshake_timeout_seconds instead of held ~forever.
        $handshakeGuard = InboundHandshakeGuard::compose(
            InboundPackageCap::onConnect(),
            $this->handshakeTimeoutSeconds,
            'relay-ws :' . $this->port,
        );
        if ($materialWatch !== null) {
            // Audit §3.2 runtime observability: every accept re-classifies
            // the TLS material (loud, rate-gated ERROR on the good->bad and
            // bad->good transitions) and every enable_crypto failure reaches
            // onError — the vendor otherwise just closes the socket, silent
            // under daemonized/systemd runs (the original defect).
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
        // Fired with each deframed WS message payload (HELLO text, then frames).
        $worker->onMessage = [$this, 'onMessage'];
        $worker->onClose = [$this, 'onClose'];
        // Join the cross-process channel broker and wire the relay proxy so
        // HTTP workers can route browser requests through the tunnels this
        // worker owns.
        $worker->onWorkerStart = [$this, 'onWorkerStart'];

        // Close DB connections in onWorkerStop (still in coroutine context) so
        // hooked PDO sockets aren't destroyed at RSHUTDOWN outside a coroutine.
        \Phlix\Hub\Common\Database\ConnectionPool::armWorkerStopCleanup($worker);

        return $worker;
    }

    /**
     * Worker-start hook: connect to the channel broker, attach the relay proxy
     * manager to the tunnel registry, and subscribe to proxy requests.
     *
     * This is where the cross-process HTTP-over-relay proxy is wired: the proxy
     * manager (which sends HTTP_REQUEST frames + reassembles HTTP_RESPONSE
     * frames) lives in this process alongside the tunnels, and incoming proxy
     * requests arrive via the channel broker.
     *
     * @return void
     *
     * @since 0.10.0
     */
    public function onWorkerStart(): void
    {
        $logger = LoggerFactory::get(LogChannels::RELAY);

        try {
            ChannelClient::connect($this->channelHost, $this->channelPort);

            /** @var mixed $tunnelManager */
            $tunnelManager = $this->container->get(TunnelManager::class);
            /** @var mixed $proxyManager */
            $proxyManager = $this->container->get(RelayProxyManager::class);

            if ($tunnelManager instanceof TunnelManager && $proxyManager instanceof RelayProxyManager) {
                $tunnelManager->setProxyManager($proxyManager);
                // The vendor Channel\Client::on() callback is typed with the
                // legacy `callback` pseudo-type, which Psalm resolves to an
                // (undefined) Channel\callback class that neither an array nor a
                // Closure can satisfy. The runtime only does is_callable(), so a
                // first-class callable is correct here.
                /** @psalm-suppress InvalidArgument */
                ChannelClient::on(RelayProxyProtocol::REQUEST_EVENT, $proxyManager->onRequest(...));
                /** @psalm-suppress InvalidArgument */
                ChannelClient::on(RelayProxyProtocol::CANCEL_EVENT, $proxyManager->onCancel(...));
                /** @psalm-suppress InvalidArgument */
                ChannelClient::on(RelayProxyProtocol::TUNNEL_CLOSE_EVENT, $tunnelManager->handleTunnelCloseEvent(...));
                $logger->info('Relay proxy: relay worker joined channel broker', [
                    'channel_host' => $this->channelHost,
                    'channel_port' => $this->channelPort,
                ]);

                // Startup reconciliation (Step B7): the relay worker owns every
                // server tunnel, so on (re)start its in-memory registry is the
                // source of truth. Close any `relay_sessions` row left open with
                // no live tunnel behind it — orphans from a prior crash/restart
                // that would otherwise keep `relay_active=1` stale and let the
                // proxy forward into a 504. At a fresh start the live set is
                // empty, so every open row is reconciled closed.
                $this->reconcileOrphanedSessions($tunnelManager, $logger);
            } else {
                $logger->error('Relay proxy: could not resolve proxy manager / tunnel manager');
            }
        } catch (Throwable $e) {
            $logger->error('Relay proxy: relay worker channel init failed', [
                'error' => $e->getMessage(),
            ]);
        }

        // S4 metrics: resolve this worker's collector and arm its flush timer +
        // a live-connection touch timer. Must be per-worker here (NOT in the
        // master via HubServicesProvider::boot()) so the tunnel connection hooks
        // feed the same registry instance the flush drains. Guarded so a metrics
        // failure never breaks the relay worker.
        try {
            /** @var mixed $collector */
            $collector = $this->container->get(MetricsCollector::class);
            /** @var mixed $touchTunnelManager */
            $touchTunnelManager = $this->container->get(TunnelManager::class);
            if (
                $collector instanceof MetricsCollector
                && $collector->isEnabled()
                && $touchTunnelManager instanceof TunnelManager
            ) {
                $this->metrics = $collector;
                /** @var mixed $flushService */
                $flushService = $this->container->get(MetricsFlushService::class);
                if ($flushService instanceof MetricsFlushService) {
                    $flushInterval = $flushService->flushIntervalSeconds();
                    Timer::add($flushInterval, static function () use ($flushService, $logger): void {
                        // Best-effort: a transient DB error on a flush tick must
                        // never escape the timer and crash the relay worker.
                        try {
                            // The relay worker is count=1 (single-instance,
                            // always started) so it is the designated single
                            // pruner: pass $shouldPrune=true so the shared-table
                            // retention DELETEs run from HERE ONLY. The HTTP and
                            // client-relay workers flush their own registries but
                            // pass false, so the DELETEs aren't multiplied by
                            // worker count ([H-W3]).
                            $flushService->flush(0, time(), true);
                        } catch (Throwable $e) {
                            // Pure log barrier: MetricsFlushService::flush()
                            // already handed the undelivered rows back to the
                            // registry section-granularly before rethrowing
                            // (write-then-drain). A caller-level whole-window
                            // restore here would re-add the sections that
                            // persisted, and the additive ODKU columns would
                            // double-count them every retry (S-hub-once-07
                            // review MAJOR-1).
                            $logger->warning('Metrics: relay flush tick failed', ['error' => $e->getMessage()]);
                        }
                    });
                    // Push each live tunnel's current cumulative bytes into the
                    // registry between flushes so the live-connection panel shows
                    // real throughput for the whole tunnel lifetime (not a zero
                    // row until it closes). Touch at least twice per flush window.
                    //
                    // S-tunnel-040 (finding hub-tunnel-073): the same guard idiom
                    // as the flush arm above. Verified throw-free today, so this
                    // is the latent class, not a live defect — but an unguarded
                    // timer body on a count=1 worker is one future throw vector
                    // away from killing the relay worker, and the asymmetry with
                    // its flush sibling was the inconsistency the finding names.
                    $touchInterval = max(1, intdiv($flushInterval, 2));
                    Timer::add($touchInterval, static function () use ($touchTunnelManager, $collector, $logger): void {
                        try {
                            $maxBufferSize = 0;
                            foreach ($touchTunnelManager->allTunnels() as $tunnel) {
                                if (!$tunnel instanceof Tunnel) {
                                    continue;
                                }
                                $ws = $tunnel->serverWs;
                                $collector->touchConnection($tunnel->tunnelId, $ws->bytesRead, $ws->bytesWritten);
                                $bufSize = $tunnel->getDecodeBufferSize();
                                if ($bufSize > $maxBufferSize) {
                                    $maxBufferSize = $bufSize;
                                }
                            }
                            // Record the maximum decode buffer size across all tunnels.
                            $collector->setRelayDecodeBufferSize($maxBufferSize);
                        } catch (Throwable $e) {
                            // Log-only: the gauge is observability, and a missed
                            // touch window costs a stale panel row, never a worker.
                            $logger->warning('Metrics: relay touch tick failed', ['error' => $e->getMessage()]);
                        }
                    });
                }
            }
        } catch (Throwable $e) {
            $logger->error('Metrics: relay worker timer init failed', [
                'error' => $e->getMessage(),
            ]);
        }

        // HB-4.6e: resolve this worker's relay-connect limiter into a field so
        // the WS-upgrade hook (onWebSocketConnect) can throttle inbound server
        // connects by remote IP. Resolved HERE (onWorkerStart, coroutine context)
        // rather than in the constructor. The limiter is a pure in-memory object
        // (no I/O), so onWebSocketConnect also lazily resolves it if this priming
        // was skipped. Guarded so a resolution failure never breaks the worker.
        $this->relayConnectLimiter = $this->resolveRelayConnectLimiter();

        // HB-2.6 (data-locality split): the DB-only reapers (stale-session reap,
        // server offline reaper, heartbeat/token prune, federation-session
        // reaper) run on the dedicated maintenance worker so their DB latency no
        // longer adds jitter to tunnel frame processing here. But the IN-MEMORY
        // reapers — the idle/half-open tunnel reaper (HB-0.1), the tunnel
        // keepalive heartbeat pinger, and the flush of the in-memory
        // byte/last-frame accumulators — scan the live TunnelManager registry +
        // accumulators that exist ONLY in THIS relay-worker process, so they must
        // be armed here (the maintenance fork's registry is empty). Armed once
        // (relay worker is count=1) from within the running loop (cid>=0).
        try {
            HubServicesProvider::startInMemoryReapers($this->container);
        } catch (Throwable $e) {
            $logger->error('Relay: failed to start in-memory reapers', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Close orphaned `relay_sessions` against the live tunnel registry.
     *
     * Resolves {@see RelaySessionManager} from the container and asks it to
     * close every open session whose `server_id` is not currently backed by a
     * live tunnel in `$tunnelManager`. Best-effort: any failure is logged and
     * swallowed so a reconciliation hiccup never blocks worker start. Separated
     * from {@see onWorkerStart()} so it is unit-testable without the channel
     * broker.
     *
     * @param TunnelManager  $tunnelManager The live tunnel registry.
     * @param StructuredLogger $logger       Relay logger.
     *
     * @return void
     *
     * @since 0.11.0
     */
    public function reconcileOrphanedSessions(TunnelManager $tunnelManager, StructuredLogger $logger): void
    {
        try {
            /** @var mixed $sessionManager */
            $sessionManager = $this->container->get(RelaySessionManager::class);
            if (!$sessionManager instanceof RelaySessionManager) {
                $logger->error('Relay: could not resolve session manager for startup reconciliation');
                return;
            }

            $liveServerIds = [];
            foreach ($tunnelManager->allTunnels() as $serverId => $_tunnel) {
                $liveServerIds[] = $serverId;
            }

            $sessionManager->closeOrphanedSessions($liveServerIds, 'reconciled_on_start');
        } catch (Throwable $e) {
            $logger->error('Relay: startup session reconciliation failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle the WebSocket upgrade for an inbound server tunnel connection.
     *
     * Fired by the Workerman WebSocket protocol once the HTTP `Upgrade`
     * handshake completes. The server_id is not yet known here — it is carried
     * in the first deframed message (the JSON HELLO) handled by {@see onMessage()}.
     *
     * @param TcpConnection    $connection New server connection being upgraded.
     * @param WorkermanRequest $request    The WS upgrade HTTP request.
     *
     * @return void
     */
    public function onWebSocketConnect(TcpConnection $connection, WorkermanRequest $request): void
    {
        // HOST-3 H3-3: the upgrade arrived — the handshake deadline has done
        // its job. Cancel FIRST, before any limiter/refuse branch, so a
        // rate-limited connection (closed below) can never have its deadline
        // fire against a reused object id later.
        InboundHandshakeGuard::cancel($connection);

        // S-tunnel-044 (hub-tunnel-034): PRE-AUTH Origin gate, ahead of the
        // rate limiter and any HELLO/token state — a browser presenting a
        // present-but-unlisted (or malformed) Origin is refused with a raw
        // HTTP 403 before the `101` is ever sent, so the socket never becomes
        // a WebSocket and no session state is touched for it (see
        // {@see RelayOriginGate} for the full law and the vendor mechanics).
        // An ABSENT Origin — every native relay client — passes untouched.
        if (!$this->originGate->allowsUpgradeOrigin(self::upgradeHeader($request, 'origin'))) {
            $refusalOrigin = self::upgradeHeader($request, 'origin') ?? '';
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'Relay: server WS upgrade refused, Origin not allowlisted',
                ['origin' => $refusalOrigin],
            );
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
                LoggerFactory::get(LogChannels::RELAY)->error(
                    'Relay: server Origin refusal close failed — contained',
                    ['origin' => $refusalOrigin, 'error' => $e->getMessage()],
                );
            }

            return;
        }

        // HB-4.6e: throttle inbound server relay-connects by remote IP BEFORE any
        // HELLO processing, closing the H-H1 tunnel-displacement DoS surface (a
        // flood of connects on :8802). The server_id is not yet known here (it
        // arrives in the first deframed HELLO), so we key on the client address.
        // phlix-hub-tunnel-040: resolve that address through TrustedProxyResolver
        // exactly like the :8803/:8804/:8805 upgrade hooks. :8802 is the DIRECT
        // listener per the pairing law, so with the shipped loopback-only default
        // trust set a real remote server peer is untrusted and the resolver
        // returns the raw peer verbatim — unchanged behavior, pinned. The delta
        // only appears when an operator deliberately fronts the port and names
        // that front in TRUSTED_PROXIES: the bucket then keys the resolved
        // client (right-to-left XFF walk, forged leftmost hops ignored) instead
        // of collapsing every server behind the front into one 10/60s bucket.
        $limiter = $this->relayConnectLimiter ??= $this->resolveRelayConnectLimiter();
        if ($limiter !== null) {
            $this->trustedProxyResolver ??= new TrustedProxyResolver();
            $ip = $this->trustedProxyResolver->resolve(
                $connection->getRemoteIp(),
                self::upgradeHeader($request, 'x-forwarded-for'),
                self::upgradeHeader($request, 'x-real-ip'),
            );
            $state = $limiter->hit('relay_connect:' . $ip);
            if ($state->limited) {
                LoggerFactory::get(LogChannels::RELAY)->warning(
                    'Relay: server relay-connect rate-limited',
                    ['remote_ip' => $ip, 'reset_at' => $state->resetAt],
                );
                // WS≠HTTP: there is no HTTP 429 envelope after the upgrade hook —
                // reject with a real WS close frame carrying code 1013 (try again
                // later) so the peer observes the code (L-4). The 429 mapping
                // (HB-4.6g) is HTTP-only.
                WebSocketCloseFrame::reject($connection, self::CLOSE_TRY_AGAIN_LATER);
                return;
            }
        }

        // S-tunnel-043 (hub-tunnel-033): per-listener max-connections cap.
        // Checked AFTER the origin gate and rate-limiter refusals above and
        // BEFORE any state mutation and the first-message deadline arm below:
        // a socket refused here never enters $liveSockets, never registers
        // with the in-flight byte budget, and never gains a deadline — the
        // same law the rate-limited branch states. Workerman must
        // accept-then-close, so the refusal is a real WS close frame with
        // 1013 (try again later): the N+1-th peer OBSERVES the code and is
        // NOT counted as active. LOUD by seat law — names the listener and
        // the cap.
        if (count(self::$liveSockets) >= $this->maxConnections) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'Relay: server WS upgrade refused at max-connections cap',
                [
                    'listener' => 'relay-ws :' . $this->port,
                    'max_connections' => $this->maxConnections,
                    'live' => count(self::$liveSockets),
                    'remote_addr' => $connection->getRemoteAddress() ?: 'unknown',
                ],
            );
            WebSocketCloseFrame::reject($connection, self::CLOSE_TRY_AGAIN_LATER);

            return;
        }

        // S-tunnel-043: aggregate in-flight byte admission. A new connect
        // arriving while the process-wide unflushed-send total is over
        // budget is refused (admitting it would only grow the very queue the
        // hub is over budget on) AND the worst offender is shed to relieve
        // the pressure — see {@see InFlightByteBudget} for the shedding law.
        // register() runs only after BOTH gates pass.
        if (InFlightByteBudget::overBudget()) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'Relay: server WS upgrade refused, aggregate in-flight byte budget exceeded',
                [
                    'listener' => 'relay-ws :' . $this->port,
                    'in_flight_bytes' => InFlightByteBudget::inFlightBytes(),
                    'budget_bytes' => InFlightByteBudget::budgetBytes(),
                    'remote_addr' => $connection->getRemoteAddress() ?: 'unknown',
                ],
            );
            InFlightByteBudget::shedIfOverBudget('relay-ws :' . $this->port);
            WebSocketCloseFrame::reject($connection, self::CLOSE_TRY_AGAIN_LATER);

            return;
        }

        self::$liveSockets[spl_object_id($connection)] = $connection;
        InFlightByteBudget::register($connection);

        // phlix-hub-tunnel-011: the upgrade ending the pre-101 window must not
        // leave the socket unguarded — an upgraded-then-silent connection used
        // to hold a hub-wide conn slot forever (IdleReaper scans tunnels, the
        // limiter above caps rate not count, no vendor ping/pong). Re-arm the
        // same one-shot machinery for the first-message window; onMessage
        // cancels it whatever the first payload is, onClose keeps the belt.
        // Arms AFTER the refuse branches above: a rate-limited connection is
        // already on its closing path and must not gain a second deadline.
        // Shared knob: timeout 0 disables both windows (documented off-switch).
        InboundHandshakeGuard::armFirstMessageDeadline(
            $connection,
            $this->handshakeTimeoutSeconds,
            'relay-ws :' . $this->port,
        );
    }

    /**
     * Resolve the relay-connect rate limiter (`rate_limiter.relay_connect`) from
     * the container.
     *
     * Best-effort: returns null (unlimited connect hook) if the limiter is not
     * registered or cannot be resolved, so a container hiccup never breaks the
     * relay worker's connect path.
     *
     * @return RateLimiterInterface|null The relay-connect limiter, or null.
     */
    private function resolveRelayConnectLimiter(): ?RateLimiterInterface
    {
        try {
            /** @var mixed $limiter */
            $limiter = $this->container->get(RateLimitProfiles::RELAY_CONNECT);
        } catch (Throwable $e) {
            // Fail-open is deliberate (cost cap, not authz) but must not be
            // silent (finding hub-once-010): announce the outage once, then
            // stay quiet for the worker's life.
            if (!$this->limiterFailureAnnounced) {
                $this->limiterFailureAnnounced = true;
                LoggerFactory::get(LogChannels::RELAY)->warning(
                    'Relay connect rate limiter unresolvable — failing OPEN (unlimited connect hook)',
                    ['profile' => RateLimitProfiles::RELAY_CONNECT, 'error' => $e->getMessage()],
                );
            }

            return null;
        }

        return $limiter instanceof RateLimiterInterface ? $limiter : null;
    }

    /**
     * Read a single header value from the parsed WS upgrade request as a string,
     * or null when absent/non-scalar. {@see WorkermanRequest::header()} returns
     * `mixed`, so we coerce defensively for the {@see TrustedProxyResolver}
     * (phlix-hub-tunnel-040) — same helper shape as the sibling workers.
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
     * Handle a deframed message from a server connection.
     *
     * The Websocket protocol has already performed the upgrade handshake and
     * deframing, so $data is a single complete WebSocket message payload. The
     * first such payload is the JSON HELLO (text frame) carrying the server_id;
     * subsequent payloads are binary relay frames delegated to the Tunnel
     * (which buffers + decodes them via its own FrameDecoder).
     *
     * @param TcpConnection $connection Server connection.
     * @param string        $data       Deframed WebSocket message payload.
     *
     * @return void
     */
    public function onMessage(TcpConnection $connection, string $data): void
    {
        $connId = spl_object_id($connection);

        // S-tunnel-043: budget shed sample. Sampling every inbound frame is
        // O(registered connections), and the registry is bounded by the four
        // listener caps, so the check is cheap; the close only fires when the
        // aggregate is over budget. The sender may itself be the shed victim
        // — reject() puts it on its closing path and its onClose releases the
        // maps; this frame is already paid for, so it is still processed.
        InFlightByteBudget::shedIfOverBudget('relay-ws :' . $this->port);

        // First message — expect JSON HELLO
        if (!isset(self::$connTunnels[$connId])) {
            // phlix-hub-tunnel-011: the first-message deadline has done its
            // job the moment any frame arrives (a malformed HELLO is refused
            // by handleHello and must not be punished by a second close).
            // Identity-gated + idempotent: no-op for connections that never
            // armed (guard disabled, or pre-upgrade-era callers).
            InboundHandshakeGuard::cancel($connection);

            $this->handleHello($connection, $data);
            return;
        }

        // Subsequent messages — delegate to tunnel.
        // HUB-S31 (HUB-56) caller-side barrier, mirroring the S312 law on
        // :8805: this :8802 worker is count=1, so a Throwable escaping a
        // Workerman callback takes Worker::stopAll(250) through the sole
        // process and drops every live tunnel. Contain per dispatch: one
        // error line, drop the poisoned socket (onClose does the map cleanup).
        try {
            self::$connTunnels[$connId]->onServerMessage($data);
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay worker: dispatch threw; kept alive',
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
     * Handle the HELLO handshake from a server.
     *
     * @param TcpConnection $connection Server connection.
     * @param string         $data       JSON HELLO payload.
     *
     * @return void
     */
    private function handleHello(TcpConnection $connection, string $data): void
    {
        $connId = spl_object_id($connection);

        try {
            /** @var mixed $hello */
            $hello = Json::decodeInbound($data, 2);
        } catch (Throwable $e) {
            // The seam rethrows ONLY the depth-exceeded class (malformed is its
            // documented null arm below), so this parser_error now names the
            // structural failure specifically.
            $this->rejectHelloBeforeTunnel($connection, 'invalid_hello', 'json_decode_failed', $e->getMessage());
            return;
        }

        if ($hello === null) {
            // Malformed bytes: same wire close reason and same shape-failure
            // class as the historical throw arm; the seam carries no parser
            // message for this class, so the log line loses only that field.
            $this->rejectHelloBeforeTunnel($connection, 'invalid_hello', 'json_decode_failed');
            return;
        }

        if (!is_array($hello)) {
            $this->rejectHelloBeforeTunnel($connection, 'invalid_hello', 'hello_json_not_an_object');
            return;
        }

        $serverId = $hello['server_id'] ?? null;
        if (!is_string($serverId) || $serverId === '') {
            $this->rejectHelloBeforeTunnel($connection, 'missing_server_id', 'server_id_absent_or_empty');
            return;
        }

        // Resolve TunnelManager from container and create tunnel
        try {
            $tunnelManager = $this->container->get(TunnelManagerInterface::class);
            if (!$tunnelManager instanceof TunnelManagerInterface) {
                $connection->close('internal_error');
                return;
            }

            $tunnel = $tunnelManager->acceptServer($serverId, $connection);
            self::$connTunnels[$connId] = $tunnel;

            // Let the tunnel process the HELLO. This validates the enrollment JWT
            // and, on success, transitions the tunnel to ACTIVE. On failure
            // Tunnel::handleHelloFrame calls close('unauthorized') and RETURNS —
            // it does NOT throw — so we MUST inspect the resulting state rather
            // than rely on an exception that never comes (the HB-2.2 defect).
            $tunnel->onServerMessage($data);

            if ($tunnel->status !== Tunnel::STATUS_ACTIVE) {
                // HELLO rejected (invalid/absent JWT, malformed payload). Any live
                // incumbent for this server_id stays routable and is NEVER evicted
                // by an unvalidated HELLO — this is the core of the HB-2.2 DoS fix.
                // Displacement is gated on validation, not on HELLO arrival.
                $tunnelManager->abortPendingConnection($serverId, $tunnel);
                return;
            }

            // JWT validated successfully — the new tunnel is now ACTIVE. Promote
            // it into the routing map and drain/displace any incumbent (HB-2.2).
            $tunnelManager->finalizeServerConnection($serverId);

            // S4 metrics: register the tunnel as a live connection. Its byte
            // counts are pushed by the periodic touch timer (see onWorkerStart)
            // and a final touch on close.
            $this->metrics?->openConnection(
                $tunnel->tunnelId,
                'websocket',
                null,
                $connection->getRemoteIp(),
                $tunnel->relaySessionId,
                null,
            );
        } catch (Throwable $e) {
            // HUB-OBS-002: this catch swallowed the Throwable in total silence.
            // A container miss above, or the wiring/DB InvalidArgumentException
            // that Tunnel::handleHelloFrame() deliberately rethrows, closed the
            // socket and vanished from the relay channel — while every boundary
            // reject just above logs its reason. LOG-ONLY: the close reason on
            // the wire is unchanged.
            //
            // REDACTION LAW (see {@see rejectHelloBeforeTunnel()}): `remote_ip`
            // is the only correlator here. $serverId and everything else decoded
            // from this HELLO are payload-derived and stay out of the context —
            // the payload carries the server's durable enrollment JWT.
            $closeReason = 'internal_error';

            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay: server HELLO handler threw; closing connection',
                [
                    'reason'    => $closeReason,
                    'remote_ip' => $connection->getRemoteIp(),
                    'error'     => $e->getMessage(),
                    'class'     => get_class($e),
                ],
            );

            $connection->close($closeReason);
        }
    }

    /**
     * Reject a HELLO that fails the wire-shape boundary, before any tunnel exists.
     *
     * F-4 (live-host observability review .reviews/2026-11-05/HOST-2.md): the
     * boundary rejects in {@see handleHello()} used to close the connection in
     * total silence while the Tunnel-side HELLO rejects ({@see
     * Tunnel::handleHelloFrame()}) logged theirs — an operator chasing a
     * misbehaving client saw nothing in the relay channel. These three paths now
     * warn with the reject reason and the shape-failure class, mirroring the
     * tunnel reject idiom. LOG-ONLY: the close reason on the wire is unchanged.
     *
     * REDACTION LAW: never add the raw payload or any value extracted from it to
     * the context. A HELLO carries the server's durable enrollment JWT (a bearer
     * credential); the shape-failure class and the parser message — which never
     * echoes payload bytes — are the entire observation. `remote_ip` is the only
     * correlator because server_id/tunnel_id do not exist yet: the payload
     * failed to parse far enough to trust them.
     *
     * @param TcpConnection $connection  The offending server connection.
     * @param string        $reason      Close reason sent on the wire (unchanged behavior).
     * @param string        $shapeFailure Machine class of the boundary failure.
     * @param string|null   $parserError json_decode error message, when one exists.
     *
     * @return void
     */
    private function rejectHelloBeforeTunnel(
        TcpConnection $connection,
        string $reason,
        string $shapeFailure,
        ?string $parserError = null,
    ): void {
        /** @var array<string, mixed> $context */
        $context = [
            'reason' => $reason,
            'shape_failure' => $shapeFailure,
            'remote_ip' => $connection->getRemoteIp(),
        ];
        if ($parserError !== null) {
            $context['parser_error'] = $parserError;
        }

        LoggerFactory::get(LogChannels::RELAY)->warning(
            'Relay: server HELLO rejected before tunnel creation',
            $context,
        );

        $connection->close($reason);
    }

    /**
     * Handle server connection close.
     *
     * @param TcpConnection $connection Server connection.
     *
     * @return void
     */
    public function onClose(TcpConnection $connection): void
    {
        // HOST-3 H3-3: a socket that died (or was rejected) before upgrading
        // must not leave its deadline armed — cancel is idempotent and keeps
        // the guard's map bounded to live pre-upgrade connections.
        InboundHandshakeGuard::cancel($connection);

        $connId = spl_object_id($connection);

        // S-tunnel-043: give the cap slot back BEFORE the no-tunnel branch
        // below — an admitted socket that never sent a HELLO still holds one,
        // and this is the only path that runs for it. Both releases are
        // idempotent (refused sockets were never registered).
        unset(self::$liveSockets[$connId]);
        InFlightByteBudget::unregister($connection);

        if (!isset(self::$connTunnels[$connId])) {
            // F-3 (live-host observability review .reviews/2026-11-05/HOST-2.md):
            // a stalled TLS handshake surfaces HERE and nothing used to be
            // logged. Workerman's ssl transport destroys the connection when a
            // handshake fails or the peer half-closes mid-handshake (vendor
            // TcpConnection::baseRead() -> doSslHandshake()/emitSslHandshakeFailure()
            // -> destroy()), so a peer that sent only a ClientHello and never
            // completed the handshake reaches onClose WITHOUT ever registering
            // a tunnel — the exact CLOSE_WAIT signature seen live on :8802.
            // Operators could not see these accepted connections being dropped;
            // this line names the lifecycle event. The byte counts carry the
            // fingerprint: ClientHello-only peers read ~1.5k and write ~0,
            // instant probes read/write 0. Nothing payload-derived is logged, so
            // no redaction duty attaches. LOG-ONLY: behavior is unchanged — the
            // unregistered connection was and remains simply ignored.
            LoggerFactory::get(LogChannels::RELAY)->info(
                'Relay: server connection closed without a tunnel',
                [
                    'remote_addr' => $connection->getRemoteAddress() ?: 'unknown',
                    'bytes_read' => $connection->bytesRead,
                    'bytes_written' => $connection->bytesWritten,
                ],
            );

            return;
        }

        $tunnel = self::$connTunnels[$connId];

        // S4 metrics: record the FINAL cumulative byte counts. Deliberately
        // NOT closeConnection() — that would drop the registry row before the
        // next flush persists it; the flush service TTL-prunes the now-idle
        // row afterwards (mirrors the server's WS close hook).
        $this->metrics?->touchConnection(
            $tunnel->tunnelId,
            $connection->bytesRead,
            $connection->bytesWritten,
        );

        $tunnel->onServerClose();
        unset(self::$connTunnels[$connId]);

        // H-1: evict the dead tunnel from the manager's routing AND pending
        // maps. Without this the CLOSED tunnel lingers forever — the idle
        // reaper cannot see it (allTunnels() yields ACTIVE-only by design)
        // and nothing else removes it, so the resident relay worker's maps
        // grew unbounded with every disconnect. The identity check means a
        // promoted replacement is never evicted by the old connection's
        // deferred close landing after the swap.
        $this->evictTunnel($tunnel);
    }

    /**
     * Remove a (now dead) tunnel from the TunnelManager maps, by identity.
     *
     * Best-effort: a container hiccup must never break the WS close path, and
     * the periodic {@see IdleReaper::tick()} prune pass is the safety net that
     * catches anything this misses.
     *
     * @param Tunnel $tunnel The tunnel whose connection just closed.
     *
     * @return void
     */
    private function evictTunnel(Tunnel $tunnel): void
    {
        try {
            /** @var mixed $tunnelManager */
            $tunnelManager = $this->container->get(TunnelManagerInterface::class);
            if ($tunnelManager instanceof TunnelManagerInterface) {
                $tunnelManager->removeTunnel($tunnel->serverId, $tunnel);
            }
        } catch (Throwable) {
            // Swallowed by design: eviction is pure in-memory cleanup, and the
            // reaper's prune pass reclaims the entry on the next tick.
        }
    }

    /**
     * Get the count of active server connections.
     *
     * @return int Active connection count.
     */
    public static function getActiveConnectionCount(): int
    {
        return count(self::$connTunnels);
    }

    /**
     * Get the count of upgraded-but-unclosed sockets — the number the
     * max-connections cap compares against (S-tunnel-043). Includes
     * pre-HELLO connections {@see getActiveConnectionCount()} cannot see.
     */
    public static function getLiveConnectionCount(): int
    {
        return count(self::$liveSockets);
    }

    /**
     * Clear the static connection→tunnel map.
     *
     * Intended for test isolation only — the static map is process-global, so
     * tests that assert {@see getActiveConnectionCount()} must reset it between
     * cases. Production never needs this (connections are removed on close).
     *
     * @return void
     */
    public static function reset(): void
    {
        // S-tunnel-043: hand back every cap slot AND its registration in the
        // process-global in-flight byte registry — a test that admitted
        // sockets then reset the worker must not leak them into the next
        // case's budget arithmetic.
        foreach (self::$liveSockets as $connection) {
            InFlightByteBudget::unregister($connection);
        }

        self::$liveSockets = [];
        self::$connTunnels = [];
    }
}
