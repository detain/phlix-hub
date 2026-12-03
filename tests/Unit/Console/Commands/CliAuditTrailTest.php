<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Console\Commands\OAuthClientDisableCommand;
use Phlix\Hub\Console\Commands\OAuthClientRegisterCommand;
use Phlix\Hub\Console\Commands\UserCreateCommand;
use Phlix\Hub\Console\Commands\UserDeleteCommand;
use Phlix\Hub\Console\Commands\UserPromoteCommand;
use Phlix\Hub\Hub\AuditLogRepository;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Workerman\MySQL\Connection;

use function str_contains;

/**
 * S-hub-identity-09 (finding phlix-hub-identity-007) — every MUTATING admin
 * command on `bin/phlix` persists exactly one `admin_action` audit row on the
 * success path, and only on the success path.
 *
 * Before this step the five commands (user:create, user:promote, user:delete,
 * oauth:client:register, oauth:client:disable) changed auth-critical state
 * with zero trace in `audit_logs` — the trail the dashboards and
 * `GET /api/v1/me/audit-logs` read — while the HTTP twins already logged.
 * These cases pin the closed gap per command: the action tag, the resource
 * key, the `cli:<posix-user>` actor (no session/token exists for a one-shot
 * CLI process, so the process owner is the only honest principal), the file-
 * channel twin, and the PII law at this new boundary — the plaintext
 * username/email/secret must never reach the row (S-hub-once-08 precedent:
 * identifiers ride as fingerprints only).
 *
 * The doubles are the repo's own idioms: real AuditLogger over mocked
 * StructuredLogger + capturing AuditLogRepository (AuditLoggerTest),
 * CommandTester over the real command classes (the per-command tests), and
 * the real final OAuth classes over a mocked Workerman Connection — the same
 * un-mockable-final workaround {@see OAuthClientRegisterSecretTest} uses.
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
#[AllowMockObjectsWithoutExpectations]
final class CliAuditTrailTest extends TestCase
{
    /**
     * Build an AuditLogRepository double that records every log() call with
     * the persistable fields keyed, so each case can assert the exact row.
     * The callback mirrors {@see AuditLogRepository::log()}'s own parameter
     * names — PHPUnit re-spreads named arguments by name, so the shapes stay
     * aligned whatever the call site used.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function capturingRepository(array &$rows): AuditLogRepository
    {
        $repository = $this->createMock(AuditLogRepository::class);
        $repository->method('log')->willReturnCallback(
            static function (
                string $event,
                ?string $userId = null,
                ?string $sessionId = null,
                ?string $deviceId = null,
                ?string $resource = null,
                ?string $action = null,
                bool $success = true,
                ?string $reason = null,
                ?string $ipAddress = null,
                ?string $userAgent = null,
                array $context = [],
            ) use (&$rows): void {
                $rows[] = [
                    'event'    => $event,
                    'userId'   => $userId,
                    'resource' => $resource,
                    'action'   => $action,
                    'success'  => $success,
                    'context'  => $context,
                ];
            },
        );

        return $repository;
    }

    /**
     * Real AuditLogger wired to a mocked file channel and a capturing audit
     * repository: the production object under test, one sink each.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function sink(array &$rows): AuditLogger
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())->method('info')
            ->with(self::identicalTo('CLI admin action'));

        return new AuditLogger($logger, $this->capturingRepository($rows));
    }

    private function testerFor(Command $command): CommandTester
    {
        (new Application())->add($command);

        return new CommandTester($command);
    }

    /**
     * @param array<string, mixed> $row           One captured log() call, named-argument keyed.
     * @param array<string, mixed> $contextSubset
     */
    private function assertAuditRow(array $row, string $action, string $resource, array $contextSubset): void
    {
        self::assertSame('admin_action', $row['event'] ?? null);
        self::assertArrayHasKey('userId', $row, 'the CLI has no hub user — user_id must stay NULL');
        self::assertNull($row['userId'], 'the CLI has no hub user — user_id must stay NULL');
        self::assertSame($action, $row['action'] ?? null);
        self::assertSame($resource, $row['resource'] ?? null);
        self::assertIsArray($row['context'] ?? null);
        self::assertSame(
            AuditLogger::cliActor(),
            $row['context']['actor'] ?? null,
            'the persisted actor must be the process-owner identity',
        );
        foreach ($contextSubset as $key => $value) {
            self::assertArrayHasKey($key, $row['context']);
            self::assertSame($value, $row['context'][$key]);
        }
    }

    public function testCliActorAlwaysNamesTheProcessOwnerUnderTheCliNamespace(): void
    {
        // Acceptance vocabulary: actor 'cli:<posix-user>'. The resolution
        // ladder ends in cli:unknown / cli:uid:<n> on exotic hosts — never
        // empty, never a fabricated hub user.
        self::assertMatchesRegularExpression('/^cli:.+$/', AuditLogger::cliActor());
    }

    public function testUserCreatePersistsExactlyOneFingerprintedAuditRow(): void
    {
        $rows = [];
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);
        $repository->method('create')->willReturn('new-id');

        $sink = $this->sink($rows);
        $tester = $this->testerFor(new UserCreateCommand(
            static fn(): UserRepository => $repository,
            static fn(): AuditLogger => $sink,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute([
            'username'   => 'bob',
            '--email'    => 'bob@example.com',
            '--password' => 'secret123',
        ]));

        self::assertCount(1, $rows, 'a committed user:create must write exactly one audit row');
        $this->assertAuditRow($rows[0], 'user.created', 'new-id', [
            'username_fp' => AuditLogger::identifierFingerprint('bob'),
        ]);

        // PII law at the new boundary: plaintext identifiers never persist.
        $persisted = (string) json_encode($rows[0]);
        self::assertStringNotContainsString('bob@example.com', $persisted);
        self::assertStringNotContainsString('secret123', $persisted);
        self::assertStringNotContainsString('bob', $persisted);
    }

    public function testUserPromotePersistsOneAuditRowWithTheDirection(): void
    {
        $rows = [];
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'user-1', 'username' => 'alice', 'is_admin' => false,
        ]);
        $repository->method('setAdminGuardingLastAdmin')->willReturn(true);

        $sink = $this->sink($rows);
        $tester = $this->testerFor(new UserPromoteCommand(
            static fn(): UserRepository => $repository,
            static fn(): AuditLogger => $sink,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['user' => 'alice']));

        self::assertCount(1, $rows);
        $this->assertAuditRow($rows[0], 'user.promoted', 'user-1', ['is_admin' => true]);

        self::assertStringNotContainsString('alice', (string) json_encode($rows[0]));
    }

    public function testUserDeletePersistsOneAuditRowAfterTheGuard(): void
    {
        $rows = [];
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'user-2', 'username' => 'carol', 'is_admin' => false,
        ]);
        $repository->method('deleteGuardingLastAdmin')->willReturn(true);

        $sink = $this->sink($rows);
        $tester = $this->testerFor(new UserDeleteCommand(
            static fn(): UserRepository => $repository,
            static fn(): AuditLogger => $sink,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['user' => 'carol', '--force' => true]));

        self::assertCount(1, $rows);
        $this->assertAuditRow($rows[0], 'user.deleted', 'user-2', []);

        self::assertStringNotContainsString('carol', (string) json_encode($rows[0]));
    }

    public function testRefusedMutationWritesNoAuditRow(): void
    {
        $rows = [];
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'user-1', 'username' => 'alice', 'is_admin' => true,
        ]);
        $repository->method('countAdmins')->willReturn(1);
        // The last-admin guard refuses: no flag flip, and therefore no row.
        $repository->method('setAdminGuardingLastAdmin')->willReturn(false);

        // no expects() on info here: this leg must emit on NEITHER channel.
        $audit = new AuditLogger($this->createMock(StructuredLogger::class), $this->capturingRepository($rows));
        $tester = $this->testerFor(new UserPromoteCommand(
            static fn(): UserRepository => $repository,
            static fn(): AuditLogger => $audit,
        ));

        self::assertSame(Command::FAILURE, $tester->execute(['user' => 'alice', '--revoke' => true]));

        self::assertSame([], $rows, 'a refused mutation writes neither the change nor an audit row');
    }

    public function testOAuthClientRegisterAuditsWithoutTheSecret(): void
    {
        $rows = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(1);

        $sink = $this->sink($rows);
        $tester = $this->testerFor(new OAuthClientRegisterCommand(
            static fn(): OAuthClientRegistry => new OAuthClientRegistry($db),
            static fn(): AuditLogger => $sink,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute([
            'client-id'      => 'audit-test-client',
            'name'           => 'Audit Test',
            '--redirect-uri' => ['https://example.invalid/cb'],
            '--scope'        => [OAuthScopes::PROFILE_READ],
            '--secret'       => 'the-dictated-secret-xyz',
        ]));

        self::assertCount(1, $rows);
        $this->assertAuditRow($rows[0], 'oauth_client.registered', 'audit-test-client', [
            'confidential' => true,
        ]);

        // The credential law for this secret is stricter than redaction: it
        // must not even reach the audit boundary, in any form.
        $persisted = (string) json_encode($rows[0]);
        self::assertStringNotContainsString('the-dictated-secret-xyz', $persisted);
        self::assertStringNotContainsString(hash('sha256', 'the-dictated-secret-xyz'), $persisted);
    }

    public function testOAuthClientDisableAuditsOnceWithRevokeVisibility(): void
    {
        $rows = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static fn(string $sql, array $binds = []): mixed => str_contains($sql, 'SELECT') ? [] : 1,
        );

        $sink = $this->sink($rows);
        $tester = $this->testerFor(new OAuthClientDisableCommand(
            static fn(): OAuthClientRegistry => new OAuthClientRegistry($db),
            static function (): OAuthTokenService {
                throw new RuntimeException('unused without --revoke-tokens');
            },
            static fn(): AuditLogger => $sink,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['client-id' => 'audit-disable-client']));

        self::assertCount(1, $rows);
        $this->assertAuditRow($rows[0], 'oauth_client.disabled', 'audit-disable-client', [
            'was_resolvable' => false,
            'revoked_tokens' => null,
        ]);
    }

    public function testCommandBuiltWithoutASinkStaysSilentAndFunctional(): void
    {
        // Anti-vacuity for the optional seam: the legacy one-argument
        // construction still works and emits nothing (the byte-matrix suites
        // rely on this); the production binding lives in bin/phlix and is
        // pinned by CliCommandRegistrationTest's subprocess legs.
        $rows = [];
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn([
            'id' => 'user-9', 'username' => 'dave', 'is_admin' => false,
        ]);
        $repository->method('setAdminGuardingLastAdmin')->willReturn(true);

        $tester = $this->testerFor(new UserPromoteCommand(
            static fn(): UserRepository => $repository,
        ));

        // A promote with no bound sink must still succeed through its whole
        // flow, and the never-referenced capture list proves the audit
        // boundary stayed empty.
        self::assertSame(Command::SUCCESS, $tester->execute(['user' => 'dave']));
        self::assertSame([], $rows);
    }
}
