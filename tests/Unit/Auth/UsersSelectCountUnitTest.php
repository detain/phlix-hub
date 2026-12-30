<?php

/**
 * Phlix hub test: Auth.
 *
 * S-hub-identity-028 (phlix-hub__identity::S-identity-025) — an auth request
 * reads the users row EXACTLY ONCE, proved by counting recorded statements.
 *
 * Why a count and never a call list: a cure that merely reorders the lookups
 * leaves every method-call pin green while the request still pays two SELECTs
 * against `users`. The assertions below filter the recorder's statement log
 * for SELECTs whose FROM names the users table and count them, so only the
 * end state — one users read per login, one per refresh — can satisfy them
 * (the S-identity-002 law: an end-state count cannot be fooled, a call
 * sequence can).
 *
 * The recorder sits under a REAL {@see UserRepository} and a REAL
 * {@see AuthManager}. There is no repository double anywhere in this file on
 * purpose: a double answers whatever the test tells it to and proves nothing
 * about the SQL the path emits. An unrecognised statement THROWS instead of
 * being served an empty set, so a new read on the auth path reddens this suite
 * by name rather than hiding behind a phantom row.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\PasswordHasher;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Unit-layer pins for the one-users-SELECT-per-request law.
 *
 * This file needs no database at all — it runs on any machine, with or
 * without `HUB_TEST_DB_*`, which is what keeps the guarantee enforced where
 * the real-DB layer skips.
 *
 * @copyright Copyright (c) 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
final class UsersSelectCountUnitTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';
    private const USER_ID = 'u-1';
    private const USERNAME = 'alice';
    private const EMAIL = 'alice@example.com';
    private const PASSWORD = 'correct-pw';

    /**
     * Pinned far ahead so the dated legacy-retirement gate never fires: this
     * suite counts reads, it does not adjudicate the cutoff (that is
     * LegacyRefreshCutoffTest's subject).
     */
    private const FUTURE_LEGACY_CUTOFF = PHP_INT_MAX;

    // Duplicated from src/Auth/UserRepository.php verbatim — exact equality IS
    // the tripwire (the LastAdminAtomicGuardTest law): a re-shaped read falls
    // through to the unknown-statement throw instead of being counted.
    private const SQL_FIND_BY_ID = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE id = :id';
    private const SQL_FIND_BY_USERNAME = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE username = :username';
    private const SQL_FIND_BY_EMAIL = 'SELECT id, username, email, password_hash, display_name, is_admin'
        . ', created_at, updated_at FROM users WHERE email = :email';
    private const SQL_UPDATE_LAST_LOGIN = 'UPDATE users SET updated_at = CURRENT_TIMESTAMP WHERE id = :id';

    /** @var list<string> Every statement the repository emitted, in order. */
    private array $statements = [];

    private string $hash = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->statements = [];
        // The canonical mint: needsRehash() stays false, so no cost-refresh
        // UPDATE rides the login and the only write on the success path is the
        // last-activity touch.
        $this->hash = PasswordHasher::hash(self::PASSWORD);
    }

    public function testLoginByUsernameIssuesExactlyOneUsersSelect(): void
    {
        $auth = $this->manager(true);

        $result = $auth->login(self::USERNAME, self::PASSWORD, '203.0.113.40', 'device-1');

        self::assertSame(
            [self::SQL_FIND_BY_USERNAME, self::SQL_UPDATE_LAST_LOGIN],
            $this->statements,
            'login by username is one users read plus the last-activity touch — nothing else',
        );
        self::assertCount(1, $this->usersSelects());
        self::assertCount(
            0,
            $this->idKeyedUsersSelects(),
            'the row the lookup already holds must never be re-fetched by id',
        );
        $this->assertAuthOutcomeParity($result);
    }

    public function testLoginByEmailIssuesNoIdKeyedReread(): void
    {
        $auth = $this->manager(false);

        $result = $auth->login(self::EMAIL, self::PASSWORD, '203.0.113.41', 'device-2');

        // Resolving an email identifier legitimately probes BOTH unique keys
        // (the username miss, then the email hit) — that is the lookup the
        // endpoint performs, not the defect. What the cure removes is every
        // read of the ALREADY-LOADED row: the id-keyed SELECT that
        // verifyPassword() and the mint used to issue after it.
        self::assertSame(
            [self::SQL_FIND_BY_USERNAME, self::SQL_FIND_BY_EMAIL, self::SQL_UPDATE_LAST_LOGIN],
            $this->statements,
        );
        self::assertCount(0, $this->idKeyedUsersSelects());
        $this->assertAuthOutcomeParity($result);
    }

    public function testRefreshIssuesExactlyOneUsersSelect(): void
    {
        $auth = $this->manager(true);
        $token = (new JwtHandler(self::SECRET))->createRefreshToken(self::USER_ID);
        $this->statements = [];

        $result = $auth->refresh($token);

        self::assertSame([self::SQL_FIND_BY_ID], $this->statements);
        self::assertCount(1, $this->usersSelects());
        $this->assertAuthOutcomeParity($result);
    }

    public function testFailedLoginIssuesOneUsersSelectAndNoTouch(): void
    {
        $auth = $this->manager(true);

        try {
            $auth->login(self::USERNAME, 'wrong-pw', '203.0.113.42', 'device-3');
            self::fail('a bad password must still be refused');
        } catch (RuntimeException) {
            self::fail('the recorder served an unexpected statement: ' . implode(' | ', $this->statements));
        } catch (InvalidArgumentException) {
            // expected — the refusal arm this pin is about
        }

        self::assertSame([self::SQL_FIND_BY_USERNAME], $this->statements);
        self::assertCount(1, $this->usersSelects());
        self::assertCount(0, $this->idKeyedUsersSelects());
    }

    /**
     * The cure is invisible everywhere except the statement count: the six-key
     * envelope, the profile projection and the secret-stripping law are
     * asserted on every arm above.
     *
     * @param array<string, mixed> $result
     */
    private function assertAuthOutcomeParity(array $result): void
    {
        self::assertSame(
            ['access_token', 'refresh_token', 'token_type', 'expires_in', 'user', 'claims'],
            array_keys($result),
        );
        self::assertIsString($result['access_token']);
        self::assertIsString($result['refresh_token']);
        self::assertSame('Bearer', $result['token_type']);
        self::assertIsArray($result['claims']);

        $user = $result['user'];
        self::assertIsArray($user);
        self::assertArrayNotHasKey('password_hash', $user);
        self::assertSame(self::USER_ID, $user['id'] ?? null);
        self::assertSame(self::USERNAME, $user['username'] ?? null);
        self::assertSame(self::EMAIL, $user['email'] ?? null);
        self::assertSame('2026-01-01 00:00:00', $user['created_at'] ?? null);
    }

    /**
     * Repository teeth, arm by arm: handing verifyPassword() the row it needs
     * costs zero statements, while omitting it keeps the historical lookup. A
     * caller that forgets to thread the row therefore still verifies (no
     * behaviour risk) but pays the read — which is what the counts above catch.
     */
    public function testVerifyPasswordWithTheLoadedRowReadsNothingAtAll(): void
    {
        $repo = new UserRepository($this->recorder());

        self::assertTrue($repo->verifyPassword(self::USER_ID, self::PASSWORD, $this->loadedRow()));
        self::assertSame([], $this->statements, 'a threaded row must not trigger a re-read');
    }

    public function testVerifyPasswordWithoutARowStillFallsBackToOneRead(): void
    {
        $repo = new UserRepository($this->recorder());

        self::assertTrue($repo->verifyPassword(self::USER_ID, self::PASSWORD));
        self::assertSame([self::SQL_FIND_BY_ID], $this->statements);
    }

    public function testVerifyPasswordIgnoresARowOfAnotherAccount(): void
    {
        $repo = new UserRepository($this->recorder());
        $foreignRow = $this->loadedRow();
        $foreignRow['id'] = 'u-somebody-else';

        // A mismatched row is not "the row the caller already holds", so the
        // repository refuses to authenticate against it and does its own
        // lookup: the answer stays the historical one, and the foreign
        // account's secret never decides anything here.
        self::assertTrue($repo->verifyPassword(self::USER_ID, self::PASSWORD, $foreignRow));
        self::assertSame(
            [self::SQL_FIND_BY_ID],
            $this->statements,
            'a row of another id must not be trusted — the lookup still runs',
        );
    }

    /**
     * The third arm of the thread-through guard: a row that carries the RIGHT
     * id but no `password_hash` is still not the full users row
     * verifyPassword() may authenticate against, so the shape check inside
     * UserRepository::rowForId() refuses it and the historical lookup answers.
     *
     * This is the arm no other pin in this file reaches — the pins above hand a
     * complete row, no row, and a foreign-id row. Delete the shape check and
     * the hash-less projection is accepted, the null-compare that follows it in
     * verifyPassword() refuses a CORRECT password, and the contract stated in
     * that method's docblock ("a row keyed by a different id … falls back to
     * the lookup, so every caller keeps the historical answer") is broken with
     * the rest of the corpus green. Both legs assert the answer AND the read
     * that produced it, so the mutation reddens this method by name.
     */
    public function testVerifyPasswordFallsBackForARightIdRowWithoutAPasswordHash(): void
    {
        $repo = new UserRepository($this->recorder());
        $hashless = $this->loadedRow();
        unset($hashless['password_hash']);

        self::assertTrue(
            $repo->verifyPassword(self::USER_ID, self::PASSWORD, $hashless),
            'a right-id row without a password_hash must fall back to the lookup, not reject a correct password',
        );
        self::assertSame(
            [self::SQL_FIND_BY_ID],
            $this->statements,
            'the fallback lookup is what answers for a hash-less projection',
        );

        $this->statements = [];

        // The refusal arm survives the same way: a wrong password is rejected
        // against the stored hash the lookup returned, never by the column the
        // projection happens to be missing.
        self::assertFalse(
            $repo->verifyPassword(self::USER_ID, 'wrong-pw', $hashless),
            'a wrong password must still be refused on the fallback path',
        );
        self::assertSame(
            [self::SQL_FIND_BY_ID],
            $this->statements,
            'the wrong-password leg must reach the same lookup, not short-circuit on the projection',
        );
    }

    private function manager(bool $usernameHits): AuthManager
    {
        return new AuthManager(
            new UserRepository($this->recorder($usernameHits)),
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 50, cap: 1000),
            null,
            null,
            null,
            true,
            null,
            null,
            null,
            null,
            self::FUTURE_LEGACY_CUTOFF,
        );
    }

    /**
     * Socket-free recorder over the real repository: every users read the
     * single-argument arms need is answered, and nothing else is.
     */
    private function recorder(bool $usernameHits = true): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param mixed $params */
            function (string $sql, mixed $params = null) use ($usernameHits): array|int {
                $this->statements[] = $sql;

                if ($sql === self::SQL_FIND_BY_ID) {
                    return $this->row();
                }

                if ($sql === self::SQL_FIND_BY_USERNAME) {
                    return $usernameHits ? $this->row() : [];
                }

                if ($sql === self::SQL_FIND_BY_EMAIL) {
                    return $usernameHits ? [] : $this->row();
                }

                if ($sql === self::SQL_UPDATE_LAST_LOGIN) {
                    return 1;
                }

                throw new RuntimeException('unexpected statement on the auth path: ' . $sql);
            }
        );

        return $db;
    }

    /** @return list<array<string, mixed>> Driver-shaped result set. */
    private function row(): array
    {
        return [$this->loadedRow()];
    }

    /**
     * The users row itself — the shape {@see UserRepository::verifyPassword()}
     * and {@see AuthManager::getCurrentUser()} accept as their thread-through
     * argument (what `findById()` hands back to its caller).
     *
     * @return array<string, mixed>
     */
    private function loadedRow(): array
    {
        return [
            'id' => self::USER_ID,
            'username' => self::USERNAME,
            'email' => self::EMAIL,
            'password_hash' => $this->hash,
            'display_name' => 'Alice',
            'is_admin' => 0,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-02 00:00:00',
        ];
    }

    /** @return list<string> SELECTs whose FROM names the users table. */
    private function usersSelects(): array
    {
        return $this->matching('/^SELECT\b.*\bFROM\s+users\b/i');
    }

    /**
     * SELECTs that re-read a users row by primary key — the exact shape of the
     * discarded-row defect: the request already holds the row and asks the
     * database for it again.
     *
     * @return list<string>
     */
    private function idKeyedUsersSelects(): array
    {
        return $this->matching('/^SELECT\b.*\bFROM\s+users\s+WHERE\s+id\s*=/i');
    }

    /** @return list<string> */
    private function matching(string $pattern): array
    {
        $out = [];
        foreach ($this->statements as $sql) {
            if (preg_match($pattern, $sql) === 1) {
                $out[] = $sql;
            }
        }

        return $out;
    }
}
