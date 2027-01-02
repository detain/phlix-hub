<?php

/**
 * Phlix hub component: Mcp.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Mcp;

use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\LogChannels;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Chunk;
use Workerman\Protocols\Http\Response as WorkermanResponse;

use function is_callable;
use function json_encode;
use function str_replace;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * The `GET /mcp` Server-Sent Events transport (S63).
 *
 * ## What this stream is, in MCP terms
 *
 * MCP's Streamable HTTP transport puts both directions on ONE endpoint. `POST`
 * carries client→server JSON-RPC (and is unchanged by this step). `GET` opens
 * the server→client channel: the server may push JSON-RPC requests and
 * notifications down it at any time, and the client keeps it open for the life
 * of the session. A server that offers no such channel is permitted to answer
 * the `GET` with `405`; a server that offers one must answer
 * `Content-Type: text/event-stream`.
 *
 * The hub offers one, and it is deliberately QUIET. Its tool set is fixed at
 * container-build time — `initialize` advertises `tools.listChanged: false` for
 * exactly that reason — and the hub exposes no resources, prompts,
 * subscriptions or progress, so there is nothing it can legitimately push. The
 * stream therefore carries only SSE **comments** (`: …` lines, which every
 * conformant parser discards) and a `retry:` hint. It never fabricates a
 * message, because a non-JSON-RPC `data:` frame on this channel would be a
 * protocol violation the client is entitled to disconnect over.
 *
 * That is still worth serving rather than 405-ing: the connection is the
 * session's liveness signal, some clients treat a missing stream as a degraded
 * server, and {@see message()} is the seam a future notification lands on
 * without re-opening the transport question.
 *
 * ## Framing: chunked, not connection-close
 *
 * The producer owns the whole on-the-wire response (see
 * {@see \Phlix\Hub\Http\Response::getStreamProducer()}). A `text/event-stream` has
 * no length known in advance, so the head declares `Transfer-Encoding: chunked`
 * and every frame goes out as one HTTP chunk — the identical idiom
 * {@see \Phlix\Hub\Http\ConnectionResponseSink::head()} uses for a relay body
 * of unknown length. The alternative (no length, no chunking, delimited by
 * connection close) contradicts the `keep-alive` the worker has already
 * negotiated and would desynchronise a pipelined client.
 *
 * ## Resident memory: the part that must not be got wrong
 *
 * This runs inside a Workerman worker that never restarts between requests, so:
 *
 *  - **No blocking sleep.** The keep-alive is an event-loop timer, never
 *    `sleep()`, which would stall every other connection in the worker.
 *  - **No per-stream state on `$this`.** One instance serves every concurrent
 *    stream, so all mutable state lives in the closures {@see open()} creates
 *    and dies with them. A `private array $streams` here would be the classic
 *    unbounded-static leak.
 *  - **Both timers are cancelled on close**, from an `onClose` hook that
 *    CHAINS the previous handler rather than replacing it. A timer surviving
 *    its connection is a leak that grows with every client that hangs up, and
 *    it would go on writing to a dead socket forever.
 *  - **The stream has a hard lifetime ceiling.** A client that opens streams
 *    and never reads them cannot accumulate them without bound; each one closes
 *    itself at {@see $maxSeconds} and any real client reconnects (that is what
 *    the `retry:` hint is for). The ceiling is a containment promise, not a
 *    nicety: if its timer cannot be installed the stream closes fail-closed at
 *    open — a live uncapped 200 is exactly the unbounded accumulation the
 *    ceiling exists to prevent, so a refused deadline must never degrade to
 *    "keep serving without it".
 *
 * ## Admission: this class bounds DURATION, the gauge bounds CONCURRENCY
 *
 * Everything above contains ONE stream. S-identity-008 (finding
 * hub-identity-008) added the other axis: {@see \Phlix\Hub\Mcp\McpSseConcurrencyGauge},
 * checked by {@see \Phlix\Hub\Http\Controllers\McpController::stream()} BEFORE
 * the head is written, so an over-cap `GET` is refused as a plain buffered 503
 * and never becomes a stream at all. The seam between the two halves is the
 * `$onRelease` callable below: the controller reserves a slot at admission and
 * hands {@see \Phlix\Hub\Mcp\McpSseConcurrencyGauge::releaseOnce()} down with
 * the connection, and this class guarantees the reservation is returned on
 * EVERY way a stream can end — client hang-up, failed write, lifetime ceiling,
 * and the fail-closed deadline-refusal arm. A release callable that is not
 * idempotent is a gauge leak waiting to happen; the controller hands out the
 * once-guarded form precisely so the two teardown paths below (finish and the
 * chained onClose, which can BOTH run for one stream) cannot double-decrement.
 *
 * ## Revocation law: authorized once at open, safe only because it is silent
 *
 * The PAT is validated exactly once, by
 * {@see \Phlix\Hub\Http\Controllers\McpController::stream()}, before the head
 * is written. A token revoked afterwards does NOT tear the live stream down:
 * it runs to its {@see $maxSeconds} ceiling and the client reconnects — and
 * only then is it refused. That window is acceptable because of one property,
 * and one property only: after the head this stream writes NOTHING BUT SSE
 * comments and the `retry:` hint, which every conformant parser discards. A
 * revoked-but-live stream therefore discloses nothing, and tool capability
 * rides `POST /mcp`, which re-authenticates every request. The moment that
 * stops being true the containment promise breaks, so the law is:
 *
 *  - server-initiated payloads require a per-write revocation check.
 *
 * The law is pinned by tests, not prose: the `SseRevocationLifetime` tests in
 * `tests/Unit/Mcp/McpSseStreamTest.php` classify every frame this class can
 * write by itself (only `:` comments and `retry:` are admitted) and census
 * `src/` for any producer of {@see message()} — the day a push path lands,
 * that census reddens and its author must implement the per-write check (or
 * revalidate in the keep-alive tick) before the payload ships.
 *
 * The keep-alive-recheck arm was declined deliberately: it puts a database
 * round trip every {@see DEFAULT_KEEPALIVE_SECONDS} on a channel that
 * carries no data, and there is nothing to recheck WITH inside the stream —
 * {@see \Phlix\Hub\Mcp\McpTokenService::validate()} takes the plaintext
 * credential the connection never holds after open, and an id-based liveness
 * query would mean new McpTokenService API.
 *
 * @package Phlix\Hub\Mcp
 * @since   S63 (MCP SSE/protocol correctness + flagged playback tool)
 */
final class McpSseStream
{
    /** Seconds between keep-alive comments. */
    public const int DEFAULT_KEEPALIVE_SECONDS = 15;

    /**
     * Hard ceiling on one stream's lifetime, in seconds.
     *
     * Fifteen minutes: long enough that a working agent is not churning
     * connections, short enough that an abandoned one is reclaimed while the
     * worker is still the same process. The client is told to reconnect after
     * {@see RETRY_MS}, so the ceiling is invisible to a conformant client.
     */
    public const int DEFAULT_MAX_SECONDS = 900;

    /** The `retry:` hint (milliseconds) sent once at stream open. */
    public const int RETRY_MS = 3000;

    /**
     * @param McpStreamTimers $timers          Event-loop timers.
     * @param int             $keepaliveSeconds Keep-alive period.
     * @param int             $maxSeconds       Lifetime ceiling.
     */
    public function __construct(
        private readonly McpStreamTimers $timers,
        private readonly int $keepaliveSeconds = self::DEFAULT_KEEPALIVE_SECONDS,
        private readonly int $maxSeconds = self::DEFAULT_MAX_SECONDS,
    ) {
    }

    /**
     * The effective lifetime ceiling of streams this instance opens, in seconds
     * (the configured value, not the constant). Read by
     * {@see \Phlix\Hub\Http\Controllers\McpController::stream()} to put an
     * honest upper bound on `Retry-After` in the over-cap refusal: a slot is
     * guaranteed to free no later than a live stream's ceiling, whatever the
     * clients do.
     */
    public function maxSeconds(): int
    {
        return $this->maxSeconds;
    }

    /**
     * The response head an SSE stream must carry.
     *
     * `X-Accel-Buffering: no` is a hint for any operator-fronting
     * nginx-family proxy (the hub image ships none since `docker/nginx.conf`
     * was deleted — it only takes effect when one sits in front), which
     * would otherwise buffer the stream and deliver every frame at once —
     * turning a live channel into a batch at close. `no-store` is on the
     * `Cache-Control` because an intermediary that cached this would replay a
     * dead session to the next client.
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return [
            // Spelled bare, with no `; charset=utf-8` parameter. SSE is defined
            // as UTF-8 so the parameter carries nothing, and the bare spelling
            // is the one `Workerman\Protocols\Http\Response::__toString()`
            // recognises for its own event-stream branch — a `===` comparison
            // that a parameter would silently miss.
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
            'Transfer-Encoding' => 'chunked',
            // This head bypasses {@see \Phlix\Hub\Http\Response::toWorkermanResponse()},
            // which stamps the hub's central security defaults; restate the one
            // that applies here — browsers must not MIME-sniff these frames.
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    /**
     * An SSE comment frame — ignored by every conformant parser, so it is the
     * only thing that may be sent on a channel with no JSON-RPC to carry.
     *
     * @param string $text Comment text. CR/LF are stripped: a newline here
     *        would end the comment and let the remainder be read as a field.
     */
    public static function comment(string $text): string
    {
        return ': ' . str_replace(["\r", "\n"], ' ', $text) . "\n\n";
    }

    /**
     * The `retry:` field, telling the client how long to wait before
     * reconnecting after the lifetime ceiling closes the stream.
     */
    public static function retry(int $milliseconds): string
    {
        return 'retry: ' . $milliseconds . "\n\n";
    }

    /**
     * A JSON-RPC message frame.
     *
     * Nothing calls this today — the hub has no server-initiated message (see
     * the class docblock). It exists so that the day it does, the framing is
     * already correct and already tested, rather than invented under pressure.
     * The `data:` payload is single-line because {@see json_encode()} without
     * `JSON_PRETTY_PRINT` emits no newline; a multi-line payload would need one
     * `data:` line per line.
     *
     * @param array<string, mixed> $envelope A JSON-RPC 2.0 envelope.
     *
     * @throws \JsonException When the envelope cannot be encoded.
     */
    public static function message(array $envelope): string
    {
        return "event: message\ndata: "
            . json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            . "\n\n";
    }

    /**
     * The bytes written the instant the stream opens: head, `retry:` hint, and
     * an opening comment so a proxy that waits for first bytes releases at once.
     *
     * Separated from {@see open()} so a test can assert the wire format without
     * installing timers.
     */
    public static function opening(): string
    {
        return (string) new Chunk(self::retry(self::RETRY_MS))
            . (string) new Chunk(self::comment('phlix-hub MCP event stream open'));
    }

    /**
     * Take ownership of `$connection` and run the stream on it.
     *
     * Authorization here is for OPENING the stream, not for its whole
     * lifetime: a PAT revoked mid-stream keeps this socket alive until the
     * ceiling, which is safe only while everything written below is a comment
     * or a `retry:` hint. See the class docblock's revocation law —
     * server-initiated payloads require a per-write revocation check.
     *
     * @param TcpConnection      $connection The live browser/client connection.
     * @param callable|null      $onRelease  Slot-return handed down by
     *        {@see \Phlix\Hub\Mcp\McpSseConcurrencyGauge::releaseOnce()} for an
     *        ADMITTED stream: this class calls it on every way a stream ends
     *        (hang-up, failed write, lifetime ceiling, fail-closed refusal) and
     *        the once-guard makes the double call the finish+onClose pair can
     *        produce inert. `null` means the stream owns no reservation (the
     *        pre-S-identity-008 shape, still valid for any other caller).
     */
    public function open(TcpConnection $connection, ?callable $onRelease = null): void
    {
        // A throw anywhere below BEFORE the teardown handlers are wired would
        // strand the caller's reservation for the life of the worker — and the
        // head writes at the top of runStream() are exactly where a client that
        // reset mid-dispatch makes one, which is the flood this gauge exists to
        // bound. The once-guard makes a release here inert whenever a wired
        // handler already returned the slot, so releasing on EVERY escaped
        // throwable is safe; the rethrow leaves the error where the HTTP
        // worker's streaming backstop expects it (the producer catch in
        // `Application`, which force-closes the connection).
        try {
            $this->runStream($connection, $onRelease);
        } catch (Throwable $failure) {
            if ($onRelease !== null) {
                $onRelease();
            }

            throw $failure;
        }
    }

    /**
     * The stream body {@see open()} guards: writes the head, installs both
     * timers and the chained close handler, and owns the socket from here on.
     *
     * Split from {@see open()} only so the reservation-return-on-throw above has
     * somewhere to sit without re-indenting a hundred lines of lifecycle; the
     * behaviour of this body is exactly the one the class docblock describes.
     */
    private function runStream(TcpConnection $connection, ?callable $onRelease): void
    {
        $connection->send((string) new WorkermanResponse(200, self::headers(), ''), true);
        $connection->send(self::opening(), true);

        // Per-stream state, by reference in the closures below — never on
        // `$this`, which is shared by every concurrent stream.
        $closed = false;
        /** @var list<int> $timerIds */
        $timerIds = [];

        $cancel = function () use (&$timerIds): void {
            foreach ($timerIds as $timerId) {
                $this->timers->del($timerId);
            }
            $timerIds = [];
        };

        $finish = static function () use ($connection, &$closed, $cancel, $onRelease): void {
            if ($closed) {
                return;
            }
            $closed = true;
            $cancel();
            // The reservation goes back before the socket does: `$connection->close()`
            // below fires `onClose`, whose release call is guarded inert by the
            // once-wrapper, so THIS is the call that actually frees the slot on
            // every self-initiated teardown.
            if ($onRelease !== null) {
                $onRelease();
            }
            // Terminating zero-length chunk, then close: a client that sees the
            // terminator knows the response ENDED rather than that the socket
            // broke, and reconnects on the `retry:` hint instead of erroring.
            $connection->send((string) new Chunk(''), true);
            $connection->close();
        };

        $keepalive = static function () use ($connection, &$closed, $finish): void {
            if ($closed) {
                return;
            }
            try {
                $failed = $connection->send((string) new Chunk(self::comment('keep-alive')), true) === false;
            } catch (Throwable) {
                // A throwing write is the same event as a `false` return: the
                // socket is gone. The barrier keeps the exception INSIDE the
                // stream — the chained-onClose wrapper below is the in-house
                // precedent for exactly this containment — because this
                // callback runs from the event loop every
                // {@see $keepaliveSeconds}: an escape here is not one bad
                // frame, it is a repeated throw into the worker that serves
                // every other connection, with this stream's timers and
                // socket left half-alive behind it.
                $failed = true;
            }
            if ($failed) {
                // The socket is gone. Stop rather than keep firing at it.
                $finish();
            }
        };

        $keepaliveId = $this->timers->add($this->keepaliveSeconds, $keepalive, true);
        if ($keepaliveId !== false) {
            $timerIds[] = $keepaliveId;
        }
        $deadlineId = $this->timers->add($this->maxSeconds, $finish, false);
        if ($deadlineId !== false) {
            $timerIds[] = $deadlineId;
        } else {
            // Fail CLOSED, unlike the keep-alive arm above. The keep-alive is a
            // nicety whose absence merely degrades the stream; the deadline is
            // the containment promise documented on the class — the only thing
            // standing between an idle client and a connection that lives for
            // the whole life of the worker. Running "without it" after the head
            // is already on the wire would be a silent 200-zombie: boundless
            // lifetime, and the keep-alive arm now the only guard, precisely
            // for clients that never read. Close the stream immediately and
            // record the breach loudly — a reconnecting client (the whole point
            // of the `retry:` hint) gets a properly capped stream next dial.
            LoggerFactory::get(LogChannels::HTTP)->error(
                'MCP SSE stream lifetime deadline could not be scheduled; closing the stream fail-closed.',
            );
            $finish();
        }

        // Cancel on hang-up. The previous handler is CHAINED, not replaced:
        // another layer may already own this connection's close, and silently
        // dropping its callback is how a resource leak is introduced while
        // fixing one. `TcpConnection::$onClose` is an untyped public property,
        // so it is narrowed to `callable|null` HERE rather than carried into the
        // closure as a `mixed` — a mixed binding is what errorLevel 1 forbids
        // and what the inferred-types percentage counts.
        $previousOnClose = is_callable($connection->onClose) ? $connection->onClose : null;
        $connection->onClose = static function (TcpConnection $conn) use (
            &$closed,
            $cancel,
            $onRelease,
            $previousOnClose
        ): void {
            $closed = true;
            $cancel();
            // The hang-up arm's release. When the stream ended through
            // `$finish()` above, Workerman's own close() call routed here too
            // and this second call is the inert half of the once-guard; when
            // the CLIENT hung up, this is the only call and the slot is freed
            // without waiting for a deadline that will never fire.
            if ($onRelease !== null) {
                $onRelease();
            }
            if ($previousOnClose !== null) {
                try {
                    $previousOnClose($conn);
                } catch (Throwable) {
                    // A failing predecessor must not prevent our cancellation,
                    // which has already happened above.
                }
            }
        };
    }
}
