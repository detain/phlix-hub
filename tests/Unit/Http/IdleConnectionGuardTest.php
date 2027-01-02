<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Http\IdleConnectionGuard;
use Phlix\Hub\Tests\Support\ScriptedEventDriver;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\TcpConnection;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function get_class_vars;
use function ini_set;
use function is_resource;
use function preg_match_all;
use function sort;
use function str_contains;
use function stream_socket_pair;
use function strpos;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * S-hub-edge-36 (phlix-hub-edge-054) — the HTTP front door must not keep an
 * ESTABLISHED connection silent forever.
 *
 * ## What this suite refuses to be (the trap that makes this row a MAJOR if
 * ## landed naively)
 *
 * The seat's literal acceptance is "default maxIdleTime 90s applied on the
 * http listener (property assertion on the built worker via the existing
 * seam)". That clause is SATISFIABLE BY A NO-OP and must not be landed as
 * one. The vendored Workerman (composer.lock pins v5.2.4) declares NO
 * `maxIdleTime` and NO `idleTimeout` anywhere in its src/, and
 * {@see Worker} is `#[AllowDynamicProperties]` — so `$worker->maxIdleTime = 90;`
 * compiles, runs, passes phpstan level 9, and enforces nothing, while
 * `property_exists($worker, 'maxIdleTime')` reports TRUE on the instance and a
 * "property assertion on the built worker" written against that predicate
 * goes GREEN on the fake. {@see
 * self::testVendorDeclaresNoIdleCeilingPropertyTheAssignmentWouldSet()} pins
 * the trap shut: the property is asserted ABSENT at the class level (the only
 * place a real listener ceiling could live), so if a future Workerman adds a
 * genuine one this test reddens and the ceiling can move upstream instead of
 * rotting here.
 *
 * ## What is pinned instead — behaviour at the real sink
 *
 * The ceiling is repo-owned: a periodic sweep over the owning worker's live
 * connections, aged on the vendor's READ+WRITTEN byte counters (so a
 * server-pushed stream that writes but never receives is NOT reaped), closing
 * a connection whose counters have frozen for at least the ceiling. The
 * acceptance is pinned on BOTH sides of the boundary, on REAL kernel sockets
 * (a socket-pair {@see TcpConnection}) under an injected monotonic fake clock
 * — never a mock's close-call count alone, because a reaped bookkeeping count
 * survives the deletion of the actual `close()`; only the socket's transition
 * to STATUS_CLOSED proves the close reached the transport. The two named
 * mutations that redden this suite: delete the sweep's `close()` (the
 * CLOSED/status assertions fail) and set the ceiling to PHP_INT_MAX (the
 * over-ceiling reap assertion fails).
 *
 * Scripted-loop harness for the arm path: a fake {@see EventInterface} is
 * installed into `Timer::$event` so `Timer::add()` takes its real `repeat()`
 * branch and the test owns fire timing (the repo's HOST-3 harness law — no
 * real sleeps).
 *
 * @package Phlix\Hub\Tests\Unit\Http
 */
final class IdleConnectionGuardTest extends TestCase
{
    use TempLoggerCapture;

    /** Peer identity the guard IS allowed to log (bare IP). */
    private const SAFE_IP = '198.51.100.77';

    /** Ported address the WARN line must never reach for. */
    private const PEELED_ADDRESS = 'tcp://198.51.100.77:44321';

    /** Tripwire shaped like a credential; must be nowhere in the capture. */
    private const CREDENTIAL_CANARY = 'CANARY.COOKIE.MUST.NEVER.BE.LOGGED';

    /** Nanoseconds per second — the fake clock's unit. */
    private const NANOS_PER_SECOND = 1_000_000_000;

    private ScriptedEventDriver $loop;

    /** Snapshot of `Timer::$event` taken before the test. */
    private ?EventInterface $previousTimerEvent = null;

    /**
     * Snapshot of `Worker::$workers` taken before the test.
     *
     * @var array<array-key, Worker>
     */
    private array $previousWorkerRegistry = [];

    /**
     * Live socket-pair ends opened by this test, closed in tearDown.
     *
     * @var list<array{0: resource, 1: resource}>
     */
    private array $openPairs = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->startLoggerCapture();

        $this->previousTimerEvent = self::readTimerEvent();
        $this->previousWorkerRegistry = self::readWorkerRegistry();

        $this->loop = new ScriptedEventDriver();
        self::writeTimerEvent($this->loop);

        IdleConnectionGuard::resetForTests();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::writeTimerEvent($this->previousTimerEvent);
        self::writeWorkerRegistry($this->previousWorkerRegistry);

        IdleConnectionGuard::resetForTests();

        foreach ($this->openPairs as $pair) {
            if (is_resource($pair[0])) {
                fclose($pair[0]);
            }
            fclose($pair[1]);
        }
        $this->openPairs = [];

        $this->stopLoggerCapture();

        parent::tearDown();
    }

    // ---- the no-op trap, pinned shut -------------------------------------------

    /**
     * THE reason this row cannot be landed as the seat's literal clause. The
     * vendored Workerman declares no idle-ceiling property, so any assignment
     * that "sets" one is a dynamic write with no sink behind it — and
     * `property_exists($instance, ...)` reports TRUE on it, which is exactly
     * the green-on-a-fake the acceptance would otherwise hand us. Assert the
     * property is absent AT THE CLASS (the only place a real ceiling would
     * live), and that setting it on an instance does not make the class
     * declare it.
     */
    public function testVendorDeclaresNoIdleCeilingPropertyTheAssignmentWouldSet(): void
    {
        $declared = get_class_vars(Worker::class);

        self::assertArrayNotHasKey(
            'maxIdleTime',
            $declared,
            'Workerman\\Worker must NOT declare maxIdleTime: if a future version adds a real '
                . 'listener ceiling, retire this repo-owned sweep and set the vendor property instead '
                . '(this pin is the tripwire that forces that decision to be made on purpose).',
        );
        self::assertArrayNotHasKey('idleTimeout', $declared);

        try {
            new ReflectionProperty(Worker::class, 'maxIdleTime');
            self::fail('ReflectionProperty resolved maxIdleTime on the class — the trap premise changed.');
        } catch (ReflectionException $e) {
            self::assertStringContainsString('maxIdleTime', $e->getMessage());
        }

        // The trap itself: a dynamic write is invisible to the class yet
        // property_exists() on the instance lies "true". This is why a
        // "property assertion on the built worker" cannot be the acceptance.
        $worker = new Worker();
        /** @phpstan-ignore-next-line intentionally writing the dynamic no-op property the trap names */
        $worker->maxIdleTime = 90;
        self::assertArrayNotHasKey(
            'maxIdleTime',
            get_class_vars(Worker::class),
            'the assignment must not promote to a declared class property',
        );
        self::assertTrue(
            property_exists($worker, 'maxIdleTime'),
            'documented trap: property_exists() on the instance is TRUE on the no-op — a test '
                . 'written against it would go green on a fake, which is the defect this pin forbids',
        );
    }

    // ---- behaviour at the real sink --------------------------------------------

    /**
     * The "just UNDER the ceiling" half of the pin: a connection idle for one
     * second less than the window on a real socket is left standing.
     */
    public function testConnectionJustUnderTheCeilingIsLeftStanding(): void
    {
        [$connection] = $this->makeLiveConnection();
        $connections = [$connection->id => $connection];

        $nanos = 1_000 * self::NANOS_PER_SECOND;
        IdleConnectionGuard::setMonotonicClockForTests(static function () use (&$nanos): int {
            return $nanos;
        });

        // Pass 1: first sight only seeds the window.
        self::assertSame(
            0,
            IdleConnectionGuard::sweep($connections, 90, 'http :8800'),
            'the seeding pass reaps nothing',
        );
        self::assertSame(1, IdleConnectionGuard::observedCount());

        // Pass 2 at ceiling-1s: inside the window, so carried, not acted on.
        $nanos += 89 * self::NANOS_PER_SECOND;
        self::assertSame(0, IdleConnectionGuard::sweep($connections, 90, 'http :8800'));
        self::assertSame(
            TcpConnection::STATUS_ESTABLISHED,
            $connection->getStatus(),
            'a connection 1s short of the ceiling must survive',
        );
        self::assertSame('', $this->capturedLoggerOutput(), 'no WARN for a connection still inside the window');
    }

    /**
     * The "idle PAST the ceiling" half, on a real kernel socket: the sweep
     * closes it and the socket actually reaches STATUS_CLOSED (not merely a
     * reaped count). Delete the sweep's `close()` and this reddens.
     */
    public function testConnectionIdlePastTheCeilingIsClosedAtTheRealSink(): void
    {
        [$connection] = $this->makeLiveConnection();
        $connections = [$connection->id => $connection];

        $nanos = 1_000 * self::NANOS_PER_SECOND;
        IdleConnectionGuard::setMonotonicClockForTests(static function () use (&$nanos): int {
            return $nanos;
        });

        IdleConnectionGuard::sweep($connections, 90, 'http :8800'); // seed

        $nanos += 90 * self::NANOS_PER_SECOND;
        self::assertSame(
            1,
            IdleConnectionGuard::sweep($connections, 90, 'http :8800'),
            'the silent connection is reaped',
        );
        self::assertSame(
            TcpConnection::STATUS_CLOSED,
            $connection->getStatus(),
            'the close must reach the transport, not just the bookkeeping map',
        );
        // The reaped entry is released, so the map does not grow across passes.
        self::assertSame(0, IdleConnectionGuard::observedCount(), 'a reaped connection leaves the observed map');

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('"reason":"idle_ceiling"', $log);
        self::assertStringContainsString('"listener":"http :8800"', $log);
        self::assertStringContainsString('"ceiling_seconds":90', $log);
        self::assertStringContainsString('"idle_seconds":90', $log);
    }

    /**
     * MUTATION PROOF for the "window is measured in BYTES, not dispatched
     * requests" law: a connection whose byte counters MOVE is kept alive even
     * though the clock has passed the original seed window. An onMessage-stamp
     * implementation (idle = no complete request) would reap this server-pushed
     * stream and fail this pin.
     */
    public function testTrafficSinceLastSweepResetsTheWindow(): void
    {
        [$connection] = $this->makeLiveConnection();
        $connections = [$connection->id => $connection];

        $nanos = 1_000 * self::NANOS_PER_SECOND;
        IdleConnectionGuard::setMonotonicClockForTests(static function () use (&$nanos): int {
            return $nanos;
        });

        IdleConnectionGuard::sweep($connections, 90, 'http :8800'); // seed at t=1000

        // At t=1089 the connection pushes a byte; at t=1095 it is only 6s from
        // its last byte, even though it is 95s from its first sight.
        $nanos += 89 * self::NANOS_PER_SECOND;
        $connection->bytesWritten += 4096;
        IdleConnectionGuard::sweep($connections, 90, 'http :8800'); // re-seeds on the move

        $nanos += 6 * self::NANOS_PER_SECOND;
        self::assertSame(
            0,
            IdleConnectionGuard::sweep($connections, 90, 'http :8800'),
            'recent traffic must reset the window',
        );
        self::assertSame(
            TcpConnection::STATUS_ESTABLISHED,
            $connection->getStatus(),
            'a streaming connection that writes must not be reaped',
        );
    }

    /**
     * A past-ceiling connection already tearing down is left alone (no second
     * act, no WARN) — teardown owns the close.
     */
    public function testAlreadyClosingConnectionIsNotActedOn(): void
    {
        $connection = $this->makeMockConnection(TcpConnection::STATUS_CLOSING);
        $connection->expects(self::never())->method('close');
        $connections = [$connection->id => $connection];

        $nanos = 1_000 * self::NANOS_PER_SECOND;
        IdleConnectionGuard::setMonotonicClockForTests(static function () use (&$nanos): int {
            return $nanos;
        });

        IdleConnectionGuard::sweep($connections, 90, 'http :8800'); // seed
        $nanos += 90 * self::NANOS_PER_SECOND;
        self::assertSame(
            0,
            IdleConnectionGuard::sweep($connections, 90, 'http :8800'),
            'a closing socket is not reaped again',
        );
        self::assertSame('', $this->capturedLoggerOutput(), 'no WARN for a socket already in teardown');
    }

    // ---- the armed chain (timer -> sweep -> close) -----------------------------

    /**
     * startSweep() arms ONE persistent sweep at the clamped interval and the
     * callback it armed, when fired, runs the real close over the worker's own
     * connections. This pins the wiring end to end, not just sweep() in
     * isolation.
     */
    public function testStartSweepArmsAPersistentTimerWhoseFireClosesIdleConnections(): void
    {
        $worker = new Worker();
        [$connection] = $this->makeLiveConnection();
        $worker->connections = [$connection->id => $connection];

        $nanos = 1_000 * self::NANOS_PER_SECOND;
        IdleConnectionGuard::setMonotonicClockForTests(static function () use (&$nanos): int {
            return $nanos;
        });

        $timerId = IdleConnectionGuard::startSweep($worker, 90, 'http :8800');

        self::assertNotNull($timerId, 'a positive ceiling arms a timer');
        self::assertSame(
            [15.0],
            $this->loop->repeats,
            'the sweep arms as a PERSISTENT repeat at the clamped interval, never a one-shot',
        );
        self::assertSame([], $this->loop->delays, 'the sweep must not arm a one-shot delay');

        // Fire the armed callback once to seed, advance past the ceiling, fire
        // again — the close must reach the real socket.
        $this->loop->fire($timerId);
        $nanos += 90 * self::NANOS_PER_SECOND;
        $this->loop->fire($timerId);

        self::assertSame(
            TcpConnection::STATUS_CLOSED,
            $connection->getStatus(),
            'the timer callback must run the sweep to the real close',
        );
    }

    public function testZeroCeilingArmsNothing(): void
    {
        $worker = new Worker();

        self::assertNull(IdleConnectionGuard::startSweep($worker, 0, 'http :8800'), 'the `0` = off law arms no timer');
        self::assertSame([], $this->loop->repeats);
    }

    /**
     * Containment (S312 family): a throw from Timer::add() outside a loop must
     * never escape startSweep() and take down onWorkerStart — the child keeps
     * running without a ceiling and logs the arm failure. The worker is created
     * BEFORE the registry is emptied because `new Worker()` self-registers, and
     * an empty registry is what makes the vendor Timer::add() throw.
     */
    public function testArmFailureIsContainedAndAttributed(): void
    {
        $worker = new Worker();

        self::writeTimerEvent(null);
        self::writeWorkerRegistry([]);

        $result = IdleConnectionGuard::startSweep($worker, 90, 'http :8800');

        self::assertNull($result, 'a failed arm returns null, never throws');
        self::assertStringContainsString(
            'idle-ceiling sweep unavailable',
            $this->capturedLoggerOutput(),
            'the arm failure is logged, never silent',
        );
    }

    /**
     * Containment of the sweep itself: a throwing logger inside the timer
     * callback must not escape (the close still proceeds).
     */
    public function testThrowingLoggerStillClosesTheIdleConnection(): void
    {
        $throwing = $this->createStub(StructuredLogger::class);
        $throwing->method('warning')->willThrowException(new RuntimeException('logging stack down'));
        (new ReflectionProperty(LoggerFactory::class, 'loggers'))->setValue(null, [LogChannels::HTTP => $throwing]);

        // The guard's last-resort breadcrumb is error_log(); redirect it to a
        // file so the fallback is provable AND stdout stays clean (the suite
        // fails on unexpected test output). Same harness law as the sibling
        // HeaderPhaseGuard throwing-logger pin.
        $fallbackFile = tempnam(sys_get_temp_dir(), 'phlix-hub-idleguard-elog-');
        self::assertIsString($fallbackFile);
        $previousErrorLog = ini_set('error_log', $fallbackFile);

        try {
            [$connection] = $this->makeLiveConnection();
            $connections = [$connection->id => $connection];

            $nanos = 1_000 * self::NANOS_PER_SECOND;
            IdleConnectionGuard::setMonotonicClockForTests(static function () use (&$nanos): int {
                return $nanos;
            });

            IdleConnectionGuard::sweep($connections, 90, 'http :8800');
            $nanos += 90 * self::NANOS_PER_SECOND;

            self::assertSame(1, IdleConnectionGuard::sweep($connections, 90, 'http :8800'));
            self::assertSame(
                TcpConnection::STATUS_CLOSED,
                $connection->getStatus(),
                'a throwing WARN must not suppress the close',
            );

            $breadcrumb = (string) file_get_contents($fallbackFile);
            self::assertStringContainsString('idle-ceiling warning log write failed', $breadcrumb);
            self::assertStringContainsString('logging stack down', $breadcrumb);
        } finally {
            ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
            unlink($fallbackFile);
        }
    }

    // ---- redaction law ---------------------------------------------------------

    public function testWarnLineFieldSetIsPinnedClosedNoAddressPortOrPayload(): void
    {
        $connection = $this->makeMockConnection();
        $connection->method('getRemoteAddress')->willReturn(self::PEELED_ADDRESS);
        $connection->method('getLocalAddress')->willReturn(self::CREDENTIAL_CANARY);
        $connections = [$connection->id => $connection];

        $nanos = 1_000 * self::NANOS_PER_SECOND;
        IdleConnectionGuard::setMonotonicClockForTests(static function () use (&$nanos): int {
            return $nanos;
        });

        IdleConnectionGuard::sweep($connections, 90, 'http :8800');
        $nanos += 90 * self::NANOS_PER_SECOND;
        IdleConnectionGuard::sweep($connections, 90, 'http :8800');

        $log = $this->capturedLoggerOutput();
        self::assertStringNotContainsString(self::PEELED_ADDRESS, $log);
        self::assertStringNotContainsString(':44321', $log);
        self::assertStringNotContainsString(self::CREDENTIAL_CANARY, $log);
        self::assertStringContainsString('"remote_ip":"' . self::SAFE_IP . '"', $log);

        $contextKeys = $this->warnLineContextKeys($log);
        // Order-independent SET pin: the context array is built in emission
        // order (reason first), so both sides are sorted before comparison —
        // what must not drift is the MEMBERSHIP, never the sequence.
        sort($contextKeys);
        $expected = [
            'bytes_read',
            'bytes_written',
            'ceiling_seconds',
            'channel',
            'idle_seconds',
            'listener',
            'reason',
            'remote_ip',
        ];
        sort($expected);
        self::assertSame(
            $expected,
            $contextKeys,
            'the idle_ceiling WARN may log EXACTLY these fields — adding any other (payload, '
                . 'address-with-port, identity) is a redaction-law breach and must redden this pin',
        );
    }

    // ---- config + wiring -------------------------------------------------------

    public function testApplicationAndConfigCarryTheIdleCeilingKnob(): void
    {
        $root = dirname(__DIR__, 3);

        $appSource = (string) file_get_contents($root . '/src/Application.php');
        self::assertStringContainsString('IdleConnectionGuard::resolveCeilingSeconds', $appSource);
        self::assertStringContainsString("'http_idle_ceiling_seconds'", $appSource);
        self::assertStringContainsString('IdleConnectionGuard::startSweep(', $appSource);
        self::assertStringContainsString(
            '$worker->onWorkerStart = static function (Worker $httpWorker)',
            $appSource,
            'the sweep must be armed per-child from onWorkerStart, which is passed the owning worker',
        );

        // The arm sits INSIDE the onWorkerStart body (after its opening), not in
        // the master: the connection registry it scans is per-process.
        $startPos = (int) strpos($appSource, '$worker->onWorkerStart = static function (Worker $httpWorker)');
        $armPos = (int) strpos($appSource, 'IdleConnectionGuard::startSweep(');
        self::assertGreaterThan($startPos, $armPos, 'the sweep arm must live inside onWorkerStart');

        $configSource = (string) file_get_contents($root . '/config/server.php');
        self::assertStringContainsString('HUB_HTTP_IDLE_CEILING_SECONDS', $configSource);
        self::assertStringContainsString("'http_idle_ceiling_seconds'", $configSource);
    }

    public function testConfigServerDefaultsTheCeilingAndParsesTheEnv(): void
    {
        $root = dirname(__DIR__, 3);
        $previous = getenv('HUB_HTTP_IDLE_CEILING_SECONDS');

        try {
            // unset -> the documented default (fail to SAFE bound, not to off).
            putenv('HUB_HTTP_IDLE_CEILING_SECONDS');
            $config = require $root . '/config/server.php';
            self::assertSame(
                IdleConnectionGuard::DEFAULT_CEILING_SECONDS,
                $config['http_idle_ceiling_seconds'],
                'unset env must yield the 90s default, never the off sentinel',
            );

            // override respected.
            putenv('HUB_HTTP_IDLE_CEILING_SECONDS=45');
            $config = require $root . '/config/server.php';
            self::assertSame(45, $config['http_idle_ceiling_seconds']);

            // `0` = off survives parsing.
            putenv('HUB_HTTP_IDLE_CEILING_SECONDS=0');
            $config = require $root . '/config/server.php';
            self::assertSame(0, $config['http_idle_ceiling_seconds'], 'the `0` = off law survives parsing');

            // JUNK falls back to the default, NOT to 0 — the whole reason this
            // key uses the numeric-gated $envInt reader and not the bare-cast
            // EnvConfig::integer (which would turn "abc" into 0 = off and
            // silently disarm the ceiling on a typo).
            putenv('HUB_HTTP_IDLE_CEILING_SECONDS=abc');
            $config = require $root . '/config/server.php';
            self::assertSame(
                IdleConnectionGuard::DEFAULT_CEILING_SECONDS,
                $config['http_idle_ceiling_seconds'],
                'a typo must NOT collapse to the off sentinel — the guard stays ON',
            );
        } finally {
            if ($previous === false) {
                putenv('HUB_HTTP_IDLE_CEILING_SECONDS');
            } else {
                putenv('HUB_HTTP_IDLE_CEILING_SECONDS=' . $previous);
            }
        }
    }

    public function testResolveCeilingSecondsIsJunkSafeAndKeepsTheOffSentinel(): void
    {
        self::assertSame(90, IdleConnectionGuard::resolveCeilingSeconds(null));
        self::assertSame(90, IdleConnectionGuard::resolveCeilingSeconds('abc'));
        self::assertSame(90, IdleConnectionGuard::resolveCeilingSeconds(-3), 'a negative is a typo, not a policy');
        self::assertSame(0, IdleConnectionGuard::resolveCeilingSeconds(0), '`0` is the documented off switch');
        self::assertSame(45, IdleConnectionGuard::resolveCeilingSeconds(45));
        self::assertSame(45, IdleConnectionGuard::resolveCeilingSeconds('45'));
    }

    public function testSweepIntervalClampsToHalfTheCeiling(): void
    {
        self::assertSame(15.0, IdleConnectionGuard::sweepIntervalSeconds(90), 'normal ceiling uses the 15s interval');
        self::assertSame(5.0, IdleConnectionGuard::sweepIntervalSeconds(10), 'a short ceiling gets a finer sweep');
        self::assertSame(1.0, IdleConnectionGuard::sweepIntervalSeconds(1), 'never finer than 1s');
    }

    // ---- helpers ----------------------------------------------------------------

    /**
     * A real kernel-socket TcpConnection (status ESTABLISHED), so the close
     * under test reaches a transport and the status transition is observable.
     *
     * @return array{0: TcpConnection, 1: array{0: resource, 1: resource}}
     */
    private function makeLiveConnection(): array
    {
        /** @var array{0: resource, 1: resource} $pair */
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->openPairs[] = $pair;
        $connection = new TcpConnection(new Select(), $pair[0]);

        return [$connection, $pair];
    }

    /**
     * @return TcpConnection&MockObject
     */
    private function makeMockConnection(int $status = TcpConnection::STATUS_ESTABLISHED): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn(self::SAFE_IP);
        // Set once, by argument: PHPUnit matches invocation rules in order, so
        // a second ->method('getStatus') in a caller would be dead code and the
        // connection would read ESTABLISHED regardless — the trap that made the
        // teardown test reap. Every status a test needs goes through here.
        $connection->method('getStatus')->willReturn($status);
        $connection->id = 4242;
        $connection->bytesRead = 0;
        $connection->bytesWritten = 0;

        return $connection;
    }

    /**
     * Quoted keys of the idle_ceiling WARN line's context object.
     *
     * @return list<string>
     */
    private function warnLineContextKeys(string $log): array
    {
        foreach (explode("\n", $log) as $line) {
            if (!str_contains($line, '{"reason":"idle_ceiling"')) {
                continue;
            }

            $slice = substr($line, (int) strpos($line, '{"reason":"idle_ceiling"'));
            preg_match_all('/"([a-z_]+)":/', $slice, $matches);

            /** @var list<string> $keys */
            $keys = $matches[1];

            return $keys;
        }

        self::fail('no idle_ceiling context slice found in the capture');
    }

    private static function readTimerEvent(): ?EventInterface
    {
        /** @var EventInterface|null $value */
        $value = (new ReflectionProperty(Timer::class, 'event'))->getValue();

        return $value;
    }

    private static function writeTimerEvent(?EventInterface $event): void
    {
        (new ReflectionProperty(Timer::class, 'event'))->setValue(null, $event);
    }

    /**
     * @return array<array-key, Worker>
     */
    private static function readWorkerRegistry(): array
    {
        /** @var array<array-key, Worker> $value */
        $value = (new ReflectionProperty(Worker::class, 'workers'))->getValue();

        return $value;
    }

    /**
     * @param array<array-key, Worker> $workers
     */
    private static function writeWorkerRegistry(array $workers): void
    {
        (new ReflectionProperty(Worker::class, 'workers'))->setValue(null, $workers);
    }
}
