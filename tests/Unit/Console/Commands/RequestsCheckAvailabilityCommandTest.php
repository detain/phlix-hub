<?php

/**
 * Phlix hub component: Commands tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Console\Commands\RequestsCheckAvailabilityCommand;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use Workerman\MySQL\Connection;

use function class_exists;
use function extension_loaded;
use function in_array;
use function is_array;
use function json_decode;
use function str_contains;
use function substr_count;
use function token_get_all;
use function trim;

use const JSON_THROW_ON_ERROR;
use const T_COMMENT;
use const T_DOC_COMMENT;

/**
 * Unit tests for {@see RequestsCheckAvailabilityCommand}.
 *
 * S-hub-once-18 r1 (critical): pins the composition contract. On ext-swoole
 * hosts the sweep MUST execute inside a coroutine — the CLI's arr transport
 * is the coroutine-hooked Swoole HTTP client, and dialing it from a plain
 * CLI stack raises an uncatchable Swoole\Error (exit 255) that no try/catch
 * in the command or the manager can survive. The cid probe runs INSIDE the
 * real checkAvailableRequests() call, so a refactor that drops the wrapper
 * reddens this test rather than the hub's cron.
 *
 * The remaining legs pin the command's own contract (success render,
 * failure render incl. the by-reference rethrow arm, JSON envelopes).
 *
 * S-edge-038 (phlix-hub-edge-056): the sweep now runs under the server-wide
 * advisory lock GET_LOCK('phlix_hub_availability_sweep', 0). Every leg below
 * injects a recording lock double (no test dials MySQL) and the lock legs
 * double-assert BOTH sides of the sandwich: the acquire AND the release, as
 * exact SQL text + named binds, in order around the sweep. A held lock skips
 * with a notice and exit 0; an unclassifiable verdict fails closed. The
 * source-form pin strips comments first and forbids a byte-identical
 * hardcoded copy of the lock name outside its single const declaration
 * (shell-017 mutation law).
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
#[AllowMockObjectsWithoutExpectations]
final class RequestsCheckAvailabilityCommandTest extends TestCase
{
    use DecodedJsonAssertions;

    /**
     * Ordered interaction log shared by the manager and lock doubles.
     *
     * @var list<string>
     */
    private array $calls = [];

    /**
     * Raw SQL the lock double saw, keyed by arm.
     *
     * @var array<string, string>
     */
    private array $lockSqls = [];

    /**
     * Bind array the lock double saw, keyed by arm. The lock identity
     * (name + timeout) travels as named :param values, never as SQL text.
     *
     * @var array<string, mixed>
     */
    private array $lockBinds = [];

    private function tester(\Closure $managerFactory, ?Connection $lock = null): CommandTester
    {
        $connection = $lock ?? $this->recordingLock();
        $application = new Application();
        $application->add(new RequestsCheckAvailabilityCommand(
            $managerFactory,
            static fn(): Connection => $connection,
        ));

        return new CommandTester($application->find('requests:check-availability'));
    }

    /**
     * Lock-connection double: records GET_LOCK / RELEASE_LOCK in the shared
     * call log and replies with the scripted GET_LOCK verdict.
     *
     * @param mixed          $getLockResult Value the GET_LOCK query returns.
     * @param Throwable|null $getError      When set, the GET_LOCK statement throws.
     */
    private function recordingLock(
        mixed $getLockResult = [['acquired' => '1']],
        ?Throwable $getError = null,
    ): Connection {
        $lock = $this->createMock(Connection::class);
        $lock->method('query')->willReturnCallback(
            /** @param mixed $binds the named-placeholder bind array the command passed */
            function (string $sql, mixed $binds = null) use ($getLockResult, $getError): mixed {
                if (str_contains($sql, 'GET_LOCK')) {
                    $this->calls[] = 'get';
                    $this->lockSqls['get'] = $sql;
                    $this->lockBinds['get'] = $binds;
                    if ($getError !== null) {
                        throw $getError;
                    }

                    return $getLockResult;
                }

                $this->calls[] = 'release';
                $this->lockSqls['release'] = $sql;
                $this->lockBinds['release'] = $binds;

                return [['released' => 1]];
            }
        );

        return $lock;
    }

    /**
     * Manager double that logs its invocation in the shared call sandwich.
     *
     * @param list<string>|Throwable $outcome Return value, or the Throwable to raise.
     */
    private function recordingManager(array|Throwable $outcome): RequestManager
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturnCallback(
            /** @return list<string> */
            function () use ($outcome): array {
                $this->calls[] = 'sweep';
                if ($outcome instanceof Throwable) {
                    throw $outcome;
                }

                return $outcome;
            }
        );

        return $manager;
    }

    public function testTheSweepRunsInsideACoroutineWhenSwooleIsLoaded(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('ext-swoole is not loaded in this PHP binary');
        }

        $seenCid = null;
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')
            ->willReturnCallback(static function () use (&$seenCid): array {
                $seenCid = class_exists(\Swoole\Coroutine::class) ? \Swoole\Coroutine::getCid() : -1;

                return [];
            });

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertIsInt($seenCid);
        self::assertGreaterThan(
            0,
            $seenCid,
            'the sweep must execute inside a coroutine — the CLI arr transport fatals '
            . '(uncatchable Swoole\Error, exit 255) when dialed from a plain CLI stack',
        );
    }

    public function testAPromotingSweepReportsEveryTransitionedRequestId(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn(['req-1', 'req-2']);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Promoted 2 request(s) to available.', $display);
        self::assertStringContainsString('req-1', $display);
        self::assertStringContainsString('req-2', $display);
    }

    public function testAnEmptySweepExitsZeroAndSaysSo(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn([]);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Promoted 0 request(s) to available.', $tester->getDisplay());
    }

    public function testAFailingSweepRendersTheErrorAndExitsFailure(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')
            ->willThrowException(new RuntimeException('backend exploded'));

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString(
            'Availability sweep failed: backend exploded',
            $tester->getDisplay(),
            'a sweep failure must travel out of the coroutine arm and hit the command\'s '
            . 'single error render, never surface as a fatal',
        );
    }

    public function testJsonModeEmitsTheTransitionedListInASuccessEnvelope(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn(['req-9']);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        self::assertSame(
            ['ok' => true, 'data' => [['req-9']]],
            json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testJsonModeEmitsTheErrorEnvelopeWhenTheSweepFails(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')
            ->willThrowException(new RuntimeException('nope'));

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true]));
        $decoded = self::arrayNode(json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(false, $decoded['ok']);
        self::assertSame('Availability sweep failed: nope', $decoded['error']);
    }

    /**
     * The manager is resolved through the factory only inside execute():
     * registering the command (the shape `php bin/phlix list` relies on)
     * must never touch the factory, so an unresolvable factory is invisible
     * until a sweep actually runs.
     */
    public function testTheManagerFactoryIsTouchedOnlyDuringExecute(): void
    {
        $factoryCalls = 0;
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn([]);

        $application = new Application();
        $application->add(new RequestsCheckAvailabilityCommand(
            static function () use (&$factoryCalls, $manager): RequestManager {
                $factoryCalls++;

                return $manager;
            },
            fn(): Connection => $this->recordingLock(),
        ));

        self::assertSame(
            0,
            $factoryCalls,
            'registration alone resolved the manager factory — bin/phlix list would need a database',
        );

        $tester = new CommandTester($application->find('requests:check-availability'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(1, $factoryCalls);
    }

    /**
     * Belt for the rethrow arm's contract: whatever Throwable the sweep
     * raises comes back with its message intact (the coroutine arm carries
     * it by reference; a lost-or-wrapped failure would render the wrong
     * error text in production cron output).
     */
    public function testTheFailureTravelingOutOfTheCoroutineKeepsItsIdentity(): void
    {
        $boom = new RuntimeException('identity probe');
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willThrowException($boom);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('identity probe', $display);
        self::assertStringNotContainsString('Swoole', $display);
    }

    // -----------------------------------------------------------------
    // S-edge-038 (phlix-hub-edge-056): advisory-lock sandwich. Each leg
    // double-asserts BOTH sides — the acquire AND the release — as exact
    // SQL text + named binds, and pins their order around the sweep.
    // -----------------------------------------------------------------

    /** @return array<string, array{mixed}> */
    public static function acceptedLockVerdicts(): array
    {
        // GET_LOCK returns 1/0 with NULL on error; emulate-prepares may
        // surface the 1 as int or string — both literals mean "held by us".
        return [
            'string one' => [[['acquired' => '1']]],
            'int one'    => [[['acquired' => 1]]],
        ];
    }

    #[DataProvider('acceptedLockVerdicts')]
    public function testAnAcquiredLockSandwichesTheSweepBetweenAcquireAndRelease(mixed $getLockResult): void
    {
        $this->calls = [];
        $tester = $this->tester(
            fn (): RequestManager => $this->recordingManager(['req-1']),
            $this->recordingLock($getLockResult),
        );

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        // The lock identity travels as named :param binds — the statements
        // must stay interpolation-free (hub DB law) — so the pins check the
        // placeholder SQL text AND the bound values, on BOTH arms.
        self::assertSame('SELECT GET_LOCK(:lock_name, :lock_timeout) AS acquired', $this->lockSqls['get']);
        self::assertSame(
            ['lock_name' => 'phlix_hub_availability_sweep', 'lock_timeout' => 0],
            $this->lockBinds['get'],
            'the sweep lock name must be exactly the seat-mandated value and the timeout must be 0 — '
            . 'an overlapping cron tick skips instead of queueing',
        );
        self::assertSame('SELECT RELEASE_LOCK(:lock_name) AS released', $this->lockSqls['release']);
        self::assertSame(['lock_name' => 'phlix_hub_availability_sweep'], $this->lockBinds['release']);
        // Strict sandwich: acquire → sweep → release.
        self::assertSame(['get', 'sweep', 'release'], $this->calls);
    }

    /** @return array<string, array{mixed}> */
    public static function heldLockVerdicts(): array
    {
        return [
            'string zero' => [[['acquired' => '0']]],
            'int zero'    => [[['acquired' => 0]]],
        ];
    }

    #[DataProvider('heldLockVerdicts')]
    public function testAHeldLockSkipsTheSweepWithANoticeAndExitsZero(mixed $getLockResult): void
    {
        $this->calls = [];
        $tester = $this->tester(
            fn (): RequestManager => $this->recordingManager([]),
            $this->recordingLock($getLockResult),
        );

        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
            'a skipped overlapping tick is a no-op, not a failure — cron mail must stay quiet',
        );
        self::assertStringContainsString(
            "Another availability sweep still holds GET_LOCK('phlix_hub_availability_sweep') — skipping this run.",
            $tester->getDisplay(),
        );
        // Acquire was attempted, the sweep never ran, and no RELEASE_LOCK:
        // we never held the lock, so releasing could free ANOTHER run's lock.
        self::assertSame(['get'], $this->calls);
    }

    public function testAHeldLockInJsonModeEmitsASuccessEnvelopeCarryingTheSkipMarker(): void
    {
        $this->calls = [];
        $tester = $this->tester(
            fn (): RequestManager => $this->recordingManager([]),
            $this->recordingLock([['acquired' => '0']]),
        );

        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        self::assertSame(
            ['ok' => true, 'data' => ['lock-held']],
            json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame(['get'], $this->calls);
    }

    public function testAFailingSweepStillReleasesTheLock(): void
    {
        $this->calls = [];
        $tester = $this->tester(
            fn (): RequestManager => $this->recordingManager(new RuntimeException('backend exploded')),
            $this->recordingLock(),
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
        // The finally arm: a sweep failure must not strand the lock.
        self::assertSame(['get', 'sweep', 'release'], $this->calls);
    }

    public function testAGetLockStatementErrorFailsClosedWithoutSweeping(): void
    {
        $this->calls = [];
        $tester = $this->tester(
            fn (): RequestManager => $this->recordingManager([]),
            $this->recordingLock([['acquired' => '1']], new RuntimeException('driver went away')),
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Could not evaluate GET_LOCK', $tester->getDisplay());
        self::assertStringContainsString('driver went away', $tester->getDisplay());
        // Unknown lock state = do NOT sweep unguarded, and no release (never held).
        self::assertSame(['get'], $this->calls);
    }

    public function testANullLockVerdictFailsClosedWithoutSweeping(): void
    {
        $this->calls = [];
        $tester = $this->tester(
            fn (): RequestManager => $this->recordingManager([]),
            $this->recordingLock([['acquired' => null]]),
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Could not evaluate GET_LOCK', $tester->getDisplay());
        self::assertSame(['get'], $this->calls);
    }

    public function testAnUnclassifiableLockVerdictFailsClosedWithoutSweeping(): void
    {
        $this->calls = [];
        $tester = $this->tester(
            fn (): RequestManager => $this->recordingManager([]),
            $this->recordingLock([['acquired' => 'yes-please']]),
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('unclassifiable verdict', $tester->getDisplay());
        self::assertSame(['get'], $this->calls);
    }

    public function testTheLockConnectionIsResolvedOnlyDuringExecute(): void
    {
        $this->calls = [];
        $lockFactoryCalls = 0;
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn([]);

        $application = new Application();
        $application->add(new RequestsCheckAvailabilityCommand(
            static fn(): RequestManager => $manager,
            function () use (&$lockFactoryCalls): Connection {
                $lockFactoryCalls++;

                return $this->recordingLock();
            },
        ));

        self::assertSame(
            0,
            $lockFactoryCalls,
            'registration alone resolved the lock connection — bin/phlix list would need a database',
        );

        $tester = new CommandTester($application->find('requests:check-availability'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(1, $lockFactoryCalls);
    }

    /**
     * Source-form pin (shell-017 mutation law): the guard must live in the
     * CODE, not in prose, and the lock name must have exactly one
     * declaration site. Comments are stripped via the PHP tokenizer first,
     * so the docblock that names GET_LOCK cannot keep this pin green, and a
     * byte-identical hardcoded clone of the lock name (instead of the const)
     * trips the single-occurrence count.
     */
    public function testTheLockGuardIsRealCodeWithASingleHardcodedLockNameSite(): void
    {
        $src = file_get_contents(dirname(__DIR__, 4) . '/src/Console/Commands/RequestsCheckAvailabilityCommand.php');
        self::assertNotFalse($src);

        $code = '';
        foreach (token_get_all($src) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        self::assertSame(
            1,
            substr_count($code, 'phlix_hub_availability_sweep'),
            'the lock name must appear exactly once in code (its const declaration) — a byte-identical '
            . 'hardcoded clone at a query site would pass every behavioral test while hiding a drift hazard',
        );
        self::assertMatchesRegularExpression(
            "/private const string LOCK_NAME = 'phlix_hub_availability_sweep';/",
            $code,
        );
        self::assertSame(1, substr_count($code, 'RELEASE_LOCK'), 'exactly one release site (the finally arm)');
        self::assertStringContainsString('SELECT GET_LOCK(:lock_name, :lock_timeout) AS acquired', $code);
        self::assertStringContainsString('self::LOCK_NAME', $code);
        // The wrap must be a try/finally, not a straight-line release that a
        // throwing sweep skips.
        self::assertSame(1, substr_count($code, '} finally {'), 'the release must sit in a finally');
    }
}
