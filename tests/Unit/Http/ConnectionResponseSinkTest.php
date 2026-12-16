<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http;

use Phlix\Hub\Application;
use Phlix\Hub\Http\ConnectionResponseSink;
use Phlix\Hub\Relay\TokenBucket;
use Phlix\Hub\Tests\Support\Http\RecordingSinkConnection;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\TcpConnection;
use Workerman\Coroutine\Channel;

use function count;
use function file_get_contents;
use function implode;
use function str_contains;
use function str_repeat;
use function substr_count;

final class ConnectionResponseSinkTest extends TestCase
{
        /**
     * A test double for the browser connection: records everything written and
     * every close() call, and lets a test force send() to fail (client gone).
     * Lives as a named class ({@see RecordingSinkConnection}) because Psalm
     * cannot parse a `TcpConnection&object{...}` intersection return type and
     * PSR-12 forbids a second class declaration in this file.
     */
    private function connection(bool $sendResult = true): RecordingSinkConnection
    {
        return new RecordingSinkConnection($sendResult);
    }

    public function testFixedLengthPreservesContentLengthAndStreamsRawBody(): void
    {
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Type' => 'video/mp2t', 'Content-Length' => '6']);
        $this->assertTrue($sink->body('foobar'));
        $sink->end();

        $written = $connection->written;
        $head = $written[0];
        $this->assertStringContainsString('HTTP/1.1 200 OK', $head);
        $this->assertStringContainsString('Content-Length: 6', $head);
        $this->assertStringContainsString('Content-Type: video/mp2t', $head);
        // Fixed-length framing: NOT chunked.
        $this->assertStringNotContainsString('Transfer-Encoding', $head);
        // Body streamed as raw bytes (no chunk-size prefix), and end() emits no
        // terminating chunk in fixed-length mode.
        $this->assertSame('foobar', $written[1]);
        $this->assertCount(2, $written);
    }

    public function testBytesStreamedCountsRawBodyBytesForFixedLength(): void
    {
        // HB-3.4 G1: bytesStreamed() is the authoritative on-the-wire download
        // total the bandwidth accounting meters — real body bytes, not headers.
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Type' => 'video/mp2t', 'Content-Length' => '6']);
        self::assertSame(0, $sink->bytesStreamed());
        $sink->body('foo');
        $sink->body('bar');
        $sink->end();

        // 6 raw body bytes ('foo' + 'bar'), independent of the head bytes.
        self::assertSame(6, $sink->bytesStreamed());
    }

    public function testBytesStreamedCountsRawBodyBytesForChunked(): void
    {
        // Chunked framing wraps each fragment in a chunk header on the wire, but
        // bytesStreamed() must count only the RAW body bytes (the download the
        // user actually received), not the chunk framing overhead.
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Type' => 'application/vnd.apple.mpegurl']);
        $sink->body('hello');
        $sink->body('worldwide');
        $sink->end();

        self::assertSame(14, $sink->bytesStreamed()); // 5 + 9
    }

    public function testBytesStreamedDoesNotCountAFailedSend(): void
    {
        // When the connection reports the body send failed (client gone), those
        // bytes never reached the wire and must not be metered.
        $connection = $this->connection(sendResult: false);
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Type' => 'video/mp2t', 'Content-Length' => '3']);
        self::assertFalse($sink->body('foo'));

        self::assertSame(0, $sink->bytesStreamed());
    }

    public function testUnknownLengthUsesChunkedTransferEncoding(): void
    {
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Type' => 'application/vnd.apple.mpegurl']);
        $sink->body('foo');
        $sink->end();

        $written = $connection->written;
        $this->assertStringContainsString('Transfer-Encoding: chunked', $written[0]);
        $this->assertStringNotContainsString('Content-Length', $written[0]);
        // Chunk framing: "3\r\nfoo\r\n" then the terminating "0\r\n\r\n".
        $this->assertSame("3\r\nfoo\r\n", $written[1]);
        $this->assertSame("0\r\n\r\n", $written[2]);
    }

    public function testPreservesContentRangeAnd206ForRangedRequests(): void
    {
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        // A direct-play Range seek: the server answers 206 + Content-Range +
        // Content-Length, all of which must survive the pass-through so <video>
        // seeking keeps working through the hub.
        $sink->head(206, [
            'Content-Type' => 'video/mp4',
            'Content-Length' => '5',
            'Content-Range' => 'bytes 10-14/1000',
            'Accept-Ranges' => 'bytes',
        ]);
        $sink->body('12345');
        $sink->end();

        $head = $connection->written[0];
        $this->assertStringContainsString('HTTP/1.1 206 Partial Content', $head);
        $this->assertStringContainsString('Content-Range: bytes 10-14/1000', $head);
        $this->assertStringContainsString('Content-Length: 5', $head);
    }

    public function testStripsHopByHopHeadersButKeepsContentLength(): void
    {
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, [
            'Content-Length' => '3',
            'Connection' => 'close',
            'Keep-Alive' => 'timeout=5',
            'Transfer-Encoding' => 'gzip',
            'X-Custom' => 'kept',
        ]);

        $head = $connection->written[0];
        $this->assertStringContainsString('Content-Length: 3', $head);
        $this->assertStringContainsString('X-Custom: kept', $head);
        // The inbound hop-by-hop values are dropped (the sink emits its own
        // Connection: keep-alive; the gzip Transfer-Encoding is not forwarded).
        $this->assertStringNotContainsString('Keep-Alive: timeout=5', $head);
        $this->assertStringNotContainsString('Transfer-Encoding: gzip', $head);
    }

    public function testBodyReportsFalseWhenTheConnectionSendFails(): void
    {
        $connection = $this->connection(sendResult: false);
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Length' => '3']);
        // send() returns false (client gone) → body() reports the downstream gone.
        $this->assertFalse($sink->body('abc'));
        // Once closed, further writes are no-ops that keep reporting gone.
        $this->assertFalse($sink->body('def'));
        // A fixed-length response that failed mid-write must not be left
        // keep-alive with fewer bytes than its declared Content-Length (finding
        // 3): the connection is force-closed rather than reused.
        $this->assertTrue($connection->closeCalled);
    }

    public function testHeadResponseIsNeverForceClosedForAShortBody(): void
    {
        // A HEAD response legitimately has zero body bytes regardless of its
        // Content-Length (RFC 9110 §9.3.2) — the short-body force-close
        // safeguard (finding 3) must not fire for it.
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection, 'HEAD');

        $sink->head(200, ['Content-Length' => '1000']);
        $sink->end();

        $this->assertFalse($connection->closeCalled);
    }

    public function testEndForceClosesAShortFixedLengthResponse(): void
    {
        // Models the relay-side inactivity/absolute-duration ceiling ending a
        // stream (RelayProxyManager::onTimeout()/touchStreamTimer()) before all
        // declared bytes arrived: end() must force-close rather than leave the
        // connection keep-alive with a short body (finding 3).
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Length' => '6']);
        $sink->body('abc'); // only half the declared 6 bytes
        $sink->end();

        $this->assertTrue($connection->closeCalled);
    }

    public function testEndDoesNotForceCloseACompleteFixedLengthResponse(): void
    {
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Length' => '6']);
        $sink->body('foobar');
        $sink->end();

        $this->assertFalse($connection->closeCalled);
    }

    public function testEndForceClosesAShortResponseWithLowercaseContentLength(): void
    {
        // F1: header names are case-insensitive (RFC 9110 §5). A relay that
        // emits `content-length` (all lowercase) must STILL arm the
        // short-body force-close safeguard — the old exact-case extraction
        // read `$filtered['Content-Length']`, missed the lowercase value, set
        // declaredLength = -1, and silently disarmed the safeguard.
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['content-type' => 'video/mp2t', 'content-length' => '6']);
        $sink->body('abc'); // only half the declared 6 bytes
        $sink->end();

        $this->assertTrue($connection->closeCalled);
    }

    public function testBodyParksOnBufferFullAndResumesOnceDrained(): void
    {
        // Regression for finding 5: proves the onBufferFull -> resume->pop() ->
        // onBufferDrain hand-off actually runs (the earlier tests never flip
        // `paused`, so this path was previously uncovered). PHPUnit has no real
        // event loop, so the drain is fired synchronously from inside send()
        // — the only way to exercise the hand-off without a live coroutine
        // scheduler — but it drives the exact same production code path
        // (`ConnectionResponseSink::body()`'s `$this->paused` branch).
        $connection = new class extends TcpConnection {
            /** @var list<string> */
            public array $written = [];
            public bool $closeCalled = false;

            public function __construct()
            {
            }

            #[\Override]
            public function send(mixed $sendBuffer, bool $raw = false): bool
            {
                if (!is_string($sendBuffer)) {
                    Assert::fail('the sink must only be sent string frames');
                }
                $this->written[] = $sendBuffer;
                if (count($this->written) === 2) {
                    // The body write fills the buffer, then immediately drains.
                    /** @var callable $onBufferFull */
                    $onBufferFull = $this->onBufferFull;
                    $onBufferFull();
                    /** @var callable $onBufferDrain */
                    $onBufferDrain = $this->onBufferDrain;
                    $onBufferDrain();
                }
                return true;
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCalled = true;
            }
        };

        $sink = new ConnectionResponseSink($connection);
        $sink->head(200, ['Content-Length' => '6']);
        // A resumed (drained) parked write is success, not abandonment.
        $this->assertTrue($sink->body('foobar'));
        $sink->end();
        $this->assertFalse($connection->closeCalled);
    }

    public function testBodyGivesUpAndForceClosesWhenDrainNeverArrives(): void
    {
        // Regression for finding 5: the abandon-while-paused path (drain never
        // comes) must report the downstream gone AND force-close (finding 3),
        // not just silently stop.
        $connection = new class extends TcpConnection {
            /** @var list<string> */
            public array $written = [];
            public bool $closeCalled = false;

            public function __construct()
            {
            }

            #[\Override]
            public function send(mixed $sendBuffer, bool $raw = false): bool
            {
                if (!is_string($sendBuffer)) {
                    Assert::fail('the sink must only be sent string frames');
                }
                $this->written[] = $sendBuffer;
                if (count($this->written) === 2) {
                    // Buffer fills and never drains.
                    /** @var callable $onBufferFull */
                    $onBufferFull = $this->onBufferFull;
                    $onBufferFull();
                }
                return true;
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCalled = true;
            }
        };

        $sink = new ConnectionResponseSink($connection);
        $sink->head(200, ['Content-Length' => '6']);
        // Only half the declared 6 bytes are written before the stall.
        $this->assertFalse($sink->body('foo'));
        $this->assertTrue($connection->closeCalled);

        // Once abandoned, further writes stay no-ops.
        $this->assertFalse($sink->body('bar'));
    }

    public function testAbortForceClosesTheConnectionAndDetachesTheHooks(): void
    {
        // The round-2 wire-corruption fix contract: after real bytes may have
        // been written, the bridge calls abort() (never end()) — it must
        // force-close the connection unconditionally and remove the
        // back-pressure hooks so a reused keep-alive socket does not inherit
        // this stream's callbacks.
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Length' => '100']);
        $sink->body('partial'); // fewer than the declared 100 bytes
        $sink->abort();

        $this->assertTrue($connection->closeCalled, 'abort() must force-close the connection');
        $this->assertNull($connection->onBufferFull, 'abort() must detach the buffer-full hook');
        $this->assertNull($connection->onBufferDrain, 'abort() must detach the buffer-drain hook');
    }

    public function testAbortAfterTheConnectionIsAlreadyClosedDoesNotCloseAgain(): void
    {
        // If the sink already force-closed (e.g. a send() failure mid-body),
        // a subsequent abort() from the bridge's exception path must be a no-op
        // that only detaches — not a second close() on a torn-down socket.
        $connection = new class extends TcpConnection {
            /** @var list<string> */
            public array $written = [];
            public int $closeCount = 0;

            public function __construct()
            {
            }

            #[\Override]
            public function send(mixed $sendBuffer, bool $raw = false): bool
            {
                if (!is_string($sendBuffer)) {
                    Assert::fail('the sink must only be sent string frames');
                }
                $this->written[] = $sendBuffer;
                return false; // client gone → body() force-closes + marks closed
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCount++;
            }
        };

        $sink = new ConnectionResponseSink($connection);
        $sink->head(200, ['Content-Length' => '6']);
        $this->assertFalse($sink->body('abc')); // send() fails → force-close (count 1)
        $this->assertSame(1, $connection->closeCount);

        // abort() now hits the already-closed early return: no second close().
        $sink->abort();
        $this->assertSame(1, $connection->closeCount, 'abort() must not close an already-closed connection again');
    }

    public function testAbortSwallowsACloseFailure(): void
    {
        // abort() is itself the error-recovery path (the caller has nowhere left
        // to route a failure), so a throw from close() must never escape it.
        $connection = new class extends TcpConnection {
            public function __construct()
            {
            }

            #[\Override]
            public function send(mixed $sendBuffer, bool $raw = false): bool
            {
                return true;
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                throw new \RuntimeException('socket already torn down');
            }
        };

        $sink = new ConnectionResponseSink($connection);
        $sink->head(200, ['Content-Length' => '6']);

        // Must not throw.
        $sink->abort();
        $this->assertNull($connection->onBufferFull, 'abort() must still detach even when close() throws');
    }

    public function testASecondHeadCallIsIgnored(): void
    {
        // head() is documented as called exactly once; a defensive second call
        // must be a no-op (not emit a second status line onto the wire).
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Length' => '3']);
        $sink->head(500, ['Content-Length' => '999']); // ignored

        $this->assertCount(1, $connection->written);
        $this->assertStringContainsString('HTTP/1.1 200 OK', $connection->written[0]);
        $this->assertStringNotContainsString('500', $connection->written[0]);
    }

    public function testEndAfterTheConnectionIsAlreadyClosedIsANoop(): void
    {
        // After a mid-body send() failure marked the sink closed, a late end()
        // must simply detach — no terminating write, no extra close().
        $connection = new class extends TcpConnection {
            /** @var list<string> */
            public array $written = [];
            public int $closeCount = 0;

            public function __construct()
            {
            }

            #[\Override]
            public function send(mixed $sendBuffer, bool $raw = false): bool
            {
                if (!is_string($sendBuffer)) {
                    Assert::fail('the sink must only be sent string frames');
                }
                $this->written[] = $sendBuffer;
                return false;
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCount++;
            }
        };

        $sink = new ConnectionResponseSink($connection);
        $sink->head(200, ['Content-Length' => '6']);
        $this->assertFalse($sink->body('abc')); // closes (count 1)
        $writesBeforeEnd = count($connection->written);

        $sink->end();
        $this->assertSame($writesBeforeEnd, count($connection->written), 'end() on a closed sink must not write');
        $this->assertSame(1, $connection->closeCount, 'end() on a closed sink must not close again');
        $this->assertNull($connection->onBufferFull, 'end() must detach even on the closed path');
    }

    public function testFixedLengthHeadDefaultsContentTypeWhenAbsent(): void
    {
        // A fixed-length response with no Content-Type must still get a valid
        // default so the browser is never left guessing the framing.
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, ['Content-Length' => '3']);

        $this->assertStringContainsString('Content-Type: application/octet-stream', $connection->written[0]);
        $this->assertStringContainsString('Connection: keep-alive', $connection->written[0]);
    }

    public function testBodyBeforeHeadIsIgnored(): void
    {
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        // Defensive: a body() before head() writes nothing and does not error.
        $this->assertTrue($sink->body('early'));
        $this->assertSame('', implode('', $connection->written));
    }

    public function testCrlfSmugglingHeadersAreDropped(): void
    {
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection);

        $sink->head(200, [
            'Content-Length' => '1',
            "X-Evil\r\nInjected" => 'x',
            'X-Bad' => "value\r\nInjected: 1",
        ]);

        $head = $connection->written[0];
        $this->assertFalse(str_contains($head, 'Injected'));
    }

    // ---------------------------------------------------------------------
    // Per-user bandwidth throttle (S43, phlix-docs docs/old/updates.md #50)
    // ---------------------------------------------------------------------

    public function testUnlimitedStreamIsNeverPaced(): void
    {
        // 0 = Unlimited → fromThrottleBps() returns null → the sink takes its
        // fast path: body() must never invoke the sleeper (no pacing overhead)
        // and streams every byte immediately.
        $bucket = TokenBucket::fromThrottleBps(0);
        $this->assertNull($bucket, '0 = Unlimited must yield no bucket');

        $connection = $this->connection();
        $sleeperCalls = 0;
        $sleeper = static function (float $seconds) use (&$sleeperCalls): void {
            $sleeperCalls++;
        };
        $sink = new ConnectionResponseSink($connection, 'GET', $bucket, $sleeper);

        $sink->head(200, ['Content-Type' => 'application/vnd.apple.mpegurl']);
        for ($i = 0; $i < 50; $i++) {
            $this->assertTrue($sink->body(str_repeat('y', 1000)));
        }
        $sink->end();

        $this->assertSame(0, $sleeperCalls, 'Unlimited (null bucket) must never pace');
        $this->assertSame(50 * 1000, $sink->bytesStreamed());
    }

    public function testThrottledBodyStreamIsPacedToTheConfiguredCap(): void
    {
        // Drive the token bucket deterministically: a virtual clock advanced ONLY
        // by the injected sleeper, so total elapsed == the time the pacing loop
        // chose to sleep — no real event loop, no wall-clock flakiness.
        $now = 1000.0;
        $slept = 0.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $sleeper = static function (float $seconds) use (&$now, &$slept): void {
            $now += $seconds;
            $slept += $seconds;
        };

        // 8000 bits/sec = 1000 bytes/sec cap, 1 s burst (1000 B capacity).
        $bucket = TokenBucket::fromThrottleBps(8000, $now);
        $this->assertNotNull($bucket);

        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection, 'GET', $bucket, $sleeper, $clock);

        // Chunked (no Content-Length) so we can stream many fragments freely
        // without tripping the fixed-length short-body safeguard.
        $sink->head(200, ['Content-Type' => 'application/vnd.apple.mpegurl']);

        $fragment = str_repeat('x', 100); // 100-byte fragments
        $fragments = 200;                 // 20 000 bytes total
        for ($i = 0; $i < $fragments; $i++) {
            $this->assertTrue($sink->body($fragment));
        }
        $sink->end();

        $bytes = $fragments * 100;
        $this->assertSame($bytes, $sink->bytesStreamed());

        // The stream was actually paced (a real, substantial virtual wait), not
        // let through instantly — this is the anti-tautology guard.
        $this->assertGreaterThan(0.0, $slept, 'a finite cap must pace (sleep) the stream');

        // Realised throughput must track the 1000 B/s cap. It sits slightly ABOVE
        // the cap for a finite run (the initial 1 s burst is delivered "for free")
        // and converges downward to the cap as the run grows; it is never far
        // below it. Assert a tight band around the configured cap.
        $realisedRate = $bytes / $slept;
        $this->assertGreaterThanOrEqual(1000.0 * 0.95, $realisedRate, 'throttle under-delivered vs cap');
        $this->assertLessThanOrEqual(1000.0 * 1.10, $realisedRate, 'throttle over-delivered vs cap');

        // Bounded memory: the sink buffers nothing — each fragment is passed
        // straight through as exactly one chunk write, so under sustained
        // over-rate the sink's footprint stays O(1). Writes = head (1) + one per
        // fragment + the terminating zero-chunk from end() (1) — none dropped,
        // duplicated, or accumulated.
        $this->assertSame($fragments + 2, count($connection->written));
    }

    public function testAThrottledStreamDoesNotAffectAConcurrentUnlimitedStream(): void
    {
        // Model two users multiplexed on one worker: each has its OWN sink +
        // bucket + clock. Throttling one must not pace the other — the throttle
        // is strictly per-connection state (no shared/static throttle).

        // User A — throttled at 1000 B/s.
        $aNow = 0.0;
        $aSlept = 0.0;
        $aClock = static function () use (&$aNow): float {
            return $aNow;
        };
        $aSleeper = static function (float $seconds) use (&$aNow, &$aSlept): void {
            $aNow += $seconds;
            $aSlept += $seconds;
        };
        $aConn = $this->connection();
        $aSink = new ConnectionResponseSink(
            $aConn,
            'GET',
            TokenBucket::fromThrottleBps(8000, $aNow),
            $aSleeper,
            $aClock,
        );

        // User B — Unlimited (null bucket). Its sleeper must NEVER fire.
        $bSleeperCalls = 0;
        $bSleeper = static function (float $seconds) use (&$bSleeperCalls): void {
            $bSleeperCalls++;
        };
        $bConn = $this->connection();
        $bSink = new ConnectionResponseSink(
            $bConn,
            'GET',
            TokenBucket::fromThrottleBps(0),
            $bSleeper,
        );

        $aSink->head(200, ['Content-Type' => 'application/vnd.apple.mpegurl']);
        $bSink->head(200, ['Content-Type' => 'application/vnd.apple.mpegurl']);

        // Interleave the two streams.
        $fragment = str_repeat('z', 500);
        for ($i = 0; $i < 60; $i++) {
            $this->assertTrue($aSink->body($fragment));
            $this->assertTrue($bSink->body($fragment));
        }
        $aSink->end();
        $bSink->end();

        // A was paced; B was never touched by A's throttle.
        $this->assertGreaterThan(0.0, $aSlept, 'the throttled stream must have been paced');
        $this->assertSame(0, $bSleeperCalls, 'the Unlimited concurrent stream must never be paced');
        $this->assertSame(60 * 500, $aSink->bytesStreamed());
        $this->assertSame(60 * 500, $bSink->bytesStreamed());
    }

    public function testAnOversizedFragmentNeverDeadlocksAThrottledStream(): void
    {
        // A fragment far larger than the whole bucket must still be released
        // (mirrors the WS path: canSpend gates on ANY positive budget, so an
        // oversized fragment drives the balance into debt that later refills pay
        // off — it can never permanently block the stream).
        $now = 0.0;
        $slept = 0.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $sleeper = static function (float $seconds) use (&$now, &$slept): void {
            $now += $seconds;
            $slept += $seconds;
        };

        // 8000 bits/sec = 1000 B/s cap, 1000 B burst capacity.
        $bucket = TokenBucket::fromThrottleBps(8000, $now);
        $connection = $this->connection();
        $sink = new ConnectionResponseSink($connection, 'GET', $bucket, $sleeper, $clock);

        $sink->head(200, ['Content-Type' => 'video/mp2t']);
        // 10 000 bytes — 10x the whole bucket — must still be delivered.
        $this->assertTrue($sink->body(str_repeat('q', 10_000)));
        // A second fragment must wait off the debt the first one drove, then go.
        $this->assertTrue($sink->body(str_repeat('q', 10_000)));
        $sink->end();

        $this->assertSame(20_000, $sink->bytesStreamed());
        $this->assertGreaterThan(0.0, $slept, 'the second oversized fragment must wait off the debt');
    }

    /**
     * S-hub-edge-07 (findings hub-edge-009/026): the request-latency clock.
     * Elapsed time recorded into the metrics buckets must derive from the
     * monotonic seam pair, and a clock that steps BACKWARD mid-request can
     * never record a negative or absurd duration — the clamp is the belt
     * (MetricsRegistry adds duration_ms unclamped, so the guard must live
     * on the producing side).
     */
    public function testLatencyElapsedClampsUnderBackSteppedClock(): void
    {
        $now = 1000.0;
        Application::setLatencyClockForTests(static function () use (&$now): float {
            return $now;
        });
        try {
            $started = Application::latencyNowSeconds();
            $this->assertSame(1000.0, $started);

            $now -= 10.0; // NTP-style step backward mid-request.
            $this->assertSame(
                0.0,
                Application::latencyElapsedMs($started),
                'a back-stepped clock must clamp elapsed to zero, never negative',
            );

            $now += 12.0; // 1002.0 — past the start sample again.
            $this->assertSame(
                2000.0,
                Application::latencyElapsedMs($started),
                'elapsed must resume in true magnitude once the clock passes the start sample',
            );
        } finally {
            Application::setLatencyClockForTests(null);
        }
    }

    public function testLatencyClockDefaultsToMonotonicReadings(): void
    {
        // The default reading derives from hrtime(): successive samples never
        // step back, and a real wait is measured rather than lost.
        $first = Application::latencyNowSeconds();
        $this->assertGreaterThan(0.0, $first);
        $second = Application::latencyNowSeconds();
        $this->assertGreaterThanOrEqual($first, $second, 'monotonic reads must never go backward');

        $spinUntil = $first + 0.001;
        $guard = 0;
        while (Application::latencyNowSeconds() < $spinUntil && $guard++ < 1_000_000) {
            // Bounded spin: the monotonic clock always advances.
        }
        $this->assertLessThan(1_000_000, $guard, 'the monotonic clock must advance past the spin bound');

        $elapsed = Application::latencyElapsedMs($first);
        $this->assertGreaterThanOrEqual(1.0, $elapsed, 'a 1 ms real wait must measure at least 1 ms');
        $this->assertLessThan(5_000.0, $elapsed, 'elapsed-ms must stay sane around a 1 ms wait');

        // The seam installs and restores cleanly (no cross-test bleed).
        Application::setLatencyClockForTests(static fn (): float => 7.0);
        try {
            $this->assertSame(7.0, Application::latencyNowSeconds());
        } finally {
            Application::setLatencyClockForTests(null);
        }
        $restored = Application::latencyNowSeconds();
        $this->assertNotSame(7.0, $restored, 'the monotonic default must be restored after the pin');
        $this->assertGreaterThan(0.0, $restored);
    }

    public function testApplicationLatencyPairIsWiredThroughTheMonotonicSeams(): void
    {
        // Source pin (finding hub-edge-009): the onMessage latency pair must
        // derive elapsed-ms from the monotonic seam pair, not the wall clock.
        $src = (string) file_get_contents(__DIR__ . '/../../../src/Application.php');

        $this->assertSame(
            1,
            substr_count($src, '$startTime = $collector !== null ? self::latencyNowSeconds() : 0.0;'),
            'the latency start sample must derive from the monotonic seam',
        );
        $this->assertSame(
            1,
            substr_count($src, '$elapsedMs = self::latencyElapsedMs($startTime);'),
            'the recorded elapsed-ms must flow through the clamped seam',
        );
        $this->assertStringNotContainsString(
            '(microtime(true) - $startTime)',
            $src,
            'the wall-clock latency pair (finding hub-edge-009) must be gone',
        );
    }

    public function testSinkDefaultClockIsMonotonicAndEpochAnchored(): void
    {
        // Source pin (finding hub-edge-026): the raw wall-clock default is
        // gone, replaced by the anchored monotonic factory.
        $src = (string) file_get_contents(__DIR__ . '/../../../src/Http/ConnectionResponseSink.php');
        $this->assertStringContainsString('$clock ?? self::monotonicEpochClock()', $src);
        $this->assertStringNotContainsString('static fn (): float => microtime(true)', $src);
        $this->assertStringContainsString('use function hrtime;', $src);

        // Behavioural arm: the factory clock lives in the epoch domain (so a
        // production bucket's updatedAt can trust it) and advances without
        // ever stepping back.
        $clock = (new ReflectionMethod(ConnectionResponseSink::class, 'monotonicEpochClock'))->invoke(null);
        $this->assertInstanceOf(\Closure::class, $clock, 'the factory yields a clock closure');
        $value = $clock();
        $this->assertGreaterThan(1_000_000_000.0, $value, 'default clock must stay epoch-comparable');
        $this->assertLessThan(4_000_000_000.0, $value, 'default clock must stay a sane epoch second');

        $first = $clock();
        $this->assertGreaterThanOrEqual($value, $first, 'monotonic: reads never step back');
        $spinUntil = $first + 0.001;
        $guard = 0;
        while ($clock() < $spinUntil && $guard++ < 1_000_000) {
            // hrtime always advances; bounded spin terminates.
        }
        $this->assertLessThan(1_000_000, $guard, 'the anchored clock must advance with monotonic time');
    }

    public function testSinkDefaultClockRefillsProductionBucketsInRealTime(): void
    {
        // Finding hub-edge-026 end-to-end: a sink built with the DEFAULT
        // clock must keep refilling a production-style bucket — the exact
        // ServerProxyController shape (fromThrottleBps seeded at wall time,
        // sink constructed beside it, no clock injected). If the default
        // clock ever left the epoch domain (e.g. a raw-hrtime refactor),
        // the bucket would never refill and the next fragment would pace
        // forever; the guarded sleeper throws long before that can hang.
        $connection = $this->connection();
        $bucket = TokenBucket::fromThrottleBps(8000);
        $sleepCalls = 0;
        $sink = new ConnectionResponseSink(
            $connection,
            'GET',
            $bucket,
            static function (float $seconds) use (&$sleepCalls): void {
                $sleepCalls++;
                if ($sleepCalls > 100) {
                    throw new RuntimeException(
                        'default sink clock never refilled the bucket: clock/bucket epoch-domain mismatch',
                    );
                }
            },
        );

        $sink->head(200, ['Content-Type' => 'application/vnd.apple.mpegurl']);
        // 1000 B burst capacity (8000 bps = 1000 B/s, 1 s burst), drained
        // EXACTLY: the bucket balance hits 0.0. (No tokens() peek here — it
        // would refill off the bucket's own wall clock and erase the state.)
        $this->assertTrue($sink->body(str_repeat('a', 500)));
        $this->assertTrue($sink->body(str_repeat('a', 500)));
        // The next fragment can only go if the default clock advanced the
        // refill off real elapsed monotonic time.
        $this->assertTrue($sink->body('a'));
        $sink->end();

        $this->assertSame(1001, $sink->bytesStreamed());
        $this->assertLessThan(10, $sleepCalls, 'an advancing epoch-domain clock must refill, not pace');
    }

    public function testStreamDeathOnSendFailureCancelsBackPressureHooks(): void
    {
        // S-hub-edge-40 (finding hub-edge-051): when body() dies on a failed
        // write the stream is over — the back-pressure hooks must be torn
        // down WITH that death, not left installed on the (still live)
        // connection until some later end()/abort() housekeeping happens to
        // run. Old code: the hooks survived the death on this exact path.
        $connection = $this->connection(false);
        $sink = new ConnectionResponseSink($connection);

        // Chunked framing (no Content-Length): no force-close, so the socket
        // legitimately stays keep-alive — the reuse the finding warns about.
        $sink->head(200, ['Content-Type' => 'video/mp2t']);
        $this->assertFalse($sink->body('nope'));

        $this->assertNull($connection->onBufferFull, 'a stream that died must not leave a buffer-full hook behind');
        $this->assertNull($connection->onBufferDrain, 'a dead stream must not leave its drain hook armed');
    }

    public function testDrainTimeoutDeathCancelsBackPressureHooks(): void
    {
        // S-hub-edge-40 (finding hub-edge-051): the abandon-while-parked path
        // is the stale-wake scenario in its purest form — the drain may still
        // fire long after we gave up (or never). Giving up must cancel the
        // hooks AT ONCE.
        $connection = new class extends TcpConnection {
            /** @var list<string> */
            public array $written = [];
            public bool $closeCalled = false;

            public function __construct()
            {
            }

            #[\Override]
            public function send(mixed $sendBuffer, bool $raw = false): bool
            {
                if (!is_string($sendBuffer)) {
                    Assert::fail('the sink must only be sent string frames');
                }
                $this->written[] = $sendBuffer;
                if (count($this->written) === 2) {
                    /** @var callable $onBufferFull */
                    $onBufferFull = $this->onBufferFull;
                    $onBufferFull();
                }
                return true;
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCalled = true;
            }
        };

        $sink = new ConnectionResponseSink($connection);
        $sink->head(200, ['Content-Length' => '6']);
        // The Memory channel answers pop() false instantly with no loop —
        // the same give-up a timed-out park takes in production.
        $this->assertFalse($sink->body('foo'));

        $this->assertNull($connection->onBufferFull, 'giving up on a parked stream must cancel its buffer-full hook');
        $this->assertNull($connection->onBufferDrain, 'giving up on a park must cancel the drain hook');
        $this->assertTrue($connection->closeCalled, 'the short fixed-length body must still be force-closed');
    }

    public function testLateWakeAfterReplacementStreamDoesNotReArmInterest(): void
    {
        // S-hub-edge-40 (finding hub-edge-051) ACCEPTANCE PIN — the
        // cand-identity law: a wake queued for the first stream, replayed
        // after the connection was handed to a NEW sink, must not re-arm
        // interest anywhere. Old code: the dead stream's drain closure still
        // pushed its cap-1 resume channel whenever it fired (a wake with no
        // waiter), and its buffer-full closure kept flipping paused on a
        // stream nothing was parked in anymore.
        $connection = new class extends TcpConnection {
            /** @var list<string> */
            public array $written = [];
            public bool $failSends = false;
            public bool $closeCalled = false;

            public function __construct()
            {
            }

            #[\Override]
            public function send(mixed $sendBuffer, bool $raw = false): bool
            {
                if (!is_string($sendBuffer)) {
                    Assert::fail('the sink must only be sent string frames');
                }
                if ($this->failSends) {
                    return false;
                }
                $this->written[] = $sendBuffer;
                return true;
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCalled = true;
            }
        };

        $first = new ConnectionResponseSink($connection);
        $first->head(200, ['Content-Type' => 'video/mp2t']);

        // Capture the first stream's hooks exactly as an event loop would: by
        // reference, BEFORE any of the churn below. Arm its paused flag the
        // way a real buffer-full does.
        /** @var \Closure $fullHook */
        $fullHook = $connection->onBufferFull;
        /** @var \Closure $drainHook */
        $drainHook = $connection->onBufferDrain;
        $fullHook();

        // The first stream dies on a failed write (chunked: keep-alive lives).
        $connection->failSends = true;
        $this->assertFalse($first->body('gone'));

        // A brand-new response stream takes over the same connection — the
        // replacement-stream fixture the step names.
        $connection->failSends = false;
        $second = new ConnectionResponseSink($connection);
        $second->head(200, ['Content-Type' => 'video/mp2t']);
        /** @var \Closure $newFullHook */
        $newFullHook = $connection->onBufferFull;
        /** @var \Closure $newDrainHook */
        $newDrainHook = $connection->onBufferDrain;

        // Replay the dead stream's stale wakes: a queued "full" landing after
        // the replacement, and a drain that arrives far too late.
        $fullHook();
        $drainHook();

        // The stale drain found its sink un-attached and no-opped: the dead
        // stream's wake channel holds nothing. (Old code: paused was armed,
        // so this exact fire pushed a wake into the channel -> length 1.)
        $resume = (new ReflectionProperty(ConnectionResponseSink::class, 'resume'))->getValue($first);
        $this->assertInstanceOf(Channel::class, $resume);
        $this->assertSame(0, $resume->length(), 'a stale drain wake must not queue interest on a dead sink');

        // The new occupant is untouched: its hooks still own the slots, and
        // the stale buffer-full never paused the NEW stream.
        $this->assertSame($newFullHook, $connection->onBufferFull, 'stale wakes must not disturb new hooks');
        $this->assertSame($newDrainHook, $connection->onBufferDrain);
        $paused = (new ReflectionProperty(ConnectionResponseSink::class, 'paused'))->getValue($second);
        $this->assertIsBool($paused);
        $this->assertFalse($paused, 'a superseded sink stale wake must not re-arm interest on the new occupant');

        // The dead stream stays dead to further writes.
        $this->assertFalse($first->body('later'));
    }

    public function testSupersededSinkCannotClobberTheNewOccupantsHooks(): void
    {
        // S-hub-edge-40 (finding hub-edge-051), the symmetric half: the old
        // detach() nulled the connection hooks UNCONDITIONALLY, so a dead
        // stream's late end()/abort() stripped the NEW occupant's freshly
        // installed back-pressure hooks — the replacement would then stream
        // with no pause and no drain-wake at all. Identity gating makes a
        // superseded sink's detach a no-op.
        $connection = $this->connection();

        $first = new ConnectionResponseSink($connection);
        $first->head(200, ['Content-Type' => 'video/mp2t']);

        $second = new ConnectionResponseSink($connection);
        $second->head(200, ['Content-Type' => 'video/mp2t']);
        /** @var \Closure $newFullHook */
        $newFullHook = $connection->onBufferFull;
        /** @var \Closure $newDrainHook */
        $newDrainHook = $connection->onBufferDrain;

        // The superseded stream finally gets its late housekeeping.
        $first->end();
        $first->abort();

        $this->assertSame(
            $newFullHook,
            $connection->onBufferFull,
            'a superseded sink must not strip the new occupant buffer-full hook'
        );
        $this->assertSame(
            $newDrainHook,
            $connection->onBufferDrain,
            'a superseded sink must not strip the new occupant drain hook'
        );

        // The new occupant keeps REAL back-pressure interest: firing its own
        // still-installed hook parks it.
        $newFullHook();
        $paused = (new ReflectionProperty(ConnectionResponseSink::class, 'paused'))->getValue($second);
        $this->assertIsBool($paused);
        $this->assertTrue($paused, 'the new occupant must still be armable after the stale stream is cleaned up');
    }
}
