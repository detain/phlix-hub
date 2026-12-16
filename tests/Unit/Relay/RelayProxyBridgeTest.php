<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\Relay\RelayResponseSink;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsRegistry;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Tests\Support\Relay\RecordingResponseSink;
use Phlix\Hub\Tests\Support\Relay\ThrowingResponseSink;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Coroutine\Channel;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function array_key_last;
use function array_values;
use function json_decode;

use const JSON_THROW_ON_ERROR;

final class RelayProxyBridgeTest extends TestCase
{
    public function testReplyEventIsUniquePerInstance(): void
    {
        $a = new RelayProxyBridge($this->createMock(StructuredLogger::class));
        $b = new RelayProxyBridge($this->createMock(StructuredLogger::class));

        $this->assertStringStartsWith('phlix.relay.proxy.reply.', $a->replyEvent());
        $this->assertNotSame($a->replyEvent(), $b->replyEvent());
    }

    public function testRequestPublishesEnvelopeAndReturnsReply(): void
    {
        /** @var array<string, mixed>|null $publishedData */
        $publishedData = null;
        $publishedEvent = null;

        // The publisher stands in for the relay worker: echo a reply straight
        // back through onReply so the blocked request resolves synchronously.
        $bridge = null;
        $publisher = function (string $event, array $data) use (&$bridge, &$publishedData, &$publishedEvent): void {
            $publishedEvent = $event;
            $publishedData = $data;
            /** @var RelayProxyBridge $bridge */
            $bridge->onReply([
                'request_id' => $data['request_id'],
                'status' => 200,
                'headers' => ['Content-Type' => 'application/json'],
                'body' => '{"ok":true}',
            ]);
        };

        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

        $result = $bridge->request(
            'srv-1',
            'GET',
            '/api/v1/libraries',
            'a=1',
            ['Accept' => 'application/json'],
            '',
            5.0,
        );

        $this->assertSame(RelayProxyProtocol::REQUEST_EVENT, $publishedEvent);
        $this->assertIsArray($publishedData);
        $this->assertSame('srv-1', $publishedData['server_id']);
        $this->assertSame('GET', $publishedData['method']);
        $this->assertSame('/api/v1/libraries', $publishedData['path']);
        $this->assertSame('a=1', $publishedData['query']);
        $this->assertSame($bridge->replyEvent(), $publishedData['reply_event']);

        $this->assertIsArray($result);
        $this->assertSame(200, $result['status']);
        $this->assertSame('{"ok":true}', $result['body']);
    }

    public function testRequestReturnsNullWhenNoReplyArrives(): void
    {
        // Publisher does nothing → the channel stays empty → pop returns false.
        $bridge = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            static function (string $event, array $data): void {
                // no reply
            },
        );

        $result = $bridge->request('srv-1', 'GET', '/x', '', [], '', 0.01);
        $this->assertNull($result);
    }

    public function testOnReplyForUnknownRequestIsNoop(): void
    {
        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class));
        // Should not throw.
        $bridge->onReply(['request_id' => 'nope', 'status' => 200]);
        // Passing means the unknown reply was ignored: no observable state to assert.
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{0: float}>
     */
    public static function forwardedTimeoutProvider(): iterable
    {
        yield 'default 30s' => [30.0];
        yield 'streaming ceiling 60s' => [60.0];
        yield 'fractional' => [42.5];
    }

    /**
     * D3: the caller's per-request reply timeout must round-trip into the
     * published envelope so the relay worker (`RelayProxyManager`) can arm an
     * identical completion timer — otherwise the worker's own timer would 504 a
     * slow playback-read segment at the default before the browser-facing wait
     * elapsed. The value is threaded through the exact channel/publish seam the
     * existing envelope test uses.
     *
     */
    #[DataProvider('forwardedTimeoutProvider')]
    public function testRequestForwardsTheTimeoutInThePublishedEnvelope(float $timeout): void
    {
        /** @var array<string, mixed>|null $publishedData */
        $publishedData = null;
        $bridge = null;
        $publisher = function (string $event, array $data) use (&$bridge, &$publishedData): void {
            $publishedData = $data;
            /** @var RelayProxyBridge $bridge */
            $bridge->onReply([
                'request_id' => $data['request_id'],
                'status' => 200,
                'headers' => [],
                'body' => '',
            ]);
        };
        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

        $bridge->request('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', $timeout);

        $this->assertIsArray($publishedData);
        $this->assertArrayHasKey('timeout', $publishedData);
        $this->assertSame($timeout, $publishedData['timeout']);
    }

    /**
     * A recording {@see RelayResponseSink}. `$bodyReturn` lets a test simulate
     * the browser going away mid-stream (body() returning false).
     */
    private function recordingSink(bool $bodyReturn = true): RecordingResponseSink
    {
        return new RecordingResponseSink($bodyReturn);
    }

    /**
     * A {@see RelayResponseSink} whose `head()`/`body()` can be made to throw,
     * for the D3s re-review Finding B regression tests below (mid-stream
     * exception must not corrupt the connection with a second response).
     */
    private function throwingSink(bool $throwOnHead, bool $throwOnBody): ThrowingResponseSink
    {
        return new ThrowingResponseSink($throwOnHead, $throwOnBody);
    }

    public function testStreamForwardsPhasedBodyToTheSinkAndFlagsTheEnvelope(): void
    {
        /** @var array<string, mixed>|null $publishedData */
        $publishedData = null;
        $bridge = null;
        $publisher = function (string $event, array $data) use (&$bridge, &$publishedData): void {
            $publishedData = $data;
            /** @var RelayProxyBridge $bridge */
            $id = $data['request_id'];
            $bridge->onReply([
                'request_id' => $id,
                'phase' => 'head',
                'status' => 200,
                'headers' => ['Content-Length' => '6']
            ]);
            $bridge->onReply(['request_id' => $id, 'phase' => 'body', 'body' => 'foo']);
            $bridge->onReply(['request_id' => $id, 'phase' => 'body', 'body' => 'bar']);
            $bridge->onReply(['request_id' => $id, 'phase' => 'end']);
        };
        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

        $sink = $this->recordingSink();
        $bridge->stream('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', 5.0, $sink);

        // The envelope opts into streaming and carries the reply timeout.
        $this->assertIsArray($publishedData);
        $this->assertTrue($publishedData['stream']);
        $this->assertSame(5.0, $publishedData['timeout']);

        // Body arrives fragment-by-fragment (two body() calls, not one blob).
        $this->assertSame(
            [['head', 200, ['Content-Length' => '6']], ['body', 'foo'], ['body', 'bar'], ['end']],
            $sink->events,
        );
        $this->assertSame('foobar', $sink->body);
    }

    public function testStreamEmitsABufferedReplyAsHeadBodyEnd(): void
    {
        // A relay-worker error reply (or a legacy/non-streaming server) arrives as
        // a single buffered message with no `phase`; stream() must still drive the
        // sink head → body → end so the browser gets a well-formed response.
        $bridge = null;
        $publisher = function (string $event, array $data) use (&$bridge): void {
            /** @var RelayProxyBridge $bridge */
            $bridge->onReply([
                'request_id' => $data['request_id'],
                'status' => 503,
                'headers' => ['Content-Type' => 'application/json'],
                'body' => '{"code":"server.no_tunnel"}',
            ]);
        };
        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

        $sink = $this->recordingSink();
        $bridge->stream('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', 5.0, $sink);

        $this->assertSame(['head', 503, ['Content-Type' => 'application/json']], $sink->events[0]);
        $this->assertSame('{"code":"server.no_tunnel"}', $sink->body);
        $this->assertSame(['end'], $sink->events[array_key_last($sink->events)]);
    }

    public function testStreamSynthesizesA504WhenNoReplyArrives(): void
    {
        // Publisher never replies → the first-phase wait elapses → 504 + end.
        $bridge = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            static function (string $event, array $data): void {
                // no reply
            },
        );

        $sink = $this->recordingSink();
        $bridge->stream('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', 0.01, $sink);

        $this->assertSame('head', $sink->events[0][0]);
        $this->assertSame(504, $sink->events[0][1] ?? null);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($sink->body, true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('gateway.timeout', $decoded['code'] ?? null);
        $this->assertSame(['end'], $sink->events[array_key_last($sink->events)]);
    }

    public function testStreamStopsConsumingWhenTheBrowserIsGone(): void
    {
        $bridge = null;
        $publisher = function (string $event, array $data) use (&$bridge): void {
            /** @var RelayProxyBridge $bridge */
            $id = $data['request_id'];
            $bridge->onReply(['request_id' => $id, 'phase' => 'head', 'status' => 200, 'headers' => []]);
            $bridge->onReply(['request_id' => $id, 'phase' => 'body', 'body' => 'first']);
            $bridge->onReply(['request_id' => $id, 'phase' => 'body', 'body' => 'second']);
            $bridge->onReply(['request_id' => $id, 'phase' => 'end']);
        };
        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

        // Sink reports the browser gone on the first body() → streaming stops.
        $sink = $this->recordingSink(bodyReturn: false);
        $bridge->stream('srv-1', 'GET', '/media/item/stream', '', [], '', 5.0, $sink);

        // Head + exactly one body; the second body and the end are never delivered.
        $this->assertSame([['head', 200, []], ['body', 'first']], $sink->events);
    }

    /**
     * S-tunnel-10 (tunnel-003): flooding replies far past the bounded stream
     * channel — a stuck/slow consumer that never drains — must fail the
     * stream EXPLICITLY instead of silently dropping phases behind a
     * completed-looking 200. The first overflowing probe fails the whole
     * delivery (no per-phase fibers, no unbounded backlog), the request is
     * untracked, the drop is COUNTED on the injected collector, and the
     * consumer — after draining what was already buffered — sees its sink
     * ABORTED rather than a tidy end. The channel ends CLOSED so any later
     * arrival fails fast.
     *
     * Driver caveat (documented posture, unchanged): under plain PHPUnit CLI
     * Workerman's Channel selects the non-blocking `Memory` driver, whose
     * push() returns false INSTANTLY on overflow — so the deliverer's bounded
     * push is pinned on its false-return arm (the explicit-fail branch) here,
     * not on real time-bounded blocking; production relies on Swoole's
     * documented push(mixed, float $timeout) semantics. All flooding happens
     * synchronously inside the publisher callback, i.e. BEFORE `stream()`'s
     * pop-loop ever runs (there is no real coroutine scheduler in this
     * process).
     */
    public function testStreamFailsExplicitlyWhenReplyDeliveryOverflows(): void
    {
        /** @var Channel|null $capturedChannel */
        $capturedChannel = null;
        $bridge = null;

        $registry = new MetricsRegistry(10);
        $publisher = function (string $event, array $data) use (&$bridge, &$capturedChannel): void {
            /** @var RelayProxyBridge $bridge */
            $id = $data['request_id'];

            // Capture the channel stream() is about to consume, before
            // flooding it, so we can inspect its post-stream() state.
            $reflected = new ReflectionProperty(RelayProxyBridge::class, 'pending');
            $reflected->setAccessible(true);
            /** @var array<string, Channel> $pendingMap */
            $pendingMap = $reflected->getValue($bridge);
            $capturedChannel = $pendingMap[$id] ?? null;

            $bridge->onReply(['request_id' => $id, 'phase' => 'head', 'status' => 200, 'headers' => []]);
            // head + 31 bodies fill the 32-slot channel; body #32 finds it
            // full and (no scheduler in this process) fails the delivery.
            for ($i = 0; $i < 40; $i++) {
                $bridge->onReply(['request_id' => $id, 'phase' => 'body', 'body' => 'x']);
            }
            $bridge->onReply(['request_id' => $id, 'phase' => 'end']);
        };
        $bridge = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            $publisher,
            null,
            new MetricsCollector($registry, true),
        );

        $sink = $this->recordingSink();
        // Must return promptly — proves no producer stays blocked on this
        // channel (the assertion is that this call returns at all).
        $bridge->stream('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', 5.0, $sink);

        $this->assertNotNull($capturedChannel);

        // The buffered phases still drain: head, then exactly the 31 bodies
        // the bounded channel accepted — nothing beyond the overflow arrives.
        $this->assertSame('head', $sink->events[0][0]);
        $bodyEvents = array_values(array_filter($sink->events, static fn (array $e): bool => $e[0] === 'body'));
        $this->assertCount(31, $bodyEvents);

        // The stream is NOT completed with a tidy end: the consumer learns
        // the reply failed mid-transfer and ABORTS instead of truncating
        // silently behind a 200.
        $this->assertSame(['abort'], $sink->events[array_key_last($sink->events)]);
        foreach ($sink->events as $event) {
            $this->assertNotSame('end', $event[0], 'an overflowed stream must never claim completion');
        }

        // Exactly one reply drop counted for the whole failed delivery.
        $this->assertSame(1, $this->registryReplyDrops($registry));

        // Full teardown: the consumer's finally cleared every per-request
        // bookkeeping map (including the explicit-fail marker), and the
        // closed channel rejects late arrivals.
        $this->assertBridgeMapsAreEmpty($bridge);
        $this->assertFalse($capturedChannel->push('late-arrival-after-stream-finished'));
    }

    /**
     * S-tunnel-10 (tunnel-035): the publisher call now runs INSIDE the
     * try/finally, so a broker throw mid-publish leaves ZERO behind — the
     * pending entry and channel that previously leaked per throw on the
     * count=1 HTTP workers are torn down by the same finally that guards the
     * pop. The throw itself still propagates unchanged (the caller writes its
     * own buffered error).
     */
    public function testRequestWithThrowingPublisherLeavesNoPendingEntryOrChannel(): void
    {
        $bridge = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            static function (string $event, array $data): void {
                throw new RuntimeException('broker-down');
            },
        );

        try {
            $bridge->request('srv-1', 'GET', '/api/v1/libraries', '', [], '', 5.0);
            $this->fail('Expected the publisher throw to propagate out of request().');
        } catch (RuntimeException $e) {
            $this->assertSame('broker-down', $e->getMessage());
        }

        $this->assertBridgeMapsAreEmpty($bridge);
    }

    /**
     * stream() half of the publish-in-try fix: a throwing publisher writes
     * nothing to the sink (no head yet — the caller's single buffered error
     * path stays intact) and leaks no bookkeeping.
     */
    public function testStreamWithThrowingPublisherWritesNothingAndLeavesNoPendingEntry(): void
    {
        $bridge = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            static function (string $event, array $data): void {
                throw new RuntimeException('broker-down');
            },
        );

        $sink = $this->recordingSink();
        try {
            $bridge->stream('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', 5.0, $sink);
            $this->fail('Expected the publisher throw to propagate out of stream().');
        } catch (RuntimeException $e) {
            $this->assertSame('broker-down', $e->getMessage());
        }

        $this->assertSame([], $sink->events);
        $this->assertBridgeMapsAreEmpty($bridge);
    }

    /**
     * Every per-request bookkeeping map must be empty after a completed or
     * failed call — no entries stranded past the finally teardown.
     */
    private function assertBridgeMapsAreEmpty(RelayProxyBridge $bridge): void
    {
        foreach (['pending', 'delivering', 'overflow', 'replyFailed'] as $map) {
            $property = new ReflectionProperty(RelayProxyBridge::class, $map);
            $property->setAccessible(true);
            /** @var array<array-key, mixed> $value */
            $value = $property->getValue($bridge);
            $this->assertSame([], $value, "the '{$map}' map must be empty after teardown");
        }
    }

    /**
     * S-tunnel-10 rework of the `onReply()` decision path — no-scheduler arm:
     * a reply whose non-blocking probe (`push($data, 0.0)`) fails while no
     * coroutine scheduler exists (`cid <= 0`, e.g. plain PHPUnit CLI or a
     * signal handler) must fail the delivery EXPLICITLY: the request is
     * untracked and marked failed, so later frames for the same request stop
     * being absorbed at all. The old code attempted a fresh fiber/push per
     * overflowing phase; the new code has exactly one loud failure point
     * ({@see RelayProxyBridge::failReplyDelivery()}).
     */
    public function testOnReplyFailsDeliveryExplicitlyWhenProbeFailsWithoutCoroutineContext(): void
    {
        $fakeChannel = new class (1) extends Channel {
            /** @var list<float> */
            public array $pushTimeouts = [];
            public bool $pushResult = false;

            #[\Override]
            public function push(mixed $data, float $timeout = -1): bool
            {
                $this->pushTimeouts[] = $timeout;
                return $this->pushResult;
            }
        };

        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class));

        $pendingProp = new ReflectionProperty(RelayProxyBridge::class, 'pending');
        $pendingProp->setAccessible(true);
        $pendingProp->setValue($bridge, ['req-1' => $fakeChannel]);

        // Channel rejects the non-blocking probe — models a full/closed
        // channel. In plain PHPUnit (cid = -1) no deliverer can park, so the
        // delivery fails explicitly on the spot.
        $fakeChannel->pushResult = false;
        $bridge->onReply(['request_id' => 'req-1', 'phase' => 'body', 'body' => 'x']);

        // The probe is non-blocking: exactly one push attempt, timeout 0.0.
        $this->assertCount(1, $fakeChannel->pushTimeouts);
        $this->assertSame(0.0, $fakeChannel->pushTimeouts[0]);

        // The request is untracked and marked failed: a second reply for the
        // same id must stop BEFORE it ever reaches the channel.
        $bridge->onReply(['request_id' => 'req-1', 'phase' => 'end']);
        $this->assertCount(1, $fakeChannel->pushTimeouts, 'a failed delivery must stop being absorbed');

        $this->assertArrayHasKey('req-1', $this->readBridgeMap($bridge, 'replyFailed'));
        $this->assertSame([], $pendingProp->getValue($bridge));
    }

    /**
     * H-R8 fix (Finding 1), pinned through the S-tunnel-10 rework: the
     * operationally-critical reply failure — a delivery that cannot reach the
     * client's consumer channel (the H-H6 stall / H-H3 back-pressure failure
     * mode) — must increment `relay_reply_drops` on the injected
     * {@see MetricsCollector}, not merely log. Before the fix
     * `RelayProxyBridge` carried no collector and the drop path only warned,
     * so an operator was blind to exactly the stall H-R8 surfaces.
     */
    public function testFailedDeliveryRecordsAReplyDropOnTheInjectedCollector(): void
    {
        $fakeChannel = new class (1) extends Channel {
            public bool $pushResult = false;

            #[\Override]
            public function push(mixed $data, float $timeout = -1): bool
            {
                return $this->pushResult;
            }
        };

        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $bridge    = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            null,
            null,
            $collector,
        );

        $pendingProp = new ReflectionProperty(RelayProxyBridge::class, 'pending');
        $pendingProp->setAccessible(true);
        $pendingProp->setValue($bridge, ['req-1' => $fakeChannel]);

        // Channel rejects the non-blocking probe (full/gone); with no
        // coroutine context (cid = -1 under plain PHPUnit) onReply() fails
        // the delivery — failReplyDelivery() must COUNT this drop, not just
        // log it.
        $fakeChannel->pushResult = false;
        $bridge->onReply(['request_id' => 'req-1', 'phase' => 'body', 'body' => 'x']);

        $this->assertSame(1, $this->registryReplyDrops($registry));
    }

    /**
     * Read the private `relayReplyDrops` counter off the registry non-destructively.
     */
    private function registryReplyDrops(MetricsRegistry $registry): int
    {
        $p = new ReflectionProperty(MetricsRegistry::class, 'relayReplyDrops');
        $p->setAccessible(true);
        /** @var int $v */
        $v = $p->getValue($registry);
        return $v;
    }

    /**
     * S-tunnel-10 (tunnel-003, the fiber-count half): while a request's ONE
     * deliverer is parked on a bounded push, every further reply phase must
     * merely ENQUEUE behind it — no probe attempt, no second deliverer. The
     * bridge never runs more than one deliverer per request at a time (the
     * `$delivering` token is the pin), which is what bounds the fiber count
     * that the old per-phase `Coroutine::create` loop drove unbounded.
     */
    public function testOnReplyQueuesBehindTheSingleDelivererWithoutSecondDelivery(): void
    {
        $fakeChannel = new class (1) extends Channel {
            /** @var list<float> */
            public array $pushTimeouts = [];
            public int $pushCount = 0;

            #[\Override]
            public function push(mixed $data, float $timeout = -1): bool
            {
                ++$this->pushCount;
                $this->pushTimeouts[] = $timeout;
                return false;
            }
        };

        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class));

        $planted = ['request_id' => 'req-1', 'phase' => 'body', 'body' => 'queued-first'];
        $this->seedRequestMaps($bridge, ['req-1' => $fakeChannel], ['req-1' => true], ['req-1' => [$planted]]);

        $bridge->onReply(['request_id' => 'req-1', 'phase' => 'body', 'body' => 'queued-second']);

        // The parked deliverer short-circuits the probe: zero push calls.
        $this->assertSame(0, $fakeChannel->pushCount, 'no second delivery attempt while the deliverer is parked');

        // FIFO order preserved, nothing failed: pin the whole queue structure
        // (assertSame takes mixed operands — no deep access into the map).
        $this->assertSame(
            [
                $planted,
                ['request_id' => 'req-1', 'phase' => 'body', 'body' => 'queued-second'],
            ],
            $this->readBridgeMap($bridge, 'overflow')['req-1'] ?? null,
            'the parked deliverer queues the overflowing phase behind the planted one'
        );
        $this->assertArrayNotHasKey('req-1', $this->readBridgeMap($bridge, 'replyFailed'));
    }

    /**
     * S-tunnel-10: the overflow QUEUE is bounded too — at capacity the next
     * phase fails the whole delivery explicitly (untrack, mark failed, count
     * the drop, close the channel) instead of accepting another ~64KB
     * payload into a backlog that would defeat the channel bound.
     */
    public function testOverflowQueueIsBoundedAndFailsTheStreamAtCapacity(): void
    {
        $channel  = new Channel(2);
        $registry = new MetricsRegistry(10);
        $bridge   = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            null,
            null,
            new MetricsCollector($registry, true),
        );

        /** @var list<array<string, mixed>> $full */
        $full = [];
        for ($i = 0; $i < 32; $i++) {
            $full[] = ['request_id' => 'req-1', 'phase' => 'body', 'body' => (string) $i];
        }
        $this->seedRequestMaps($bridge, ['req-1' => $channel], ['req-1' => true], ['req-1' => $full]);

        $bridge->onReply(['request_id' => 'req-1', 'phase' => 'body', 'body' => 'one-too-many']);

        $this->assertSame([], $this->readBridgeMap($bridge, 'pending'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'delivering'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'overflow'));
        $this->assertArrayHasKey('req-1', $this->readBridgeMap($bridge, 'replyFailed'));
        $this->assertSame(1, $this->registryReplyDrops($registry));
        // Closed channel: further pushes fail fast.
        $this->assertFalse($channel->push('late'));
    }

    /**
     * A request whose delivery already failed must absorb NOTHING further:
     * late frames are ignored outright, so a stalled consumer cannot make the
     * bridge retain payloads for a dead stream.
     */
    public function testOnReplyStopsAbsorbingFramesAfterExplicitFailure(): void
    {
        $fakeChannel = new class (1) extends Channel {
            public int $pushCount = 0;

            #[\Override]
            public function push(mixed $data, float $timeout = -1): bool
            {
                ++$this->pushCount;
                return true;
            }
        };

        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class));
        $this->seedRequestMaps(
            $bridge,
            ['req-1' => $fakeChannel],
            [],
            [],
            ['req-1' => true],
        );

        $bridge->onReply(['request_id' => 'req-1', 'phase' => 'body', 'body' => 'late']);

        $this->assertSame(0, $fakeChannel->pushCount, 'a failed request must not re-engage the channel');
        // Pending deliberately stays seeded here: proves the early return —
        // not the untrack — is what stopped the absorption.
        $this->assertArrayHasKey('req-1', $this->readBridgeMap($bridge, 'pending'));
    }

    /**
     * Regression for D3s re-review Finding B: if the sink throws BEFORE
     * `head()` has ever succeeded, nothing has been written to the connection
     * yet — it is safe (and correct) for the exception to propagate out of
     * `stream()` so the caller's normal buffered-error fallback can run
     * exactly once. `abort()` must NOT be called in this case (there is
     * nothing to abort; a clean single response is still possible).
     */
    public function testStreamRethrowsWhenHeadItselfThrowsBeforeAnyBytesAreWritten(): void
    {
        $bridge = null;
        $publisher = function (string $event, array $data) use (&$bridge): void {
            /** @var RelayProxyBridge $bridge */
            $id = $data['request_id'];
            $bridge->onReply(['request_id' => $id, 'phase' => 'head', 'status' => 200, 'headers' => []]);
        };
        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

        $sink = $this->throwingSink(throwOnHead: true, throwOnBody: false);

        try {
            $bridge->stream('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', 5.0, $sink);
            $this->fail('Expected the head()-time exception to propagate out of stream().');
        } catch (RuntimeException $e) {
            $this->assertSame('boom-in-head', $e->getMessage());
        }

        $this->assertTrue($sink->headCalled);
        $this->assertFalse($sink->abortCalled, 'nothing was written yet — abort() must not be called');
        $this->assertFalse($sink->endCalled);
    }

    /**
     * Regression for D3s re-review Finding B (the substantive fix): once
     * `head()` has succeeded, real bytes (status line + headers) are already
     * on the wire. A LATER exception (here, from `body()`) must be caught
     * internally and turned into `abort()` — it must NOT propagate out of
     * `stream()`, because a caller catching it and sending its own fresh
     * buffered response would write a second, unrelated response onto a
     * connection that already carries partial HTTP framing.
     */
    public function testStreamAbortsInsteadOfRethrowingWhenBodyThrowsAfterHeadSucceeded(): void
    {
        $bridge = null;
        $publisher = function (string $event, array $data) use (&$bridge): void {
            /** @var RelayProxyBridge $bridge */
            $id = $data['request_id'];
            $bridge->onReply(['request_id' => $id, 'phase' => 'head', 'status' => 200, 'headers' => []]);
            $bridge->onReply(['request_id' => $id, 'phase' => 'body', 'body' => 'x']);
        };
        $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

        $sink = $this->throwingSink(throwOnHead: false, throwOnBody: true);

        // Must return normally — no exception may escape.
        $bridge->stream('srv-1', 'GET', '/hls/job/seg-00007.ts', '', [], '', 5.0, $sink);

        $this->assertTrue($sink->headCalled);
        $this->assertTrue($sink->bodyCalled);
        $this->assertTrue($sink->abortCalled, 'bytes were already written — the sink must be aborted');
        $this->assertFalse($sink->endCalled, 'end() must not run after an abort()');
    }

    /**
     * The single deliverer drains its request's overflow queue FIFO into the
     * consumer channel and retires cleanly, leaving the `$delivering` token
     * free for any phase that arrives after it.
     */
    public function testDelivererDrainsQueuedPhasesInOrderAndRetires(): void
    {
        $channel = new Channel(10);
        $bridge  = new RelayProxyBridge($this->createMock(StructuredLogger::class));

        $this->seedRequestMaps($bridge, ['req-1' => $channel], ['req-1' => true], ['req-1' => [
            ['request_id' => 'req-1', 'phase' => 'body', 'body' => 'a'],
            ['request_id' => 'req-1', 'phase' => 'body', 'body' => 'b'],
        ]]);

        $this->invokeDeliverer($bridge, $channel, 'req-1');

        // Memory driver: both phases are now buffered in the channel, in order
        // (whole-structure equality — pop() returns mixed by signature).
        $this->assertSame(
            ['request_id' => 'req-1', 'phase' => 'body', 'body' => 'a'],
            $channel->pop()
        );
        $this->assertSame(
            ['request_id' => 'req-1', 'phase' => 'body', 'body' => 'b'],
            $channel->pop()
        );
        $this->assertFalse($channel->pop());

        // Retired: token freed, queue emptied, nothing marked failed, and the
        // consumer still owns its pending entry.
        $this->assertSame([], $this->readBridgeMap($bridge, 'delivering'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'overflow'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'replyFailed'));
        $this->assertArrayHasKey('req-1', $this->readBridgeMap($bridge, 'pending'));
    }

    /**
     * The deliverer's bounded push failing (timeout arm in production; the
     * Memory driver's instant false here) must fail the WHOLE stream
     * explicitly — untrack, mark failed, clear the queue, count the drop —
     * never the old silent dropReply() that left the consumer truncating
     * behind a 200.
     */
    public function testDelivererPushFailureFailsStreamExplicitly(): void
    {
        $fakeChannel = new class (1) extends Channel {
            /** @var list<float> */
            public array $pushTimeouts = [];

            #[\Override]
            public function push(mixed $data, float $timeout = -1): bool
            {
                $this->pushTimeouts[] = $timeout;
                return false;
            }
        };

        $registry = new MetricsRegistry(10);
        $bridge   = new RelayProxyBridge(
            $this->createMock(StructuredLogger::class),
            null,
            null,
            new MetricsCollector($registry, true),
        );

        $this->seedRequestMaps(
            $bridge,
            ['req-1' => $fakeChannel],
            ['req-1' => true],
            ['req-1' => [['request_id' => 'req-1', 'phase' => 'body', 'body' => 'x']]],
        );

        $this->invokeDeliverer($bridge, $fakeChannel, 'req-1');

        // The deliverer pushed with the DOCUMENTED bounded timeout…
        $this->assertSame([45.0], $fakeChannel->pushTimeouts);
        // …and its false return failed the delivery at the single loud point.
        $this->assertSame([], $this->readBridgeMap($bridge, 'pending'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'delivering'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'overflow'));
        $this->assertArrayHasKey('req-1', $this->readBridgeMap($bridge, 'replyFailed'));
        $this->assertSame(1, $this->registryReplyDrops($registry));
    }

    /**
     * If the consumer already tore down its pending entry (client gone /
     * timeout), the deliverer must retire WITHOUT touching any other
     * request's state and without marking anything failed.
     */
    public function testDelivererRetiresQuietlyWhenTheConsumerAlreadyLeft(): void
    {
        $orphaned  = new Channel(2);
        $other     = new Channel(2);
        $bridge    = new RelayProxyBridge($this->createMock(StructuredLogger::class));

        // 'req-1' was already untracked by its consumer; a DIFFERENT request
        // is live. The deliverer for 'req-1' must not disturb either.
        $this->seedRequestMaps($bridge, ['other' => $other], ['req-1' => true], ['req-1' => [
            ['request_id' => 'req-1', 'phase' => 'body', 'body' => 'x'],
        ]]);

        $this->invokeDeliverer($bridge, $orphaned, 'req-1');

        $this->assertSame([], $this->readBridgeMap($bridge, 'delivering'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'overflow'));
        $this->assertSame([], $this->readBridgeMap($bridge, 'replyFailed'));
        $this->assertArrayHasKey('other', $this->readBridgeMap($bridge, 'pending'));
        $this->assertFalse($orphaned->pop(), 'nothing was pushed for the abandoned request');
    }

    /**
     * Seed the bridge's private per-request bookkeeping maps for the
     * deliverer-path tests (no Swoole scheduler exists under plain PHPUnit,
     * so `Coroutine::create` is never reached by unit tests — mirroring the
     * pre-existing posture; the deliverer BODY is exercised directly via
     * {@see self::invokeDeliverer()} instead).
     *
     * @param array<string, Channel>         $pending
     * @param array<string, true>            $delivering
     * @param array<string, list<array<string, mixed>>> $overflow
     * @param array<string, true>            $replyFailed
     */
    private function seedRequestMaps(
        RelayProxyBridge $bridge,
        array $pending,
        array $delivering,
        array $overflow,
        array $replyFailed = [],
    ): void {
        $maps = [
            'pending' => $pending,
            'delivering' => $delivering,
            'overflow' => $overflow,
            'replyFailed' => $replyFailed,
        ];
        foreach ($maps as $name => $value) {
            $property = new ReflectionProperty(RelayProxyBridge::class, $name);
            $property->setAccessible(true);
            $property->setValue($bridge, $value);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function readBridgeMap(RelayProxyBridge $bridge, string $name): array
    {
        $property = new ReflectionProperty(RelayProxyBridge::class, $name);
        $property->setAccessible(true);
        /** @var array<array-key, mixed> $value */
        $value = $property->getValue($bridge);
        return $value;
    }

    private function invokeDeliverer(RelayProxyBridge $bridge, Channel $channel, string $requestId): void
    {
        $method = new ReflectionMethod(RelayProxyBridge::class, 'deliverOverflow');
        $method->setAccessible(true);
        $method->invoke($bridge, $channel, $requestId);
    }
}
