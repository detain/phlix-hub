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
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * phlix-hub-once-087 (S-once-030): the maintenance worker's arm used to
 * catch every failure, warn ONCE, and let the child idle forever — alive to
 * every supervisor, dead to the reapers. The seat's acceptance is the
 * opposite posture: after N failed arms the worker exits(1) so Workerman's
 * master re-fork (and a `Restart=on-failure` systemd unit) can act, and the
 * test asserts the exit path.
 *
 * These tests drive the extracted seam {@see
 * Application::armMaintenanceWorker()} through its injectable $arm /
 * $sleep / $exit boundaries — the budget, the backoff and the give-up code
 * are what the finding is about, and the real exit() stays behind the seam
 * so a unit run never kills the PHPUnit process — plus one clean `env -i`
 * child that runs the REAL default exit arm to prove the child dies with
 * status 1, and source pins that the boot closure actually wires the seam
 * and that the Swoole-loop give-up branch is the vendor's own
 * stop-the-loop remedy (Workerman dispatches onWorkerStart in a coroutine,
 * where a bare exit() throws Swoole\ExitException instead of terminating).
 *
 * @package Phlix\Hub\Tests\Unit
 */
final class ApplicationMaintenanceArmBudgetTest extends TestCase
{
    use TempLoggerCapture;

    /** Per-attempt warning token — the same text the old idle shape emitted. */
    private const ATTEMPT_TOKEN = 'Maintenance worker failed to start: ';

    /** The give-up token that must precede the exit(1). */
    private const GIVEUP_TOKEN = 'arm budget exhausted';

    /** The budget under test, mirrored from the private constant's contract. */
    private const MAX_ATTEMPTS = 3;

    #[\Override]
    protected function setUp(): void
    {
        $this->startLoggerCapture();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->stopLoggerCapture();
    }

    public function testSpendTheBudgetAndExitOneWhenEveryArmFails(): void
    {
        $armCalls = 0;
        $slept = [];
        $exitCode = null;

        Application::armMaintenanceWorker(
            static function () use (&$armCalls): void {
                $armCalls++;
                throw new RuntimeException('db unreachable (attempt ' . $armCalls . ')');
            },
            static function (int $attempt, string $error): void {
                // The per-attempt warning leg; asserted via the logger below.
            },
            static function (int $seconds) use (&$slept): void {
                $slept[] = $seconds;
            },
            static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        self::assertSame(
            self::MAX_ATTEMPTS,
            $armCalls,
            'the child re-arms a bounded number of times before giving up',
        );
        self::assertCount(
            self::MAX_ATTEMPTS - 1,
            $slept,
            'backoff sits BETWEEN attempts, never after the last one',
        );
        self::assertSame(
            1,
            $exitCode,
            'a spent budget exits(1) — non-zero so the master logs it and re-forks',
        );

        $output = $this->capturedLoggerOutput();
        self::assertStringContainsString(
            self::GIVEUP_TOKEN,
            $output,
            'the give-up is logged LOUD before the death (distinct from the per-attempt warning)',
        );
    }

    public function testFirstArmSuccessReturnsWithoutSleepOrExit(): void
    {
        $armCalls = 0;
        $slept = 0;
        $exitCalls = 0;

        Application::armMaintenanceWorker(
            static function () use (&$armCalls): void {
                $armCalls++;
            },
            static function (int $attempt, string $error): void {
                self::fail('a healthy arm must never report a failure');
            },
            static function (int $seconds) use (&$slept): void {
                $slept++;
            },
            static function (int $code) use (&$exitCalls): void {
                $exitCalls++;
            },
        );

        self::assertSame(1, $armCalls, 'the arm ran once');
        self::assertSame(0, $slept, 'no backoff after a success');
        self::assertSame(0, $exitCalls, 'no give-up after a success');
        self::assertSame('', $this->capturedLoggerOutput(), 'a healthy arm logs nothing');
    }

    public function testTransientFailureClearsOnAReArmInsideTheSameChild(): void
    {
        $armCalls = 0;
        $slept = [];
        $exitCode = null;
        $failures = [];

        Application::armMaintenanceWorker(
            static function () use (&$armCalls): void {
                $armCalls++;
                if ($armCalls < 2) {
                    throw new RuntimeException('db blip');
                }
            },
            static function (int $attempt, string $error) use (&$failures): void {
                $failures[] = [$attempt, $error];
            },
            static function (int $seconds) use (&$slept): void {
                $slept[] = $seconds;
            },
            static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        self::assertSame(2, $armCalls, 'the second arm succeeded in-process — no re-fork needed');
        self::assertCount(1, $slept, 'exactly one backoff, before the re-arm');
        self::assertNull($exitCode, 'a cleared failure must never reach the exit');
        self::assertSame([[1, 'db blip']], $failures, 'the failed attempt is reported once, 1-based');
    }

    public function testEveryFailedAttemptIsReportedInOrder(): void
    {
        $failures = [];

        Application::armMaintenanceWorker(
            static function (): void {
                throw new RuntimeException('always down');
            },
            static function (int $attempt, string $error) use (&$failures): void {
                $failures[] = $attempt;
            },
            static function (int $seconds): void {
            },
            static function (int $code): void {
            },
        );

        self::assertSame([1, 2, 3], $failures, 'each failed arm is logged under its own 1-based attempt');
    }

    /**
     * The literal acceptance in a clean child running the REAL default exit
     * arm (no injected $exit): a spent budget must terminate the process
     * with status 1 — the status Workerman's monitor logs and a
     * `Restart=on-failure` supervisor acts on. The `env -i` shape follows
     * ApplicationDbCeilingTest's precedent: no PHPUnit runtime in the child,
     * so the plain `exit(1)` lands exactly as it does in a non-coroutine
     * context.
     */
    public function testDefaultExitArmTerminatesAChildWithStatusOne(): void
    {
        $root = dirname(__DIR__, 2);

        $child = 'require ' . escapeshellarg($root . '/vendor/autoload.php') . ';'
            . '\Phlix\Hub\Application::armMaintenanceWorker('
            . ' function (): void { throw new \RuntimeException("forced arm failure"); },'
            . ' function (int $attempt, string $error): void {},'
            . ' function (int $seconds): void {}'
            . ');'
            . ' fwrite(STDERR, "SURVIVED-THE-EXIT");';
        $cmd = 'env -i PATH=' . escapeshellarg((string) getenv('PATH')) . ' '
            . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>&1';

        exec($cmd, $out, $exit);
        $text = implode("\n", $out);

        self::assertStringNotContainsString(
            'SURVIVED-THE-EXIT',
            $text,
            'the default arm must actually terminate the child, child said: ' . $text,
        );
        self::assertSame(
            1,
            $exit,
            'a spent arm budget exits(1); child said: ' . $text,
        );
    }

    /**
     * Wiring + branch pins at the boot site: the closure calls the seam
     * (the old shape — warn once, idle forever — is extinct), and the
     * default exit arm carries the Swoole-loop remedy. On the hub's pinned
     * loop Workerman dispatches onWorkerStart inside a coroutine, where a
     * bare exit() THROWS Swoole\ExitException (measured 2026-12-31, Swoole
     * 6.3.0); the catch mirrors Worker::stopAll()'s own "Ignore Swoole
     * ExitException" block and stops the loop WITHOUT STATUS_SHUTDOWN, so
     * the child's epilogue exits non-zero (250) from the main context.
     * Either loop the child dies visible; only the direct path is
     * exit(1), which the clean-child test above proves.
     */
    public function testBootClosureWiresTheSeamAndTheSwooleBranchIsTheVendorRemedy(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/Application.php');

        self::assertStringContainsString(
            'self::armMaintenanceWorker(',
            $src,
            'the maintenance onWorkerStart must arm through the bounded seam',
        );
        self::assertStringContainsString(
            'Swoole\ExitException',
            $src,
            'the coroutine-loop exit throw must be named where the give-up branch is explained',
        );
        self::assertStringContainsString(
            'Worker::$globalEvent?->stop();',
            $src,
            'the Swoole branch stops the event loop so the child epilogue exits non-zero',
        );
        // The idle posture is gone: the warning survives ONLY as the
        // per-attempt log leg inside the injected $onFailure closure — the
        // code path that ends in exit(1), never in a silent idle.
        self::assertSame(
            1,
            substr_count($src, "'" . self::ATTEMPT_TOKEN . "'"),
            'the per-attempt token exists exactly once, at the seam call site',
        );
        self::assertStringNotContainsString(
            'log and idle rather than exit',
            $src,
            'the permanently-idle posture comment must not survive the fix',
        );
        self::assertStringContainsString(
            self::GIVEUP_TOKEN,
            $src,
            'the give-up token is code-resident',
        );
    }

    /**
     * The ratified posture is operator-facing: docs/operator-hardening.md
     * carries the bounded re-arm, the exit-then-refork consequence, the grep
     * tokens, and the recovery command (the seat's second acceptance arm,
     * held here as a tripwire so the doc cannot drift from the code).
     */
    public function testOperatorDocCarriesTheRatifiedPostureAndRecoveryCommand(): void
    {
        $doc = (string) file_get_contents(__DIR__ . '/../../docs/operator-hardening.md');

        self::assertStringContainsString('Maintenance worker: bounded re-arm', $doc);
        self::assertStringContainsString('Maintenance worker failed to start', $doc);
        self::assertStringContainsString(self::GIVEUP_TOKEN, $doc);
        self::assertStringContainsString('exit with status', $doc);
        self::assertStringContainsString('Recovery command', $doc);
        self::assertStringContainsString('systemctl restart phlix-hub', $doc);
    }
}
