<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Console\Commands\UserDeleteCommand;
use Phlix\Hub\Console\Commands\UserPromoteCommand;
use Phlix\Hub\Http\Controllers\AdminUserController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Workerman\MySQL\Connection;

/**
 * S-hub-identity-07: the last-admin guard is one locked transaction.
 *
 * Every surface that removes an admin (CLI demote, CLI delete, HTTP
 * set-admin demote, HTTP delete) must converge on
 * {@see UserRepository::mutateRemovingAdmin()} and issue, in order:
 * BEGIN → SELECT … FOR UPDATE (the locked admin-set read) → the guard →
 * [REVOKE → MCP_REVOKE → FAMILY_REVOKE → RELAY_PURGE → QUOTA_PURGE →
 * DELEGATION_PURGE — delete arms only, the six-leg
 * credential teardown of S-hub-identity-03/03b (OAuth grants, MCP PATs,
 * login session families) extended by the S-tunnel-25 relay-identity
 * purges (client_relay_tokens, relay_user_quotas,
 * federation_admin_delegations)] → the WRITE → COMMIT — with refusal rolling
 * back and writing nothing (no revoke either).
 *
 * The recorder below models a real InnoDB transaction: the lock read sees
 * only COMMITTED state, staged writes become visible solely on COMMIT, and
 * ROLLBACK discards them. Two {@see UserRepository} instances share the one
 * state, which is what proves two racing demotes can never both pass — the
 * loser's locked re-read sees the winner's committed removal.
 *
 * Every SQL string is matched by EXACT equality against the repository's
 * literals (duplicated here on purpose as the tripwire): a guard stripped of
 * `FOR UPDATE` — the mutation this whole finding is about — falls through to
 * the unclassified-SQL throw and reddens the suite, mirroring the server's
 * B2 AuthLock precedent.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class LastAdminAtomicGuardTest extends TestCase
{
    use TempLoggerCapture;

    // Must match src/Auth/UserRepository.php verbatim; exact matching IS the
    // FOR-UPDATE mutation kill (a stripped lock lands in the throw branch).
    private const SQL_LOCK = 'SELECT id FROM users WHERE is_admin = 1 FOR UPDATE';
    private const SQL_SET_ADMIN = 'UPDATE users SET is_admin = :flag WHERE id = :id';
    private const SQL_DELETE = 'DELETE FROM users WHERE id = :id';
    private const SQL_REVOKE_USER = 'UPDATE oauth_tokens SET revoked_at = NOW()'
        . ' WHERE user_id = :user_id AND revoked_at IS NULL';
    // Must match src/Mcp/McpTokenService.php + src/Auth/TokenSessionRepository.php
    // verbatim — same exact-equality tripwire law as SQL_REVOKE_USER.
    private const SQL_MCP_REVOKE = 'UPDATE mcp_tokens SET revoked_at = NOW()'
        . ' WHERE user_id = :user_id AND revoked_at IS NULL';
    private const SQL_SESSION_REVOKE =
        "UPDATE auth_token_sessions SET status = 'revoked', revoke_reason = :reason, revoked_at = NOW()"
        . " WHERE user_id = :user_id AND status = 'active'";
    // S-tunnel-25: the three relay-identity purge legs emitted by
    // UserRepository::delete(), verbatim — same exact-equality tripwire law.
    private const SQL_RELAY_PURGE = 'DELETE FROM client_relay_tokens WHERE user_id = :user_id';
    private const SQL_QUOTA_PURGE = 'DELETE FROM relay_user_quotas WHERE user_id = :user_id';
    private const SQL_DELEGATION_PURGE = 'DELETE FROM federation_admin_delegations WHERE user_id = :user_id';
    // S-identity-027 (hub-identity-030): the signup-guard release leg emitted
    // by UserRepository::delete(), verbatim — same tripwire law. A guard
    // leg stripped from the src falls through to the unclassified throw.
    private const SQL_GUARD_PURGE = 'DELETE FROM auth_signup_guard WHERE user_id = :user_id';
    private const SQL_COUNT = 'SELECT COUNT(*) AS c FROM users WHERE is_admin = 1';
    private const SQL_FIND_BY_ID = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE id = :id';
    private const SQL_FIND_BY_USERNAME = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE username = :username';
    private const SQL_FIND_BY_EMAIL = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE email = :email';

    /** @var list<string> */
    private array $events = [];

    /** @var array<string, array<string, mixed>> keyed by username */
    private array $committed = [];

    /** @var list<callable(): void> */
    private array $pending = [];

    private bool $inTx = false;

    private bool $failNextWrite = false;

    /** When true the next rollBackTrans() throws — models a sick connection. */
    private bool $failNextRollback = false;

    private Connection $db;

    #[\Override]
    protected function setUp(): void
    {
        $this->events = [];
        $this->committed = [];
        $this->pending = [];
        $this->inTx = false;
        $this->failNextWrite = false;
        $this->failNextRollback = false;
        $this->db = $this->makeRecorder();
    }

    public function testCliDemoteOrdersBeginLockWriteCommit(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 1);

        $exit = $this->promoteTester()->execute(['user' => 'alice', '--revoke' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame(['BEGIN', 'LOCK', 'WRITE', 'COMMIT'], $this->events);
        self::assertSame(0, $this->isAdminFlag('alice'));
        self::assertSame(1, $this->isAdminFlag('bob'));
    }

    public function testCliDeleteOrdersBeginLockWriteCommit(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 1);
        $this->seedRow('u-3', 'carol', 0);

        $exit = $this->deleteTester()->execute(['user' => 'carol', '--force' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        // The advisory gate 1 is read-only; the authoritative guard is the
        // BEGIN → LOCK → REVOKE×3 → WRITE → COMMIT the delete itself now
        // runs under: all three credential legs go dark inside the same
        // transaction, ordered before the row dies (S-hub-identity-03/03b),
        // and the guard release rides the delete leg (S-identity-027).
        self::assertSame(
            ['BEGIN', 'LOCK', 'REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE',
                'RELAY_PURGE', 'QUOTA_PURGE', 'DELEGATION_PURGE', 'GUARD_PURGE', 'WRITE', 'COMMIT'],
            $this->events
        );
        self::assertArrayNotHasKey('carol', $this->committed);
    }

    public function testHttpDemoteOrdersBeginLockWriteCommit(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 1);
        $audit = $this->createMock(AuditLogger::class);
        $audit
            ->expects(self::once())
            ->method('logAdminAction')
            ->with('actor', 'user.set_admin', 'u-1', ['is_admin' => false]);

        $res = $this->controller($audit)->setAdmin($this->httpRequest('actor', ['is_admin' => false]), ['id' => 'u-1']);

        self::assertSame(200, $res->statusCode);
        self::assertSame(['BEGIN', 'LOCK', 'WRITE', 'COMMIT'], $this->events);
        self::assertSame(0, $this->isAdminFlag('alice'));
    }

    public function testHttpDeleteOrdersBeginLockWriteCommit(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-3', 'carol', 0);
        $audit = $this->createMock(AuditLogger::class);
        $audit
            ->expects(self::once())
            ->method('logAdminAction')
            ->with('actor', 'user.delete', 'u-3');

        $res = $this->controller($audit)->delete($this->httpRequest('actor'), ['id' => 'u-3']);

        self::assertSame(200, $res->statusCode);
        // Same teardown transaction as the CLI arm — every delete surface
        // revokes all three credential families and releases the election
        // mutex before it removes (S-hub-identity-03/03b, S-identity-027).
        self::assertSame(
            ['BEGIN', 'LOCK', 'REVOKE', 'MCP_REVOKE', 'FAMILY_REVOKE',
                'RELAY_PURGE', 'QUOTA_PURGE', 'DELEGATION_PURGE', 'GUARD_PURGE', 'WRITE', 'COMMIT'],
            $this->events
        );
        self::assertArrayNotHasKey('carol', $this->committed);
    }

    public function testSoleAdminCliDemoteRefusesWithLockRollbackAndNoWrite(): void
    {
        $this->seedRow('u-1', 'alice', 1);

        $tester = $this->promoteTester();
        $exit = $tester->execute(['user' => 'alice', '--revoke' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame('Cannot demote the last admin.', trim($tester->getDisplay()));
        self::assertSame(['BEGIN', 'LOCK', 'ROLLBACK'], $this->events);
        self::assertSame(1, $this->isAdminFlag('alice'));
    }

    public function testSoleAdminCliDeleteRefusesBeforeAnyWrite(): void
    {
        $this->seedRow('u-1', 'alice', 1);

        $tester = $this->deleteTester();
        $exit = $tester->execute(['user' => 'alice', '--force' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame('Cannot delete the last admin.', trim($tester->getDisplay()));
        // Advisory gate 1 fires first (message precedence); the authoritative
        // locked guard still refuses downstream — the row is never written.
        self::assertSame([], $this->events);
        self::assertArrayHasKey('alice', $this->committed);
    }

    public function testSoleAdminHttpDemoteRefusesWithLockRollbackAndNoWrite(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logAdminAction');

        $res = $this->controller($audit)->setAdmin($this->httpRequest('actor', ['is_admin' => false]), ['id' => 'u-1']);

        self::assertSame(409, $res->statusCode);
        self::assertSame(
            ['error' => 'Conflict', 'code' => 'last_admin', 'message' => 'Cannot demote the last admin'],
            json_decode((string) $res->body, true)
        );
        self::assertSame(['BEGIN', 'LOCK', 'ROLLBACK'], $this->events);
        self::assertSame(1, $this->isAdminFlag('alice'));
    }

    public function testSoleAdminHttpDeleteRefusesWithLockRollbackAndNoWrite(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logAdminAction');

        $res = $this->controller($audit)->delete($this->httpRequest('actor'), ['id' => 'u-1']);

        self::assertSame(409, $res->statusCode);
        self::assertSame(
            ['error' => 'Conflict', 'code' => 'last_admin', 'message' => 'Cannot delete the last admin'],
            json_decode((string) $res->body, true)
        );
        self::assertSame(['BEGIN', 'LOCK', 'ROLLBACK'], $this->events);
        self::assertArrayHasKey('alice', $this->committed);
    }

    public function testConcurrentDemotesCannotBothPass(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 1);

        // Two connections (repositories) race to remove an admin. Whoever
        // commits first serialises the other's locked re-read: alice demotes,
        // bob is then the sole admin in the committed set, and bob's own
        // removal is refused under the lock — never both.
        $first = (new UserRepository($this->db))->setAdminGuardingLastAdmin('u-1', false);
        $second = (new UserRepository($this->db))->deleteGuardingLastAdmin('u-2');

        self::assertTrue($first);
        self::assertFalse($second);
        self::assertSame(['BEGIN', 'LOCK', 'WRITE', 'COMMIT', 'BEGIN', 'LOCK', 'ROLLBACK'], $this->events);
        self::assertSame(0, $this->isAdminFlag('alice'));
        self::assertSame(1, $this->isAdminFlag('bob'));
        self::assertArrayHasKey('bob', $this->committed);
    }

    public function testPromoteArmIsMonotoneSafeAndZeroTransaction(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 0);

        self::assertTrue((new UserRepository($this->db))->setAdminGuardingLastAdmin('u-2', true));
        // Promotion can never reduce the admin set, so it skips the locked
        // guard entirely (server B2 law): a plain UPDATE, no BEGIN / no LOCK.
        self::assertSame(['WRITE'], $this->events);
        self::assertSame(1, $this->isAdminFlag('bob'));
    }

    public function testCliPromoteAlsoSkipsTheTransaction(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 0);

        $exit = $this->promoteTester()->execute(['user' => 'bob']);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame(['WRITE'], $this->events);
        self::assertSame(1, $this->isAdminFlag('bob'));
    }

    public function testPersistFailureRollsBackAndRethrows(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 1);
        $this->failNextWrite = true;

        try {
            (new UserRepository($this->db))->setAdminGuardingLastAdmin('u-1', false);
            self::fail('expected the persist failure to propagate');
        } catch (RuntimeException $e) {
            self::assertSame('db down', $e->getMessage());
        }

        self::assertSame(['BEGIN', 'LOCK', 'WRITE', 'ROLLBACK'], $this->events);
        // The write was ATTEMPTED inside the transaction and discarded with
        // the rollback:
        self::assertSame(1, $this->isAdminFlag('alice'));
    }

    public function testRollbackFailurePreservesOriginalExceptionAndLogsSecondary(): void
    {
        $this->seedRow('u-1', 'alice', 1);
        $this->seedRow('u-2', 'bob', 1);
        $this->failNextWrite = true;
        $this->failNextRollback = true;

        // identity-010: the secondary announcement rides the AUTH channel
        // through LoggerFactory — the bare error_log builtin escaped the
        // HUB_LOG_LEVEL / HUB_LOG_DIR seams, which is what the cure closed
        // (it also retired the "un-logged class" idiom this test used to
        // capture via ini_set(error_log)). Captured below through the house
        // TempLoggerCapture idiom; the raw error-log witness file must stay
        // EMPTY.
        $this->startLoggerCapture();
        // Build the AUTH channel logger NOW: autoload chatter from the very
        // first get() must not land in the raw-error-log witness file.
        LoggerFactory::get(LogChannels::AUTH);

        $logFile = tempnam(sys_get_temp_dir(), 'px-identity-021-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            try {
                (new UserRepository($this->db))->setAdminGuardingLastAdmin('u-1', false);
                self::fail('expected the persist failure to survive a throwing rollback');
            } catch (RuntimeException $e) {
                // The ORIGINAL failure surfaces — an unguarded rollback call
                // would have replaced this with 'rollback connection dead'
                // and lost the persist error entirely (hub-identity-024).
                self::assertSame('db down', $e->getMessage());
            }

            self::assertSame(['BEGIN', 'LOCK', 'WRITE', 'ROLLBACK'], $this->events);
            $capture = $this->capturedLoggerOutput();
            $rawWritten = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', (string) $previousLog);
            $this->stopLoggerCapture();
            if (is_file($logFile)) {
                unlink($logFile);
            }
        }

        self::assertStringContainsString(
            'auth.ERROR',
            $capture,
            'identity-010: the rollback secondary is an ERROR on the AUTH channel',
        );
        self::assertStringContainsString('roll back of a failed', $capture);
        self::assertStringContainsString('rollback connection dead', $capture);
        self::assertSame('', $rawWritten, 'identity-010: nothing reaches the raw error log any more');

        // The rollback still discarded the staged write: the demote never
        // lands, whatever the failed ROLLBACK did to the connection.
        self::assertSame(1, $this->isAdminFlag('alice'));
    }

    private function promoteTester(): CommandTester
    {
        $application = new Application();
        $application->add(new UserPromoteCommand(fn(): UserRepository => new UserRepository($this->db)));

        return new CommandTester($application->find('user:promote'));
    }

    private function deleteTester(): CommandTester
    {
        $application = new Application();
        $application->add(new UserDeleteCommand(fn(): UserRepository => new UserRepository($this->db)));

        return new CommandTester($application->find('user:delete'));
    }

    private function controller(AuditLogger $audit): AdminUserController
    {
        // S-edge-015: the controller now carries the AuthManager session-cut
        // seam; this suite never reaches resetPassword(), so an inert mock
        // stands in for the wiring.
        return new AdminUserController(new UserRepository($this->db), $audit, $this->createMock(AuthManager::class));
    }

    /** @param array<string, mixed> $body */
    private function httpRequest(string $actorId, array $body = []): Request
    {
        $request = new Request();
        $request->userId = $actorId;
        $request->body = $body;

        return $request;
    }

    private function makeRecorder(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('beginTrans')->willReturnCallback(function (): bool {
            $this->events[] = 'BEGIN';
            $this->inTx = true;

            return true;
        });
        $db->method('commitTrans')->willReturnCallback(function (): bool {
            $this->events[] = 'COMMIT';
            foreach ($this->pending as $operation) {
                $operation();
            }
            $this->pending = [];
            $this->inTx = false;

            return true;
        });
        $db->method('rollBackTrans')->willReturnCallback(function (): bool {
            $this->events[] = 'ROLLBACK';
            $this->pending = [];
            $this->inTx = false;
            if ($this->failNextRollback) {
                // A connection sick enough to fail its own ROLLBACK: the
                // secondary throws out of rollBackTrans() (hub-identity-024).
                $this->failNextRollback = false;

                throw new RuntimeException('rollback connection dead');
            }

            return true;
        });
        $db->method('query')->willReturnCallback(function (string $sql, mixed $params = null): array|bool|int {
            return $this->recordQuery($sql, $params);
        });

        return $db;
    }

    /**
     * @param mixed $params
     * @return array<array<string, mixed>>|bool|int
     */
    private function recordQuery(string $sql, mixed $params): array|bool|int
    {
        if ($sql === self::SQL_LOCK) {
            // A locking read sees the latest COMMITTED set — never another
            // transaction's staged writes (that is the race property).
            $this->events[] = 'LOCK';
            $rows = [];
            foreach ($this->committed as $row) {
                if (self::rowInt($row, 'is_admin') === 1) {
                    $rows[] = ['id' => self::rowString($row, 'id')];
                }
            }

            return $rows;
        }

        if ($sql === self::SQL_SET_ADMIN) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for set-admin UPDATE');
            }
            $id = self::paramString($params, 'id');
            $flag = self::paramInt($params, 'flag');
            $this->stageWrite();
            $this->applyWrite(function () use ($id, $flag): void {
                foreach ($this->committed as $key => $row) {
                    if (self::rowString($row, 'id') === $id) {
                        $row['is_admin'] = $flag;
                        $this->committed[$key] = $row;
                    }
                }
            });

            return true;
        }

        if ($sql === self::SQL_DELETE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for user DELETE');
            }
            $id = self::paramString($params, 'id');
            $this->stageWrite();
            $this->applyWrite(function () use ($id): void {
                foreach ($this->committed as $key => $row) {
                    if (self::rowString($row, 'id') === $id) {
                        unset($this->committed[$key]);
                    }
                }
            });

            return true;
        }

        if ($sql === self::SQL_REVOKE_USER) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for OAuth revoke');
            }
            self::paramString($params, 'user_id');
            // This recorder's store models `users` only — no oauth_tokens
            // rows exist here, so the honest affected-row count is 0. The
            // EVENT is what this suite pins: the revoke rides the delete's
            // transaction and orders before the user DELETE. The revoke's
            // effect on real grants is asserted, row-by-row, in
            // UserDeletionCredentialTeardownTest.
            $this->events[] = 'REVOKE';

            return 0;
        }

        if ($sql === self::SQL_MCP_REVOKE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for MCP revoke');
            }
            self::paramString($params, 'user_id');
            // Same users-only honesty as the OAuth arm above: the EVENT and
            // its order is this suite's law; the effects live row-by-row in
            // UserDeletionCredentialTeardownTest.
            $this->events[] = 'MCP_REVOKE';

            return 0;
        }

        if ($sql === self::SQL_SESSION_REVOKE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for session-family revoke');
            }
            self::paramString($params, 'user_id');
            self::paramString($params, 'reason');
            $this->events[] = 'FAMILY_REVOKE';

            return 0;
        }

        if ($sql === self::SQL_RELAY_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for relay token purge');
            }
            self::paramString($params, 'user_id');
            // Same users-only honesty as the revoke arms above: the EVENT
            // and its order is this suite's law; the effects live row-by-row
            // in UserDeletionCredentialTeardownTest (S-tunnel-25).
            $this->events[] = 'RELAY_PURGE';

            return 0;
        }

        if ($sql === self::SQL_QUOTA_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for relay quota purge');
            }
            self::paramString($params, 'user_id');
            $this->events[] = 'QUOTA_PURGE';

            return 0;
        }

        if ($sql === self::SQL_DELEGATION_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for delegation purge');
            }
            self::paramString($params, 'user_id');
            $this->events[] = 'DELEGATION_PURGE';

            return 0;
        }

        if ($sql === self::SQL_GUARD_PURGE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for signup-guard purge');
            }
            self::paramString($params, 'user_id');
            // Users-only honesty as in the arms above: the EVENT and its
            // order is this suite's law; the guard-store effects live in
            // UserDeletionCredentialTeardownTest and the real DB in
            // SignupGuardDeleteRealDbTest (S-identity-027).
            $this->events[] = 'GUARD_PURGE';

            return 0;
        }

        if ($sql === self::SQL_COUNT) {
            $count = 0;
            foreach ($this->committed as $row) {
                if (self::rowInt($row, 'is_admin') === 1) {
                    $count++;
                }
            }

            return [['c' => $count]];
        }

        if ($sql === self::SQL_FIND_BY_ID || $sql === self::SQL_FIND_BY_USERNAME || $sql === self::SQL_FIND_BY_EMAIL) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for user finder');
            }
            $byId = $sql === self::SQL_FIND_BY_ID;
            $byName = $sql === self::SQL_FIND_BY_USERNAME;
            $field = $byId ? 'id' : ($byName ? 'username' : 'email');
            $value = self::paramString($params, $field);
            foreach ($this->committed as $row) {
                if (self::rowString($row, $field) === $value) {
                    return [$row];
                }
            }

            return [];
        }

        throw new RuntimeException('unclassified SQL: ' . $sql);
    }

    private function stageWrite(): void
    {
        $this->events[] = 'WRITE';
        if ($this->failNextWrite) {
            $this->failNextWrite = false;
            throw new RuntimeException('db down');
        }
    }

    /**
     * Inside an open transaction the write is staged and becomes visible
     * only on COMMIT (ROLLBACK discards it); outside one it lands directly,
     * matching MySQL autocommit — the zero-txn promote arm runs this way.
     */
    private function applyWrite(callable $operation): void
    {
        if ($this->inTx) {
            $this->pending[] = $operation;

            return;
        }

        $operation();
    }

    private function seedRow(string $id, string $username, int $isAdmin): void
    {
        $this->committed[$username] = [
            'id' => $id,
            'username' => $username,
            'email' => $username . '@example.com',
            'password_hash' => 'hash',
            'display_name' => '',
            'is_admin' => $isAdmin,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
    }

    private function isAdminFlag(string $username): int
    {
        $row = $this->committed[$username] ?? null;
        self::assertIsArray($row);

        return self::rowInt($row, 'is_admin');
    }

    /**
     * Typed narrowing for the recorder: mixed DB row / bound-param fields
     * never receive bare casts. A shape violation here means the recorder's
     * own expectations drifted, so it fails loudly instead of coercing.
     *
     * @param array<string, mixed> $row
     */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        throw new RuntimeException('expected int row field ' . $key);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        throw new RuntimeException('expected string row field ' . $key);
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private static function paramString(array $params, string $key): string
    {
        $value = $params[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        throw new RuntimeException('expected string bound param ' . $key);
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private static function paramInt(array $params, string $key): int
    {
        $value = $params[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        throw new RuntimeException('expected int bound param ' . $key);
    }
}
