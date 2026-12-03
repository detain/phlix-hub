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
use Phlix\Hub\Http\Response;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Swoole\Coroutine;
use Throwable;
use Workerman\Coroutine\Channel;

use function array_shift;
use function base64_encode;
use function bin2hex;
use function count;
use function getmypid;
use function is_array;
use function is_int;
use function is_string;
use function random_bytes;

/**
 * HTTP-worker side of the cross-process relay proxy.
 *
 * Lives in each HTTP worker process. {@see request()} publishes a proxy request
 * to the relay-ws worker (which owns the tunnel) over the `workerman/channel`
 * broker and blocks the calling coroutine on a per-request channel until the
 * assembled response arrives on this worker's unique reply event — or the
 * timeout elapses. {@see onReply()} (wired as the reply-event subscriber in the
 * worker's `onWorkerStart`) hands the response to the waiting coroutine.
 *
 * The Workerman Swoole event loop runs every connection/message callback inside
 * a coroutine, so {@see Channel::pop()} suspends only the request's coroutine
 * (never the event loop) and the reply callback's {@see Channel::push()} into a
 * capacity-1 channel returns immediately.
 *
 * Reply delivery is BOUNDED and FAILS LOUD. {@see onReply()} never blocks the
 * shared subscriber: a phase whose non-blocking probe finds the consumer's
 * channel full is handed to — or appended to the queue of — AT MOST ONE
 * deliverer fiber per request (a backlog of one fiber per overflowing phase
 * would pin every queued ~64 KB payload and defeat the channel capacity
 * bound). The per-request overflow queue itself is bounded
 * ({@see self::REPLY_OVERFLOW_QUEUE_CAPACITY}); a deliverer push that times
 * out, a queue that overflows, or the absence of a coroutine scheduler all
 * FAIL THE STREAM EXPLICITLY ({@see self::failReplyDelivery()}): the request is
 * untracked and counted, and the consumer surfaces a synthesised 502 (nothing
 * sent yet) or aborts the connection (bytes already on the wire) instead of
 * ending the response silently truncated behind a 200.
 *
 * @package Phlix\Hub\Relay
 * @since 0.10.0
 */
final class RelayProxyBridge
{
    /**
     * Capacity of the per-request coroutine channel used by {@see self::stream()}
     * to hand streamed response phases (head/body/end) from {@see self::onReply()}
     * to the consuming coroutine. Bounded so a slow browser (whose sink parks on
     * connection back-pressure and stops draining) makes {@see self::onReply()}'s
     * push block once this many ~64 KB fragments are queued — the upstream
     * back-pressure signal — instead of letting the hub buffer without bound.
     */
    private const STREAM_CHANNEL_CAPACITY = 32;

    /**
     * Bounded timeout (seconds) for {@see self::onReply()}'s push into a
     * per-request channel.
     *
     * `onReply()` is the SINGLE shared subscriber for this worker's reply event
     * (wired once in `Application.php`'s `onWorkerStart`), so an un-timed push
     * (the `Workerman\Coroutine\Channel::push()` default is to block forever)
     * would stall delivery of every OTHER in-flight request's reply on this
     * worker while it waits on one stuck consumer — not just the slow stream.
     * Bounding it converts that indefinite worker-wide stall into, at worst, a
     * bounded delay before the stuck reply is dropped (see
     * {@see self::onReply()}).
     *
     * MUST stay comfortably above {@see \Phlix\Hub\Http\ConnectionResponseSink::BACKPRESSURE_WAIT_SECONDS}
     * (30s): while a slow-but-alive browser is parked draining its send buffer,
     * the consuming coroutine in {@see self::stream()} is not popping the
     * channel, so it can legitimately look "full" for up to that long without
     * the stream actually being dead. A push timeout at or below that value
     * would misclassify a merely-slow browser as an abandoned one. The channel
     * is also explicitly {@see Channel::close()}d as soon as {@see self::stream()}
     * gives up (see its `finally`), which wakes any blocked push immediately —
     * this timeout is the defense-in-depth backstop for any path that doesn't
     * go through that close (e.g. a future refactor, or the buffered
     * capacity-1 channel used by {@see self::request()}).
     *
     * **Test-environment note:** this timeout's actual blocking/bounding
     * behavior relies on Swoole's documented `Swoole\Coroutine\Channel::push(mixed
     * $data, float $timeout)` semantics under a real coroutine scheduler. Plain
     * PHPUnit CLI has no Swoole event loop running, so `Workerman\Coroutine\Channel`
     * falls back to its non-blocking `Memory` driver, whose `push()` never
     * actually blocks regardless of the value passed here — so no test in this
     * repo can directly observe a real bounded wait. What the tests DO pin,
     * independent of which driver is in effect, is the whole `false`-return arm
     * this timeout feeds: {@see self::deliverOverflow()} passing the bounded
     * value, and the explicit fail (untrack + count + consumer-visible 502 /
     * abort) a `false` return triggers. The "does this value actually bound a
     * live block" claim is verified by this docblock's API-documentation
     * reasoning alone, not by an executable test.
     */
    private const REPLY_PUSH_TIMEOUT_SECONDS = 45.0;

    /**
     * Capacity of the per-request BOUNDED OVERFLOW QUEUE that
     * {@see self::onReply()} appends to while one deliverer fiber
     * ({@see self::deliverOverflow()}) is already parked on the consumer's
     * full channel.
     *
     * Together with {@see self::STREAM_CHANNEL_CAPACITY} this makes the total
     * bridge-held bytes for one request hard-bounded at (32 + 32) in-flight
     * ~64 KB fragments — roughly 4 MB worst-case per stuck stream. Previously
     * every overflowing phase spawned its own fiber, each retaining a payload
     * reference with NO upper bound, so the channel capacity never actually
     * bounded memory the way its docblock claims. An arriving phase that would
     * exceed this queue capacity fails the stream explicitly
     * ({@see self::failReplyDelivery()}) rather than growing the backlog.
     */
    private const REPLY_OVERFLOW_QUEUE_CAPACITY = 32;

    /**
     * Unique-per-process channel event the relay worker publishes this worker's
     * replies on.
     *
     * @var string
     */
    private readonly string $replyEvent;

    /**
     * In-flight requests keyed by request id → the coroutine channel the
     * waiting {@see request()} call is blocked on.
     *
     * @var array<string, Channel>
     */
    private array $pending = [];

    /**
     * Request ids that currently have ONE deliverer fiber parked on a full
     * consumer channel ({@see self::deliverOverflow()}).
     *
     * The presence of an id here is the single-writer token: while set, later
     * overflowing phases queue onto {@see self::$overflow} instead of spawning
     * more fibers, which is what keeps fiber count (and the payload references
     * each suspended push retains) at most one per request.
     *
     * @var array<string, true>
     */
    private array $delivering = [];

    /**
     * Phases waiting for the one deliverer fiber of each flagged request, in
     * arrival order, bounded by {@see self::REPLY_OVERFLOW_QUEUE_CAPACITY}.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $overflow = [];

    /**
     * Request ids whose reply delivery has already failed explicitly
     * ({@see self::failReplyDelivery()}). Set only while the consumer still
     * owns the request (pending entry present), cleared by the consumer's
     * `finally` — so it can never grow past the live-request set.
     *
     * @var array<string, true>
     */
    private array $replyFailed = [];

    /**
     */
    private \Closure $publisher;

    /**
     * @param StructuredLogger                                  $logger    Relay logger.
     * @param (callable(string, array<string, mixed>): void)|null $publisher Channel publisher
     *        (defaults to {@see ChannelClient::publish()}; overridable for tests).
     * @param string|null                                        $replyEvent Reply event override (tests).
     * @param MetricsCollector|null                              $metrics   Relay metrics collector
     *        (the per-worker SHARED singleton; no-op when null or metrics disabled).
     */
    public function __construct(
        private readonly StructuredLogger $logger,
        ?callable $publisher = null,
        ?string $replyEvent = null,
        private readonly ?MetricsCollector $metrics = null,
    ) {
        $this->publisher = \Closure::fromCallable($publisher ?? static function (string $event, array $data): void {
            ChannelClient::publish($event, $data);
        });
        $pid = getmypid();
        $this->replyEvent = $replyEvent
            ?? ('phlix.relay.proxy.reply.' . ($pid === false ? 0 : $pid) . '.' . bin2hex(random_bytes(4)));
    }

    /**
     * The unique reply event this worker subscribes to.
     *
     * @return string
     *
     * @since 0.10.0
     */
    public function replyEvent(): string
    {
        return $this->replyEvent;
    }

    /**
     * Proxy one request to the server over the relay tunnel and await the response.
     *
     * @param string                $serverId Target server UUID.
     * @param string                $method   HTTP method.
     * @param string                $path     Request path (no query string).
     * @param string                $query    Raw query string (no leading '?').
     * @param array<string, string> $headers  Forwarded request headers.
     * @param string                $body     Raw request body.
     * @param float                 $timeout  Seconds to wait for the response.
     *
     * @return array<string, mixed>|null The relay reply payload (status/headers/body),
     *                                    or null on timeout / no response.
     *
     * @since 0.10.0
     */
    public function request(
        string $serverId,
        string $method,
        string $path,
        string $query,
        array $headers,
        string $body,
        float $timeout,
    ): ?array {
        $requestId = bin2hex(random_bytes(16));
        $channel = new Channel(1);
        // Register the pending entry BEFORE publishing: a reply that arrives
        // during the publish call itself (same-process broker echo, as tests
        // exercise it) must find this channel rather than be dropped as late.
        $this->pending[$requestId] = $channel;

        try {
            // The publish happens INSIDE the try: a throwing publisher (broker
            // down) previously left the pending entry and its channel behind on
            // every failure — a permanent per-throw leak on the count=1 HTTP
            // workers. The `finally` below is now the single teardown point no
            // matter where this request dies.
            ($this->publisher)(RelayProxyProtocol::REQUEST_EVENT, [
                'request_id' => $requestId,
                'reply_event' => $this->replyEvent,
                'server_id' => $serverId,
                'method' => $method,
                'path' => $path,
                'query' => $query,
                'headers' => $headers,
                'body_b64' => base64_encode($body),
                // Forward the caller's per-request ceiling so the relay worker's
                // completion timer uses the identical bound (playback-read
                // segments get the wider streaming timeout). Absent/invalid →
                // the relay worker falls back to its injected default,
                // preserving old behaviour.
                'timeout' => $timeout,
            ]);

            /** @var mixed $result */
            $result = $channel->pop($timeout);
        } finally {
            unset(
                $this->pending[$requestId],
                $this->delivering[$requestId],
                $this->overflow[$requestId],
                $this->replyFailed[$requestId],
            );
            // Wake/fail any push a late-arriving reply might still be blocked on
            // (see the docblock on {@see self::REPLY_PUSH_TIMEOUT_SECONDS}).
            $channel->close();
        }

        if (!is_array($result)) {
            $this->logger->warning('Relay proxy: timed out waiting for server response', [
                'server_id' => $serverId,
                'request_id' => $requestId,
                'path' => $path,
            ]);
            return null;
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * Proxy one request and stream the server's response straight to the browser
     * as it arrives, without buffering the whole body on the hub.
     *
     * Publishes the request with a `stream` flag so the relay worker forwards the
     * response as phased channel messages (`head` → `body`* → `end`) instead of
     * reassembling and publishing one buffered blob. Each phase is delivered to
     * the given {@see RelayResponseSink} — {@see RelayResponseSink::head()} once,
     * then {@see RelayResponseSink::body()} per fragment (raw bytes — the response
     * path carries NO base64: only the REQUEST direction uses `body_b64`, decoded
     * once by the relay worker in {@see RelayProxyManager::onRequest()}),
     * then {@see RelayResponseSink::end()}.
     *
     * A non-phased reply is still handled: relay-worker error replies
     * (`server.no_tunnel`, timeout, tunnel-drop) and any legacy/non-streaming
     * server come through as a single buffered message, which is emitted as one
     * head + body + end. So this method degrades cleanly to the buffered result
     * on every error and BC path.
     *
     * The first phase is awaited for up to `$timeout` seconds (time-to-first-byte,
     * aligned to the server's segment-encode ceiling for `/hls`/`/dash`); once the
     * head arrives each subsequent phase is awaited for the same interval as an
     * *inactivity* bound, so a long-but-steady transfer is never cut off (this is
     * what lets a large direct-play stream run past the old 30 s total-body
     * ceiling). If {@see RelayResponseSink::body()} reports the browser gone, or a
     * phase never arrives, streaming stops.
     *
     * @param string                $serverId Target server UUID.
     * @param string                $method   HTTP method.
     * @param string                $path     Request path (no query string).
     * @param string                $query    Raw query string (no leading '?').
     * @param array<string, string> $headers  Forwarded request headers.
     * @param string                $body     Raw request body.
     * @param float                 $timeout  Per-phase wait (seconds).
     * @param RelayResponseSink     $sink     Downstream to write the response to.
     *
     * @return void
     *
     * @since 0.11.0
     */
    public function stream(
        string $serverId,
        string $method,
        string $path,
        string $query,
        array $headers,
        string $body,
        float $timeout,
        RelayResponseSink $sink,
    ): void {
        $requestId = bin2hex(random_bytes(16));
        $channel = new Channel(self::STREAM_CHANNEL_CAPACITY);
        // Register the pending entry BEFORE publishing (see request()): a
        // phased reply that arrives during the publish call itself must find
        // this channel.
        $this->pending[$requestId] = $channel;

        // Doubles as the exception-safety signal for the `catch` below (finding
        // B, D3s re-review): once `$sink->head()` has SUCCEEDED, real bytes
        // (status line + headers) are on the wire, so any LATER exception must
        // never be allowed to reach the caller's generic buffered-error
        // fallback — a second response can never safely be written onto a
        // connection that already carries partial HTTP framing. An exception
        // raised before or during `head()` itself (which never returns, so
        // `$headSent` stays false) is still safe to rethrow: our own
        // `ConnectionResponseSink::head()` performs exactly one `send()` call as
        // its last statement in each branch, so it cannot itself leave partial
        // bytes on the wire without having returned successfully.
        $headSent = false;
        try {
            // The publish happens INSIDE the try (see request()): a throwing
            // publisher previously left the pending entry and its channel
            // behind on every failure; the `finally` below is now the single
            // teardown point no matter where this request dies.
            ($this->publisher)(RelayProxyProtocol::REQUEST_EVENT, [
                'request_id' => $requestId,
                'reply_event' => $this->replyEvent,
                'server_id' => $serverId,
                'method' => $method,
                'path' => $path,
                'query' => $query,
                'headers' => $headers,
                'body_b64' => base64_encode($body),
                'timeout' => $timeout,
                // Ask the relay worker to forward the response as phased frames
                // rather than one reassembled buffered blob.
                'stream' => true,
            ]);

            while (true) {
                /** @var mixed $message */
                $message = $channel->pop($timeout);
                if (!is_array($message)) {
                    if (isset($this->replyFailed[$requestId])) {
                        // Reply DELIVERY for this request failed explicitly
                        // (bounded overflow queue full, deliverer push timed
                        // out, or no coroutine scheduler — see
                        // {@see self::failReplyDelivery()}). The stream must
                        // NOT end as if it completed: nothing written yet →
                        // synthesise an explicit 502; bytes already on the wire
                        // → abort, so the client sees a reset rather than a
                        // silently truncated body behind a 200.
                        if (!$headSent) {
                            $sink->head(502, ['Content-Type' => 'application/json']);
                            $sink->body(Response::errorBody(
                                'server.relay_unavailable',
                                'The relay could not deliver the response within its bounded buffering capacity.',
                            ));
                            $sink->end();
                        } else {
                            $sink->abort();
                        }
                        return;
                    }
                    // No phase arrived within the wait. If nothing was sent yet,
                    // synthesise a gateway timeout; otherwise close the stream.
                    if (!$headSent) {
                        $sink->head(504, ['Content-Type' => 'application/json']);
                        $headSent = true;
                        $sink->body(Response::errorBody(
                            'gateway.timeout',
                            'The server did not respond over the relay in time.',
                        ));
                    }
                    $sink->end();
                    return;
                }

                /** @var array<string, mixed> $message */
                $phase = '';
                if (array_key_exists('phase', $message) && is_string($message['phase'])) {
                    $phase = $message['phase'];
                }

                if ($phase === 'body') {
                    $decoded = $this->decodeBody($message);
                    if ($decoded !== '' && $sink->body($decoded) === false) {
                        // Browser gone — stop consuming and cancel the relay
                        // request so the paired server stops transferring bytes
                        // for this now-orphaned stream. The `finally` drops the
                        // pending entry so any later phases from the relay
                        // worker are discarded by onReply().
                        ($this->publisher)(RelayProxyProtocol::CANCEL_EVENT, [
                            'request_id' => $requestId,
                            'server_id' => $serverId,
                        ]);
                        return;
                    }
                    continue;
                }

                if ($phase === 'head') {
                    $sink->head($this->replyStatus($message), $this->replyHeaders($message));
                    $headSent = true;
                    continue;
                }

                if ($phase === 'end') {
                    $sink->end();
                    return;
                }

                // No phase → a single buffered reply (error / non-streaming path):
                // emit it whole and finish.
                $sink->head($this->replyStatus($message), $this->replyHeaders($message));
                $headSent = true;
                $decoded = $this->decodeBody($message);
                if ($decoded !== '') {
                    $sink->body($decoded);
                }
                $sink->end();
                return;
            }
        } catch (Throwable $e) {
            $this->logger->error('Relay proxy: streaming response failed mid-transfer', [
                'server_id' => $serverId,
                'path' => $path,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
            if ($headSent) {
                // Real bytes (status line + headers, maybe body) are already on
                // the wire — do NOT let this exception reach a caller that
                // would send a second, buffered response over the same
                // connection (that would corrupt the wire framing). Abort the
                // sink directly instead: it force-closes the connection and
                // must not itself throw.
                $sink->abort();
                return;
            }
            // `head()` never succeeded — nothing was written yet, so it is
            // safe to propagate this exception. In PRACTICE, though, it will
            // NOT reach `Application::onMessage`'s outer buffered-500 handler:
            // `onMessage` wraps the streaming-producer call in its OWN
            // defense-in-depth `catch` that force-closes the connection
            // directly for ANY exception, because from that call site alone it
            // cannot distinguish "safe to send a graceful 500" (this case) from
            // "bytes may already be on the wire" (the `abort()` case above) —
            // so it treats every streaming-producer failure the same way. The
            // net effect for THIS case is a raw connection close rather than a
            // JSON 500 body; both read as "this request/fragment failed" to a
            // client (hls.js/native-HLS retries a failed segment fetch the
            // same way whether it was reset or answered with a 500), so this
            // is an accepted simplification, not a defect — see
            // `Application::onMessage`'s matching comment and
            // `quality_worklog.md` D3s round-3 (Finding D).
            throw $e;
        } finally {
            unset(
                $this->pending[$requestId],
                $this->delivering[$requestId],
                $this->overflow[$requestId],
                $this->replyFailed[$requestId],
            );
            // Close the channel as soon as this coroutine stops consuming it —
            // whether it finished normally or gave up early (browser gone,
            // timeout, or the exception path above). Closing wakes any push
            // {@see self::onReply()} is CURRENTLY blocked on (returns false
            // immediately, per `Workerman\Coroutine\Channel::close()`), and
            // makes every future push on this channel fail fast instead of
            // hanging — fixing the resource leak a stuck consumer would
            // otherwise cause.
            $channel->close();
        }
    }

    /**
     * Extract the HTTP status from a reply/phase message.
     *
     * @param array<string, mixed> $message
     *
     * @return int
     */
    private function replyStatus(array $message): int
    {
        if (array_key_exists('status', $message) && is_int($message['status'])) {
            return $message['status'];
        }
        return 502;
    }

    /**
     * Extract the header map from a reply/phase message.
     *
     * @param array<string, mixed> $message
     *
     * @return array<string, string>
     */
    private function replyHeaders(array $message): array
    {
        $raw = $message['headers'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        /** @var mixed $value */
        foreach ($raw as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $out[$name] = $value;
            }
        }
        return $out;
    }

    /**
     * Extract the raw body of a reply/phase message.
     *
     * @param array<string, mixed> $message
     *
     * @return string Raw body bytes ('' when absent).
     */
    private function decodeBody(array $message): string
    {
        $body = $message['body'] ?? null;
        if (!is_string($body) || $body === '') {
            return '';
        }
        return $body;
    }

    /**
     * Deliver a relay reply (or, for a streaming request, one phase of it) to
     * the waiting request coroutine.
     *
     * Wired as the {@see replyEvent()} subscriber in the worker's
     * `onWorkerStart`. This is the SINGLE shared subscriber for every in-flight
     * request on this worker, so the push must NEVER block indefinitely or for
     * a long bounded time — doing so would stall delivery of every OTHER
     * in-flight request while the single shared subscriber waits on one stuck
     * consumer (Head-Of-Line blocking).
     *
     * Strategy (every step returns without blocking the subscriber):
     *
     *  1. A deliverer fiber is already parked for this request → APPEND the
     *     phase to its bounded queue. Queueing rather than probing keeps phase
     *     ORDER: a probe that happens to find room would otherwise overtake a
     *     phase still parked in front of it.
     *  2. Probe push (`timeout 0`). If accepted, done — the common fast path.
     *  3. Probe failed, coroutine scheduler available → start this request's
     *     ONE deliverer fiber ({@see self::deliverOverflow()}) carrying exactly
     *     this phase; at most one fiber per request exists, ever, which is
     *     what makes the retained-payload bound real (previously every
     *     overflowing phase spawned a fresh fiber pinned to its own ~64 KB
     *     payload with no cap, silently defeating the channel capacity).
     *  4. Probe failed, no coroutine context (cid <= 0, e.g. a pcntl signal
     *     handler) → fail the stream EXPLICITLY; we cannot block there and
     *     must not truncate silently.
     *
     * Queue overflow past {@see self::REPLY_OVERFLOW_QUEUE_CAPACITY} and a
     * deliverer push timeout both route through
     * {@see self::failReplyDelivery()} — the single loud-failure point. A
     * closed channel (consumer gone) makes every push fail; that path simply
     * stops delivering (the consumer's own teardown already wrote the final
     * bytes it intended).
     *
     * @param mixed $data The published reply/phase payload.
     *
     * @return void
     *
     * @since 0.10.0
     */
    public function onReply(mixed $data): void
    {
        if (!is_array($data)) {
            return;
        }

        /** @var mixed $requestId */
        $requestId = $data['request_id'] ?? null;
        if (!is_string($requestId)) {
            return;
        }

        if (isset($this->replyFailed[$requestId])) {
            // Delivery for this request already failed explicitly — stop
            // absorbing its remaining frames (a memory bound on the broken
            // stream continuing to publish into this worker).
            return;
        }

        $channel = $this->pending[$requestId] ?? null;
        if ($channel === null) {
            // Already timed out/closed and removed — drop the late reply.
            return;
        }

        /** @var array<string, mixed> $data */

        // Step 1: one deliverer already parked → keep order by queueing.
        if (isset($this->delivering[$requestId])) {
            $this->enqueueOverflow($requestId, $data);
            return;
        }

        // Step 2: try non-blocking first so the shared subscriber never stalls.
        if ($channel->push($data, 0.0) === true) {
            return;
        }

        // Step 3: claim the single-deliverer slot BEFORE creating the fiber so
        // even a synchronous immediate run (non-Swoole fallback drivers) sees
        // itself as the parked deliverer for any subsequent phase, and no
        // second fiber can be created for this request.
        $cid = Coroutine::getCid();
        if ($cid > 0) {
            $this->delivering[$requestId] = true;
            $this->overflow[$requestId] = [$data];
            Coroutine::create(function () use ($channel, $requestId): void {
                $this->deliverOverflow($channel, $requestId);
            });
            return;
        }

        // Step 4: no coroutine context and no room in the channel — we cannot
        // safely block there, so fail explicitly instead of truncating.
        $this->failReplyDelivery($requestId, $channel);
    }

    /**
     * Append one overflowing phase to its request's bounded delivery queue.
     *
     * Called only while the request's single deliverer fiber is parked
     * ({@see self::$delivering}). A phase that would exceed
     * {@see self::REPLY_OVERFLOW_QUEUE_CAPACITY} fails the stream explicitly —
     * the consumer has not drained the fragments already queued in front of it
     * for a full bounded-push window, so further buffering would only deepen
     * the very backlog the channel capacity exists to bound.
     *
     * @param string              $requestId The request whose deliverer is parked.
     * @param array<string, mixed> $data     The phase payload to queue.
     *
     * @return void
     */
    private function enqueueOverflow(string $requestId, array $data): void
    {
        $queue = $this->overflow[$requestId] ?? [];
        if (count($queue) >= self::REPLY_OVERFLOW_QUEUE_CAPACITY) {
            $channel = $this->pending[$requestId] ?? null;
            if ($channel !== null) {
                $this->failReplyDelivery($requestId, $channel);
            } else {
                unset($this->delivering[$requestId], $this->overflow[$requestId]);
            }
            return;
        }
        $queue[] = $data;
        $this->overflow[$requestId] = $queue;
    }

    /**
     * Body of a request's ONE deliverer fiber.
     *
     * Drains the per-request overflow queue to the consumer channel in FIFO
     * order, blocking (bounded) only this fiber on a full channel — never the
     * shared {@see self::onReply()} subscriber. The phase is shifted off the
     * queue BEFORE the suspending push, so the in-flight payload is not
     * double-counted against the queue bound.
     *
     * A `false` push means either the bounded window expired or the consumer
     * closed the channel mid-wait; the first is a stuck/dead stream and fails
     * explicitly, the second is the consumer's own teardown
     * ({@see self::failReplyDelivery()} discriminates via the pending entry).
     *
     * @param Channel $channel   The consumer's channel.
     * @param string  $requestId The request this fiber delivers for.
     *
     * @return void
     */
    private function deliverOverflow(Channel $channel, string $requestId): void
    {
        while (true) {
            if (
                isset($this->replyFailed[$requestId])
                || ($this->pending[$requestId] ?? null) !== $channel
            ) {
                // Consumer teardown (or an explicit failure) happened while
                // this fiber was suspended — it already wrote the final bytes
                // it intended; retire.
                unset($this->delivering[$requestId], $this->overflow[$requestId]);
                return;
            }

            $queue = $this->overflow[$requestId] ?? [];
            if ($queue === []) {
                unset($this->delivering[$requestId], $this->overflow[$requestId]);
                return;
            }
            /** @var array<string, mixed> $phase */
            $phase = array_shift($queue);
            if ($queue === []) {
                unset($this->overflow[$requestId]);
            } else {
                $this->overflow[$requestId] = $queue;
            }

            if ($channel->push($phase, self::REPLY_PUSH_TIMEOUT_SECONDS) === false) {
                $this->failReplyDelivery($requestId, $channel);
                return;
            }
        }
    }

    /**
     * Fail one request's reply delivery EXPLICITLY — the single loud point of
     * the bounded-delivery design (replaces the old silent drop-and-untrack
     * that let a stream end TRUNCATED behind a 200).
     *
     * Mirrors `RelayProxyManager::failBufferedOverflow()`'s precedent: untrack,
     * count on the shared {@see MetricsCollector} (the H-R8 operationally-
     * critical drop — the same `relay_reply_drops` counter migration 036
     * drains), log, and make the failure OBSERVABLE to the consumer: the
     * pending entry is removed and the channel closed, while the
     * {@see self::$replyFailed} flag (set only while the consumer still owns
     * the request, so it can never outlive the consumer's own `finally` that
     * clears it) tells {@see self::stream()}'s next drained pop to synthesise
     * a 502 `server.relay_unavailable` (nothing written yet) or ABORT the
     * connection (bytes already on the wire) instead of ending cleanly.
     *
     * @param string  $requestId The request to stop tracking.
     * @param Channel $channel   Its consumer channel (identity-checked).
     *
     * @return void
     */
    private function failReplyDelivery(string $requestId, Channel $channel): void
    {
        $queuedDropped = count($this->overflow[$requestId] ?? []);
        unset($this->delivering[$requestId], $this->overflow[$requestId]);

        if (($this->pending[$requestId] ?? null) !== $channel) {
            // The consumer's own teardown already ran (or is running): it wrote
            // the final bytes it intended. Stop delivering — flags cleared —
            // but write NO replyFailed entry: nothing would clear it, and the
            // request is over anyway.
            return;
        }

        unset($this->pending[$requestId]);
        $this->metrics?->recordRelayReplyDrop();
        $this->logger->warning('Relay proxy: reply delivery failed — failing stream explicitly', [
            'request_id' => $requestId,
            'queued_phases_dropped' => $queuedDropped,
        ]);
        // Ordering contract: untrack, THEN mark failed, THEN close. The
        // consumer's pop() returns false on the closed channel, observes
        // $replyFailed, and renders the explicit failure; its `finally` clears
        // the mark.
        $this->replyFailed[$requestId] = true;
        $channel->close();
    }
}
