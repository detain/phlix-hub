<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use InvalidArgumentException;
use Phlix\Hub\Auth\UserRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see UserRepository}.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class UserRepositoryTest extends TestCase
{
    public function testFindByIdReturnsUserRecord(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                'SELECT id, username, email, password_hash, display_name, is_admin, created_at, updated_at '
                 . 'FROM users WHERE id = :id',
                ['id' => 'u-1'],
            )
            ->willReturn([['id' => 'u-1', 'username' => 'alice', 'email' => 'a@example.com']]);

        $repo = new UserRepository($db);
        $row = $repo->findById('u-1');

        self::assertIsArray($row);
        self::assertSame('alice', $row['username']);
    }

    public function testFindByIdReturnsNullWhenMissing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        self::assertNull($repo->findById('unknown'));
    }

    public function testFindByUsernameReturnsRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => 'u-2', 'username' => 'bob']]);

        $repo = new UserRepository($db);
        $row = $repo->findByUsername('bob');
        self::assertIsArray($row);
        self::assertSame('u-2', $row['id']);
    }

    public function testFindByEmailReturnsUserRecord(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => 'u-3', 'email' => 'c@example.com']]);

        $repo = new UserRepository($db);
        $row = $repo->findByEmail('c@example.com');
        self::assertIsArray($row);
        self::assertSame('u-3', $row['id']);
    }

    public function testFindByEmailReturnsNullWhenMissing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        self::assertNull($repo->findByEmail('nobody@example.com'));
    }

    /**
     * hub-identity-003 (S-identity-003): the WHERE clause IS the admission
     * predicate, so it is pinned verbatim exactly like the sibling
     * {@see self::testFindByIdReturnsUserRecord()} pin above. Nothing else in
     * the estate re-checks the flag — `AdminMiddleware`, the controllers' own
     * requireAdmin reads and the health readiness gate all ask "is this id an
     * admin?" of the RETURN VALUE alone — so an arm deleted here silently
     * admits every signed-in user to every admin surface. The real-DB twin
     * (`tests/Integration/Auth/AdminAdmissionPredicateRealDbTest`) proves the
     * behaviour against seeded rows; this pin keeps the statement itself from
     * being rewritten out from under that proof.
     */
    public function testFindAdminByIdReturnsRowWhenAdmin(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                'SELECT id, username, email, password_hash, display_name, is_admin, created_at, updated_at '
                 . 'FROM users WHERE id = :id AND is_admin = 1',
                ['id' => 'u-4'],
            )
            ->willReturn([['id' => 'u-4', 'is_admin' => 1]]);

        $repo = new UserRepository($db);
        $row = $repo->findAdminById('u-4');

        self::assertIsArray($row);
        self::assertSame('u-4', $row['id']);
    }

    public function testFindAdminByIdReturnsNullWhenNotAdmin(): void
    {
        // The null arm is the refusal, and the refusal lives in the SQL, not in
        // a caller-side filter: pin the same statement here so the negative
        // answer cannot be re-explained by a row that was fetched and thrown
        // away. Against a real table the same arm is proved by
        // AdminAdmissionPredicateRealDbTest::testFindAdminByIdRefusesASeededNonAdminRow().
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                'SELECT id, username, email, password_hash, display_name, is_admin, created_at, updated_at '
                 . 'FROM users WHERE id = :id AND is_admin = 1',
                ['id' => 'u-5'],
            )
            ->willReturn([]);

        $repo = new UserRepository($db);
        self::assertNull($repo->findAdminById('u-5'));
    }

    public function testCountUsersExtractsScalar(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['c' => 5]]);

        $repo = new UserRepository($db);
        self::assertSame(5, $repo->countUsers());
    }

    public function testCountUsersReturnsZeroForEmptyResult(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        self::assertSame(0, $repo->countUsers());
    }

    public function testSetAdminEmitsExpectedUpdate(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with('UPDATE users SET is_admin = :flag WHERE id = :id', ['flag' => 1, 'id' => 'u-9']);

        $repo = new UserRepository($db);
        $repo->setAdmin('u-9', true);
    }

    public function testInsertUserReturnsInsertedId(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('INSERT INTO users'),
                self::callback(static function ($bindings): bool {
                    return is_array($bindings)
                        && isset($bindings['username'])
                        && $bindings['username'] === 'alice'
                        && isset($bindings['email'])
                        && $bindings['email'] === 'a@example.com'
                        && isset($bindings['pwd'])
                        && is_string($bindings['pwd'])
                        && str_starts_with($bindings['pwd'], '$argon2id$');
                }),
            );

        $repo = new UserRepository($db);
        $id = $repo->create([
            'username' => 'alice',
            'email'    => 'a@example.com',
            'password' => 'correct-horse-battery',
        ]);

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $id,
        );
    }

    public function testInsertUserUsesDisplayNameWhenProvided(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('INSERT INTO users'),
                self::callback(static function ($bindings): bool {
                    return is_array($bindings) && ($bindings['display'] ?? '') === 'Alice Liddell';
                }),
            );

        $repo = new UserRepository($db);
        $repo->create([
            'username'     => 'alice',
            'email'        => 'a@example.com',
            'password'     => 'correct-horse-battery',
            'display_name' => 'Alice Liddell',
        ]);
    }

    public function testInsertUserDuplicateEmailThrows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willThrowException(new \RuntimeException('Duplicate entry'));

        $repo = new UserRepository($db);
        $this->expectException(\RuntimeException::class);
        $repo->create([
            'username' => 'dup',
            'email'    => 'dup@example.com',
            'password' => 'correct-horse-battery',
        ]);
    }

    public function testCreateStoresPrecomputedDigestArmVerbatim(): void
    {
        $digest = password_hash('longenough-pw', PASSWORD_ARGON2ID);
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('INSERT INTO users'),
                self::callback(static fn (array $b): bool => ($b['pwd'] ?? null) === $digest),
            );

        $repo = new UserRepository($db);
        $repo->create([
            'username'      => 'alice',
            'email'         => 'a@example.com',
            'password_hash' => $digest,
        ]);
    }

    public function testCreateRejectsBothCredentialArms(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $repo = new UserRepository($db);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly one credential arm');
        $repo->create([
            'username'      => 'alice',
            'email'         => 'a@example.com',
            'password'      => 'longenough-pw',
            'password_hash' => '$argon2id$v=19$m=65536,t=4,p=1$x$y',
        ]);
    }

    public function testCreateRejectsMissingCredentialArms(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $repo = new UserRepository($db);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly one credential arm');
        $repo->create(['username' => 'alice', 'email' => 'a@example.com']);
    }

    public function testCreateRejectsForeignShapedDigestArm(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $repo = new UserRepository($db);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Argon2id digest');
        $repo->create([
            'username'      => 'alice',
            'email'         => 'a@example.com',
            'password_hash' => 'hunter2!!',
        ]);
    }

    public function testVerifyPasswordTrueWhenMatching(): void
    {
        $hash = password_hash('hunter2!!', PASSWORD_ARGON2ID);
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => 'u-1', 'password_hash' => $hash]]);

        $repo = new UserRepository($db);
        self::assertTrue($repo->verifyPassword('u-1', 'hunter2!!'));
    }

    public function testVerifyPasswordFalseWhenWrong(): void
    {
        $hash = password_hash('hunter2!!', PASSWORD_ARGON2ID);
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => 'u-1', 'password_hash' => $hash]]);

        $repo = new UserRepository($db);
        self::assertFalse($repo->verifyPassword('u-1', 'wrong-password'));
    }

    public function testVerifyPasswordFalseWhenUserMissing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        self::assertFalse($repo->verifyPassword('nobody', 'anything'));
    }

    /**
     * B-06 hub law: the absent-user timing burn lives on the REPOSITORY
     * lookup path — not on one caller's private lazy random dummy — so a
     * future hub entry point that calls verifyPassword() directly still
     * pays one full Argon2id verification and cannot re-open the account
     * enumeration oracle by response time. The double records the seam AND
     * defers to the parent, so the real burn against the deterministic
     * dummy constant executes end-to-end.
     */
    public function testVerifyPasswordForMissingUserRoutesThroughTheBurnSeam(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new class ($db) extends UserRepository {
            /** @var list<string> */
            public array $burns = [];

            #[\Override]
            public function burnPasswordVerifyTime(string $password): void
            {
                $this->burns[] = $password;
                parent::burnPasswordVerifyTime($password);
            }
        };

        self::assertFalse($repo->verifyPassword('ghost-user-id', 'candidate-password'));
        self::assertSame(
            ['candidate-password'],
            $repo->burns,
            'verifyPassword() must spend one burn on every absent-user lookup '
                . 'before answering false.'
        );
    }

    /**
     * The burn itself is a plain verify against the never-matching dummy —
     * it must never throw, whatever the candidate string is, and must not
     * leak a return value.
     */
    public function testBurnPasswordVerifyTimeNeverThrowsForAnyCandidate(): void
    {
        $db = $this->createMock(Connection::class);
        $repo = new UserRepository($db);

        $repo->burnPasswordVerifyTime('');
        $repo->burnPasswordVerifyTime('a-candidate-that-will-never-match');
        $this->expectNotToPerformAssertions();
    }

    /**
     * B-06 forward-only cost correction (server twin, UserRepository): a
     * credential that just authenticated but was minted outside the
     * canonical ARGON2ID parameters is re-minted at the moment the
     * plaintext is legitimately in hand — no migration, no lockout of
     * pre-existing sessions, and the write is a transparent cost refresh,
     * not a password change.
     */
    public function testVerifyPasswordReMintsDriftedCredentialForward(): void
    {
        $legacy = password_hash('hunter2!!', PASSWORD_ARGON2ID, [
            'memory_cost' => 1024,
            'time_cost' => 1,
            'threads' => 1,
        ]);

        /** @var array<int, array{0: string, 1: array<string, string>}> $writes */
        $writes = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(
                static function (string $sql, array $params) use ($legacy, &$writes) {
                    if (str_starts_with($sql, 'SELECT')) {
                        return [['id' => 'u-9', 'password_hash' => $legacy]];
                    }
                    $writes[] = [$sql, $params];
                    return 1;
                }
            );

        $repo = new UserRepository($db);
        self::assertTrue($repo->verifyPassword('u-9', 'hunter2!!'));

        self::assertCount(1, $writes, 'exactly one re-mint write after the drifted verify');
        self::assertStringContainsString('UPDATE users SET password_hash = :password_hash', $writes[0][0]);
        self::assertStringContainsString('WHERE id = :id', $writes[0][0]);
        self::assertSame('u-9', $writes[0][1]['id']);

        $fresh = $writes[0][1]['password_hash'];
        self::assertStringStartsWith('$argon2id$v=19$m=65536,t=4,p=1$', $fresh);
        self::assertTrue(password_verify('hunter2!!', $fresh));
    }

    /**
     * A credential already minted at the canonical cost answers needsRehash()
     * false, so a normal login issues the SELECT and NOTHING else — no
     * per-login churn of healthy hashes.
     */
    public function testVerifyPasswordDoesNotReMintCanonicalCredential(): void
    {
        $canonical = password_hash('hunter2!!', PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost' => 4,
            'threads' => 1,
        ]);

        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->willReturn([['id' => 'u-9', 'password_hash' => $canonical]]);

        $repo = new UserRepository($db);
        self::assertTrue($repo->verifyPassword('u-9', 'hunter2!!'));
    }

    /**
     * Hub-specific hardening on top of the server shape (brief item (c)):
     * the re-mint UPDATE is a best-effort cost refresh, so a write failure
     * on it must NEVER undo an already-authenticated login. The old hash
     * still verifies (parameters are embedded in the hash), so the login
     * simply lands where it was before B-06 — degraded, not broken.
     */
    public function testReMintWriteFailureNeverBreaksTheLogin(): void
    {
        $legacy = password_hash('hunter2!!', PASSWORD_ARGON2ID, [
            'memory_cost' => 1024,
            'time_cost' => 1,
            'threads' => 1,
        ]);

        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(
                static function (string $sql, array $params) use ($legacy) {
                    if (str_starts_with($sql, 'SELECT')) {
                        return [['id' => 'u-9', 'password_hash' => $legacy]];
                    }
                    throw new RuntimeException('simulated write failure on the cost refresh');
                }
            );

        $repo = new UserRepository($db);
        self::assertTrue(
            $repo->verifyPassword('u-9', 'hunter2!!'),
            'A failed transparent re-mint must not break the login flow.'
        );
    }

    public function testEmailExistsTrueForKnown(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['1' => 1]]);

        $repo = new UserRepository($db);
        self::assertTrue($repo->emailExists('a@example.com'));
    }

    public function testEmailExistsFalseForUnknown(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        self::assertFalse($repo->emailExists('nobody@example.com'));
    }

    public function testUsernameExistsTrueForKnown(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['1' => 1]]);

        $repo = new UserRepository($db);
        self::assertTrue($repo->usernameExists('alice'));
    }

    public function testUsernameExistsFalseForUnknown(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        self::assertFalse($repo->usernameExists('ghost'));
    }

    public function testUpdateLastLoginEmitsUpdate(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('UPDATE users SET updated_at'), ['id' => 'u-7']);

        $repo = new UserRepository($db);
        $repo->updateLastLogin('u-7');
    }

    public function testFindAllSelectsPublicColumnsOnly(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('SELECT id, username, email, is_admin, created_at, updated_at'))
            ->willReturn([
                ['id' => 'u-1', 'username' => 'alice', 'is_admin' => 1],
                ['id' => 'u-2', 'username' => 'bob', 'is_admin' => 0],
            ]);

        $repo = new UserRepository($db);
        $rows = $repo->findAll();

        self::assertCount(2, $rows);
        self::assertSame('alice', $rows[0]['username']);
        self::assertSame('u-2', $rows[1]['id']);
    }

    public function testFindAllReturnsEmptyWhenQueryNotArray(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(false);

        $repo = new UserRepository($db);
        self::assertSame([], $repo->findAll());
    }

    public function testUpdateBuildsNamedPlaceholderQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(static function (string $sql): bool {
                    return str_contains($sql, 'UPDATE users SET')
                        && str_contains($sql, 'username = :username')
                        && str_contains($sql, 'email = :email')
                        && str_contains($sql, 'WHERE id = :id');
                }),
                self::callback(static function (array $params): bool {
                    return ($params['username'] ?? null) === 'newname'
                        && ($params['email'] ?? null) === 'new@example.com'
                        && ($params['id'] ?? null) === 'u-1';
                }),
            );

        $repo = new UserRepository($db);
        $repo->update('u-1', ['username' => 'newname', 'email' => 'new@example.com']);
    }

    public function testUpdateHashesPlainPassword(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('password_hash = :password_hash'),
                self::callback(static function (array $params): bool {
                    $hash = $params['password_hash'] ?? null;
                    return is_string($hash)
                        && str_starts_with($hash, '$argon2id$')
                        && ($params['id'] ?? null) === 'u-1';
                }),
            );

        $repo = new UserRepository($db);
        $repo->update('u-1', ['password' => 'correct-horse-battery']);
    }

    public function testUpdateWithNoRecognisedKeysIssuesNoQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $repo = new UserRepository($db);
        $repo->update('u-1', ['unknown_column' => 'ignored']);
    }

    public function testDeleteEmitsNamedPlaceholderDelete(): void
    {
        // S-tunnel-25 + S-identity-027: the delete primitive is now a
        // five-statement purge seam — the user's three relay-identity
        // tables and any signup-guard election row she holds go first, the
        // users row last, every statement a named-placeholder DELETE.
        $statements = [];
        $params = [];
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(5))
            ->method('query')
            ->willReturnCallback(
                /** @param array<string,mixed> $bound */
                static function (string $sql, array $bound) use (&$statements, &$params): array {
                    $statements[] = $sql;
                    $params[] = $bound;

                    return [];
                },
            );

        $repo = new UserRepository($db);
        $repo->delete('u-9');

        self::assertSame(
            [
                'DELETE FROM client_relay_tokens WHERE user_id = :user_id',
                'DELETE FROM relay_user_quotas WHERE user_id = :user_id',
                'DELETE FROM federation_admin_delegations WHERE user_id = :user_id',
                'DELETE FROM auth_signup_guard WHERE user_id = :user_id',
                'DELETE FROM users WHERE id = :id',
            ],
            $statements,
            'children must be purged before the parent, in the named order',
        );
        self::assertSame(
            [
                ['user_id' => 'u-9'],
                ['user_id' => 'u-9'],
                ['user_id' => 'u-9'],
                ['user_id' => 'u-9'],
                ['id' => 'u-9'],
            ],
            $params,
        );
    }

    public function testCountAdminsExtractsScalar(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('WHERE is_admin = 1'))
            ->willReturn([['c' => 3]]);

        $repo = new UserRepository($db);
        self::assertSame(3, $repo->countAdmins());
    }

    public function testCountAdminsReturnsZeroForEmptyResult(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        self::assertSame(0, $repo->countAdmins());
    }

    public function testCountAdminsReturnsZeroWhenFirstRowNotArray(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(['not-a-row']);

        $repo = new UserRepository($db);
        self::assertSame(0, $repo->countAdmins());
    }

    // SH-068 folded the public static UserRepository::generateUuid() delegate
    // away; its canonical-shape law was the exact same regex already pinned at
    // the mint itself — tests/Unit/Common/Support/IdsTest::
    // testUuidV4MatchesCanonicalShape — so the pin lives there now.
}
