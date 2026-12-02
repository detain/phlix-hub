<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Console\Commands\UserPromoteCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Unit tests for {@see UserPromoteCommand}.
 *
 * Since S-hub-identity-07 the command routes BOTH arms through the
 * repository's guarded primitive {@see UserRepository::setAdminGuardingLastAdmin()}
 * (the last-admin check lives in the BEGIN → lock → guard → write → COMMIT
 * transaction itself); these tests pin that the command converges on it and
 * re-emits the refusal, while the no-raw-setAdmin / no-countAdmins boundary
 * laws prove the command itself never performs an unguarded write and never
 * re-implements the predicate.
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
final class UserPromoteCommandTest extends TestCase
{
    private function tester(UserRepository $repository): CommandTester
    {
        $application = new Application();
        $application->add(new UserPromoteCommand(static fn(): UserRepository => $repository));

        return new CommandTester($application->find('user:promote'));
    }

    public function testPromoteSetsAdminTrueAndNeverCountsAdmins(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'u1',
            'username' => 'alice',
            'is_admin' => 0,
        ]);
        $repository->expects(self::never())->method('countAdmins');
        $repository->expects(self::never())->method('setAdmin');
        $repository->expects(self::once())
            ->method('setAdminGuardingLastAdmin')
            ->with('u1', true)
            ->willReturn(true);

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('promoted to admin', $tester->getDisplay());
    }

    public function testPromoteJsonEmitsExactEnvelope(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'u1',
            'username' => 'alice',
            'is_admin' => 0,
        ]);
        $repository->method('setAdminGuardingLastAdmin')->willReturn(true);

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice', '--json' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            '{"ok":true,"data":[{"id":"u1","username":"alice","is_admin":true}]}',
            trim($tester->getDisplay()),
        );
    }

    public function testDemoteProceedsWhenAnotherAdminExists(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'u1',
            'username' => 'alice',
            'is_admin' => 1,
        ]);
        $repository->expects(self::never())->method('countAdmins');
        $repository->expects(self::once())
            ->method('setAdminGuardingLastAdmin')
            ->with('u1', false)
            ->willReturn(true);

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice', '--revoke' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('demoted from admin', $tester->getDisplay());
    }

    public function testDemoteLastAdminIsRefusedWithJsonErrorAndNoWrite(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'u1',
            'username' => 'alice',
            'is_admin' => 1,
        ]);
        // The primitive answers false (refused inside its own locked
        // transaction); the command must surface it verbatim and never touch
        // the raw setAdmin path.
        $repository->expects(self::once())
            ->method('setAdminGuardingLastAdmin')
            ->with('u1', false)
            ->willReturn(false);
        $repository->expects(self::never())->method('setAdmin');
        $repository->expects(self::never())->method('countAdmins');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice', '--revoke' => true, '--json' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            '{"ok":false,"error":"Cannot demote the last admin."}',
            trim($tester->getDisplay()),
        );
    }

    public function testUserNotFoundExitsOneBothModes(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(null);
        $repository->method('findByEmail')->willReturn(null);
        $repository->expects(self::never())->method('setAdmin');
        $repository->expects(self::never())->method('setAdminGuardingLastAdmin');

        $plain = $this->tester($repository);
        self::assertSame(Command::FAILURE, $plain->execute(['user' => 'ghost']));
        self::assertStringContainsString('User not found: ghost', $plain->getDisplay());

        $json = $this->tester($repository);
        self::assertSame(Command::FAILURE, $json->execute(['user' => 'ghost', '--json' => true]));
        self::assertStringContainsString('"ok":false', trim($json->getDisplay()));
    }
}
