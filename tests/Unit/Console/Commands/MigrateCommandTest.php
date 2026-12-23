<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Common\Database\MigrationRunner;
use Phlix\Hub\Console\Commands\MigrateCommand;
use Phlix\Hub\Tests\Support\ConnectionPoolTestControl;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see MigrateCommand}.
 *
 * The {@see MigrationRunner} is fully mocked, so no real database is
 * touched; each test wires a stubbed runner through the command's lazy
 * factory and asserts the rendered summary and exit code. The lock side is
 * likewise a recording double: every path through the command exercises the
 * S-hub-once-26 serialisation discipline (GET_LOCK before apply,
 * RELEASE_LOCK in a finally, refuse-and-exit on lock ambiguity), and no
 * test dials MySQL.
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
#[AllowMockObjectsWithoutExpectations]
final class MigrateCommandTest extends TestCase
{
    use ConnectionPoolTestControl;

    /**
     * Ordered interaction log shared by the runner and lock doubles.
     *
     * @var list<string>
     */
    private array $calls = [];

    /**
     * Raw SQL the lock double last saw, keyed by arm.
     *
     * @var array<string, string>
     */
    private array $lockSqls = [];

    /**
     * Bind array the lock double last saw, keyed by arm. The lock identity
     * (name + timeout) now travels as named :param values, never as SQL text.
     *
     * @var array<string, mixed>
     */
    private array $lockBinds = [];

    /** How many times the default/explicit lock provider was invoked. */
    private int $lockProviderInvocations = 0;

    /**
     * Build a CommandTester around a MigrateCommand backed by the given
     * runner and lock connection.
     */
    private function tester(MigrationRunner $runner, Connection $lock): CommandTester
    {
        $application = new Application();
        $application->add(new MigrateCommand(
            static fn(): MigrationRunner => $runner,
            static fn(): Connection => $lock,
        ));

        return new CommandTester($application->find('migrate'));
    }

    /**
     * Runner double whose run() joins the shared ordered call log.
     *
     * @param list<string>           $files   discoverFiles() result.
     * @param list<string>|Throwable $outcome run() returns the list or throws.
     */
    private function recordingRunner(array $files, array|Throwable $outcome): MigrationRunner
    {
        $runner = $this->createMock(MigrationRunner::class);
        $runner->method('discoverFiles')->willReturn($files);
        $runner->method('run')->willReturnCallback(
            /** @return list<string> */
            function () use ($outcome): array {
                $this->calls[] = 'apply';
                if ($outcome instanceof Throwable) {
                    throw $outcome;
                }

                return $outcome;
            }
        );

        return $runner;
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

    #[DataProvider('acceptedLockVerdicts')]
    public function testAcceptedLockVerdictAppliesUnderTheScriptLock(mixed $getLockResult): void
    {
        $this->calls = [];
        $runner = $this->recordingRunner(['/tmp/migrations/001.sql'], ['001.sql']);
        $tester = $this->tester($runner, $this->recordingLock($getLockResult));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        // The whole point of S-hub-once-26: the console path must request the
        // SAME server-wide lock name and timeout as scripts/run-migrations.php
        // (that identity is what makes the two appliers mutually exclusive).
        // hub-identity-034: the identity travels as named :param binds — the
        // statements must stay interpolation-free, so the pins check the
        // placeholder SQL text AND the bound values.
        self::assertSame('SELECT GET_LOCK(:lock_name, :lock_timeout) AS acquired', $this->lockSqls['get']);
        self::assertSame(
            ['lock_name' => 'phlix_hub_migrations', 'lock_timeout' => 300],
            $this->lockBinds['get'],
        );
        self::assertSame('SELECT RELEASE_LOCK(:lock_name) AS released', $this->lockSqls['release']);
        self::assertSame(['lock_name' => 'phlix_hub_migrations'], $this->lockBinds['release']);
        // Strict sandwich: acquire → apply → release.
        self::assertSame(['get', 'apply', 'release'], $this->calls);
    }

    /** @return array<string, array{mixed}> */
    public static function acceptedLockVerdicts(): array
    {
        // GET_LOCK returns 1/0 with NULL on error; emulate-prepares may
        // surface the 1 as int or string — both literals mean "held".
        return [
            'string one' => [[['acquired' => '1']]],
            'int one'    => [[['acquired' => 1]]],
        ];
    }

    #[DataProvider('nonAcquiredLockVerdicts')]
    public function testNonAcquiredLockRefusesToApplyAndNeverReleases(mixed $getLockResult): void
    {
        $this->calls = [];
        $runner = $this->createMock(MigrationRunner::class);
        $runner->method('discoverFiles')->willReturn(['/tmp/migrations/001.sql']);
        $runner->expects(self::never())->method('run');
        $tester = $this->tester($runner, $this->recordingLock($getLockResult));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('refusing to apply concurrently', $tester->getDisplay());
        // Failed acquisition = lock not held: no apply, and no RELEASE_LOCK
        // (mirrors the script, which exits 1 without reaching its finally).
        self::assertSame(['get'], $this->calls);
    }

    /** @return array<string, array{mixed}> */
    public static function nonAcquiredLockVerdicts(): array
    {
        return [
            // Timeout expiry: 0 as string / int.
            'string zero'    => [[['acquired' => '0']]],
            'int zero'       => [[['acquired' => 0]]],
            // Statement-level lock error verdict: NULL.
            'null verdict'   => [[['acquired' => null]]],
            // Anything the driver cannot classify is "not held" — fail closed.
            'missing key'    => [[['other' => 1]]],
            'empty row'      => [[[]]],
            'no rows'        => [[]],
            'non-array'      => ['garbage'],
            'null result'    => [null],
        ];
    }

    public function testGetLockErrorFailsClosedWithoutApplying(): void
    {
        $this->calls = [];
        $runner = $this->createMock(MigrationRunner::class);
        $runner->method('discoverFiles')->willReturn(['/tmp/migrations/001.sql']);
        $runner->expects(self::never())->method('run');
        $tester = $this->tester($runner, $this->recordingLock(
            [['acquired' => '1']],
            new RuntimeException('driver went away'),
        ));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Could not evaluate GET_LOCK', $tester->getDisplay());
        self::assertStringContainsString('driver went away', $tester->getDisplay());
        self::assertSame(['get'], $this->calls);
    }

    public function testEmptyMigrationsDirectorySkipsTheLockEntirely(): void
    {
        $this->calls = [];
        $this->lockProviderInvocations = 0;
        $runner = $this->createMock(MigrationRunner::class);
        $runner->method('discoverFiles')->willReturn([]);
        $runner->expects(self::never())->method('run');

        $application = new Application();
        $application->add(new MigrateCommand(
            static fn(): MigrationRunner => $runner,
            function (): Connection {
                $this->lockProviderInvocations++;

                return $this->recordingLock();
            },
        ));
        $tester = new CommandTester($application->find('migrate'));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('No SQL migrations found', $tester->getDisplay());
        // Nothing to apply → nothing to serialise: the lock must not be
        // opened at all (same ordering as the script's early exit).
        self::assertSame(0, $this->lockProviderInvocations);
        self::assertSame([], $this->calls);
    }

    public function testDefaultLockProviderResolvesTheMemoisedPoolConnection(): void
    {
        // Single-session guarantee: with no explicit seam, the command locks
        // on the SAME memoised ConnectionPool object bin/phlix's runner
        // factory resolves — GET_LOCK, the runner's DDL and RELEASE_LOCK
        // share one MySQL session, which is what a session-scoped advisory
        // lock requires (the script holds the lock on the very connection it
        // hands the runner; the console path must match).
        $this->calls = [];
        $lock = $this->recordingLock();
        (new ReflectionProperty(ConnectionPool::class, 'connections'))->setValue(null, ['mysql' => $lock]);

        $poolSeenByRunnerFactory = null;
        $runner = $this->recordingRunner(['/tmp/migrations/001.sql'], ['001.sql']);
        $application = new Application();
        $application->add(new MigrateCommand(
            static function () use ($runner, &$poolSeenByRunnerFactory): MigrationRunner {
                // bin/phlix's exact shape: the runner is built on the pool's
                // mysql connection, resolved lazily inside execute().
                $poolSeenByRunnerFactory = ConnectionPool::getConnection('mysql');

                return $runner;
            },
            // Second arg deliberately omitted → default ConnectionPool provider.
        ));
        $tester = new CommandTester($application->find('migrate'));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        // Both paths resolved one and the same memoised connection…
        self::assertSame($lock, $poolSeenByRunnerFactory);
        // …and the lock statements landed on exactly that object.
        self::assertSame(['get', 'apply', 'release'], $this->calls);
    }

    public function testNoMigrationFilesExitsZeroWithNotice(): void
    {
        $this->calls = [];
        $runner = $this->createMock(MigrationRunner::class);
        $runner->method('discoverFiles')->willReturn([]);
        $runner->expects(self::never())->method('run');

        $tester = $this->tester($runner, $this->recordingLock());
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('No SQL migrations found', $tester->getDisplay());
        self::assertSame([], $this->calls);
    }

    public function testAppliedMigrationsAreListedAndExitZero(): void
    {
        $this->calls = [];
        $runner = $this->recordingRunner(['/tmp/migrations/001.sql', '/tmp/migrations/002.sql'], [
            '001.sql',
            '002.sql',
        ]);

        $tester = $this->tester($runner, $this->recordingLock());
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $output = $tester->getDisplay();
        self::assertStringContainsString('Applied: 001.sql', $output);
        self::assertStringContainsString('Applied: 002.sql', $output);
        self::assertStringContainsString('Migrations complete (2 applied).', $output);
        self::assertSame(['get', 'apply', 'release'], $this->calls);
    }

    public function testAllAppliedExitsZeroWithNothingToDo(): void
    {
        $this->calls = [];
        $runner = $this->recordingRunner(['/tmp/migrations/001.sql'], []);

        $tester = $this->tester($runner, $this->recordingLock());
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('All migrations already applied', $tester->getDisplay());
        self::assertSame(['get', 'apply', 'release'], $this->calls);
    }

    public function testRunnerFailureExitsOneWithError(): void
    {
        $this->calls = [];
        $runner = $this->recordingRunner(['/tmp/migrations/001.sql'], new RuntimeException('boom'));

        $tester = $this->tester($runner, $this->recordingLock());
        $exitCode = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Migration failed: boom', $tester->getDisplay());
        // The finally still releases the lock after a failed apply — the
        // script's shape; a stranded advisory lock would stall every later
        // applier until session teardown.
        self::assertSame(['get', 'apply', 'release'], $this->calls);
    }
}
