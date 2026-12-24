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
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\Time\MonotonicClock;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Relay\RelayHttpRequest;
use Phlix\Shared\Relay\RelayHttpRequestCodec;
use Phlix\Shared\Relay\RelayHttpRequestHead;
use Phlix\Shared\Relay\RelayHttpResponseChunk;
use Phlix\Shared\Relay\RelayHttpResponseCodec;
use Phlix\Shared\Relay\RelayHttpResponseHead;
use Throwable;
use Workerman\Timer;

use function base64_decode;
use function explode;
use function filter_var;
use function is_array;
use function is_numeric;
use function is_string;
use function strlen;
use function trim;

/**
 * Relay-ws-worker side of the cross-process HTTP proxy.
 *
 * Lives in the single relay worker process (the one that owns the server
 * tunnels). It subscribes to {@see RelayProxyProtocol::REQUEST_EVENT}; for each
 * proxy request it allocates a per-request id, sends an
 * {@see RelayFrameType::HTTP_REQUEST} frame down the matching tunnel, then
 * reassembles the streamed {@see RelayFrameType::HTTP_RESPONSE} chunks
 * (HEAD → BODY* → END) and publishes the finished response back to the
 * originating HTTP worker on its `reply_event`.
 *
 * @package Phlix\Hub\Relay
 * @since 0.10.0
 */
final class RelayProxyManager
{
    /**
     * First request id. Allocated from a high range so they never clash with
     * the low, monotonically-increasing client channel ids on the same tunnel.
     */
    private const FIRST_REQUEST_ID = 0x80000001;

    /** Wrap-around ceiling for request ids (stays within uint32). */
    private const MAX_REQUEST_ID = 0xFFFFFFFF;

    /**
     * Absolute ceiling (seconds) on how long any in-flight response entry —
     * streaming OR buffered — may remain open, regardless of activity.
     *
     * The per-request timer (inactivity timeout) is now replaced by a single
     * sweep timer that runs periodically and checks ALL pending entries. A
     * steadily-dripping origin (a pathologically slow encode, or a
     * compromised/misbehaving paired server sending one byte every
     * `<timeout>s`) could otherwise keep the entry alive forever and hold the
     * browser connection, this pending entry, and the underlying server-side
     * transfer open indefinitely. This is defense-in-depth: once an entry has
     * been open this long it is terminated even if the inactivity timeout has
     * not yet fired. S-tunnel-11 extended the bound to buffered entries too
     * (finding hub-tunnel-012): a buffered entry's `lastActivityAt` also
     * refreshes on every BODY frame, so before this change a steadily-dripping
     * paired server could hold a buffered entry — and its whole reassembled
     * body — open forever. Deliberately generous (15 minutes — well beyond any
     * real HLS/DASH segment or direct-play transfer) so it never clips a
     * legitimate slow-but-finite transfer; it exists purely to bound the
     * pathological/malicious case. Low risk in today's threat model (the origin
     * is the authenticated owner's own paired server), so a generous bound is
     * appropriate.
     */
    private const MAX_STREAM_DURATION_SECONDS = 900.0;

    /**
     * Interval (seconds) between sweep timer runs.
     *
     * The sweep timer is a single periodic timer that checks ALL pending entries
     * for inactivity timeouts and absolute duration exceeded. This replaces the
     * previous per-request timer approach which created/destroyed timers on every
     * response frame for streaming requests.
     */
    private const SWEEP_INTERVAL_SECONDS = 2.0;

    /**
     * H-3: default ceiling (bytes) for a buffered (stream=false) response body.
     *
     * Buffered reassembly holds the WHOLE body in resident relay-worker memory
     * (`$entry['body'] .= $chunk->body` on every HTTP_RESPONSE BODY chunk).
     * Without a cap, a paired server streaming endless chunks on one request_id
     * grows that string until the worker OOMs. The stream-path ceilings now
     * guard buffered entries as well: {@see self::MAX_STREAM_DURATION_SECONDS}
     * bounds every in-flight entry regardless of activity (S-tunnel-11, finding
     * hub-tunnel-012), and the aggregate pending ceilings below cap the resident
     * TOTAL across concurrent requests — a per-request cap alone multiplies
     * against the relay rate limit. 50 MB comfortably covers legitimate API
     * payloads while bounding the worst case per in-flight request; configurable
     * via the constructor.
     */
    public const DEFAULT_MAX_BUFFERED_RESPONSE_BYTES = 50 * 1024 * 1024;

    /**
     * S-tunnel-11 (finding hub-tunnel-012): default ceiling on the TOTAL number
     * of pending relay-proxy requests admitted by {@see onRequest()}. Beyond it
     * new requests are refused 503 fail-fast at admission. The count=1 relay
     * worker processes every tunnel's frames in one loop; an unbounded pending
     * map degrades all tenants at once. 256 comfortably exceeds realistic
     * concurrent fan-out while bounding worst-case map/sweep work.
     */
    public const DEFAULT_MAX_PENDING_REQUESTS = 256;

    /**
     * S-tunnel-11 (finding hub-tunnel-012): default ceiling on the aggregate
     * buffered-body bytes resident across ALL pending requests. The H-3 cap is
     * per-request only; the rate limiter admits ~600 requests/60s, and
     * 600 x 50 MB of permitted buffering is far more RAM than the worker has —
     * the aggregate gate is what actually bounds resident memory. 100 MB total;
     * every buffered BODY byte counts here and is released on teardown.
     */
    public const DEFAULT_MAX_PENDING_BYTES = 100 * 1024 * 1024;

    /**
     * S-tunnel-11 (finding hub-tunnel-012): default ceiling on concurrent
     * in-flight requests for ONE requesting user, enforced at admission inside
     * the relay worker — regardless of whether a `relay_user_quotas` row exists
     * (the HTTP-worker quota check treats a missing row as unlimited, leaving a
     * single member able to pile up buffered entries unbounded). 64 per user;
     * keyed off the `X-Phlix-Relay-User` header the HTTP worker stamps.
     */
    public const DEFAULT_MAX_PENDING_REQUESTS_PER_USER = 64;

    /**
     * S-tunnel-27 (finding hub-tunnel-043): default ceiling on concurrent
     * in-flight requests from ONE client IP for proxy requests that carry no
     * authenticated requesting user. The per-user ceiling above binds only
     * when the forwarded `X-Phlix-Relay-User` header is non-empty, so an
     * unattributed flood from a single broker host slipped past it and ate
     * into the shared 256/100MiB aggregate caps (fairness impact). This
     * fallback bucket bounds the same 64 per client IP, keyed off the
     * `X-Forwarded-For` header the HTTP worker stamps with the RESOLVED
     * trusted client address (client-supplied copies are stripped first —
     * see ServerProxyController::buildForwardHeaders). It applies ONLY when
     * attribution is absent; an attributed request is bound by the per-user
     * ceiling instead.
     */
    public const DEFAULT_MAX_PENDING_REQUESTS_PER_IP = 64;

    /**
     * @var int Next request id to allocate.
     */
    private int $nextRequestId = self::FIRST_REQUEST_ID;

    /**
     * O(1) lookup map: clientRequestId → relayRequestId.
     *
     * Populated in {@see onRequest()} and cleared symmetrically with the pending
     * entry by EVERY terminal path — END, failBufferedOverflow, failServer,
     * onTimeout, and cancelRequest itself (all funnel through
     * {@see dropEntry()}; finding hub-tunnel-036). No path may drop one map
     * without the other: cancelRequest owns the reverse entry, so its sole
     * caller onCancel() must not unset it first. Enables O(1) cancel lookups
     * instead of the prior O(N) linear scan through $pending.
     *
     * @var array<string, int>
     */
    private array $clientToRelayRequestId = [];

    /**
     * In-flight proxy requests keyed by request id.
     *
     * S-tunnel-11 accounting keys: `user` is the authenticated requesting user
     * extracted from the `X-Phlix-Relay-User` header at admission ('' when
     * absent) and `bytes_counted` is this entry's live contribution to the
     * aggregate buffered-byte counter. S-tunnel-27 (finding hub-tunnel-043)
     * adds `ip`: the client address extracted from the forwarded
     * `X-Forwarded-For` header ('' when absent or unparseable) — only
     * UNATTRIBUTED entries (`user` === '') consume a per-IP bucket; an
     * attributed entry carries `ip` for context but never counts against it.
     * {@see dropEntry()} releases byte, per-user and per-IP accounting on
     * every terminal path. Entries injected directly by tests may lack these
     * keys — teardown treats them as untracked (no counter math, maps still
     * dropped).
     *
     * @todo Cancel-frame gap, deliberately deferred (D3s round 1 Finding 4):
     *       when a streaming entry's browser side is abandoned,
     *       `RelayProxyBridge::stream()` closes its own channel but this entry
     *       stays pending here and frames keep being published (into what is
     *       now a closed channel, dropped at O(1) cost — no leak) until the
     *       origin sends END or an inactivity/absolute-duration ceiling fires.
     *       There is currently no cancel signal to tell the tunnel/paired
     *       server to stop transferring early — only a wasted-bandwidth/CPU
     *       cost, bounded by those same ceilings, not a correctness issue. A
     *       future lightweight `HTTP_CANCEL {requestId}` relay frame (emitted
     *       from the bridge's "browser gone" branch) would let this entry be
     *       torn down immediately instead of waiting out a ceiling. See
     *       `quality_worklog.md` D3s round-1 Finding 4 disposition.
     *
     * @var array<int, array{
     *     reply_event: string,
     *     request_id: string,
     *     server_id: string,
     *     head: RelayHttpResponseHead|null,
     *     body: string,
     *     stream: bool,
     *     stream_started: bool,
     *     first_byte_recorded: bool,
     *     ttfb_ms?: float,
     *     timeout: float,
     *     stream_opened_at: float,
     *     sent_at: float,
     *     lastActivityAt: float,
     *     user: string,
     *     ip: string,
     *     bytes_counted: int
     * }>
     */
    private array $pending = [];

    /**
     * S-tunnel-11: total bytes currently reassembled across ALL buffered pending
     * entries (each BODY append adds, every teardown subtracts the entry's
     * tracked `bytes_counted`). Gate value for {@see self::$maxPendingBytes}.
     */
    private int $pendingBufferedBytes = 0;

    /**
     * S-tunnel-11: in-flight request count keyed by requesting user (admission
     * increments when the entry carries a non-'' `user`, teardown decrements).
     * Gate value for {@see self::$maxPendingRequestsPerUser}.
     *
     * @var array<string, int>
     */
    private array $pendingPerUser = [];

    /**
     * S-tunnel-27 (finding hub-tunnel-043): in-flight request count keyed by
     * client IP, fed ONLY by unattributed admissions (entry `user` === '' and
     * a non-'' entry `ip`); teardown releases under exactly the same
     * condition. Gate value for {@see self::$maxPendingRequestsPerIp}.
     *
     * @var array<string, int>
     */
    private array $pendingPerIp = [];

    /**
     */
    private \Closure $publisher;

    /**
     * @var MetricsCollector|null
     */
    private ?MetricsCollector $metrics;

    /**
     * @param TunnelManagerInterface                              $tunnelManager Tunnel registry (lookup + send).
     * @param StructuredLogger                                    $logger        Relay logger.
     * @param int                                                 $timeoutSeconds Fallback
     *        completion-timer timeout (seconds), used only when a published
     *        request's `timeout` field ({@see asTimeout()}) is absent or
     *        non-positive.
     * @param (callable(string, array<string, mixed>): void)|null $publisher     Channel publisher
     *        (defaults to {@see ChannelClient::publish()}; overridable for tests).
     * @param MetricsCollector|null                               $metrics       Relay metrics collector
     *        (optional; no-op when null).
     * @param int                                                 $maxBufferedResponseBytes
     *        H-3: per-request ceiling for buffered (stream=false) response bodies
     *        in bytes. Beyond it the request fails with 502 and the server is
     *        cancelled. {@see self::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES}.
     * @param int                                                 $maxPendingRequests
     *        S-tunnel-11: aggregate admission ceiling on the TOTAL number of
     *        pending requests; 0 disables the gate.
     *        {@see self::DEFAULT_MAX_PENDING_REQUESTS}.
     * @param int                                                 $maxPendingBytes
     *        S-tunnel-11: aggregate admission ceiling on the total buffered-body
     *        bytes resident across all pending requests (also enforced during
     *        reassembly); 0 disables the gate.
     *        {@see self::DEFAULT_MAX_PENDING_BYTES}.
     * @param int                                                 $maxPendingRequestsPerUser
     *        S-tunnel-11: admission ceiling on concurrent in-flight requests per
     *        authenticated requesting user, enforced in the relay worker with no
     *        database involvement (a missing quota row cannot bypass it); 0
     *        disables the gate. {@see self::DEFAULT_MAX_PENDING_REQUESTS_PER_USER}.
     * @param int                                                 $maxPendingRequestsPerIp
     *        S-tunnel-27: admission ceiling on concurrent in-flight requests per
     *        client IP for UNATTRIBUTED proxy requests (empty
     *        `X-Phlix-Relay-User`), the per-IP fallback for finding
     *        hub-tunnel-043; 0 disables the gate.
     *        {@see self::DEFAULT_MAX_PENDING_REQUESTS_PER_IP}.
     */
    public function __construct(
        private readonly TunnelManagerInterface $tunnelManager,
        private readonly StructuredLogger $logger,
        private readonly int $timeoutSeconds = RelayProxyProtocol::DEFAULT_TIMEOUT_SECONDS,
        ?callable $publisher = null,
        ?MetricsCollector $metrics = null,
        private readonly int $maxBufferedResponseBytes = self::DEFAULT_MAX_BUFFERED_RESPONSE_BYTES,
        private readonly int $maxPendingRequests = self::DEFAULT_MAX_PENDING_REQUESTS,
        private readonly int $maxPendingBytes = self::DEFAULT_MAX_PENDING_BYTES,
        private readonly int $maxPendingRequestsPerUser = self::DEFAULT_MAX_PENDING_REQUESTS_PER_USER,
        private readonly int $maxPendingRequestsPerIp = self::DEFAULT_MAX_PENDING_REQUESTS_PER_IP,
    ) {
        $this->publisher = \Closure::fromCallable($publisher ?? static function (string $event, array $data): void {
            ChannelClient::publish($event, $data);
        });
        $this->metrics = $metrics;

        // Single sweep timer that periodically checks all pending entries for
        // inactivity timeouts and absolute duration exceeded.
        try {
            Timer::add(self::SWEEP_INTERVAL_SECONDS, function (): void {
                $this->sweepStreamTimers();
            }, [], true);
        } catch (Throwable) {
            // Timer unavailable (e.g. outside the event loop / tests) — the
            // sweep will not run. In tests, call sweepStreamTimers() directly.
        }
    }

    /**
     * Handle a proxy request published by an HTTP worker.
     *
     * @param mixed $data The published request payload.
     *
     * @return void
     *
     * @since 0.10.0
     */
    public function onRequest(mixed $data): void
    {
        if (!is_array($data)) {
            return;
        }

        $replyEvent = self::asString($data['reply_event'] ?? null);
        $clientRequestId = self::asString($data['request_id'] ?? null);
        $serverId = self::asString($data['server_id'] ?? null);

        if ($replyEvent === '' || $clientRequestId === '' || $serverId === '') {
            $this->logger->warning('Relay proxy: malformed proxy request payload');
            return;
        }

        // Authoritative request-time liveness cross-check. The in-memory tunnel
        // registry — owned by this relay worker — is the source of truth for
        // proxy admission, NOT the `relay_active` DB flag the HTTP worker saw
        // (which can be stale after a crash/restart). If there is no live,
        // active tunnel for this server we fail fast with 503 here rather than
        // letting the request hang and time out into a 504 downstream. The
        // distinct `server.no_tunnel` code marks this as the registry verdict.
        $tunnel = $this->tunnelManager->getTunnelForServer($serverId);
        if ($tunnel === null || $tunnel->getStatus() !== Tunnel::STATUS_ACTIVE) {
            // Registry verdict: no live tunnel. Count this 503 the same way the
            // tunnel-dropped path (failServer) does, so the `server.no_tunnel`
            // fail-fast is not invisible to the relay-error metrics.
            $this->metrics?->recordRelayError(503);
            $this->reply(
                $replyEvent,
                $clientRequestId,
                503,
                [],
                Response::errorBody('server.no_tunnel', 'No live relay tunnel for this server.'),
            );
            return;
        }

        $headers = self::stringMap($data['headers'] ?? null);

        // S-tunnel-11 (finding hub-tunnel-012): aggregate admission ceilings.
        // The per-request H-3 cap alone multiplies against the relay rate limit
        // into unbounded resident memory on the count=1 relay worker, and the
        // HTTP-worker per-user stream quota only binds when a relay_user_quotas
        // row exists. These gates run BEFORE any pending entry is created, so a
        // refusal leaves the maps and the aggregate counters untouched.
        $user = self::requestingUser($headers);
        $ip = self::clientIp($headers);
        if ($this->maxPendingRequests > 0 && count($this->pending) >= $this->maxPendingRequests) {
            $this->refuseAdmission($replyEvent, $clientRequestId, 'pending request count cap reached', [
                'server_id' => $serverId,
                'pending_count' => count($this->pending),
                'limit' => $this->maxPendingRequests,
            ]);
            return;
        }
        if ($this->maxPendingBytes > 0 && $this->pendingBufferedBytes >= $this->maxPendingBytes) {
            $this->refuseAdmission($replyEvent, $clientRequestId, 'aggregate buffered-bytes cap reached', [
                'server_id' => $serverId,
                'pending_bytes' => $this->pendingBufferedBytes,
                'limit_bytes' => $this->maxPendingBytes,
            ]);
            return;
        }
        if (
            $user !== ''
            && $this->maxPendingRequestsPerUser > 0
            && ($this->pendingPerUser[$user] ?? 0) >= $this->maxPendingRequestsPerUser
        ) {
            $this->refuseAdmission($replyEvent, $clientRequestId, 'per-user in-flight cap reached', [
                'server_id' => $serverId,
                'active_for_user' => $this->pendingPerUser[$user] ?? 0,
                'limit' => $this->maxPendingRequestsPerUser,
            ]);
            return;
        }
        // S-tunnel-27 (finding hub-tunnel-043): per-client-IP fallback. An
        // unattributed request ($user === '') skipped the per-user ceiling
        // entirely, so one broker host could flood the shared aggregate caps
        // while every attributed tenant stayed bounded. The same 64-request
        // bound now applies per resolved client IP whenever attribution is
        // absent; an attributed request is bound by the per-user ceiling
        // instead and never touches the IP buckets. No IP to key off (header
        // absent/unparseable) → the aggregate ceilings keep bounding it.
        if (
            $user === ''
            && $ip !== ''
            && $this->maxPendingRequestsPerIp > 0
            && ($this->pendingPerIp[$ip] ?? 0) >= $this->maxPendingRequestsPerIp
        ) {
            $this->refuseAdmission($replyEvent, $clientRequestId, 'per-client-IP in-flight cap reached', [
                'server_id' => $serverId,
                'active_for_ip' => $this->pendingPerIp[$ip] ?? 0,
                'limit' => $this->maxPendingRequestsPerIp,
            ]);
            return;
        }

        $bodyB64 = self::asString($data['body_b64'] ?? null);
        $decoded = $bodyB64 === '' ? '' : base64_decode($bodyB64, true);
        $body = is_string($decoded) ? $decoded : '';

        $envelope = new RelayHttpRequest(
            self::asString($data['method'] ?? null, 'GET'),
            self::asString($data['path'] ?? null, '/'),
            self::asString($data['query'] ?? null, ''),
            $headers,
            $body,
        );

        try {
            $json = $envelope->toJson();
        } catch (Throwable $e) {
            $this->reply(
                $replyEvent,
                $clientRequestId,
                500,
                [],
                Response::errorBody('relay.encode_error', $e->getMessage()),
            );
            return;
        }

        $requestId = $this->allocateRequestId();
        // Per-request completion ceiling forwarded by the HTTP worker so the
        // sweep timer matches the browser-facing wait (playback-read segments
        // carry the wider streaming timeout). Absent/invalid → the injected default.
        $timeout = $this->asTimeout($data['timeout'] ?? null);
        // Streaming requests forward the response as phased frames (head/body/
        // end) instead of one reassembled blob, so the hub never buffers the
        // whole body. Absent/false → the historical buffered behaviour.
        $stream = ($data['stream'] ?? null) === true;

        $now = MonotonicClock::now();
        $this->pending[$requestId] = [
            'reply_event' => $replyEvent,
            'request_id' => $clientRequestId,
            'server_id' => $serverId,
            'head' => null,
            'body' => '',
            'stream' => $stream,
            'stream_started' => false,
            'first_byte_recorded' => false,
            'timeout' => $timeout,
            'stream_opened_at' => $now,
            'sent_at' => $now,
            // Inactivity clock: seeded to the send time and refreshed on every
            // response frame in onResponseFrame(). The sweep measures idleness
            // from THIS field (not the fixed `sent_at`), so an actively-streaming
            // entry is only terminated once it has been genuinely IDLE for
            // `timeout` seconds — never `timeout` seconds after it STARTED.
            'lastActivityAt' => $now,
            // S-tunnel-11 accounting: the authenticated requesting user as
            // stamped by the HTTP worker ('' when absent — the per-user ceiling
            // then does not bind, but the S-tunnel-27 per-client-IP fallback
            // may, and the aggregate ceilings still do), and this
            // entry's live contribution to the aggregate buffered-byte counter
            // (kept in lockstep with the BODY-append path in onResponseFrame()).
            // `ip` is the S-tunnel-27 per-IP bucket key ('' when unresolvable).
            'user' => $user,
            'ip' => $ip,
            'bytes_counted' => 0,
        ];
        $this->clientToRelayRequestId[$clientRequestId] = $requestId;
        if ($user !== '') {
            $this->pendingPerUser[$user] = ($this->pendingPerUser[$user] ?? 0) + 1;
        } elseif ($ip !== '') {
            // S-tunnel-27: unattributed admissions consume their client-IP bucket.
            $this->pendingPerIp[$ip] = ($this->pendingPerIp[$ip] ?? 0) + 1;
        }
        $this->metrics?->setRelayPendingRequests(count($this->pending));

        // Use chunked sending when the body is large enough that the
        // base64-encoded JSON would exceed the 65535-byte frame limit.
        // For empty bodies or small encoded sizes, send as a single frame
        // for backwards compatibility.
        if ($body === '' || strlen($json) <= 65535) {
            $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, $requestId, $json));
        } else {
            // Chunked path: HEAD + BODY chunks + END
            $head = new RelayHttpRequestHead(
                $envelope->method,
                $envelope->path,
                $envelope->query,
                $headers,
            );
            $head = $head->withBodySize(strlen($body));

            $tunnel->sendToServer(new RelayFrame(
                RelayFrameType::HTTP_REQUEST,
                $requestId,
                RelayHttpRequestCodec::encodeHead($head),
            ));

            foreach (RelayHttpRequestCodec::chunkBodyIterator($body) as $bodyChunk) {
                $tunnel->sendToServer(new RelayFrame(
                    RelayFrameType::HTTP_REQUEST,
                    $requestId,
                    $bodyChunk,
                ));
            }

            $tunnel->sendToServer(new RelayFrame(
                RelayFrameType::HTTP_REQUEST,
                $requestId,
                RelayHttpRequestCodec::encodeEnd(),
            ));
        }

        $this->logger->info('Relay proxy: forwarded request to server', [
            'server_id' => $serverId,
            'request_id' => $requestId,
            'method' => $envelope->method,
            'path' => $envelope->path,
        ]);
    }

    /**
     * S-tunnel-11: refuse a proxy request at admission (finding hub-tunnel-012).
     *
     * Publishes the byte-shaped 503 error reply the client's proxy call is
     * waiting on and counts it in the relay error metrics. No pending entry or
     * aggregate counter is created or touched — this runs before admission
     * bookkeeping. `provider_unavailable` is an already-registered contracts
     * error code (no new codes minted; wire law), matching the degraded-boot 503
     * shape the same HTTP route family already returns.
     *
     * @param array<string, int|string> $context Bounded log context (never
     *        user-identifying beyond the key already logged by callers).
     */
    private function refuseAdmission(string $replyEvent, string $clientRequestId, string $reason, array $context): void
    {
        $this->metrics?->recordRelayError(503);
        $this->reply(
            $replyEvent,
            $clientRequestId,
            503,
            [],
            Response::errorBody(
                'provider_unavailable',
                'The relay proxy is at its pending-capacity limit. Retry shortly.',
            ),
        );
        $this->logger->warning('Relay proxy: request refused at admission — ' . $reason, $context);
    }

    /**
     * S-tunnel-11: drop a pending entry and BOTH of its map registrations, in
     * lockstep, on every terminal path (END, failBufferedOverflow, failServer,
     * onTimeout, cancelRequest) — the symmetry invariant from finding
     * hub-tunnel-036. No caller may unset one map without the other.
     *
     * Also releases the entry's S-tunnel-11 aggregate accounting. Entries
     * injected directly into $pending (legacy test fixtures) may lack the
     * tracking keys; they are treated as never-counted (null-safe defaults) so
     * the counters cannot drift negative, and the maps are still dropped.
     *
     * @param array<string, mixed> $entry The live pending entry (legacy shapes may omit the tracking keys).
     */
    private function dropEntry(int $requestId, array $entry): void
    {
        $clientRequestId = isset($entry['request_id']) && is_string($entry['request_id'])
            ? $entry['request_id']
            : '';
        $trackedBytes = isset($entry['bytes_counted']) && is_int($entry['bytes_counted'])
            ? $entry['bytes_counted']
            : 0;
        $user = isset($entry['user']) && is_string($entry['user']) ? $entry['user'] : '';
        $ip = isset($entry['ip']) && is_string($entry['ip']) ? $entry['ip'] : '';

        unset($this->pending[$requestId], $this->clientToRelayRequestId[$clientRequestId]);
        $this->pendingBufferedBytes = max(0, $this->pendingBufferedBytes - $trackedBytes);
        if ($user !== '') {
            $remaining = ($this->pendingPerUser[$user] ?? 0) - 1;
            if ($remaining > 0) {
                $this->pendingPerUser[$user] = $remaining;
            } else {
                unset($this->pendingPerUser[$user]);
            }
        } elseif ($ip !== '') {
            // S-tunnel-27: mirror of the unattributed admission increment.
            $remaining = ($this->pendingPerIp[$ip] ?? 0) - 1;
            if ($remaining > 0) {
                $this->pendingPerIp[$ip] = $remaining;
            } else {
                unset($this->pendingPerIp[$ip]);
            }
        }
        $this->metrics?->setRelayPendingRequests(count($this->pending));
    }

    /**
     * S-tunnel-11: extract the authenticated requesting user from a proxy
     * request's forwarded headers — the `X-Phlix-Relay-User` value the HTTP
     * worker stamps AFTER stripping client-supplied copies. Case-insensitive key
     * scan (header casing is not guaranteed across hops); '' when absent, in
     * which case the per-user ceiling simply does not bind — the S-tunnel-27
     * per-client-IP fallback ({@see self::clientIp()}) may then bind instead.
     *
     * @param array<string, string> $headers
     */
    private static function requestingUser(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'X-Phlix-Relay-User') === 0 && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * S-tunnel-27 (finding hub-tunnel-043): extract the client IP a proxy
     * request is attributed to from its forwarded headers — the
     * `X-Forwarded-For` value the HTTP worker stamps with the RESOLVED trusted
     * client address AFTER stripping client-supplied copies
     * (ServerProxyController::buildForwardHeaders), so this key cannot be
     * spoofed by the requester. Case-insensitive key scan (header casing is
     * not guaranteed across hops). A comma chain takes its LEFT-MOST entry —
     * the original client. '' when the header is absent or its left-most
     * entry is not a valid IP, in which case the per-IP ceiling simply does
     * not bind (the aggregate ceilings still do).
     *
     * @param array<string, string> $headers
     */
    private static function clientIp(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'X-Forwarded-For') !== 0 || $value === '') {
                continue;
            }

            $first = trim(explode(',', $value)[0]);

            return filter_var($first, FILTER_VALIDATE_IP) !== false ? $first : '';
        }

        return '';
    }

    /**
     * Handle an HTTP_RESPONSE frame arriving from a server tunnel.
     *
     * SECURITY (C-1 hub__secnet): the frame is bound to its source tunnel.
     * Relay request ids allocate from one deterministic per-process counter
     * shared by ALL tunnels, so the `seq` of another tenant's in-flight
     * request is addressable by any paired server. `$sourceServerId` is the
     * AUTHENTICATED server id of the tunnel the frame actually arrived on
     * (threaded in by {@see Tunnel::onHttpResponse()} from its own verified
     * HELLO identity); it must equal the pending entry's `server_id` — the
     * tunnel this hub sent the matching HTTP_REQUEST down — or the frame is
     * foreign and is dropped unapplied. This is the same cross-server check
     * {@see onCancel()} already performs on the cancel path; without it a
     * malicious paired server could forge HEAD/BODY/END phases into another
     * tenant's proxied response stream.
     *
     * @param RelayFrame $frame          The HTTP_RESPONSE frame (request id in seq).
     * @param string     $sourceServerId Authenticated server id of the tunnel the frame arrived on.
     *
     * @return void
     *
     * @since 0.10.0
     */
    public function onResponseFrame(RelayFrame $frame, string $sourceServerId): void
    {
        $requestId = $frame->channelId();
        $entry = $this->pending[$requestId] ?? null;
        if ($entry === null) {
            $this->logger->warning('Relay proxy: HTTP_RESPONSE for unknown/closed request, dropping', [
                'request_id' => $requestId,
            ]);
            $this->metrics?->recordRelayReplyDrop();
            return;
        }

        // Foreign-tunnel guard BEFORE any state touch: a frame arriving on a
        // tunnel that does not own the pending entry must not refresh the
        // inactivity clock, apply body bytes, or publish any phase into the
        // victim's browser stream.
        if ($entry['server_id'] !== $sourceServerId) {
            $this->logger->warning('Relay proxy: HTTP_RESPONSE arrived on foreign tunnel, dropping', [
                'request_id' => $requestId,
                'tunnel_server_id' => $sourceServerId,
                'owner_server_id' => $entry['server_id'],
            ]);
            $this->metrics?->recordRelayReplyDrop();
            return;
        }

        try {
            $chunk = RelayHttpResponseCodec::decode($frame->payload);
        } catch (Throwable $e) {
            $this->logger->warning('Relay proxy: malformed HTTP_RESPONSE chunk', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);
            return;
        }

        // Any decoded response frame (HEAD/BODY/END) proves the stream is still
        // alive, so refresh the inactivity clock the sweep reads. This is on the
        // per-frame hot path — the shared MonotonicClock reads a nanosecond
        // counter register, cheaper than any wall-clock query; the inactivity
        // timeouts are 30-60s and the sweep runs every 2s, so sub-second
        // precision buys nothing beyond what the clock gives for free.
        // S-tunnel-13: seeds, refreshes and the sweep now read ONE clock, so
        // the mixed-clock class — where a step skewed sweep ages against these
        // stamps and killed live streams early (or kept stale ones alive) —
        // cannot recur. Cost is one float assignment per frame (never per byte).
        $this->pending[$requestId]['lastActivityAt'] = MonotonicClock::now();

        $streaming = $this->pending[$requestId]['stream'];

        // First-byte (TTFB) latency: the time from sending the HTTP_REQUEST frame
        // to the first response frame decoded for this request. Recorded once, on
        // the first frame, for BOTH the streaming and buffered paths — this is the
        // ONLY value that feeds the migration-036 relay-latency histogram, which is
        // defined as "time from HTTP_REQUEST sent to first response byte". The
        // total round-trip (send → END) is deliberately NOT recorded into that
        // histogram: for a streaming response total == the whole stream/session
        // duration (up to the ~900s ceiling), which would pollute the "> 5s" bucket
        // on every normal playback and fire spurious latency alerts.
        if (!$this->pending[$requestId]['first_byte_recorded']) {
            $this->pending[$requestId]['first_byte_recorded'] = true;
            $firstByteMs = max(0.0, (MonotonicClock::now() - $this->pending[$requestId]['sent_at']) * 1000.0);
            // S-tunnel-13: the max() clamp is a law, not decoration — samples
            // feed the migration-036 relay-latency histogram, and a negative
            // TTFB there is a clock regression. MonotonicClock cannot step
            // behind a stamp it produced; the clamp bounds the pathological
            // case (e.g. a future steppable refactor) anyway. The clamped
            // sample is RETAINED on the entry so
            // RelayProxyManagerTest::testTimeToFirstByteIsNeverNegative pins
            // it at the VALUE level — the histogram alone cannot distinguish
            // a clamped 0.0 from a raw negative (both match the 10ms bound).
            $this->pending[$requestId]['ttfb_ms'] = $firstByteMs;
            $this->metrics?->recordRelayLatency($firstByteMs);
        }

        if ($chunk->kind === RelayHttpResponseChunk::KIND_HEAD) {
            if ($streaming) {
                $head = $chunk->head;
                $this->pending[$requestId]['stream_started'] = true;
                $this->publishPhaseHead(
                    $this->pending[$requestId]['reply_event'],
                    $this->pending[$requestId]['request_id'],
                    $head !== null ? $head->status : 502,
                    $head !== null ? $head->headers : [],
                );
                return;
            }
            $this->pending[$requestId]['head'] = $chunk->head;
            return;
        }

        if ($chunk->kind === RelayHttpResponseChunk::KIND_BODY) {
            if ($streaming) {
                $this->publishPhaseBody(
                    $this->pending[$requestId]['reply_event'],
                    $this->pending[$requestId]['request_id'],
                    $chunk->body,
                );
                return;
            }
            $added = strlen($chunk->body);
            $this->pending[$requestId]['body'] .= $chunk->body;
            $this->pending[$requestId]['bytes_counted'] = ($entry['bytes_counted'] ?? 0) + $added;
            $this->pendingBufferedBytes += $added;
            // H-3: hard bound on buffered reassembly. Each appended chunk is an
            // O(n) copy already; letting the string grow without limit lets a
            // paired server OOM this resident worker. S-tunnel-11 adds the
            // AGGREGATE companion: the same trickling across several requests
            // must not exceed maxPendingBytes in total either. Either cap
            // failure drops the entry — later chunks (including END) then fall
            // at the unknown-request guard above.
            if (strlen($this->pending[$requestId]['body']) > $this->maxBufferedResponseBytes) {
                $this->failBufferedOverflow($requestId);
            } elseif ($this->maxPendingBytes > 0 && $this->pendingBufferedBytes > $this->maxPendingBytes) {
                $this->failBufferedOverflow($requestId);
            }
            return;
        }

        // KIND_END.
        $entry = $this->pending[$requestId];
        $this->dropEntry($requestId, $entry);

        if ($streaming) {
            $this->publishPhaseEnd($entry['reply_event'], $entry['request_id']);
            $this->logger->info('Relay proxy: completed streamed response from server', [
                'request_id' => $requestId,
            ]);
            return;
        }

        // Buffered path — assemble and publish the whole body at once.
        $head = $entry['head'];
        $status = $head !== null ? $head->status : 502;
        $headers = $head !== null ? $head->headers : [];

        $this->reply($entry['reply_event'], $entry['request_id'], $status, $headers, $entry['body']);

        $this->logger->info('Relay proxy: completed response from server', [
            'request_id' => $requestId,
            'status' => $status,
            'body_len' => strlen($entry['body']),
        ]);
    }

    /**
     * H-3: fail a buffered request whose reassembled body exceeded the cap.
     *
     * Drops the pending entry (so later chunks of the same response are
     * discarded), tells the server to stop transferring via a cancel frame when
     * its tunnel is still ACTIVE, counts a 502 relay error, and answers the
     * waiting HTTP worker with an error reply. Mirrors {@see cancelRequest()}'s
     * teardown shape but reports the overflow to the client instead of treating
     * it as a client-side abandonment.
     *
     * @param int $requestId The relay request id whose buffer overflows.
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function failBufferedOverflow(int $requestId): void
    {
        $entry = $this->pending[$requestId];
        $this->dropEntry($requestId, $entry);
        $this->metrics?->recordRelayError(502);

        $tunnel = $this->tunnelManager->getTunnelForServer($entry['server_id']);
        if ($tunnel !== null && $tunnel->getStatus() === Tunnel::STATUS_ACTIVE) {
            $tunnel->sendCancel($requestId);
        }

        $this->logger->warning('Relay proxy: buffered response exceeded size cap, failing request', [
            'request_id' => $requestId,
            'server_id' => $entry['server_id'],
            'limit_bytes' => $this->maxBufferedResponseBytes,
            'pending_bytes' => $this->pendingBufferedBytes,
            'aggregate_limit_bytes' => $this->maxPendingBytes,
        ]);

        $this->reply(
            $entry['reply_event'],
            $entry['request_id'],
            502,
            [],
            Response::errorBody(
                'server.relay_unavailable',
                'The relay refused to buffer a response larger than its configured limit.',
            ),
        );
    }

    /**
     * Fail all in-flight requests for a server whose tunnel just dropped.
     *
     * @param string $serverId The server whose tunnel closed.
     *
     * @return void
     *
     * @since 0.10.0
     */
    public function failServer(string $serverId): void
    {
        foreach ($this->pending as $requestId => $entry) {
            if ($entry['server_id'] !== $serverId) {
                continue;
            }
            // S-tunnel-11: symmetric teardown (both maps + aggregate counters) via dropEntry().
            $this->dropEntry($requestId, $entry);
            $this->metrics?->recordRelayError(503);
            if ($entry['stream'] && $entry['stream_started']) {
                // The head (and some body) already reached the browser — a fresh
                // 503 body cannot be substituted, so just terminate the stream.
                $this->publishPhaseEnd($entry['reply_event'], $entry['request_id']);
                continue;
            }
            $this->reply(
                $entry['reply_event'],
                $entry['request_id'],
                503,
                [],
                Response::errorBody('server.offline', 'The relay tunnel closed before the response completed.'),
            );
        }
        $this->metrics?->setRelayPendingRequests(count($this->pending));
    }

    /**
     * Cancel an in-flight request and signal the server to stop transferring.
     *
     * Called when the browser abandons a streaming request so the server can
     * stop CPU/bandwidth work on a request whose response can no longer be
     * delivered. The pending entry is removed immediately; any subsequent
     * frames from the server for this request are dropped at O(1) cost.
     *
     * S-tunnel-11 (finding hub-tunnel-036): teardown is SYMMETRIC like every
     * other terminal path — dropEntry() unsets BOTH $pending and the
     * clientToRelayRequestId reverse entry (previously only $pending was
     * dropped here, leaving a stale reverse-map row unless the caller happened
     * to unset it first — a latent trap for any future direct caller).
     *
     * @param int $requestId The hub-assigned relay request id to cancel.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function cancelRequest(int $requestId): void
    {
        $entry = $this->pending[$requestId] ?? null;
        if ($entry === null) {
            // Already timed out / completed / cancelled — nothing to do.
            return;
        }

        $this->dropEntry($requestId, $entry);
        // Count the cancel-to-stop signal: the client abandoned this request, so
        // the hub is about to ask the server (via HTTP_CANCEL) to stop work on a
        // response that can no longer be delivered. Pairs with server SV-4.2.
        $this->metrics?->recordRelayCancel();

        $tunnel = $this->tunnelManager->getTunnelForServer($entry['server_id']);
        if ($tunnel !== null && $tunnel->getStatus() === Tunnel::STATUS_ACTIVE) {
            $tunnel->sendCancel($requestId);
        }

        $this->logger->info('Relay proxy: request cancelled', [
            'request_id' => $requestId,
            'server_id' => $entry['server_id'],
            'stream' => $entry['stream'],
            'stream_started' => $entry['stream_started'],
        ]);
    }

    /**
     * Handle a CANCEL_EVENT from an HTTP worker (browser abandoned the request).
     *
     * The published payload carries `server_id` and the HTTP-worker's internal
     * `request_id` (the client's `bin2hex(random_bytes(16))`), not the hub's
     * relay request id. We look up the pending entry by that client request id
     * to find the relay request id, then call {@see cancelRequest()}.
     *
     * @param mixed $data The published cancel payload.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function onCancel(mixed $data): void
    {
        if (!is_array($data)) {
            return;
        }

        $clientRequestId = self::asString($data['request_id'] ?? null);
        $serverId = self::asString($data['server_id'] ?? null);

        if ($clientRequestId === '' || $serverId === '') {
            $this->logger->warning('Relay proxy: malformed cancel payload');
            return;
        }

        // O(1) lookup via the clientRequestId → relayRequestId map.
        $relayRequestId = $this->clientToRelayRequestId[$clientRequestId] ?? null;
        if ($relayRequestId === null || !isset($this->pending[$relayRequestId])) {
            $this->logger->debug('Relay proxy: cancel for unknown/completed request, dropping', [
                'client_request_id' => $clientRequestId,
                'server_id' => $serverId,
            ]);
            return;
        }

        // If the server_id in the pending entry doesn't match the cancelling
        // server, this is a cross-server cancel race (e.g. a second server came
        // online with the same id) — ignore it.
        if ($this->pending[$relayRequestId]['server_id'] !== $serverId) {
            $this->logger->debug('Relay proxy: cancel server_id mismatch, dropping', [
                'client_request_id' => $clientRequestId,
                'server_id' => $serverId,
            ]);
            return;
        }

        // S-tunnel-11 (finding hub-tunnel-036): cancelRequest() now owns the
        // symmetric teardown of BOTH maps via dropEntry() — do not unset the
        // reverse entry here.
        $this->cancelRequest($relayRequestId);
    }

    /**
     * Time out an in-flight request that never completed.
     *
     * @param int $requestId The relay request id.
     *
     * @return void
     */
    private function onTimeout(int $requestId): void
    {
        $entry = $this->pending[$requestId] ?? null;
        if ($entry === null) {
            return;
        }
        // S-tunnel-11: symmetric teardown (both maps + aggregate counters).
        $this->dropEntry($requestId, $entry);
        $this->metrics?->recordRelayError(504);

        if ($entry['stream'] && $entry['stream_started']) {
            // Head already streamed to the browser — terminate the stream rather
            // than emit a fresh 504 body. This fires as an *inactivity* cutoff:
            // the sweep only reaches here once `lastActivityAt` (refreshed on
            // every response frame) is older than `timeout`, so it trips only
            // when the server genuinely stalls mid-transfer — or when the
            // absolute MAX_STREAM_DURATION_SECONDS ceiling is reached.
            $this->logger->warning('Relay proxy: streamed response stalled, terminating', [
                'request_id' => $requestId,
                'server_id' => $entry['server_id'],
            ]);
            $this->publishPhaseEnd($entry['reply_event'], $entry['request_id']);
            return;
        }

        $this->logger->warning('Relay proxy: request timed out awaiting server', [
            'request_id' => $requestId,
            'server_id' => $entry['server_id'],
        ]);
        $this->reply(
            $entry['reply_event'],
            $entry['request_id'],
            504,
            [],
            Response::errorBody('gateway.timeout', 'The server did not respond over the relay in time'),
        );
    }

    /**
     * Sweep all pending entries and time out any that have exceeded their
     * inactivity timeout or absolute maximum duration.
     *
     * This is called periodically by a single sweep timer (every
     * {@see self::SWEEP_INTERVAL_SECONDS}) instead of per-entry timers that were
     * re-armed on every response frame (which caused timer churn for streaming
     * responses with many frames per second).
     *
     * @return void
     */
    private function sweepStreamTimers(): void
    {
        if ($this->pending === []) {
            return;
        }

        $now = MonotonicClock::now();
        // Iterate over a snapshot of keys so that if failServer() modifies
        // $this->pending mid-sweep, we process all entries that existed when
        // the sweep started (failServer's modifications won't cause keys to be
        // skipped or double-processed).
        foreach (array_keys($this->pending) as $requestId) {
            $entry = $this->pending[$requestId] ?? null;
            if ($entry === null) {
                // Already completed / cancelled / timed out — nothing to do.
                continue;
            }

            // Absolute duration ceiling for EVERY pending entry — streaming or
            // buffered (S-tunnel-11, finding hub-tunnel-012). Once an entry has
            // been open this long it is terminated even if frames are still
            // actively arriving: the inactivity clock refreshes on every BODY
            // frame, so without this bound a steadily-dripping paired server
            // could hold a buffered entry — its reassembled body and both map
            // registrations — open forever.
            if ($now - $entry['stream_opened_at'] >= self::MAX_STREAM_DURATION_SECONDS) {
                $this->onTimeout($requestId);
                continue;
            }

            // Inactivity timeout: terminate ONLY when the stream has been
            // genuinely IDLE — no response frame for longer than the per-request
            // timeout. `lastActivityAt` is refreshed on every response frame
            // (onResponseFrame), so an actively-streaming entry is NOT killed
            // `timeout` seconds after it STARTED (the fixed-`sent_at` regression
            // this replaces). A stuck-but-trickling stream is still bounded by
            // the absolute MAX_STREAM_DURATION_SECONDS ceiling checked above.
            if ($now - $entry['lastActivityAt'] >= $entry['timeout']) {
                $this->onTimeout($requestId);
            }
        }
    }

    /**
     * Publish a streaming HEAD phase back to the originating HTTP worker.
     *
     * @param string                $replyEvent      Per-request reply event.
     * @param string                $clientRequestId The HTTP worker's request id.
     * @param int                   $status          HTTP status code.
     * @param array<string, string> $headers         Response headers.
     *
     * @return void
     */
    private function publishPhaseHead(string $replyEvent, string $clientRequestId, int $status, array $headers): void
    {
        ($this->publisher)($replyEvent, [
            'request_id' => $clientRequestId,
            'phase' => 'head',
            'status' => $status,
            'headers' => $headers,
        ]);
    }

    /**
     * Publish a streaming BODY phase (one fragment) back to the HTTP worker.
     *
     * @param string $replyEvent      Per-request reply event.
     * @param string $clientRequestId The HTTP worker's request id.
     * @param string $chunk           Raw body fragment.
     *
     * @return void
     */
    private function publishPhaseBody(string $replyEvent, string $clientRequestId, string $chunk): void
    {
        ($this->publisher)($replyEvent, [
            'request_id' => $clientRequestId,
            'phase' => 'body',
            'body' => $chunk,
        ]);
    }

    /**
     * Publish the streaming END phase back to the HTTP worker.
     *
     * @param string $replyEvent      Per-request reply event.
     * @param string $clientRequestId The HTTP worker's request id.
     *
     * @return void
     */
    private function publishPhaseEnd(string $replyEvent, string $clientRequestId): void
    {
        ($this->publisher)($replyEvent, [
            'request_id' => $clientRequestId,
            'phase' => 'end',
        ]);
    }

    /**
     * Publish an assembled response back to the originating HTTP worker.
     *
     * @param string                $replyEvent      Per-request reply event.
     * @param string                $clientRequestId The HTTP worker's request id.
     * @param int                   $status          HTTP status code.
     * @param array<string, string> $headers         Response headers.
     * @param string                $body            Raw response body.
     *
     * @return void
     */
    private function reply(string $replyEvent, string $clientRequestId, int $status, array $headers, string $body): void
    {
        ($this->publisher)($replyEvent, [
            'request_id' => $clientRequestId,
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
        ]);
    }

    /**
     * Allocate the next request id, wrapping within the high uint32 range.
     *
     * @return int
     */
    private function allocateRequestId(): int
    {
        $id = $this->nextRequestId;
        $this->nextRequestId = $this->nextRequestId >= self::MAX_REQUEST_ID
            ? self::FIRST_REQUEST_ID
            : $this->nextRequestId + 1;

        return $id;
    }

    /**
     * Coerce a mixed value from the untyped published payload into a string,
     * falling back to the given default when it is not a string.
     *
     * @param mixed  $value   The raw payload field.
     * @param string $default Value to use when $value is not a string.
     *
     * @return string
     */
    private static function asString(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : $default;
    }

    /**
     * Coerce the per-request timeout from the published payload into a positive
     * float, falling back to this worker's injected default when the field is
     * absent or non-positive.
     *
     * Keeps the completion timer aligned with the HTTP worker's browser-facing
     * wait: a playback-read segment carries the wider streaming ceiling, while a
     * legacy HTTP worker that omits the field (or sends garbage) keeps the
     * historical default and behaviour is unchanged.
     *
     * @param mixed $value The raw payload `timeout` field.
     *
     * @return float Seconds for the completion timer.
     */
    private function asTimeout(mixed $value): float
    {
        if (is_numeric($value)) {
            $seconds = (float) $value;
            if ($seconds > 0.0) {
                return $seconds;
            }
        }

        return (float) $this->timeoutSeconds;
    }

    /**
     * Coerce a mixed value into a string→string map, dropping any entry whose
     * key or value is not a string.
     *
     * @param mixed $value The raw payload field (expected to be a map).
     *
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        /** @var mixed $item */
        foreach ($value as $name => $item) {
            if (is_string($name) && is_string($item)) {
                $out[$name] = $item;
            }
        }

        return $out;
    }
}
