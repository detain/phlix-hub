<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Channel\Client as ChannelClient;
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
use ReflectionProperty;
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
 * answering green. The bare `AsyncTcpConnection` the vendor dials with carries
 * no reconnect of its own (a failed `doConnect()` emits onError and returns);
 * `Channel\Client::onRemoteClose()` does arm a 1 s retry, but under the hub's
 * default Swoole loop that retry is useless — `connect()` assigns
 * `$_remoteConnection` AFTER the close nulled it, so the static keeps a
 * destroyed link and every later `connect()` no-ops on the vendor's own
 * `if (self::$_remoteConnection) return;` guard (measured against closed
 * ports; the r1 verdict carries both probe transcripts). Recovery therefore
 * needs someone to REAP that poisoned static and re-dial on a capped cadence —
 * the supervisor cannot help a child that looks perfectly healthy.
 *
 * These tests drive the seam {@see Application::armBrokerConnectBackoff()}
 * through the boot seam's injectable $connect/$schedule/$joined boundaries — a
 * unit run has no event loop to advance, so the fake scheduler IS the clock —
 * and prove against the REAL emitted log lines:
 *
 *  - the backoff is REACHABLE from the worker's real failure mode (r1 major):
 *    inside a live loop the vendor never throws, so boot must watch
 *    `Channel\Client::$onClose` — the only signal that loop produces — and a
 *    close there arms the chain exactly like a synchronous throw does;
 *  - a tick succeeds only on a CONFIRMED join (r1 major): "no throw" is always
 *    true inside a loop, so a merely-returning connect must keep the chain
 *    alive and log nothing, never a false-green recovery;
 *  - a failing connect arms a self-rearming backoff tick (1 s, doubling,
 *    capped at 30 s, unbounded in attempts: a broker that returns after an
 *    hour is still joined);
 *  - the ticks re-attempt the SAME $connect callable and hand the join to the
 *    boot call's $confirm, so a confirmed tick runs the same
 *    `noteBrokerConnected()` bookkeeping a healthy join runs (proved twice: a
 *    source pin on the threading, and the marker flipping);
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
        // The vendor link static + signal callbacks are process-global too: the
        // default $joined predicate reads $_remoteConnection, and boot WIRES
        // $onConnect/$onClose, so a stale link or callback from a prior test
        // would decide these assertions. Clear all three every test.
        self::resetVendorBrokerStatics();
    }

    #[\Override]
    protected function tearDown(): void
    {
        RelayProxyProtocol::resetForTests();
        self::resetVendorBrokerStatics();
        $this->stopLoggerCapture();
    }

    /**
     * Null the vendor's `Channel\Client::$_remoteConnection` static and reset
     * its `$onConnect`/`$onClose` callbacks to the pristine `null`.
     *
     * The two callback properties are typed with the vendor's undefined legacy
     * `callback` pseudo-type, which neither an assignment of null nor a call
     * satisfies for the analysers — the same suppression the src side carries
     * (Application::bootHttpWorkerChannels, Relay/FederationWorker).
     */
    private static function resetVendorBrokerStatics(): void
    {
        $link = new ReflectionProperty(ChannelClient::class, '_remoteConnection');
        $link->setAccessible(true);
        $link->setValue(null, null);
        /** @psalm-suppress InvalidPropertyAssignmentValue */
        // @phpstan-ignore assign.propertyType
        ChannelClient::$onConnect = null;
        /** @psalm-suppress InvalidPropertyAssignmentValue */
        // @phpstan-ignore assign.propertyType
        ChannelClient::$onClose = null;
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

        $this->bootChannels(
            new RecordingServiceContainer(),
            $connect,
            $this->nullSubscribe(),
            static function () use (&$connectCalls): bool {
                // The r1-major contract: a tick joins only when the link is
                // CONFIRMED, and the fake's confirmation is the same condition
                // its throwing model of failure turns off.
                return $connectCalls >= 9;
            },
        );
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

        $this->bootChannels(
            new RecordingServiceContainer(),
            $connect,
            $this->nullSubscribe(),
            static function () use (&$connectCalls): bool {
                return $connectCalls >= 3;
            },
        );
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

        $this->bootChannels(
            new RecordingServiceContainer(),
            $connect,
            $this->nullSubscribe(),
            static function () use (&$connectCalls): bool {
                return $connectCalls >= 15;
            },
        );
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
            static function () use (&$connectCalls): bool {
                return $connectCalls >= 4;
            },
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

    public function testTheReArmRunsTheBootSeamsOwnConnectAndAConfirmFlipsTheBrokerMarker(): void
    {
        // Wiring pin: the re-arm is threaded the boot seam's $connect/$schedule
        // callables plus the join-confirmation pair — not fresh closures — which
        // is what makes a confirmed tick run the same
        // RelayProxyProtocol::noteBrokerConnected() bookkeeping a healthy boot
        // runs (DeregisterHandler's tunnel-sever leg gates on that marker).
        $src = (string) file_get_contents(__DIR__ . '/../../src/Application.php');
        // Whitespace-normalised so the pin survives PSR-12 re-wrapping of the
        // call but still dies if the seam callables stop being threaded.
        $flat = (string) preg_replace('/\s+/', ' ', $src);
        self::assertSame(
            1,
            substr_count(
                $flat,
                'self::armBrokerConnectBackoff( $channelHost, $channelPort, $connect, $schedule, 1, '
                . 'self::BROKER_CONNECT_RETRY_BASE_SECONDS, $joined, $confirm, );',
            ),
            'the backoff must be threaded the seam callables, exactly once, at the degraded entry',
        );

        // Behavioural half: the marker is latched by the CONFIRMATION, not by a
        // connect() that merely returned — during the outage it stays false
        // (r1 minor: the old immediate latch read TRUE through a whole outage),
        // and it flips the moment a tick confirms a join.
        self::assertFalse(RelayProxyProtocol::brokerConnected(), 'premise: no broker in this process');

        $connectCalls = 0;
        $connect = static function (string $host, int $port) use (&$connectCalls): void {
            $connectCalls++;
            if ($connectCalls < 3) {
                throw new RuntimeException('broker down');
            }
        };

        $this->bootChannels(
            new RecordingServiceContainer(),
            $connect,
            $this->nullSubscribe(),
            static function () use (&$connectCalls): bool {
                return $connectCalls >= 3;
            },
        );

        self::assertFalse(
            RelayProxyProtocol::brokerConnected(),
            'the outage is still degraded — a failed tick must not claim a join',
        );

        $this->advanceClock();

        self::assertTrue(
            RelayProxyProtocol::brokerConnected(),
            'the confirmed tick ran the same bookkeeping, so guarded publishers un-gate',
        );
    }

    // ------------------------------------------------------------------
    // Finding 011 r1 major: reachability from the worker's REAL failure mode
    // ------------------------------------------------------------------

    public function testTheVendorAsyncCloseSignalArmsTheBackoffInsideALiveLoop(): void
    {
        // The failure the finding is about: INSIDE a live event loop the vendor
        // never throws — a refused dial is reported asynchronously through
        // Channel\Client::$onClose (vendor Client.php:113 wires it, :181-192
        // emits it), which is why the boot catch that armed this backoff can
        // never run there. So the backoff must be armed from that signal.
        $connect = static function (string $host, int $port): void {
            // Exactly what Channel\Client::connect() does in a loop with a dead
            // broker: it returns. Measured under both Select and the hub's
            // default Swoole loop against closed ports.
        };

        $this->bootChannels(new RecordingServiceContainer(), $connect, $this->nullSubscribe());

        // Read the wired signal through a typed local: the vendor declares the
        // property with the undefined legacy `callback` pseudo-type, so a
        // direct call is unanalysable (same reason the src side annotates its
        // assignment). @var restates it as the callable it actually holds.
        /** @var (callable(): void)|null $closeSignal */
        $closeSignal = ChannelClient::$onClose;
        self::assertIsCallable(
            $closeSignal,
            'the HTTP worker boot must watch the vendor close signal — it is the only '
            . 'thing a live loop reports, and without it the re-arm is unreachable',
        );

        // Be the vendor: emit the signal a dead broker actually produces.
        $closeSignal();

        self::assertSame(
            [1.0],
            $this->armLog,
            'the async close arms exactly one backoff tick at the base delay',
        );
        self::assertSame(
            1,
            substr_count($this->capturedLoggerOutput(), self::CONNECT_TOKEN),
            'and the degraded period opens with exactly one line',
        );

        // A long outage fires the close signal once per failed attempt (the
        // vendor's own 1 s retry keeps dialling): that must not stack a chain
        // per attempt, and must not log the degraded state per attempt either.
        $closeSignal();
        $closeSignal();

        self::assertSame([1.0], $this->armLog, 'a repeat close while degraded arms nothing new');
        self::assertSame(
            1,
            substr_count($this->capturedLoggerOutput(), self::CONNECT_TOKEN),
            'one line per STATE CHANGE still holds when the close signal repeats',
        );
    }

    public function testATickThatOnlyFailsToThrowDoesNotClaimARecovery(): void
    {
        // The other half of the same major: inside a loop "no throw" is always
        // true, so a tick that treats it as a join trades a silent degradation
        // for a false-green recovery. Success must be a CONFIRMED join.
        $connect = static function (string $host, int $port): void {
            // Never throws — and never joins: the link is not established.
        };

        Application::armBrokerConnectBackoff('127.0.0.1', 1881, $connect, $this->fakeScheduler());

        $this->runOneTick();

        self::assertStringNotContainsString(
            self::RECOVERED_TOKEN,
            $this->capturedLoggerOutput(),
            'a tick whose connect merely returned must not report a recovery',
        );
        self::assertFalse(RelayProxyProtocol::brokerConnected(), 'and must not claim a broker join');
        self::assertSame(
            [1.0, 2.0],
            $this->armLog,
            'instead it stays degraded and arms the next, longer, tick',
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
     * @param callable(string, int): void              $connect
     * @param (callable(string, callable): void)|null  $subscribe
     * @param (callable(): bool)|null                  $joined
     */
    private function bootChannels(
        RecordingServiceContainer $container,
        callable $connect,
        ?callable $subscribe,
        ?callable $joined = null,
    ): void {
        $method = new ReflectionMethod(Application::class, 'bootHttpWorkerChannels');
        $method->invoke(null, '127.0.0.1', 1881, $container, $connect, $subscribe, $this->fakeScheduler(), $joined);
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
