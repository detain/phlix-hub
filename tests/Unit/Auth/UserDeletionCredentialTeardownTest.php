<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Console\Commands\UserDeleteCommand;
use Phlix\Hub\OAuth\OAuthGrant;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Workerman\MySQL\Connection;

/**
 * S-hub-identity-03: user deletion transactionally revokes the user's
 * third-party OAuth grants.
 *
 * The finding: deleting a hub account left its OAuth tokens live until the
 * TTL — a ghost identity kept rotating refresh tokens for thirty days
 * ({@see OAuthTokenService::REFRESH_TTL_SECONDS}). The cure rides the
 * S-hub-identity-07 transaction: the delete arms of
 * {@see UserRepository::deleteGuardingLastAdmin()} issue
 * {@see OAuthTokenService::revokeForUser()} as the persist's first leg, so
 * BEGIN → LOCK → guard → REVOKE → DELETE → COMMIT makes identity and
 * credentials go dark together, or neither does.
 *
 * Unlike {@see LastAdminAtomicGuardTest} — whose store models `users` only
 * and pins the transaction SHAPE — this recorder keeps a live `oauth_tokens`
 * table with the same predicate semantics the real UPDATEs carry
 * (`revoked_at IS NULL`, `expires_at > NOW()`), so it can assert the revoke's
 * EFFECT: real {@see OAuthTokenService} code, real {@see UserDeleteCommand},
 * refresh consumption actually refused after the delete. Every SQL string is
 * matched by exact equality against the src literals (duplicated here as the
 * tripwire — a stripped leg or a widened predicate lands in the
 * unclassified-SQL throw or fails an assertion, mirroring the B2 precedent).
 *
 * Part 2 (S-hub-identity-03b) adds the MCP PAT and session-family legs to
 * the same transaction; this class is the OAuth-grant half of the law.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class UserDeletionCredentialTeardownTest extends TestCase
{
    // --- users-side SQL (verbatim src/Auth/UserRepository.php) ------------
    private const SQL_LOCK = 'SELECT id FROM users WHERE is_admin = 1 FOR UPDATE';
    private const SQL_COUNT = 'SELECT COUNT(*) AS c FROM users WHERE is_admin = 1';
    private const SQL_DELETE = 'DELETE FROM users WHERE id = :id';
    private const SQL_FIND_BY_USERNAME = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE username = :username';
    private const SQL_FIND_BY_EMAIL = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE email = :email';

    // --- oauth-side SQL (verbatim src/OAuth/OAuthTokenService.php) --------
    private const SQL_REVOKE_USER = 'UPDATE oauth_tokens SET revoked_at = NOW()'
        . ' WHERE user_id = :user_id AND revoked_at IS NULL';
    private const SQL_CONSUME_UPDATE = 'UPDATE oauth_tokens SET revoked_at = NOW()'
        . ' WHERE token_hash = :token_hash AND kind = :kind'
        . ' AND revoked_at IS NULL AND expires_at > NOW()';
    private const SQL_CONSUME_SELECT = 'SELECT id, kind, client_id, user_id, scopes, code_id FROM oauth_tokens'
        . ' WHERE token_hash = :token_hash LIMIT 1';
    private const SQL_LOOKUP_ACTIVE = 'SELECT id, kind, client_id, user_id, scopes, code_id FROM oauth_tokens'
        . ' WHERE token_hash = :token_hash AND kind = :kind'
        . ' AND revoked_at IS NULL AND expires_at > NOW() LIMIT 1';

    /** Marker `revoked_at` on a pre-revoked seed — must survive untouched. */
    private const PRE_REVOKED_AT = 123;

    /** @var array<string, array<string, mixed>> committed users, keyed by username */
    private array $committed = [];

    /** @var array<string, array<string, mixed>> oauth_tokens rows, keyed by row id */
    private array $tokens = [];

    /** @var list<string> transaction-protocol events (BEGIN/LOCK/REVOKE/WRITE/COMMIT/ROLLBACK) */
    private array $events = [];

    /** @var list<callable(): void> writes staged inside the open transaction */
    private array $pending = [];

    private bool $inTx = false;

    private bool $failNextWrite = false;

    /** Every query() call is counted so "no query at all" is assertable. */
    private int $queryCount = 0;

    private int $tokenSeq = 0;

    private Connection $db;

    protected function setUp(): void
    {
        $this->committed = [];
        $this->tokens = [];
        $this->events = [];
        $this->pending = [];
        $this->inTx = false;
        $this->failNextWrite = false;
        $this->queryCount = 0;
        $this->tokenSeq = 0;
        $this->db = $this->makeRecorder();
    }

    /**
     * Control leg: without it every post-delete refusal below could be
     * vacuous (a fake that refuses everything passes the "gone" assertions).
     * This pins that the SAME real service accepts the pair before the
     * delete, including the single-use refresh rotation itself.
     */
    public function testGrantsAreLiveAndRotationWorksBeforeTheDelete(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        $this->seedUser('u-2', 'bob', 1);
        $this->seedUser('u-3', 'carol', 0);
        [$access, $refresh] = $this->seedGrant('u-3', 'client-1');

        $service = new OAuthTokenService($this->db);

        $grant = $service->validateAccess($access);
        self::assertInstanceOf(OAuthGrant::class, $grant);
        self::assertSame('u-3', $grant->userId);
        self::assertSame('client-1', $grant->clientId);

        $rotated = $service->consumeRefresh($refresh);
        self::assertInstanceOf(OAuthGrant::class, $rotated);
        self::assertSame('u-3', $rotated->userId);
        // Strictly single-use: the consume UPDATE stamped revoked_at, so the
        // re-presentation must already be refused. Proves the fake models
        // revocation, not just hash lookup.
        self::assertNull($service->consumeRefresh($refresh));
    }

    /**
     * THE acceptance test: the CLI delete orders BEGIN → LOCK → REVOKE →
     * WRITE → COMMIT and, afterwards, every grant of the deleted user is
     * dark — access validation and the 30-day rotation chain both refuse —
     * while another user's grant on the same client stays live (surgical).
     */
    public function testDeleteViaCommandRevokesEveryGrantBeforeRemovingUser(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        $this->seedUser('u-2', 'bob', 1);
        $this->seedUser('u-3', 'carol', 0);
        $this->seedUser('u-9', 'dave', 0);
        [$access1, $refresh1] = $this->seedGrant('u-3', 'client-1');
        [$access2, $refresh2] = $this->seedGrant('u-3', 'client-2');
        [$daveAccess, $daveRefresh] = $this->seedGrant('u-9', 'client-1');

        $service = new OAuthTokenService($this->db);
        self::assertNotNull($service->validateAccess($access2));
        self::assertNotNull($service->validateAccess($daveAccess));

        $tester = $this->deleteTester();
        $exit = $tester->execute(['user' => 'carol', '--force' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame('Deleted user "carol" (u-3).', trim($tester->getDisplay()));
        // The REVOKE leg orders strictly before the WRITE (the user DELETE):
        // dropping it, or reordering it after the row dies, reddens this
        // exact-match (and the post-delete refusals below).
        self::assertSame(['BEGIN', 'LOCK', 'REVOKE', 'WRITE', 'COMMIT'], $this->events);

        self::assertArrayNotHasKey('carol', $this->committed);
        // Both of carol's grants go dark — access AND the rotation door:
        // consuming her refresh post-delete is the ghost-30-day bug.
        self::assertNull($service->validateAccess($access1));
        self::assertNull($service->validateAccess($access2));
        self::assertNull($service->consumeRefresh($refresh1));
        self::assertNull($service->consumeRefresh($refresh2));
        // Surgical: dave shares client-1 with carol and must be untouched —
        // a revoke predicate that dropped `user_id =` would go red here.
        self::assertNotNull($service->validateAccess($daveAccess));
        self::assertInstanceOf(
            OAuthGrant::class,
            $service->consumeRefresh($daveRefresh),
            'another user rotation on the same client must survive the teardown'
        );
    }

    /**
     * The failing-persist arm: when the user DELETE throws mid-transaction,
     * the rollback must discard the staged revoke exactly as it discards the
     * row removal — no half-deleted state where the identity lives with its
     * credentials dark.
     */
    public function testPersistFailureRollbackDiscardsTheRevoke(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        $this->seedUser('u-2', 'bob', 1);
        $this->seedUser('u-3', 'carol', 0);
        [$access, $refresh] = $this->seedGrant('u-3', 'client-1');

        $this->failNextWrite = true;

        $tester = $this->deleteTester();
        $exit = $tester->execute(['user' => 'carol', '--force' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame('User deletion failed: db down', trim($tester->getDisplay()));
        self::assertSame(['BEGIN', 'LOCK', 'REVOKE', 'WRITE', 'ROLLBACK'], $this->events);

        // Both legs were attempted and neither landed:
        self::assertArrayHasKey('carol', $this->committed);
        $service = new OAuthTokenService($this->db);
        self::assertNotNull($service->validateAccess($access));
        self::assertInstanceOf(OAuthGrant::class, $service->consumeRefresh($refresh));
    }

    /**
     * CLI refusal arm of the last-admin guard: the advisory count fires
     * first, so the transaction (and with it any revoke) never starts and
     * the sole admin's grants stay live.
     */
    public function testSoleAdminCliRefusalStartsNoTransactionAndWritesNoRevoke(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        [$access, $refresh] = $this->seedGrant('u-1', 'client-1');

        $tester = $this->deleteTester();
        $exit = $tester->execute(['user' => 'alice', '--force' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame('Cannot delete the last admin.', trim($tester->getDisplay()));
        self::assertSame([], $this->events);

        $service = new OAuthTokenService($this->db);
        self::assertNotNull($service->validateAccess($access));
        self::assertNotNull($service->consumeRefresh($refresh));
    }

    /**
     * Repository-level arm: the locked guard refuses the sole admin before
     * the persist closure runs, so the REVOKE never even appears in the
     * transaction — the refusal is zero-write, revoke included.
     */
    public function testSoleAdminGuardRefusalSkipsTheRevokeBeforePersist(): void
    {
        $this->seedUser('u-1', 'alice', 1);
        [$access, $refresh] = $this->seedGrant('u-1', 'client-1');

        self::assertFalse((new UserRepository($this->db))->deleteGuardingLastAdmin('u-1'));
        self::assertSame(['BEGIN', 'LOCK', 'ROLLBACK'], $this->events);

        $service = new OAuthTokenService($this->db);
        self::assertNotNull($service->validateAccess($access));
        self::assertNotNull($service->consumeRefresh($refresh));
    }

    /**
     * Direct store semantics of the new service leg: exact predicate.
     * Only the named user's rows go dark, only rows not already revoked,
     * the count reports what was stamped, and the empty-user guard issues
     * NO query at all (a bare '' must never become `user_id = ''` surgery).
     */
    public function testRevokeForUserIsSurgicalAtTheStore(): void
    {
        [$carolAccess, $carolRefresh] = $this->seedGrant('u-3', 'client-1');
        $preRevokedId = $this->seedTokenRow('u-3', OAuthTokenService::KIND_ACCESS, 'client-1', self::PRE_REVOKED_AT);
        [$daveAccess, $daveRefresh] = $this->seedGrant('u-9', 'client-2');

        $service = new OAuthTokenService($this->db);

        self::assertSame(0, $service->revokeForUser(''));
        self::assertSame(0, $this->queryCount, 'the empty-user guard must issue no query');

        self::assertSame(2, $service->revokeForUser('u-3'));

        self::assertNull($service->validateAccess($carolAccess));
        self::assertNull($service->consumeRefresh($carolRefresh));
        // A row already revoked keeps its original stamp — the predicate's
        // `revoked_at IS NULL` half is load-bearing for the count and for
        // not clobbering forensic timestamps.
        self::assertSame(
            self::PRE_REVOKED_AT,
            $this->tokens[$preRevokedId]['revoked_at'],
            'pre-revoked rows must not be re-stamped'
        );
        // Untouched neighbour — different user, and the shared-client case
        // lives in the command test above:
        self::assertNotNull($service->validateAccess($daveAccess));
        self::assertInstanceOf(OAuthGrant::class, $service->consumeRefresh($daveRefresh));
    }

    // ------------------------------------------------------------------ //

    private function deleteTester(): CommandTester
    {
        $application = new Application();
        $application->add(new UserDeleteCommand(fn(): UserRepository => new UserRepository($this->db)));

        return new CommandTester($application->find('user:delete'));
    }

    private function seedUser(string $id, string $username, int $isAdmin): void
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

    /**
     * Seed one consented grant: the live access/refresh pair a real
     * {@see OAuthTokenService::issue()} would persist, stored directly in
     * the fake table with hashed plaintexts (the fake never serves INSERT).
     *
     * @return array{0: string, 1: string} plaintext [access, refresh]
     */
    private function seedGrant(string $userId, string $clientId): array
    {
        $access = OAuthTokenService::ACCESS_TOKEN_PREFIX . bin2hex(random_bytes(8));
        $refresh = OAuthTokenService::REFRESH_TOKEN_PREFIX . bin2hex(random_bytes(8));
        $codeId = 'code-' . (++$this->tokenSeq);

        $this->storeToken($access, OAuthTokenService::KIND_ACCESS, $clientId, $userId, $codeId, null);
        $this->storeToken($refresh, OAuthTokenService::KIND_REFRESH, $clientId, $userId, $codeId, null);

        return [$access, $refresh];
    }

    /**
     * Seed one row with a chosen revokedAt (already-dark row).
     *
     * @return string the row id, so assertions can read the store directly.
     */
    private function seedTokenRow(string $userId, string $kind, string $clientId, int $revokedAt): string
    {
        $plaintext = 'seed-' . $kind . '-' . $userId . '-' . hash('sha256', (string) $this->tokenSeq);

        return $this->storeToken($plaintext, $kind, $clientId, $userId, 'code-seed', $revokedAt);
    }

    /**
     * Direct table seed — plaintext is hashed on the way in exactly as the
     * real INSERT would persist it, so the service's lookup paths hit it.
     *
     * @return string the generated row id.
     */
    private function storeToken(
        string $plaintext,
        string $kind,
        string $clientId,
        string $userId,
        string $codeId,
        ?int $revokedAt,
    ): string {
        $id = 't-' . (++$this->tokenSeq);
        $this->tokens[$id] = [
            'id' => $id,
            'token_hash' => hash('sha256', $plaintext),
            'kind' => $kind,
            'client_id' => $clientId,
            'user_id' => $userId,
            'scopes' => OAuthScopes::toStorage([OAuthScopes::PROFILE_READ]),
            'code_id' => $codeId,
            'revoked_at' => $revokedAt,
            'expires_at' => time() + 3600,
        ];

        return $id;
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
        $this->queryCount++;

        // --- users table (delete path) ------------------------------------
        if ($sql === self::SQL_LOCK) {
            // A locking read sees only committed state (S-hub-identity-07 law).
            $this->events[] = 'LOCK';
            $rows = [];
            foreach ($this->committed as $row) {
                if (self::rowInt($row, 'is_admin') === 1) {
                    $rows[] = ['id' => self::rowString($row, 'id')];
                }
            }

            return $rows;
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

        if ($sql === self::SQL_FIND_BY_USERNAME || $sql === self::SQL_FIND_BY_EMAIL) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for user finder');
            }
            $field = $sql === self::SQL_FIND_BY_USERNAME ? 'username' : 'email';
            $value = self::paramString($params, $field);
            foreach ($this->committed as $row) {
                if (self::rowString($row, $field) === $value) {
                    return [$row];
                }
            }

            return [];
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

        // --- oauth_tokens table -------------------------------------------
        if ($sql === self::SQL_REVOKE_USER) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for OAuth revoke');
            }
            $userId = self::paramString($params, 'user_id');
            $this->events[] = 'REVOKE';
            // The count reflects rows dark NOW (staged at COMMIT inside a
            // transaction) — the store truth behind revokeForUser(): int.
            $affected = [];
            foreach ($this->tokens as $id => $row) {
                if (self::rowString($row, 'user_id') === $userId && $row['revoked_at'] === null) {
                    $affected[] = $id;
                }
            }
            $this->applyWrite(function () use ($affected): void {
                $now = time();
                foreach ($affected as $id) {
                    $row = $this->tokens[$id];
                    $row['revoked_at'] = $now;
                    $this->tokens[$id] = $row;
                }
            });

            return count($affected);
        }

        if ($sql === self::SQL_CONSUME_UPDATE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for refresh consume');
            }
            $hash = self::paramString($params, 'token_hash');
            $kind = self::paramString($params, 'kind');
            $match = null;
            foreach ($this->tokens as $id => $row) {
                if (
                    self::rowString($row, 'token_hash') === $hash
                    && self::rowString($row, 'kind') === $kind
                    && $row['revoked_at'] === null
                    && self::rowInt($row, 'expires_at') > time()
                ) {
                    $match = $id;
                    break;
                }
            }
            if ($match === null) {
                return 0;
            }
            $this->applyWrite(function () use ($match): void {
                $row = $this->tokens[$match];
                $row['revoked_at'] = time();
                $this->tokens[$match] = $row;
            });

            return 1;
        }

        if ($sql === self::SQL_CONSUME_SELECT) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for consume follow-up');
            }
            $hash = self::paramString($params, 'token_hash');
            foreach ($this->tokens as $row) {
                if (self::rowString($row, 'token_hash') === $hash) {
                    return [self::project($row)];
                }
            }

            return [];
        }

        if ($sql === self::SQL_LOOKUP_ACTIVE) {
            if (!is_array($params)) {
                throw new RuntimeException('expected bound params for active lookup');
            }
            $hash = self::paramString($params, 'token_hash');
            $kind = self::paramString($params, 'kind');
            foreach ($this->tokens as $row) {
                if (
                    self::rowString($row, 'token_hash') === $hash
                    && self::rowString($row, 'kind') === $kind
                    && $row['revoked_at'] === null
                    && self::rowInt($row, 'expires_at') > time()
                ) {
                    return [self::project($row)];
                }
            }

            return [];
        }

        throw new RuntimeException('unclassified SQL: ' . $sql);
    }

    /**
     * The projection the real hydrate() reads (src select lists, verbatim
     * columns); revoked_at/expires_at/token_hash stay out because the real
     * SELECTs leave them out too — a service bug that started reading them
     * would land in the unclassified throw via a changed SQL string.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function project(array $row): array
    {
        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'client_id' => $row['client_id'],
            'user_id' => $row['user_id'],
            'scopes' => $row['scopes'],
            'code_id' => $row['code_id'],
        ];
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
     * matching MySQL autocommit — the consume/revoke-outside-tx arms run
     * this way.
     */
    private function applyWrite(callable $operation): void
    {
        if ($this->inTx) {
            $this->pending[] = $operation;

            return;
        }

        $operation();
    }

    /**
     * Typed narrowing for the recorder (same discipline as
     * LastAdminAtomicGuardTest): a shape violation means the recorder's own
     * expectations drifted, so it fails loudly instead of coercing.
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
}
