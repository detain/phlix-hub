<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Application;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Federation\FederationPushBridge;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\SyncPlay\ChannelPendingCommandPusher;
use Phlix\Hub\SyncPlay\PendingCommandPusherInterface;
use Phlix\Hub\Tests\Support\RecordingServiceContainer;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Workerman\Timer;

/**
 * phlix-hub-edge-011 + phlix-hub-edge-025 (seat S-edge-011).
 *
 * ## Finding 011 — a boot-time broker miss used to be FOREVER
 *
 * A resident HTTP worker forked while the channel broker was down logged
 * 'HTTP worker channel broker connect failed' once and never called
 * `connect()` again, so relay-proxy replies, pending-command pushes and the
 * federation bridge stayed dead for the process lifetime while /health kept
 * answering green. Workerman 5.1's `AsyncTcpConnection` carries no reconnect
 * of its own (measured in vendor/workerman/workerman/src/Connection/
 * AsyncTcpConnection.php: a failed `doConnect()` emits onError and returns —
 * nothing re-attempts), so the ONLY recovery path was the supervisor, and a
 * supervisor cannot help a child that looks perfectly healthy.
 *
 * These tests drive the seam {@see Application::armBrokerConnectBackoff()}
 * through the boot seam's injectable $connect/$schedule boundaries — a unit
 * run has no event loop to advance, so the fake scheduler IS the clock — and
 * prove against the REAL emitted log lines:
 *
 *  - a failing connect arms a self-rearming backoff tick (1 s, doubling,
 *    capped at 30 s, unbounded in attempts: a broker that returns after an
 *    hour is still joined);
 *  - the ticks re-attempt the SAME $connect callable, so a successful tick
 *    runs the same `noteBrokerConnected()` bookkeeping the boot path runs
 *    (proved twice: a source pin on the threading, and the marker flipping);
 *  - a successful attempt subscribes EXACTLY ONCE — the three reply events
 *    are registered at boot and the re-arm never re-registers them, because
 *    the vendor's own `onRemoteConnect()` re-sends a SUBSCRIBE frame for
 *    every registered event the moment a connection lands;
 *  - one log line per STATE CHANGE, never per tick: the failure once, the
 *    recovery once, and nothing at all across a long degraded period;
 *  - the production arm is a one-shot `Timer::add(..., persistent: false)`
 *    (each tick schedules its own successor) and a `Timer::add()` that cannot
 *    arm is reported LOUD, never swallowed — swallowing it silently restores
 *    the permanent-degraded defect.
 *
 * ## Finding 025 — the maintenance arm warning bypassed the channel logger
 *
 * Same seat, second finding: the per-attempt warning was a bare
 * `trigger_error(..., E_USER_WARNING)`, so a reaper outage left nothing in
 * relay.log for an operator to grep, while the scope one frame away already
 * used `LoggerFactory::get(LogChannels::RELAY)`. The bounded re-arm itself
 * (capped attempts, then exit(1) for the master to re-fork) landed earlier in
 * phlix-hub-once-087 (S-once-030) and is pinned by
 * {@see ApplicationMaintenanceArmBudgetTest}; what this step closes is the
 * log-channel half plus a pin that the attempt cap is still wired.
 *
 * @package Phlix\Hub\Tests\Unit
 */
final class ApplicationBrokerConnectBackoffTest extends TestCase
{
    use TempLoggerCapture;
    use WorkermanTimerRuntimeControl;

    /** The failure that OPENS the degraded period (pre-existing token). */
    private const CONNECT_TOKEN = 'Relay proxy: HTTP worker channel broker connect failed';

    /** The success that CLOSES it — the other half of "once per state change". */
    private const RECOVERED_TOKEN = 'Relay proxy: HTTP worker channel broker connect recovered';

    /** A re-arm that could not be scheduled must be reported, not swallowed. */
    private const NO_TIMER_TOKEN = 'Relay proxy: HTTP worker channel broker re-arm could not be scheduled';

    /** Finding 025's line, now on the channel logger. */
    private const MAINTENANCE_ATTEMPT_TOKEN = 'Maintenance worker failed to start: ';

    private const RELAY_EVENT = 'phlix.test.relay.proxy.reply.backoff';
    private const PENDING_EVENT = 'phlix.test.syncplay.pending.reply.backoff';
    private const FEDERATION_EVENT = 'phlix.test.federation.push.reply.backoff';

    /** @var list<float> Delays handed to the fake scheduler, in arm order — the clock's tape. */
    private array $armLog = [];

    /** @var list<callable(): void> Ticks armed and not yet run. */
    private array $pendingTicks = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->startLoggerCapture();
        $this->armLog = [];
        $this->pendingTicks = [];
        // The broker marker is process-global; start every test from "no
        // connection in this process" so a sibling suite's note cannot leak in.
        RelayProxyProtocol::resetForTests();
    }

    #[\Override]
    protected function tearDown(): void
    {
        RelayProxyProtocol::resetForTests();
        $this->stopLoggerCapture();
    }

    // ------------------------------------------------------------------
    // Finding 011: the backoff
    // ------------------------------------------------------------------

    public function testFailingConnectArmsASelfRearingBackoffInsteadOfIdlingForever(): void
    {
        $connectCalls = 0;
        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            throw new RuntimeException('broker refused connect on ' . $host . ':' . $port);
        };

        $this->bootChannels(new RecordingServiceContainer(), $connect, $this->nullSubscribe());

        // The pre-existing contract: the worker still boots, the legs still
        // attempt, the failure still logs its own token.
        self::assertSame(1, $connectCalls, 'the boot path attempted connect once');
        self::assertStringContainsString(self::CONNECT_TOKEN, $this->capturedLoggerOutput());
        self::assertStringNotContainsString(self::RECOVERED_TOKEN, $this->capturedLoggerOutput());

        // The NEW contract: exactly one tick armed, at the base delay.
        self::assertSame(
            [1.0],
            $this->armLog,
            'a failed connect must arm one backoff tick at the base delay',
        );

        $this->runOneTick();

        self::assertSame(2, $connectCalls, 'the tick re-attempted connect — the loop is self-rearming');
        self::assertSame([1.0, 2.0], $this->armLog, 'and armed its own successor');
    }

    public function testBackoffDoublesAndCapsAtThirtySecondsButNeverStopsTrying(): void
    {
        $connectCalls = 0;
        // Down for the first eight attempts (the boot call + seven ticks),
        // then the broker comes back.
        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            if ($connectCalls < 9) {
                throw new RuntimeException('broker down');
            }
        };

        $this->bootChannels(new RecordingServiceContainer(), $connect, $this->nullSubscribe());
        $this->advanceClock();

        self::assertSame(
            [1.0, 2.0, 4.0, 8.0, 16.0, 30.0, 30.0, 30.0],
            $this->armLog,
            'the delay doubles from 1 s and CLAMPS at 30 s — capped in rate, never in count',
        );
        self::assertSame(9, $connectCalls, 'the ninth attempt joined');
        self::assertSame(
            [],
            $this->pendingTicks,
            'a successful tick arms no successor — the loop terminates on success',
        );
    }

    public function testASuccessfulTickLogsOneRecoveryCarryingTheAttemptCount(): void
    {
        $connectCalls = 0;
        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            if ($connectCalls < 3) {
                throw new RuntimeException('broker down');
            }
        };

        $this->bootChannels(new RecordingServiceContainer(), $connect, $this->nullSubscribe());
        $this->advanceClock();

        $output = $this->capturedLoggerOutput();

        // "log fires once per state change": two state changes, two lines,
        // across three failed attempts and two ticks.
        self::assertSame(
            1,
            substr_count($output, self::CONNECT_TOKEN),
            'the degraded period opens with exactly one line',
        );
        self::assertSame(
            1,
            substr_count($output, self::RECOVERED_TOKEN),
            'and closes with exactly one line',
        );
        self::assertStringContainsString(
            '"attempts":2',
            $output,
            'the recovery names how many re-arms the outage cost, so the outage is measurable',
        );
    }

    public function testALongOutageLogsNothingBetweenItsTwoStateChanges(): void
    {
        $connectCalls = 0;
        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            if ($connectCalls < 15) {
                throw new RuntimeException('broker still down');
            }
        };

        $this->bootChannels(new RecordingServiceContainer(), $connect, $this->nullSubscribe());
        $this->advanceClock();

        $output = $this->capturedLoggerOutput();

        self::assertSame(15, $connectCalls, 'the boot attempt plus 14 re-arms');
        self::assertSame(
            1,
            substr_count($output, self::CONNECT_TOKEN),
            'fourteen failures, one line — an operator greps state changes, not a heartbeat',
        );
        self::assertSame(1, substr_count($output, self::RECOVERED_TOKEN));
        self::assertStringContainsString('"attempts":14', $output);
    }

    public function testASuccessfulAttemptSubscribesExactlyOnce(): void
    {
        $bridge = $this->bridge();
        $pending = $this->pendingPusher();
        $federation = $this->federationBridge();
        $container = new RecordingServiceContainer([
            RelayProxyBridge::class => $bridge,
            PendingCommandPusherInterface::class => $pending,
            FederationPushBridge::class => $federation,
        ]);

        $connectCalls = 0;
        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            if ($connectCalls < 4) {
                throw new RuntimeException('broker down at boot');
            }
        };

        $subscribed = [];
        $subscribe = static function (string $event, callable $handler) use (&$subscribed): void {
            $subscribed[] = $event;
        };

        $method = new ReflectionMethod(Application::class, 'bootHttpWorkerChannels');
        $method->invoke(
            null,
            '127.0.0.1',
            1881,
            $container,
            $connect,
            $subscribe,
            $this->fakeScheduler(),
        );
        $this->advanceClock();

        self::assertSame(4, $connectCalls, 'boot + three ticks, the third joined');
        self::assertSame(
            [$bridge->replyEvent(), $pending->replyEvent(), $federation->replyEvent()],
            $subscribed,
            'each unique reply event is registered EXACTLY ONCE across the whole degraded period — '
            . 'the re-arm re-runs connect only, and the vendor re-SUBSCRIBEs registered events on '
            . 'connect (a second on() would stack a duplicate handler on a singleton bridge)',
        );
        self::assertSame(
            [
                RelayProxyBridge::class,
                PendingCommandPusherInterface::class,
                FederationPushBridge::class,
            ],
            $container->requestedIds(),
            'the three legs resolved once at boot, never again from a tick',
        );
    }

    public function testTheReArmRunsTheBootSeamsOwnConnectSoTheBrokerMarkerFlips(): void
    {
        // Wiring pin: the re-arm is handed the seam's $connect variable, not a
        // fresh closure — which is what makes a successful tick run the same
        // RelayProxyProtocol::noteBrokerConnected() bookkeeping the boot path
        // runs (DeregisterHandler's tunnel-sever leg gates on that marker).
        $src = (string) file_get_contents(__DIR__ . '/../../src/Application.php');
        self::assertSame(
            1,
            substr_count($src, 'self::armBrokerConnectBackoff($channelHost, $channelPort, $connect, $schedule);'),
            'the backoff must be threaded the seam callable, exactly once, at the connect catch',
        );

        // Behavioural half: a connect that mirrors the production default
        // (note on success) leaves the marker false through the outage and
        // true the moment a tick joins.
        self::assertFalse(RelayProxyProtocol::brokerConnected(), 'premise: no broker in this process');

        $connectCalls = 0;
        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            if ($connectCalls < 3) {
                throw new RuntimeException('broker down');
            }
            RelayProxyProtocol::noteBrokerConnected();
        };

        $this->bootChannels(new RecordingServiceContainer(), $connect, $this->nullSubscribe());

        self::assertFalse(
            RelayProxyProtocol::brokerConnected(),
            'the outage is still degraded — a failed tick must not claim a join',
        );

        $this->advanceClock();

        self::assertTrue(
            RelayProxyProtocol::brokerConnected(),
            'the successful tick ran the same bookkeeping, so guarded publishers un-gate',
        );
    }

    // ------------------------------------------------------------------
    // Finding 011: the production timer arm
    // ------------------------------------------------------------------

    public function testTheDefaultArmIsAOneShotWorkermanTimer(): void
    {
        // Real Timer::add, real task table — the fake scheduler is absent, so
        // this exercises the production default closure.
        $this->forceWorkermanRuntime();

        $connect = static function (string $host, int $port): void {
            throw new RuntimeException('broker down');
        };

        $this->bootChannelsWithDefaultScheduler(new RecordingServiceContainer(), $connect, $this->nullSubscribe());

        self::assertSame(
            1,
            $this->pendingTimerTaskCount(),
            'the failed connect armed exactly one timer, not a persistent one plus a successor',
        );

        $entries = [];
        foreach (self::readTimerArray('tasks') as $bucket) {
            /** @var array<int|string, mixed> $bucket */
            foreach ($bucket as $entry) {
                $entries[] = $entry;
            }
        }

        self::assertCount(1, $entries);
        self::assertIsArray($entries[0]);
        /** @var array{0: callable, 1: array<mixed>, 2: bool, 3: float} $entry */
        $entry = $entries[0];
        self::assertFalse(
            $entry[2],
            'persistent MUST be false: every tick re-arms its own successor, so a persistent '
            . 'timer would double the attempt rate on every tick',
        );
        self::assertSame(1.0, $entry[3], 'the first tick is the base delay');

        // The same law stated where it is written: the default arm passes the
        // trailing literal false, per the house precedent in
        // Common/Support/WorkermanProcessReloader.php.
        $src = (string) file_get_contents(__DIR__ . '/../../src/Application.php');
        self::assertSame(
            1,
            substr_count($src, 'Timer::add($delaySeconds, $tick, [], false);'),
            'the production schedule arm is a one-shot Timer::add',
        );

        // Timer::add() left a pcntl_alarm(1) running for the task table;
        // disarm it so this process cannot take a stray SIGALRM.
        Timer::delAll();
    }

    public function testAReArmThatCannotBeScheduledIsReportedLoud(): void
    {
        // No event loop and an empty worker registry: Timer::add() throws.
        // Swallowing that would silently restore the permanent-degraded
        // defect, so the default arm reports it on the RELAY channel instead.
        $this->forceNoWorkermanRuntime();
        self::assertStringStartsWith(
            'throw:',
            $this->timerAddOutcome(),
            'premise: this test must be driving the THROWING arm of Timer::add()',
        );

        $connect = static function (string $host, int $port): void {
            throw new RuntimeException('broker down');
        };

        $this->bootChannelsWithDefaultScheduler(new RecordingServiceContainer(), $connect, $this->nullSubscribe());

        $output = $this->capturedLoggerOutput();
        self::assertStringContainsString(self::CONNECT_TOKEN, $output, 'the connect failure still logs');
        self::assertStringContainsString(
            self::NO_TIMER_TOKEN,
            $output,
            'and the worker is told its degraded state cannot self-heal',
        );
        self::assertStringContainsString('"delay_seconds":1', $output, 'the line names the delay it lost');
    }

    // ------------------------------------------------------------------
    // Finding 025: the maintenance arm warning channel
    // ------------------------------------------------------------------

    public function testMaintenanceArmFailureLegUsesTheChannelLoggerNotTriggerError(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/Application.php');

        self::assertSame(
            0,
            substr_count($src, 'trigger_error('),
            'the finding is that the line bypassed the channel logger; the bypass is gone from '
            . 'the file, not just from this one path',
        );
        self::assertSame(
            1,
            substr_count($src, "'" . self::MAINTENANCE_ATTEMPT_TOKEN . "'"),
            'the per-attempt token still lives once, at the boot-site leg (HookEnforcementGuardTest '
            . 'pins it sits after the coroutine apply it must not outrun)',
        );

        // The leg's own shape, read off the source: the channel logger call
        // opens the statement that carries the token, so the window reaches
        // BACK from the token to the statement head.
        $at = strpos($src, "'" . self::MAINTENANCE_ATTEMPT_TOKEN . "'");
        self::assertIsInt($at);
        $leg = substr($src, max(0, $at - 260), 400);
        self::assertStringContainsString(
            'LoggerFactory::get(LogChannels::RELAY)->warning(',
            $leg,
            'the per-attempt line goes through LoggerFactory RELAY',
        );
        self::assertStringContainsString("['attempt' => \$attempt]", $leg, 'and carries its attempt');

        // The capped re-arm the finding asks for is still wired (the bounded
        // budget itself is pinned behaviourally by
        // ApplicationMaintenanceArmBudgetTest; S-once-030).
        self::assertStringContainsString('self::armMaintenanceWorker(', $src);
        self::assertStringContainsString('MAINTENANCE_ARM_MAX_ATTEMPTS = 3', $src);
        self::assertStringContainsString('MAINTENANCE_ARM_RETRY_SECONDS = 2', $src);
    }

    public function testARelayChannelWarningLandsInTheRelayStreamStampedWithItsChannel(): void
    {
        // The acceptance half that a source pin cannot prove: that the call the
        // boot site now makes really reaches the LoggerFactory RELAY channel
        // capture, stamped as relay — i.e. `journalctl`/relay.log greps find it.
        LoggerFactory::get(LogChannels::RELAY)->warning(
            self::MAINTENANCE_ATTEMPT_TOKEN . 'db unreachable',
            ['attempt' => 1],
        );

        $output = $this->capturedLoggerOutput();

        self::assertStringContainsString(self::MAINTENANCE_ATTEMPT_TOKEN . 'db unreachable', $output);
        self::assertStringContainsString('WARNING', $output);
        self::assertStringContainsString('"channel":"relay"', $output, 'the record is routed as RELAY');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * The fake clock: records every armed delay and keeps the tick runnable.
     */
    private function fakeScheduler(): callable
    {
        return function (float $delaySeconds, callable $tick): void {
            $this->armLog[] = $delaySeconds;
            $this->pendingTicks[] = $tick;
        };
    }

    /**
     * Run every armed tick in order; a tick arms its own successor, so the
     * drain ends when a success stops the re-arming. Only valid for a connect
     * that EVENTUALLY SUCCEEDS — an always-failing broker re-arms forever (the
     * finding's whole point), which is what {@see self::runOneTick()} is for.
     */
    private function advanceClock(int $cap = 64): void
    {
        $ran = 0;
        while ($this->pendingTicks !== []) {
            self::assertLessThan(
                $cap,
                $ran,
                'the backoff armed ' . $cap . ' ticks without ever stopping — it is not '
                . 'self-terminating on a successful connect',
            );
            $tick = array_shift($this->pendingTicks);
            $ran++;
            $tick();
        }
    }

    /** Run exactly one armed tick, leaving its successor pending. */
    private function runOneTick(): void
    {
        $tick = array_shift($this->pendingTicks);
        self::assertNotNull($tick, 'a tick must have been armed');
        $tick();
    }

    /**
     * @param callable(string, int): void       $connect
     * @param (callable(string, callable): void)|null $subscribe
     */
    private function bootChannels(
        RecordingServiceContainer $container,
        callable $connect,
        ?callable $subscribe,
    ): void {
        $method = new ReflectionMethod(Application::class, 'bootHttpWorkerChannels');
        $method->invoke(null, '127.0.0.1', 1881, $container, $connect, $subscribe, $this->fakeScheduler());
    }

    /**
     * Same, with NO injected scheduler: the production Timer arm runs for real.
     *
     * @param callable(string, int): void $connect
     */
    private function bootChannelsWithDefaultScheduler(
        RecordingServiceContainer $container,
        callable $connect,
        ?callable $subscribe,
    ): void {
        $method = new ReflectionMethod(Application::class, 'bootHttpWorkerChannels');
        $method->invoke(null, '127.0.0.1', 1881, $container, $connect, $subscribe, null);
    }

    /** A subscribe seam that records nothing (the legs resolve wrong-type anyway). */
    private function nullSubscribe(): callable
    {
        return static function (string $event, callable $handler): void {
        };
    }

    private function bridge(): RelayProxyBridge
    {
        return new RelayProxyBridge(
            LoggerFactory::get(LogChannels::RELAY),
            static function (string $event, array $data): void {
                // never publishes in these tests
            },
            self::RELAY_EVENT,
        );
    }

    private function pendingPusher(): ChannelPendingCommandPusher
    {
        return new ChannelPendingCommandPusher(
            LoggerFactory::get(LogChannels::RELAY),
            static function (string $event, array $data): void {
                // never publishes in these tests
            },
            self::PENDING_EVENT,
        );
    }

    private function federationBridge(): FederationPushBridge
    {
        return new FederationPushBridge(
            LoggerFactory::get(LogChannels::RELAY),
            static function (string $event, array $data): void {
                // never publishes in these tests
            },
            self::FEDERATION_EVENT,
        );
    }
}
