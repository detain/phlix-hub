<?php

/**
 * Phlix hub test: SyncPlay Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\SyncPlay;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Relay\WebSocketCloseFrame;
use Phlix\Hub\SyncPlay\SyncPlayClient;
use Phlix\Hub\SyncPlay\SyncPlayRelayWorker;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

use function abs;
use function array_slice;
use function count;
use function file;
use function implode;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function time;

/**
 * S-tunnel-040 (finding hub-tunnel-072) — the `:8804` liveness timer is a
 * GUARDED arm and the sweep it holds is contained.
 *
 * ## The defect
 *
 * `livenessTick()` was armed bare (`[$this, 'livenessTick']`) over a body with
 * no `try`, while its sibling mount-revalidation arm a few lines below it
 * carried BOTH halves of the guard. The docblock asserted the sweep was
 * "bounded and total by design" — an assumption, not a proof:
 * `$connection->send()` is a throw vector, and Workerman installs exactly ONE
 * error handler on a worker's loop (`Worker::run()` → `Worker::stopAll(250)`).
 * One throw out of the ping sweep therefore did not lose a tick — it ended the
 * count=1 process, and with it the ping/reap law for EVERY watch party that
 * worker served: the ghost host the sweep exists to evict freezes its party
 * forever precisely because the timer that proves it dead died.
 *
 * ## What these pins hold
 *
 *  1. Containment is PER CLIENT. A socket whose ping throws costs that socket
 *     its own ping and nothing else — the silent neighbour behind it is still
 *     reaped with its 1013 close frame and the healthy neighbour is still
 *     pinged. A body-level-only `try` would pass "the tick did not throw"
 *     while quietly skipping every client queued after the poisoned one, so
 *     the neighbour assertions are the teeth, not the absence of a throw.
 *  2. The last-resort barrier: a throw from inside the per-client containment
 *     (here a log handler that dies) is caught one level up, so the tick
 *     returns.
 *  3. The arming site routes through the guarded tick AND sits in its own
 *     `try` — asserted on the source, because "the guard exists" says nothing
 *     about "the timer uses it" (the same omission shape
 *     {@see \Phlix\Hub\Tests\Unit\MaintenanceSweepGuardTest} pins for the
 *     idle reaper).
 *  4. After a throwing tick the timer entry is STILL armed with the vendor's
 *     re-arm predicate intact (`persistent` && `Timer::$status[$id]`, see
 *     `Timer::tick()`), and the next fire still pings.
 *
 * The mock-socket harness follows
 * {@see \Phlix\Hub\Tests\Unit\SyncPlay\SyncPlayLivenessTest}; the RELAY-logger
 * swap follows
 * {@see \Phlix\Hub\Tests\Unit\Relay\RelayWorkerExceptionBarrierTest}; the
 * Workerman task-table access follows
 * {@see \Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl}.
 *
 * No coverage metadata: it discards other files' coverage in this repository
 * (S311). Do not spell the tag name here either — in a docblock it is parsed
 * as a real, invalid entry and throws this file's attribution away.
 *
 * @package Phlix\Hub\Tests\Unit\SyncPlay
 */
final class SyncPlayLivenessGuardTest extends TestCase
{
    use WorkermanTimerRuntimeControl;
    use LoggerFactoryIsolation;

    /** The wire shape of the liveness probe: FIN+opcode 0x9, empty payload. */
    private const PING_WIRE = "\x89\x00";

    /**
     * Every warning line the tick logged, in call order.
     *
     * @var list<array{0: string, 1: array<string, mixed>}>
     */
    private array $lines = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        SyncPlayRelayWorker::reset();
        $this->lines = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        SyncPlayRelayWorker::reset();
    }

    // --------------------------------------------- 1. per-client containment

    /**
     * The core cure: one poisoned socket must not spare the ghost behind it
     * nor starve the healthy neighbour of its ping. Pre-S-tunnel-040 the
     * RuntimeException from `send()` escaped the sweep, so neither of the two
     * later clients was touched at all.
     */
    public function testThrowingPingIsContainedPerClientAndTheSweepFinishes(): void
    {
        $this->injectRecordingLogger();
        $this->client($this->connectionThatThrowsOnSend('socket exploded'));

        $ghostSink = [];
        $ghostConn = $this->recordingConnection($ghostSink);
        $this->makeHandshakeComplete($ghostConn);
        $ghost = $this->client($ghostConn, silent: true);
        $ghostConn->expects(self::once())
            ->method('close')
            ->with(WebSocketCloseFrame::bytes(SyncPlayRelayWorker::CLOSE_LIVENESS_TIMEOUT), true);

        $liveSink = [];
        $liveConn = $this->recordingConnection($liveSink);
        $this->client($liveConn);

        self::assertSame(
            3,
            self::clientCount(),
            'control: three mounts registered, or the sweep below proves nothing',
        );

        $this->worker()->livenessTick();

        self::assertSame(
            [],
            $ghostSink,
            'a reaped socket gets a close frame, never a ping it cannot answer',
        );
        self::assertSame(
            [self::PING_WIRE],
            $liveSink,
            'the healthy neighbour past a throwing socket is still pinged — the sweep did not stop at the failure',
        );

        $contained = $this->linesMatching('client sweep failed');
        self::assertCount(1, $contained, 'exactly one containment line for the one poisoned socket');
        self::assertSame('socket exploded', $contained[0][1]['error'] ?? null);
        self::assertSame(RuntimeException::class, $contained[0][1]['exception'] ?? null);

        $reaped = $this->linesMatching('reaping silent client');
        self::assertCount(1, $reaped, 'the ghost behind the failure was still reaped');
        self::assertSame($ghost->clientId, $reaped[0][1]['client_id'] ?? null);
    }

    // --------------------------------------------- 2. last-resort barrier

    /**
     * The per-client containment is itself a call site: a log handler that
     * dies while reporting the failure must not escape the tick. This is what
     * the entry-level barrier exists for, and it is mutation-toothed — delete
     * the wrapper and this throws straight out of `livenessTick()`.
     */
    public function testThrowingContainmentLineIsCaughtByTheTickLevelBarrier(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            function (string $message, array $context = []): void {
                if (str_contains($message, 'client sweep failed')) {
                    throw new RuntimeException('log handler died');
                }

                $this->lines[] = [$message, $context];
            },
        );
        $this->swapRelayLogger($logger);

        $this->client($this->connectionThatThrowsOnSend('socket exploded'));

        $this->worker()->livenessTick();

        $barrier = $this->linesMatching('SyncPlay liveness: tick failed');
        self::assertCount(1, $barrier, 'the escape was reported once by the last-resort guard');
        self::assertSame('log handler died', $barrier[0][1]['error'] ?? null);
        self::assertSame(RuntimeException::class, $barrier[0][1]['exception'] ?? null);
    }

    // --------------------------------------------- 3. the arming site

    /**
     * Asserting the guard works says nothing about whether the arming site
     * uses it. Both arms must be visible in the source: the `try` around
     * `Timer::add`, the guarded tick inside the closure, and the two catch
     * bodies (entry barrier + per-client containment).
     */
    public function testTheLivenessTimerIsArmedThroughTheGuard(): void
    {
        $source = self::methodText(new ReflectionMethod(SyncPlayRelayWorker::class, 'onWorkerStart'));

        self::assertMatchesRegularExpression(
            '/try \{\s*Timer::add\(\s*self::LIVENESS_PING_INTERVAL_SECONDS,\s*'
            . 'function \(\): void \{\s*\$this->livenessTick\(\);/',
            $source,
            'the liveness timer must be armed inside a Throwable guard AND through the guarded '
            . 'tick, not by the bare [$this, \'livenessTick\'] route it shipped with',
        );
        self::assertStringContainsString(
            'SyncPlay: liveness timer init failed',
            $source,
            'the catch arm must be a log, not a comment',
        );

        $tick = self::methodText(new ReflectionMethod(SyncPlayRelayWorker::class, 'livenessTick'));
        self::assertStringContainsString('catch (Throwable', $tick, 'the tick entry point carries the barrier');

        $sweep = self::methodText(new ReflectionMethod(SyncPlayRelayWorker::class, 'runLivenessTick'));
        self::assertStringContainsString(
            'catch (Throwable',
            $sweep,
            'containment is per client, so one poisoned socket cannot skip the rest of the pass',
        );
    }

    // --------------------------------------------- 4. the timer re-arms

    /**
     * Fire the callback the timer ACTUALLY holds — pulled out of Workerman's
     * task table after a real `onWorkerStart()` — with a poisoned mount in the
     * map. Nothing escapes, the entry is still there with the vendor's re-arm
     * predicate intact, and the NEXT fire still pings the healthy client.
     *
     * The production kill mechanism is an escaped Throwable reaching the loop's
     * single error handler, so "no escape + an intact armed entry" is what
     * re-arming means under this harness: `Timer::tick()` re-queues a
     * persistent task only while `Timer::$status[$id]` is set, and nothing but
     * `Timer::del()`/`Worker::stopAll()` ever clears it.
     */
    public function testAThrowingTickLeavesTheArmedTimerInPlaceAndTheNextTickStillRuns(): void
    {
        $this->forceWorkermanRuntime();
        $this->injectRecordingLogger();

        $liveSink = [];
        $liveConn = $this->recordingConnection($liveSink);
        $this->client($this->connectionThatThrowsOnSend('socket exploded'));
        $this->client($liveConn);

        $worker = $this->worker();
        $worker->onWorkerStart();

        $armed = $this->armedTimer((float) SyncPlayRelayWorker::LIVENESS_PING_INTERVAL_SECONDS);

        ($armed['callback'])();

        self::assertSame(
            [self::PING_WIRE],
            $liveSink,
            'the armed callback is the real sweep: the healthy client was pinged through it',
        );
        self::assertTrue($armed['persistent'], 'the liveness timer must stay persistent');
        self::assertSame(
            true,
            self::readTimerStatus()[$armed['timerId']] ?? null,
            'a lost Timer::$status latch is a lost timer — the entry must still be armed after the throw',
        );

        // And it keeps running: a second fire of the SAME armed entry pings
        // again, having swallowed the poisoned socket once more.
        ($armed['callback'])();

        self::assertSame(
            [self::PING_WIRE, self::PING_WIRE],
            $liveSink,
            'the loop survived the first failure and served the next tick',
        );
        self::assertCount(
            2,
            $this->linesMatching('client sweep failed'),
            'both fires reached the poisoned socket — the sweep stays idempotent under failure',
        );
    }

    // ------------------------------------------------------------- harness

    private function worker(): SyncPlayRelayWorker
    {
        return new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->unusedContainer());
    }

    /**
     * The liveness sweep resolves NOTHING through the container (unlike the
     * revalidation sweep), so the seam stays a stub that refuses to be asked —
     * a future tick that starts reaching for a service fails here loudly
     * instead of quietly depending on one this harness never modelled.
     */
    private function unusedContainer(): ContainerInterface
    {
        return new class () implements ContainerInterface {
            #[\Override]
            public function get(string $id): mixed
            {
                throw new RuntimeException("the liveness sweep must resolve nothing, asked for: {$id}");
            }

            #[\Override]
            public function has(string $id): bool
            {
                return false;
            }
        };
    }

    /**
     * Register one client on the worker's process-global map — the same door
     * the production auth path fills, opened by reflection so the test drives
     * liveness state without a socket, a token or a DB.
     */
    private function client(TcpConnection&MockObject $connection, bool $silent = false): SyncPlayClient
    {
        $client = new SyncPlayClient(
            $connection,
            'srv-' . spl_object_id($connection),
            'cli-' . spl_object_id($connection),
            'user-a',
            'room-a',
        );

        if ($silent) {
            $client->lastSeenAt = time() - SyncPlayRelayWorker::LIVENESS_REAP_AFTER_SILENCE_SECONDS;
        }

        $property = new ReflectionProperty(SyncPlayRelayWorker::class, 'clients');
        /** @var array<int, SyncPlayClient> $clients */
        $clients = $property->getValue();
        $clients[spl_object_id($connection)] = $client;
        $property->setValue(null, $clients);

        return $client;
    }

    private static function clientCount(): int
    {
        /** @var array<int, SyncPlayClient> $clients */
        $clients = (new ReflectionProperty(SyncPlayRelayWorker::class, 'clients'))->getValue();

        return count($clients);
    }

    /** A mock socket whose raw ping write throws — the throw vector the finding names. */
    private function connectionThatThrowsOnSend(string $message): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willThrowException(new RuntimeException($message));

        return $connection;
    }

    /**
     * A mock socket recording every frame written to it.
     *
     * @param list<string> $sink
     */
    private function recordingConnection(array &$sink): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(
            static function (mixed $data) use (&$sink): bool {
                if (!is_string($data)) {
                    return false;
                }

                $sink[] = $data;

                return true;
            },
        );

        return $connection;
    }

    /**
     * Mark the handshake open so {@see WebSocketCloseFrame::reject()} takes the
     * production immediate-close arm (a liveness reap only ever meets live
     * sockets).
     */
    private function makeHandshakeComplete(TcpConnection $connection): void
    {
        $context = new stdClass();
        $context->websocketHandshake = 'open';
        $connection->context = $context;
    }

    /** Swap the memoised RELAY logger for one that records every warning line. */
    private function injectRecordingLogger(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            function (string $message, array $context = []): void {
                $this->lines[] = [$message, $context];
            },
        );

        $this->swapRelayLogger($logger);
    }

    /**
     * Write the mock into {@see LoggerFactory}'s memo so every
     * `LoggerFactory::get(LogChannels::RELAY)` inside the sweep resolves to it.
     */
    private function swapRelayLogger(StructuredLogger $logger): void
    {
        (new ReflectionProperty(LoggerFactory::class, 'loggers'))->setValue(null, [
            LogChannels::RELAY => $logger,
        ]);
    }

    /**
     * The single armed task at $intervalSeconds, with the fields
     * `Timer::tick()` reads to decide whether to re-queue it.
     *
     * @return array{timerId: int, interval: float, persistent: bool, callback: callable}
     */
    private function armedTimer(float $intervalSeconds): array
    {
        /** @var array<int, array<int, array{0: callable, 1: array<array-key, mixed>, 2: bool, 3: float}>> $tasks */
        $tasks = (new ReflectionProperty(Timer::class, 'tasks'))->getValue();

        foreach ($tasks as $bucket) {
            foreach ($bucket as $timerId => $task) {
                if (abs((float) $task[3] - $intervalSeconds) < 0.001) {
                    return [
                        'timerId' => (int) $timerId,
                        'interval' => (float) $task[3],
                        'persistent' => (bool) $task[2],
                        'callback' => $task[0],
                    ];
                }
            }
        }

        self::fail(sprintf('no timer callback is armed at %.1fs', $intervalSeconds));
    }

    /**
     * @return array<int, mixed>
     */
    private static function readTimerStatus(): array
    {
        /** @var array<int, mixed> $status */
        $status = (new ReflectionProperty(Timer::class, 'status'))->getValue();

        return $status;
    }

    /**
     * Recorded warning lines whose message carries $needle.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function linesMatching(string $needle): array
    {
        $matched = [];
        foreach ($this->lines as [$message, $context]) {
            if (str_contains($message, $needle)) {
                $matched[] = [$message, $context];
            }
        }

        return $matched;
    }

    private static function methodText(ReflectionMethod $method): string
    {
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);

        return implode('', array_slice(
            $lines,
            (int) $method->getStartLine() - 1,
            (int) $method->getEndLine() - (int) $method->getStartLine() + 1,
        ));
    }
}
