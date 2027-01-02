<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Mcp;

use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Mcp\McpSseConcurrencyGauge;
use Phlix\Hub\Mcp\McpSseStream;
use Phlix\Hub\Mcp\McpStreamTimers;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\RecordingStreamTimers;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\Connection\TcpConnection;

use function bin2hex;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function hexdec;
use function implode;
use function is_string;
use function json_decode;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rmdir;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Unit tests for {@see McpSseStream} — the `GET /mcp` transport (S63).
 *
 * ## What this suite is really about
 *
 * Two things, and they are of different kinds.
 *
 * The first is WIRE FORMAT: SSE is a line protocol with exactly two structural
 * rules (a frame ends at a blank line; a `:`-leading line is a comment). Both
 * are easy to get subtly wrong and impossible to notice by eye in a chunked
 * body, so they are asserted on the bytes.
 *
 * The second, and the one that would actually cause an incident, is TIMER
 * LIFECYCLE. This runs in a Workerman worker that never restarts, so a timer
 * that outlives its connection leaks once per dropped client and then writes to
 * a dead socket forever. Nothing about that is visible in a passing integration
 * test — the stream works fine; it is the cleanup that does not. So the timers
 * are driven by hand ({@see RecordingStreamTimers}) and the cancellations are
 * asserted directly.
 *
 * @package Phlix\Hub\Tests\Unit\Mcp
 */
final class McpSseStreamTest extends TestCase
{
    // The deadline-fail arm logs through LoggerFactory; its statics are
    // process-global, so this class isolates them like every other suite that
    // touches the factory (see LoggerFactoryIsolation).
    use LoggerFactoryIsolation;

    // The S-identity-008 release tests admit against a real gauge, so they need
    // a token id to key it by. Any opaque string works — the gauge never parses
    // it.
    private const string TOKEN = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    // ------------------------------------------------------------------
    // Wire format
    // ------------------------------------------------------------------

    public function testTheHeadersDeclareAnUnbufferedEventStream(): void
    {
        $headers = McpSseStream::headers();

        self::assertSame('text/event-stream', $headers['Content-Type'] ?? null);
        self::assertSame('chunked', $headers['Transfer-Encoding'] ?? null);
        self::assertSame('no', $headers['X-Accel-Buffering'] ?? null, 'nginx would otherwise batch the stream.');
        self::assertStringContainsString('no-store', strtolower($headers['Cache-Control'] ?? ''));
    }

    /**
     * The `Content-Type` must be the BARE media type.
     *
     * `Workerman\Protocols\Http\Response::__toString()` branches on
     * `$headers['Content-Type'] === 'text/event-stream'` — an equality test, so
     * a `; charset=utf-8` parameter would silently miss it. The value is
     * asserted exactly rather than with `assertStringContainsString`, because
     * `'text/event-stream'` is a substring of every spelling that would NOT hit
     * that branch.
     */
    public function testTheContentTypeIsBareSoWorkermansOwnSseBranchMatches(): void
    {
        self::assertSame('text/event-stream', McpSseStream::headers()['Content-Type'] ?? null);
    }

    public function testACommentFrameIsAColonLineTerminatedByABlankLine(): void
    {
        $frame = McpSseStream::comment('hello');

        self::assertSame(": hello\n\n", $frame);
        self::assertTrue(str_starts_with($frame, ':'), 'an SSE comment must lead with a colon or it is a field.');
    }

    /**
     * A newline inside a comment would END the comment and let the rest of the
     * text be parsed as an SSE FIELD — an injection into the protocol. Both CR
     * and LF are neutralised.
     */
    public function testACommentCannotInjectAField(): void
    {
        $frame = McpSseStream::comment("ok\ndata: {\"jsonrpc\":\"2.0\"}\r\nevent: message");

        self::assertSame(1, substr_count($frame, "\n\n"), 'the comment produced more than one frame.');
        self::assertStringNotContainsString("\ndata:", $frame);
        self::assertStringNotContainsString("\nevent:", $frame);
    }

    public function testTheRetryFieldIsAWholeFrame(): void
    {
        self::assertSame("retry: 3000\n\n", McpSseStream::retry(3000));
    }

    /**
     * The message framing exists for the first server-initiated notification,
     * which does not exist yet. It is tested now so that framing is not invented
     * under pressure later — and because a `data:` payload spanning two lines
     * would be parsed as two frames, which is the failure it is easiest to ship.
     */
    public function testAMessageFrameCarriesTheEnvelopeOnOneDataLine(): void
    {
        $frame = McpSseStream::message(['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']);

        self::assertStringStartsWith("event: message\ndata: ", $frame);
        self::assertStringEndsWith("\n\n", $frame);
        self::assertSame(1, substr_count($frame, "\n\n"));

        $payload = substr($frame, strlen("event: message\ndata: "), -2);
        self::assertStringNotContainsString(
            "\n",
            $payload,
            'the payload spans multiple lines, so an SSE parser would read it as two frames.',
        );
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($payload, true);
        self::assertIsArray($decoded, 'the data line is not valid JSON: ' . $payload);
        self::assertSame('2.0', $decoded['jsonrpc'] ?? null);
    }

    /**
     * The opening bytes carry the reconnect hint AND a comment, so an
     * intermediary waiting for first bytes releases at once instead of holding
     * the connection until the first keep-alive 15 seconds later.
     */
    public function testTheOpeningBytesCarryARetryHintAndAComment(): void
    {
        $opening = McpSseStream::opening();

        self::assertStringContainsString('retry: ' . McpSseStream::RETRY_MS, $opening);
        self::assertStringContainsString(': phlix-hub MCP event stream open', $opening);
    }

    // ------------------------------------------------------------------
    // Opening a stream
    // ------------------------------------------------------------------

    public function testOpeningWritesAHeadThenTheOpeningFrames(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);

        (new McpSseStream($timers))->open($connection);

        self::assertStringStartsWith('HTTP/1.1 200 OK', $written);
        self::assertStringContainsString("Content-Type: text/event-stream\r\n", $written);
        self::assertStringContainsString("Transfer-Encoding: chunked\r\n", $written);
        self::assertStringContainsString('retry: ' . McpSseStream::RETRY_MS, $written);
        self::assertStringNotContainsString(
            'Content-Length',
            $written,
            'a Content-Length on an open-ended stream would truncate it at the declared length.',
        );
    }

    /**
     * Exactly two timers: a repeating keep-alive and a one-shot deadline.
     */
    public function testOpeningSchedulesARepeatingKeepaliveAndAOneShotDeadline(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';

        (new McpSseStream($timers, 15, 900))->open($this->connection($written));

        self::assertSame(
            [
                ['interval' => 15, 'persistent' => true],
                ['interval' => 900, 'persistent' => false],
            ],
            $timers->scheduled,
        );
    }

    public function testTheKeepaliveWritesACommentFrame(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        (new McpSseStream($timers))->open($this->connection($written));

        $keepaliveId = $timers->firstLiveIdWithPersistence(true);
        self::assertNotNull($keepaliveId, 'no repeating timer was scheduled.');

        $before = $written;
        self::assertTrue($timers->fire($keepaliveId));

        $added = substr($written, strlen($before));
        self::assertStringContainsString(': keep-alive', $added);
        self::assertStringNotContainsString('data:', $added, 'the quiet stream must never emit a message frame.');
    }

    /**
     * The deadline closes the stream CLEANLY: a terminating zero-length chunk
     * first, then the socket. A client that sees the terminator knows the
     * response ended and reconnects on the `retry:` hint; one that sees a bare
     * socket reset reports an error.
     */
    public function testTheDeadlineTerminatesTheStreamAndClosesTheConnection(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);
        $connection->expects(self::once())->method('close');

        (new McpSseStream($timers))->open($connection);

        $deadlineId = $timers->firstLiveIdWithPersistence(false);
        self::assertNotNull($deadlineId);

        $before = strlen($written);
        self::assertTrue($timers->fire($deadlineId));

        self::assertStringContainsString("0\r\n\r\n", substr($written, $before), 'no terminating chunk was sent.');
    }

    // ------------------------------------------------------------------
    // Timer lifecycle — the leak the class exists to avoid
    // ------------------------------------------------------------------

    /**
     * A client hang-up cancels BOTH timers.
     *
     * This is the assertion that matters most in a resident-memory worker. The
     * `onClose` hook is invoked the way Workerman invokes it, and both scheduled
     * ids must have been cancelled.
     */
    public function testAClientHangupCancelsEveryTimer(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);

        (new McpSseStream($timers))->open($connection);

        self::assertCount(2, $timers->live, 'the fixture did not schedule the timers it is about to check.');

        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);

        self::assertSame([], $timers->live, 'a timer outlived its connection — that is a leak per dropped client.');
        self::assertCount(2, $timers->cancelled);
    }

    /**
     * ...and the keep-alive is INERT afterwards: a timer that somehow fires
     * after close must not write to a dead socket.
     */
    public function testTheKeepaliveWritesNothingAfterClose(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);
        $stream = new McpSseStream($timers);
        $stream->open($connection);

        $keepaliveId = $timers->firstLiveIdWithPersistence(true);
        self::assertNotNull($keepaliveId);
        $keepalive = $timers->live[$keepaliveId]['callback'];

        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);

        $before = $written;
        $keepalive();

        self::assertSame($before, $written, 'the keep-alive wrote to a closed connection.');
    }

    /**
     * The previous `onClose` handler is CHAINED, not replaced.
     *
     * Another layer may already own this connection's close. Silently dropping
     * its callback would introduce a leak while fixing one — the exact shape
     * that makes a "cleanup" change a regression.
     */
    public function testAPreExistingOncloseHandlerIsStillInvoked(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);

        $predecessorRan = false;
        $connection->onClose = static function () use (&$predecessorRan): void {
            $predecessorRan = true;
        };

        (new McpSseStream($timers))->open($connection);
        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);

        self::assertTrue($predecessorRan, 'the pre-existing onClose handler was discarded.');
        self::assertSame([], $timers->live);
    }

    /**
     * ...and a THROWING predecessor still leaves the timers cancelled. The
     * cancellation happens first precisely so it cannot be skipped by somebody
     * else's bug.
     */
    public function testAThrowingPredecessorDoesNotPreventCancellation(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);
        $connection->onClose = static function (): void {
            throw new \RuntimeException('predecessor exploded');
        };

        (new McpSseStream($timers))->open($connection);
        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);

        self::assertSame([], $timers->live);
    }

    /**
     * A failed keep-alive WRITE terminates the stream rather than firing at a
     * dead socket every 15 seconds until the deadline.
     */
    public function testAFailedKeepaliveWriteTerminatesTheStream(): void
    {
        $timers = new RecordingStreamTimers();
        $sends = 0;
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(
            static function () use (&$sends): bool {
                $sends++;
                // The head and the opening frame succeed; everything after the
                // client has gone fails.
                return $sends <= 2;
            },
        );
        $connection->expects(self::once())->method('close');

        (new McpSseStream($timers))->open($connection);

        $keepaliveId = $timers->firstLiveIdWithPersistence(true);
        self::assertNotNull($keepaliveId);
        self::assertTrue($timers->fire($keepaliveId));

        self::assertSame([], $timers->live, 'a dead socket left its timers running.');
    }

    /**
     * If timers cannot be scheduled at all — the "no event loop" degradation
     * {@see \Phlix\Hub\Mcp\WorkermanStreamTimers} reports as `false` — the
     * stream still OPENS and still writes its head, no bogus id is recorded
     * for cancellation, and the refused DEADLINE arm closes it fail-closed
     * (see testSseTimerFailClosedWhenDeadlineCannotBeScheduled — the breach
     * logging lives there; here the factory is pinned to the no-handler
     * state so that error call cannot resolve against another suite's
     * memoised sink under `executionOrder="random"`).
     *
     * The alternative (throwing) would take down the request that was being
     * served over a keep-alive that is a nicety.
     */
    public function testAStreamStillOpensWhenNoTimerCanBeScheduled(): void
    {
        LoggerFactory::reset();
        $timers = new RecordingStreamTimers(refuse: true);
        $written = '';
        $connection = $this->connection($written);
        $connection->expects(self::once())->method('close');

        (new McpSseStream($timers))->open($connection);

        self::assertStringStartsWith('HTTP/1.1 200 OK', $written);
        self::assertSame([], $timers->live);
        self::assertStringContainsString(
            "0\r\n\r\n",
            $written,
            'the refused deadline must still terminate the stream cleanly.',
        );

        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);
        self::assertSame([], $timers->cancelled, 'a timer that was never scheduled must not be cancelled.');
    }

    /**
     * S-hub-identity-12 / finding phlix-hub-identity-010: a REFUSED DEADLINE
     * is not a degradation, it is a containment breach. The head is already
     * on the wire, the client is waiting, and the lifetime ceiling — the only
     * thing bounding an idle, never-reading client — just failed to install.
     * The stream must therefore close itself IMMEDIATELY (terminating chunk +
     * close, the same clean shape the deadline itself uses), must cancel the
     * keep-alive it did schedule, and must record the breach loudly through
     * LoggerFactory rather than vanish it. Pre-cure this ERRORS: no close,
     * keep-alive left running, silent 200-zombie for the life of the worker.
     */
    public function testSseTimerFailClosedWhenDeadlineCannotBeScheduled(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-ssetimers-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $logFile = (string) tempnam($dir, 'log-');
        file_put_contents(
            $dir . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $logFile . "', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($dir . '/logger.php');

        try {
            // The keep-alive arm schedules normally; ONLY the one-shot deadline
            // is refused — exactly the asymmetric failure the two arms must
            // treat asymmetrically.
            $timers = new class implements McpStreamTimers {
                /** @var array<int, callable> */
                public array $live = [];

                /** @var list<int> */
                public array $cancelled = [];

                private int $nextId = 1;

                #[\Override]
                public function add(int $intervalSeconds, callable $callback, bool $persistent): int|false
                {
                    if (!$persistent) {
                        return false;
                    }
                    $id = $this->nextId++;
                    $this->live[$id] = $callback;

                    return $id;
                }

                #[\Override]
                public function del(int $timerId): void
                {
                    $this->cancelled[] = $timerId;
                    unset($this->live[$timerId]);
                }
            };

            $written = '';
            $connection = $this->connection($written);
            $connection->expects(self::once())->method('close');

            (new McpSseStream($timers, 15, 900))->open($connection);

            self::assertStringStartsWith('HTTP/1.1 200 OK', $written, 'the stream opened as documented...');
            self::assertStringContainsString(
                "0\r\n\r\n",
                $written,
                '...but a refused deadline left no terminating chunk — the close was not the clean one.',
            );
            self::assertSame(
                [1],
                $timers->cancelled,
                'the keep-alive survived the fail-closed teardown — that is a timer writing to a dead socket.',
            );
            self::assertSame([], $timers->live);

            $log = (string) file_get_contents($logFile);
            self::assertStringContainsString('lifetime deadline could not be scheduled', $log);
            self::assertStringContainsString('fail-closed', $log);
        } finally {
            LoggerFactory::reset();
            @unlink($logFile);
            @unlink($dir . '/logger.php');
            @rmdir($dir);
        }
    }

    /**
     * S-hub-identity-12 / finding phlix-hub-identity-021: a keep-alive write
     * that THROWS (not just returns false) must be CONTAINED — caught, then
     * the stream finishes. The chained-onClose wrapper is the in-house
     * precedent for exactly this Throwable barrier. Without it, the exception
     * escapes into the event loop every {@see McpSseStream::DEFAULT_KEEPALIVE_SECONDS}
     * with this stream's timers and socket left half-alive — a repeated throw
     * in the worker that serves every other connection. Pre-cure this ERRORS
     * with the raw RuntimeException.
     */
    public function testSseTimerFailClosedWhenKeepaliveSendThrows(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(
            /** @param mixed $payload */
            static function (mixed $payload) use (&$written): bool {
                // Discriminate on the comment FRAME (`: keep-alive\n`), not the
                // bare word: the 200 head itself carries a `Connection:
                // keep-alive` header line, which must sail through untouched.
                if (is_string($payload) && str_contains($payload, ": keep-alive\n")) {
                    // The client is gone and this platform's send() reports it
                    // by throwing rather than returning false.
                    throw new \RuntimeException('send exploded on a dying socket');
                }
                if (is_string($payload)) {
                    $written .= $payload;
                }

                return true;
            },
        );
        $connection->expects(self::once())->method('close');

        (new McpSseStream($timers))->open($connection);

        $keepaliveId = $timers->firstLiveIdWithPersistence(true);
        self::assertNotNull($keepaliveId);

        $before = $written;
        self::assertTrue($timers->fire($keepaliveId));

        self::assertSame(
            [],
            $timers->live,
            'the throwing write escaped the barrier — its timers survived to fire at a dead socket.',
        );
        self::assertStringContainsString(
            "0\r\n\r\n",
            substr($written, strlen($before)),
            'the containment did not run finish() — the client got a socket reset, not a terminating chunk.',
        );
    }

    // ------------------------------------------------------------------
    // S-identity-008: the admission slot is returned on EVERY teardown path
    // ------------------------------------------------------------------

    /**
     * A client hang-up releases the reserved slot.
     *
     * The release is driven from the REAL gauge rather than a counting closure:
     * the once-guard that makes the finish()+onClose pair safe lives in
     * {@see McpSseConcurrencyGauge::releaseOnce()}, and a test that handed
     * `open()` an unguarded callback would be testing a shape the controller
     * never produces. Asserting on `liveStreams()` therefore proves the whole
     * admission/teardown seam, not just that something was called.
     */
    public function testAClientHangupReleasesTheAdmittedSlot(): void
    {
        $gauge = new McpSseConcurrencyGauge(2);
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);

        self::assertTrue($gauge->tryAdmit(self::TOKEN));
        self::assertSame(1, $gauge->liveStreams(self::TOKEN));

        (new McpSseStream($timers))->open($connection, $gauge->releaseOnce(self::TOKEN));
        self::assertSame(1, $gauge->liveStreams(self::TOKEN), 'the slot was released before the stream ended.');

        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);

        self::assertSame(0, $gauge->liveStreams(self::TOKEN), 'a hang-up did not return the reserved slot.');
    }

    /**
     * The lifetime-ceiling expiry releases the slot exactly once.
     *
     * `finish()` releases, and the `close()` it triggers routes back through
     * the chained onClose — a SECOND call for the same admission. The guard in
     * `releaseOnce()` is what makes that inert; with a raw decrement the count
     * would go to -1 (floored to 0 here, but the next admission would then be
     * the one that silently frees nothing), which is the budget-inflation
     * direction of the same bug a leak has in the other direction.
     */
    public function testTheDeadlineReleasesTheSlotExactlyOnce(): void
    {
        $gauge = new McpSseConcurrencyGauge(2);
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);
        $connection->method('close')->willReturnCallback(static function (): void {
        });

        self::assertTrue($gauge->tryAdmit(self::TOKEN));
        self::assertTrue($gauge->tryAdmit(self::TOKEN));

        (new McpSseStream($timers))->open($connection, $gauge->releaseOnce(self::TOKEN));

        $deadlineId = $timers->firstLiveIdWithPersistence(false);
        self::assertNotNull($deadlineId);
        self::assertTrue($timers->fire($deadlineId));

        self::assertSame(1, $gauge->liveStreams(self::TOKEN), 'the ceiling did not return exactly one slot.');

        // Workerman's close() fires onClose; the stream's own chained handler
        // runs and must find the guard already spent.
        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);

        self::assertSame(
            1,
            $gauge->liveStreams(self::TOKEN),
            'finish() and onClose each decremented — one admission released twice.',
        );
    }

    /**
     * A failed keep-alive write (the client vanished mid-stream) also returns
     * the slot: that path runs `finish()`, and a release wired only to onClose
     * would leak one slot per dead socket until the worker restarts.
     */
    public function testAFailedKeepaliveWriteReleasesTheSlot(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);
        $timers = new RecordingStreamTimers();
        $sends = 0;
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(
            static function () use (&$sends): bool {
                $sends++;
                return $sends <= 2;
            },
        );
        $connection->method('close')->willReturnCallback(static function (): void {
        });

        self::assertTrue($gauge->tryAdmit(self::TOKEN));

        (new McpSseStream($timers))->open($connection, $gauge->releaseOnce(self::TOKEN));

        $keepaliveId = $timers->firstLiveIdWithPersistence(true);
        self::assertNotNull($keepaliveId);
        self::assertTrue($timers->fire($keepaliveId));

        self::assertSame(0, $gauge->liveStreams(self::TOKEN), 'a dead socket left its admission reserved.');
    }

    /**
     * The fail-closed deadline-refusal arm returns the slot too. The stream
     * never became usable, so keeping its reservation would be a permanent leak
     * caused by a refusal to serve. (LoggerFactory is isolated by this class's
     * trait, exactly as the sibling fail-closed test does.)
     */
    public function testTheFailClosedDeadlineRefusalReleasesTheSlot(): void
    {
        LoggerFactory::reset();
        $gauge = new McpSseConcurrencyGauge(1);
        $timers = new RecordingStreamTimers(refuse: true);
        $written = '';
        $connection = $this->connection($written);
        $connection->expects(self::once())->method('close');

        self::assertTrue($gauge->tryAdmit(self::TOKEN));

        (new McpSseStream($timers))->open($connection, $gauge->releaseOnce(self::TOKEN));

        self::assertStringContainsString("0\r\n\r\n", $written);
        self::assertSame(0, $gauge->liveStreams(self::TOKEN), 'a stream that closed itself fail-closed kept its slot.');
    }

    /**
     * A stream opened with no release callable (the pre-S-identity-008 shape)
     * still tears down cleanly — the parameter is genuinely optional and every
     * existing lifecycle assertion above holds for that shape too.
     */
    public function testAStreamWithoutAReleaseStillTearsDown(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);

        (new McpSseStream($timers))->open($connection);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $written);

        self::assertIsCallable($connection->onClose);
        ($connection->onClose)($connection);

        self::assertSame([], $timers->live);
    }

    /**
     * A throw WHILE THE HEAD IS BEING WRITTEN returns the slot and rethrows.
     *
     * This is the leak path the guard in {@see McpSseStream::open()} exists for.
     * A client that resets between the admission and the first `send()` throws
     * BEFORE the timers and the chained `onClose` are installed — so neither of
     * the two teardown arms that release a slot exists yet, and the reservation
     * would be stranded for the whole life of the worker. A flood of such
     * clients is precisely the flood this gauge was added to bound, so the
     * stranding is not a corner case: `cap` broken dials would take the token
     * permanently offline. The error must still reach the producer's catch in
     * `Application` (which force-closes the socket), so the guard rethrows
     * rather than swallowing.
     */
    public function testAThrowWhileWritingTheHeadReleasesTheSlotAndRethrows(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);
        $timers = new RecordingStreamTimers();
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willThrowException(new RuntimeException('client reset mid-dispatch'));

        self::assertTrue($gauge->tryAdmit(self::TOKEN));

        try {
            (new McpSseStream($timers))->open($connection, $gauge->releaseOnce(self::TOKEN));
            self::fail('the head-write failure was swallowed instead of rethrown to the producer catch.');
        } catch (RuntimeException $failure) {
            self::assertSame('client reset mid-dispatch', $failure->getMessage());
        }

        self::assertSame(0, $gauge->liveStreams(self::TOKEN), 'a stream that died writing its head kept its slot.');
        self::assertSame([], $timers->live, 'a throw before the timers were installed scheduled one anyway.');
    }

    // ------------------------------------------------------------------
    // Anti-vacuity
    // ------------------------------------------------------------------

    /**
     * The stream must never emit a JSON-RPC `data:` frame on its own.
     *
     * The hub has nothing to push (`tools.listChanged: false`, no resources, no
     * prompts, no subscriptions), and a non-JSON-RPC `data:` frame on this
     * channel is a protocol violation the client may disconnect over. Asserted
     * over the whole lifecycle — open, keep-alive, close — rather than at one
     * instant.
     */
    public function testNothingTheStreamEmitsByItselfIsADataFrame(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);

        $stream = new McpSseStream($timers);
        $stream->open($connection);
        $keepaliveId = $timers->firstLiveIdWithPersistence(true);
        self::assertNotNull($keepaliveId);
        $timers->fire($keepaliveId);
        $timers->fire($keepaliveId);
        $deadlineId = $timers->firstLiveIdWithPersistence(false);
        self::assertNotNull($deadlineId);
        $timers->fire($deadlineId);

        self::assertFalse(str_contains($written, 'data:'), 'the quiet stream fabricated a message.');
        self::assertFalse(str_contains($written, 'event:'), 'the quiet stream fabricated an event.');
        // ...and the run was not vacuous: real frames WERE written.
        self::assertGreaterThan(1, substr_count($written, ': keep-alive'));
    }

    // ------------------------------------------------------------------
    // Revocation law (S-hub-identity-13 / finding phlix-hub-identity-020)
    // ------------------------------------------------------------------

    /**
     * The revocation window — between open-time authentication and the
     * lifetime ceiling — is safe only because the stream is SILENT. Asserted
     * as a wire-shape census, not a substring absence: every frame written
     * over the whole window (open, two keep-alive ticks, ceiling teardown)
     * is unpacked from its HTTP chunk framing, and every SSE field line must
     * be a comment (`:`) or the `retry:` hint — the only kinds the class
     * docblock admits. The day a timer callback pushes a `data:`/`event:`/
     * `id:` payload into this window, this pin reddens before it ships.
     */
    public function testSseRevocationLifetimeWindowWritesNoPayloadFramesWhileTokenCouldBeRevoked(): void
    {
        $timers = new RecordingStreamTimers();
        $written = '';
        $connection = $this->connection($written);

        $stream = new McpSseStream($timers);
        $stream->open($connection);
        $keepaliveId = $timers->firstLiveIdWithPersistence(true);
        self::assertNotNull($keepaliveId);
        $timers->fire($keepaliveId);
        $timers->fire($keepaliveId);
        $deadlineId = $timers->firstLiveIdWithPersistence(false);
        self::assertNotNull($deadlineId);
        $timers->fire($deadlineId);

        $headEnd = strpos($written, "\r\n\r\n");
        self::assertIsInt($headEnd, 'no completed HTTP head — there is nothing to census.');
        $body = substr($written, $headEnd + 4);

        /** @var list<string> $frames */
        $frames = [];
        $sawTerminator = false;
        while ($body !== '') {
            $sizeEnd = strpos($body, "\r\n");
            self::assertIsInt($sizeEnd, 'chunked framing broken: a size line never ended.');
            $sizeHex = substr($body, 0, $sizeEnd);
            self::assertMatchesRegularExpression('/^[0-9a-f]+$/', $sizeHex, 'not a chunk size line.');
            $size = (int) hexdec($sizeHex);
            if ($size === 0) {
                self::assertSame(
                    "\r\n",
                    substr($body, $sizeEnd + 2),
                    'the zero chunk must be the last write on the wire.',
                );
                $sawTerminator = true;
                break;
            }
            $payloadStart = $sizeEnd + 2;
            $payload = substr($body, $payloadStart, $size);
            self::assertSame(
                "\r\n",
                substr($body, $payloadStart + $size, 2),
                'chunk payload not terminated by CRLF.',
            );
            $body = substr($body, $payloadStart + $size + 2);
            foreach (explode("\n\n", $payload) as $frame) {
                if ($frame !== '') {
                    $frames[] = $frame;
                }
            }
        }

        self::assertTrue($sawTerminator, 'the censused window never ended in a terminating zero chunk.');
        self::assertNotEmpty($frames, 'the census window wrote no SSE frames at all — vacuous.');

        $keepaliveComments = 0;
        foreach ($frames as $frame) {
            foreach (explode("\n", $frame) as $line) {
                self::assertTrue(
                    str_starts_with($line, ':') || preg_match('/^retry: \d+$/', $line) === 1,
                    'the revocation window wrote a field no silent stream may write: ' . $line,
                );
                if ($line === ': keep-alive') {
                    $keepaliveComments++;
                }
            }
        }

        self::assertGreaterThanOrEqual(
            2,
            $keepaliveComments,
            'fewer than two keep-alive comments in the window — the ticks did not really run.',
        );
    }

    /**
     * The law itself is a documented artifact: if it is ever edited out of
     * the docblocks while the frame census still passes, the next reader of
     * this stream has no way to learn WHY the silence is load-bearing. Pin
     * the canonical sentence at its source seam.
     */
    public function testSseRevocationLifetimeLawIsDocumentedAtTheOpenSeam(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/src/Mcp/McpSseStream.php');
        self::assertIsString($src);
        self::assertStringContainsString(
            'server-initiated payloads require a per-write revocation check',
            $src,
            'the revocation law left the docblock while tests still pin the census it justifies.',
        );
    }

    /**
     * The frame census covers what McpSseStream writes BY ITSELF. The other
     * door is {@see McpSseStream::message()}: nothing in `src/` may call it
     * today, which is exactly why a revoked PAT cannot currently leak
     * anything down a live stream. Census the whole production tree — the
     * day a notification path adds its first producer, this pin reddens and
     * forces the per-write revocation check the class docblock demands.
     */
    public function testSseRevocationLifetimeMessageSeamHasNoProducerInSrc(): void
    {
        /** @var list<string> $producers */
        $producers = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if (is_string($contents) && preg_match('/\b(?:self|static|McpSseStream)::message\(/', $contents) === 1) {
                $producers[] = $file->getPathname();
            }
        }

        self::assertSame(
            [],
            $producers,
            'a producer of McpSseStream::message() entered src/ (' . implode(', ', $producers) . '). '
            . 'The SSE channel is no longer silent, and by the revocation law on the McpSseStream '
            . 'class docblock every payload write must re-check the token before it ships — '
            . 'implement that check with this census, never around it.',
        );
    }

    /**
     * A `TcpConnection` double that appends everything sent to `$sink`.
     *
     * @param string $sink Receives every byte written, by reference.
     */
    private function connection(string &$sink): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(
            static function (mixed $payload) use (&$sink): bool {
                if (!is_string($payload)) {
                    self::fail('the SSE stream must only write string frames');
                }
                $sink .= $payload;
                return true;
            },
        );

        return $connection;
    }
}
