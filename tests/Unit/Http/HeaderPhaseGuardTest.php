<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http;

use Phlix\Hub\Application;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Http\HeaderPhaseGuard;
use Phlix\Hub\Tests\Support\ScriptedEventDriver;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\TcpConnection;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

use function file_get_contents;
use function ini_set;
use function preg_match_all;
use function sort;
use function stream_socket_pair;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * S-hub-edge-15 (phlix-hub-edge-017) — the HTTP front door must not keep
 * sockets that never complete a request head.
 *
 * The finding: the HTTP worker's onConnect pinned only the declared 1 MiB
 * body cap (M-HUB-30) — a SIZE bound. Nothing bounded TIME: a slow-loris
 * client trickling headers, or any client that falls silent after connect,
 * held a worker connection slot and the vendor reassembly buffer
 * indefinitely. This suite pins the cure: a repo-owned, config-gated
 * deadline armed at TCP-accept and cancelled by the first complete request
 * dispatch, answering silence with ONE WARN line (`reason=
 * header_phase_timeout`) + a plain close.
 *
 * Scripted-loop harness (no real sleeps): a fake {@see EventInterface} is
 * installed into `Timer::$event`, so `Timer::add(..., persistent:false)`
 * takes its real delegation branch and the test owns fire timing. The fake
 * allocates ids from 0 ON PURPOSE — Events\Event's first timer id really is
 * 0 while StreamSelect/Ev/Swoole start at 1, so the fake is STRICTER than
 * production, and its offDelay deliberately LEAVES the callback fireable
 * (adversarial driver simulation), so the guard's own map-identity gate must
 * be what renders a cancelled deadline inert — not vendor luck.
 *
 * Wire law: successful clients see byte-identical behavior — their deadline
 * is cancelled before the handler does anything, and the body-cap 413 stays
 * the dispatch boundary's own refusal. No close codes, no envelopes, and the
 * WARN line's context key set is pinned closed (the zero-payload redaction
 * law: an incomplete head is untrusted input; the transport byte counters
 * are the F-3 fingerprint idiom, not payload).
 *
 * @package Phlix\Hub\Tests\Unit\Http
 */
final class HeaderPhaseGuardTest extends TestCase
{
    use TempLoggerCapture;

    /** Peer identity the guard IS allowed to log (bare IP, F-4 law). */
    private const SAFE_IP = '198.51.100.23';

    /** Ported address the WARN line must never reach for. */
    private const PEELED_ADDRESS = 'tcp://198.51.100.23:43210';

    /** Tripwire shaped like a credential; must be nowhere in the capture. */
    private const CREDENTIAL_CANARY = 'CANARY.ENROLLMENT.JWT.MUST.NEVER.BE.LOGGED';

    private ScriptedEventDriver $loop;

    /** Snapshot of `Timer::$event` taken before the test. */
    private ?EventInterface $previousTimerEvent = null;

    /**
     * Snapshot of `Worker::$workers` taken before the test.
     *
     * @var array<array-key, Worker>
     */
    private array $previousWorkerRegistry = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->startLoggerCapture();

        $this->previousTimerEvent = self::readTimerEvent();
        $this->previousWorkerRegistry = self::readWorkerRegistry();

        $this->loop = new ScriptedEventDriver();
        self::writeTimerEvent($this->loop);

        HeaderPhaseGuard::resetForTests();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::writeTimerEvent($this->previousTimerEvent);
        self::writeWorkerRegistry($this->previousWorkerRegistry);

        HeaderPhaseGuard::resetForTests();

        $this->stopLoggerCapture();

        parent::tearDown();
    }

    // ---- deadline lifecycle ---------------------------------------------------

    public function testSilentInboundIsClosedAtDeadlineWithHeaderPhaseTimeoutReason(): void
    {
        $connection = $this->makeSilentConnection();
        $connection->expects($this->once())->method('close');

        $this->armGuard(10.0)($connection);

        $this->assertSame([10.0], $this->loop->delays, 'the deadline must arm as a ONE-SHOT delay at the bound');
        $this->assertSame([], $this->loop->repeats, 'the deadline must never arm as a repeating timer');
        $this->assertSame(
            0,
            $this->loop->lastDelayId,
            'the driver hands out id 0 first — the guard must not treat it as "no timer"',
        );
        $this->assertSame(1, HeaderPhaseGuard::armedCount());

        $this->loop->fire(0);

        $log = $this->capturedLoggerOutput();
        $this->assertStringContainsString('"reason":"header_phase_timeout"', $log);
        $this->assertStringContainsString('"listener":"http :8000"', $log);
        $this->assertStringContainsString('"remote_ip":"' . self::SAFE_IP . '"', $log);
        // F-3 fingerprint shape: a trickling head reads small, writes zero —
        // the slow-loris signature carried in transport counters only.
        $this->assertStringContainsString('"bytes_read":1533', $log);
        $this->assertSame(0, HeaderPhaseGuard::armedCount(), 'the fired deadline releases its slot');
    }

    public function testWarnLineFieldSetIsPinnedClosedNoAddressPortOrPayload(): void
    {
        $connection = $this->makeSilentConnection();
        // Fields a careless implementation could reach for and must not: the
        // ported address and (by shape of the field-set pin) anything else.
        $connection->method('getRemoteAddress')->willReturn(self::PEELED_ADDRESS);
        $connection->method('getLocalAddress')->willReturn(self::CREDENTIAL_CANARY);

        $this->armGuard(10.0)($connection);
        $this->loop->fire(0);

        $log = $this->capturedLoggerOutput();
        $this->assertStringNotContainsString(self::PEELED_ADDRESS, $log);
        $this->assertStringNotContainsString(':43210', $log);
        $this->assertStringNotContainsString(self::CREDENTIAL_CANARY, $log);

        $contextKeys = $this->warnLineContextKeys($log);
        $expected = [
            'bytes_read',
            'bytes_written',
            'channel',
            'elapsed_seconds',
            'listener',
            'reason',
            'remote_ip',
            'timeout_seconds',
        ];
        sort($contextKeys);
        $this->assertSame(
            $expected,
            $contextKeys,
            'the header_phase_timeout WARN line may log EXACTLY these fields — adding any other (payload, '
                . 'address-with-port, identity) is a redaction-law breach and must redden this pin',
        );
    }

    public function testDispatchedRequestCancelsTheDeadlineAndNeverCloses(): void
    {
        $connection = $this->makeSilentConnection();
        $connection->expects($this->never())->method('close');

        $this->armGuard(10.0)($connection);
        HeaderPhaseGuard::cancel($connection);

        $this->assertSame([0], $this->loop->cancelled, 'cancel must del() the armed id (0 is a REAL id)');
        $this->assertSame(0, HeaderPhaseGuard::armedCount());

        // Adversarial driver: offDelay left the callback installed — the
        // guard's map-identity gate is what must make the late fire inert.
        $this->loop->fire(0);

        $this->assertSame(
            '',
            $this->capturedLoggerOutput(),
            'a cancelled deadline must log nothing when it fires late',
        );
    }

    public function testStaleCallbackIsInertWhenTheSlotWasReArmedByIdentity(): void
    {
        // The scenario the fire-path identity clause ($held !== $timerId)
        // guards — the slot re-armed while the stale callback is still
        // fireable (the adversarial driver guarantees fireability, so only
        // the clause can make this inert). Weakening the clause to a bare
        // null check reddens this test.
        $connection = $this->makeSilentConnection();
        $connection->expects($this->once())->method('close');

        $this->armGuard(10.0)($connection); // id 0 arms the slot
        HeaderPhaseGuard::cancel($connection);
        $this->armGuard(10.0)($connection); // id 1 re-arms the SAME object

        $this->assertSame([10.0, 10.0], $this->loop->delays, 'both arms must take the real delay branch');
        $this->assertSame([0], $this->loop->cancelled, 'cancel must del() the first id even though 0 is falsy');
        $this->assertSame(1, HeaderPhaseGuard::armedCount());

        // The departed deadline fires late: the live arm owns the slot now —
        // identity gate must refuse it with no act, no log, no slot loss.
        $this->loop->fire(0);
        $this->assertSame('', $this->capturedLoggerOutput(), 'a superseded deadline must be inert');
        $this->assertSame(1, HeaderPhaseGuard::armedCount(), 'the stale fire must not consume the live slot');

        // The live deadline (id 1) still owns the connection and acts once.
        $this->loop->fire(1);
        $this->assertStringContainsString('"reason":"header_phase_timeout"', $this->capturedLoggerOutput());
        $this->assertSame(0, HeaderPhaseGuard::armedCount());
    }

    public function testDoubleFireClosesExactlyOnce(): void
    {
        $connection = $this->makeSilentConnection();
        $connection->expects($this->once())->method('close');

        $this->armGuard(10.0)($connection);

        $this->loop->fire(0);
        $this->loop->fire(0);

        $this->assertSame(0, HeaderPhaseGuard::armedCount());
    }

    public function testDeadlineOnAlreadyClosingConnectionActsSilentlyAndReleasesItsSlot(): void
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn(self::SAFE_IP);
        $connection->method('getStatus')->willReturn(TcpConnection::STATUS_CLOSING);
        $connection->expects($this->never())->method('close');

        $this->armGuard(10.0)($connection);
        $this->loop->fire(0);

        $this->assertSame(
            '',
            $this->capturedLoggerOutput(),
            'teardown already owns the close — no second act, no second line',
        );
        $this->assertSame(0, HeaderPhaseGuard::armedCount(), 'the armed slot must still be released');
    }

    public function testThrowingCloseIsContainedAndAttributed(): void
    {
        $connection = $this->makeSilentConnection();
        $connection->method('close')->willThrowException(new RuntimeException('dead socket'));

        $this->armGuard(10.0)($connection);
        $this->loop->fire(0); // must NOT escape (R3 survivor-sweep family law)

        $log = $this->capturedLoggerOutput();
        $this->assertStringContainsString('header-phase-timeout close threw', $log);
        $this->assertStringContainsString('dead socket', $log);
    }

    /**
     * phlix-hub-tunnel-037 family law: fire() runs inside a timer callback of
     * the HTTP worker. A WARN emission that THROWS must neither consume the
     * armed slot's closing action nor crash the loop — the socket still
     * closes and the failure leaves a last-resort error_log() breadcrumb.
     */
    public function testFireSwallowsThrowingLoggerAndStillCloses(): void
    {
        $connection = $this->makeSilentConnection();
        $connection->expects($this->once())->method('close');

        $throwing = $this->createStub(StructuredLogger::class);
        $throwing->method('warning')->willThrowException(new RuntimeException('logging stack down'));
        (new ReflectionProperty(LoggerFactory::class, 'loggers'))->setValue(null, [LogChannels::HTTP => $throwing]);

        $fallbackFile = tempnam(sys_get_temp_dir(), 'phlix-hub-httpguard-elog-');
        $this->assertIsString($fallbackFile);
        $previousErrorLog = ini_set('error_log', $fallbackFile);

        try {
            $this->armGuard(10.0)($connection);
            $this->loop->fire(0);

            $this->assertSame(
                0,
                HeaderPhaseGuard::armedCount(),
                'a throwing WARN must not leave the slot or suppress the close',
            );
            $captured = (string) file_get_contents($fallbackFile);
            $this->assertStringContainsString('header-phase-timeout warning log write failed', $captured);
            $this->assertStringContainsString('logging stack down', $captured);
        } finally {
            ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
            unlink($fallbackFile);
        }
    }

    // ---- monotonic measurement (phlix-hub-edge-032) ---------------------------

    /**
     * phlix-hub-edge-032 acceptance pin: `armedAt` is an hrtime-domain sample
     * and the WARN's `elapsed_seconds` is the difference of two readings from
     * the guard's monotonic seam — an NTP step between accept and expiry can
     * neither warp nor invert the figure the incident log carries. The pin
     * injects a fake nanosecond clock, advances it 12.5 s across the scripted
     * fire, and asserts the emitted figure is the seam's difference (a
     * wall-clock pair could not be made to answer 12.5 on command).
     */
    public function testElapsedSecondsIsTheMonotonicSeamDifference(): void
    {
        $nowNanos = 5_000_000_000;
        HeaderPhaseGuard::setMonotonicClockForTests(static function () use (&$nowNanos): int {
            return $nowNanos;
        });

        $connection = $this->makeSilentConnection();
        $connection->expects($this->once())->method('close');

        $this->armGuard(10.0)($connection);

        // The scripted window elapses: the seam — not the kernel clock —
        // decides what the guard measured.
        $nowNanos += 12_500_000_000;
        $this->loop->fire(0);

        $log = $this->capturedLoggerOutput();
        $this->assertStringContainsString('"reason":"header_phase_timeout"', $log);
        $this->assertStringContainsString('"elapsed_seconds":12.5', $log);
    }

    /**
     * Source pin (the ConnectionResponseSinkTest idiom): the deadline pair
     * reads the monotonic clock, never the wall clock. A reintroduced
     * microtime() read anywhere in the guard reddens this pin.
     */
    public function testDeadlineClockReadsHrtimeNeverWallClock(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../../src/Http/HeaderPhaseGuard.php');
        $this->assertStringContainsString('use function hrtime;', $src);
        $this->assertStringNotContainsString('microtime', $src);
    }

    // ---- config gate ----------------------------------------------------------

    public function testZeroTimeoutDisablesTheGuardButStillRunsTheInnerHandler(): void
    {
        $innerRan = false;
        $handler = HeaderPhaseGuard::compose(
            static function () use (&$innerRan): void {
                $innerRan = true;
            },
            0.0,
            'http :8000',
        );

        $connection = $this->makeSilentConnection();
        $connection->expects($this->never())->method('close');

        $handler($connection);

        $this->assertTrue($innerRan, 'the declared body-cap handler must always run, guard or no guard');
        $this->assertSame([], $this->loop->delays, 'disabled guard arms nothing');
        $this->assertSame(0, HeaderPhaseGuard::armedCount());
    }

    public function testResolveTimeoutSecondsParsesBoundaryValues(): void
    {
        // Missing / slop → default (fail to SAFE bound, not to off).
        $this->assertSame(30.0, HeaderPhaseGuard::resolveTimeoutSeconds(null));
        $this->assertSame(30.0, HeaderPhaseGuard::resolveTimeoutSeconds('abc'));
        $this->assertSame(30.0, HeaderPhaseGuard::resolveTimeoutSeconds(-1));
        // Negative is a typo, not a policy — it must not flip the guard OFF.
        $this->assertSame(5.0, HeaderPhaseGuard::resolveTimeoutSeconds('5'));
        $this->assertSame(5.5, HeaderPhaseGuard::resolveTimeoutSeconds(5.5));
        // 0 IS the documented off switch.
        $this->assertSame(0.0, HeaderPhaseGuard::resolveTimeoutSeconds(0));
        $this->assertSame(0.0, HeaderPhaseGuard::resolveTimeoutSeconds('0'));
    }

    public function testArmFailureOutsideRuntimeDegradesGracefullyWithLoudLog(): void
    {
        // No event driver AND no registered workers → Timer::add takes the
        // vendor THROWING arm. The accept path must survive it (resident
        // worker containment) with a loud line, never a silent hole.
        self::writeTimerEvent(null);
        self::writeWorkerRegistry([]);

        $connection = $this->makeSilentConnection();
        $connection->expects($this->never())->method('close');

        $this->armGuard(10.0)($connection); // must NOT throw

        $log = $this->capturedLoggerOutput();
        $this->assertStringContainsString('header-phase guard unavailable', $log);
        $this->assertSame(0, HeaderPhaseGuard::armedCount());
    }

    // ---- cap composition + scripted half-request on real connections ----------

    public function testComposedHandlerStillLandsTheDeclaredBodyCapOnARealConnection(): void
    {
        /** @var array{0: resource, 1: resource} $pair */
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $connection = new TcpConnection(new Select(), $pair[0]);

        try {
            $this->armGuard(10.0)($connection);

            $this->assertSame(
                Application::MAX_REQUEST_BODY_BYTES,
                $connection->maxPackageSize,
                'guard composition must keep the M-HUB-30 cap law intact on the surface',
            );
            $this->assertSame(1, HeaderPhaseGuard::armedCount());

            HeaderPhaseGuard::cancel($connection);
            $this->assertSame(0, HeaderPhaseGuard::armedCount());
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    /**
     * The acceptance pin, executed end-to-end on a real socket pair: a peer
     * that writes a PARTIAL request head (no blank-line terminator — the
     * slow-loris posture) and then says nothing is force-closed when the
     * configured window elapses. The step accepts the scripted driver's fire
     * in place of wall-clock waiting (the repo's HOST-3 harness law); the
     * socket facts proven here are real: the deadline was armed against a
     * live kernel socket, and the close destroys it, so the peer observes EOF.
     */
    public function testHalfRequestOnASilentSocketIsForceClosedAtTheDeadline(): void
    {
        /** @var array{0: resource, 1: resource} $pair */
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $connection = new TcpConnection(new Select(), $pair[0]);

        try {
            // A head that never terminates: valid prefix, no final CRLF CRLF.
            $written = fwrite($pair[1], "GET / HTTP/1.1\r\nHost: hub\r\n");
            $this->assertGreaterThan(0, $written);

            $this->armGuard(10.0)($connection);

            $this->assertSame([10.0], $this->loop->delays);
            $this->assertSame(1, HeaderPhaseGuard::armedCount(), 'the incomplete head keeps the deadline armed');

            $this->loop->fire(0);

            $this->assertNotSame(
                TcpConnection::STATUS_ESTABLISHED,
                $connection->getStatus(),
                'the silent half-request socket must no longer be ESTABLISHED after the deadline',
            );
            $this->assertSame(TcpConnection::STATUS_CLOSED, $connection->getStatus());
            $this->assertSame(0, HeaderPhaseGuard::armedCount());

            // The peer sees the teardown: reading an emptied pipe yields ''
            // (clean EOF) and reading one whose discarded unread head
            // triggers a reset yields false — either way feof turns true,
            // proving the kernel socket is really gone, not merely un-armed
            // in a bookkeeping map.
            $peerRead = fread($pair[1], 1);
            $this->assertTrue(
                $peerRead === '' || $peerRead === false,
                'after the force-close the peer must observe nothing readable',
            );
            $this->assertTrue(feof($pair[1]), 'force-close must reach the kernel socket');

            $log = $this->capturedLoggerOutput();
            $this->assertStringContainsString('"reason":"header_phase_timeout"', $log);
        } finally {
            // destroy() owns the hub-side close once the deadline fired;
            // the guard only closes what is still open (the cancel-path
            // counterpart never reaches destroy).
            if (is_resource($pair[0])) {
                fclose($pair[0]);
            }
            fclose($pair[1]);
        }
    }

    /**
     * Counterpart pin: once the request completes, the onMessage-first cancel
     * releases the deadline and the late-fire cannot kill the (keep-alive)
     * connection — a socket that spoke correctly is never touched by the
     * guard again on this connection (disclosed per-connection boundary).
     */
    public function testCancelForADispatchedRequestLeavesTheRealSocketOpen(): void
    {
        /** @var array{0: resource, 1: resource} $pair */
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $connection = new TcpConnection(new Select(), $pair[0]);

        try {
            $this->armGuard(10.0)($connection);
            $this->assertSame(1, HeaderPhaseGuard::armedCount());

            // Models the Application onMessage first statement.
            HeaderPhaseGuard::cancel($connection);
            $this->assertSame([0], $this->loop->cancelled);

            $this->loop->fire(0); // adversarially retained callback

            $this->assertSame(
                TcpConnection::STATUS_ESTABLISHED,
                $connection->getStatus(),
                'a dispatched request must leave its connection standing',
            );
            $this->assertSame('', $this->capturedLoggerOutput(), 'the inert late fire logs nothing');

            // The socket really survived: the peer can still write into it.
            $this->assertGreaterThan(0, fwrite($pair[1], "GET /second HTTP/1.1\r\n\r\n"));
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    // ---- wiring ---------------------------------------------------------------

    public function testApplicationAndConfigCarryTheHeaderPhaseKnob(): void
    {
        $root = dirname(__DIR__, 3);

        $appSource = (string) file_get_contents($root . '/src/Application.php');
        $this->assertStringContainsString('HeaderPhaseGuard::resolveTimeoutSeconds', $appSource);
        $this->assertStringContainsString("'http_header_timeout_seconds'", $appSource);
        $this->assertStringContainsString('HeaderPhaseGuard::compose(', $appSource);
        $this->assertStringContainsString(
            '$connection->maxPackageSize = self::MAX_REQUEST_BODY_BYTES;',
            $appSource,
            'the M-HUB-30 cap pin must stay visibly composed inside the guard wrapper',
        );
        $this->assertSame(
            2,
            substr_count($appSource, 'HeaderPhaseGuard::cancel($connection);'),
            'exactly two cancel sites: the onMessage dispatch belt + the worker onClose belt',
        );
        $this->assertStringContainsString('$worker->onClose = static function (TcpConnection $connection)', $appSource);

        // Ordering: compose (arm) precedes the message handler, whose body
        // cancels — deadline exists only for the receive phase.
        $this->assertLessThan(
            (int) strpos($appSource, '$worker->onMessage = static function ('),
            (int) strpos($appSource, 'HeaderPhaseGuard::compose('),
            'the arm site must sit on the accept path, before the dispatch handler',
        );

        $argumentSites = preg_match_all('/\$httpHeaderTimeoutSeconds[,)]/', $appSource);
        $this->assertSame(
            1,
            $argumentSites,
            'the deadline flows through exactly one compose site (HTTP is one worker surface)',
        );

        $configSource = (string) file_get_contents($root . '/config/server.php');
        $this->assertStringContainsString('HUB_HTTP_HEADER_TIMEOUT_SECONDS', $configSource);
        $this->assertStringContainsString("'http_header_timeout_seconds'", $configSource);
    }

    public function testConfigServerDefaultsTheHeaderPhaseKnobAndParsesTheEnv(): void
    {
        $root = dirname(__DIR__, 3);

        $previous = getenv('HUB_HTTP_HEADER_TIMEOUT_SECONDS');

        try {
            putenv('HUB_HTTP_HEADER_TIMEOUT_SECONDS');
            $config = require $root . '/config/server.php';
            $this->assertSame(
                30.0,
                $config['http_header_timeout_seconds'],
                'unset env must yield the family default (fail to SAFE bound, not to off)',
            );

            putenv('HUB_HTTP_HEADER_TIMEOUT_SECONDS=7.5');
            $config = require $root . '/config/server.php';
            $this->assertSame(7.5, $config['http_header_timeout_seconds']);

            putenv('HUB_HTTP_HEADER_TIMEOUT_SECONDS=0');
            $config = require $root . '/config/server.php';
            $this->assertSame(0.0, $config['http_header_timeout_seconds'], 'the `0` = off law survives parsing');
        } finally {
            if ($previous === false) {
                putenv('HUB_HTTP_HEADER_TIMEOUT_SECONDS');
            } else {
                putenv('HUB_HTTP_HEADER_TIMEOUT_SECONDS=' . $previous);
            }
        }
    }

    // ---- helpers ----------------------------------------------------------------

    private function armGuard(float $seconds): callable
    {
        return HeaderPhaseGuard::compose(
            static function (TcpConnection $connection): void {
                $connection->maxPackageSize = Application::MAX_REQUEST_BODY_BYTES;
            },
            $seconds,
            'http :8000',
        );
    }

    /**
     * @return TcpConnection&MockObject
     */
    private function makeSilentConnection(): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn(self::SAFE_IP);
        $connection->method('getStatus')->willReturn(TcpConnection::STATUS_ESTABLISHED);
        // Trickling head: bytes read small, bytes written zero — the
        // slow-loris fingerprint, carried as transport counters (F-3 idiom).
        $connection->bytesRead = 1533;
        $connection->bytesWritten = 0;

        return $connection;
    }

    /**
     * Quoted keys of the header_phase_timeout WARN line's context object.
     *
     * Slices from the context opening (`{"reason":"header_phase_timeout"`) to
     * the line end so message/level renderings outside the context never join
     * the compared set.
     *
     * @return list<string>
     */
    private function warnLineContextKeys(string $log): array
    {
        foreach (explode("\n", $log) as $line) {
            if (!str_contains($line, '{"reason":"header_phase_timeout"')) {
                continue;
            }

            $slice = substr($line, (int) strpos($line, '{"reason":"header_phase_timeout"'));
            preg_match_all('/"([a-z_]+)":/', $slice, $matches);

            /** @var list<string> $keys */
            $keys = $matches[1];

            return $keys;
        }

        $this->fail('no header_phase_timeout context slice found in the capture');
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
