<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use InvalidArgumentException;
use PDOException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\RefreshTokenRevocationService;
use Phlix\Hub\Auth\SignupsDisabledException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Shared\Auth\JwtClaims;
use Phlix\Shared\Events\Auth\UserCreated;
use Phlix\Shared\Events\Auth\UserLoggedIn;
use Phlix\Shared\Events\Auth\UserLoggedOut;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see AuthManager}.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class AuthManagerTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';

    /**
     * S-identity-015 r1 cure: refresh pins here assert that a refresh MINTS —
     * the dated legacy-retirement cutoff is incidental to that law, so the
     * seam is pinned to a far-future value instead of riding on
     * AuthManager::LEGACY_REFRESH_CUTOFF_DEFAULT staying in the future. The
     * cutoff boundary itself is pinned by LegacyRefreshCutoffTest.
     */
    private const FUTURE_LEGACY_CUTOFF = PHP_INT_MAX;

    /**
     * @return array{
     *     0: UserRepository&\PHPUnit\Framework\MockObject\MockObject,
     *     1: JwtHandler,
     *     2: AuditLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     3: StructuredLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     4: RateLimiter
     * }
     */
    private function deps(): array
    {
        $repo = $this->createMock(UserRepository::class);
        $jwt = new JwtHandler(self::SECRET);
        $audit = $this->createMock(AuditLogger::class);
        $logger = $this->createMock(StructuredLogger::class);
        $rateLimiter = new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000);
        return [$repo, $jwt, $audit, $logger, $rateLimiter];
    }

    public function testRegisterPassesPrecomputedDigestArmToCreate(): void
    {
        // Minor 45: register() hashes BEFORE the transaction opens and hands
        // the repository the digest arm — no plaintext 'password' key may
        // reach create(), and the digest must verify the chosen password.
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        // Declared before the by-ref closure binds: the capture would
        // auto-vivify at runtime, but the variable must exist in this scope
        // for the recorder to provably write it (psalm tests-corpus law).
        /** @var array<string, mixed> $seen */
        $seen = [];
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(2);
        $repo->method('create')->willReturnCallback(
            /** @param array<string, mixed> $data */
            static function (array $data) use (&$seen): string {
                $seen = $data;
                return 'u-new';
            }
        );
        $repo->method('findById')->willReturn([
            'id' => 'u-new',
            'username' => 'alice',
            'email' => 'a@example.com',
            'password_hash' => 'secret',
        ]);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $mgr->register('alice', 'a@example.com', 'longenough');

        // No assertIsArray here: after the typed declaration the check is
        // provably true (phpstan flags impossible asserts). The callback-
        // fired law is carried by assertArrayHasKey below — an unfired
        // recorder leaves $seen empty and that assertion fails.
        self::assertArrayNotHasKey('password', $seen, 'the plaintext arm must not reach create() from register()');
        self::assertArrayHasKey('password_hash', $seen);
        $digest = $seen['password_hash'];
        if (!is_string($digest)) {
            self::fail('password_hash arm must reach create() as a string digest');
        }
        self::assertStringStartsWith('$argon2id$', $digest);
        self::assertTrue(password_verify('longenough', $digest));
    }

    public function testRegisterValidatesUsernameLength(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Username must be 3-50 characters');
        $mgr->register('ab', 'a@example.com', 'longenough');
    }

    public function testRegisterValidatesEmail(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid email format');
        $mgr->register('alice', 'not-an-email', 'longenough');
    }

    public function testRegisterValidatesPasswordLength(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Password must be at least 8 bytes');
        $mgr->register('alice', 'a@example.com', 'short');
    }

    public function testRegisterRejectsDuplicateUsername(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(true);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Username already taken');
        $mgr->register('alice', 'a@example.com', 'longenough');
    }

    public function testRegisterRejectsDuplicateEmail(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(true);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Email already registered');
        $mgr->register('alice', 'a@example.com', 'longenough');
    }

    public function testRegisterCreatesUserAndDispatchesUserCreatedEvent(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(2);
        $repo->method('create')->willReturn('u-new');
        $repo->method('findById')->willReturn([
            'id' => 'u-new',
            'username' => 'alice',
            'email' => 'a@example.com',
            'password_hash' => 'secret'
        ]);

        // S-hub-once-08: register() now forwards the client IP to the audit
        // row; this call site used the '' default (no peer known).
        $audit->expects(self::once())->method('logSignup')->with('u-new', 'alice', 'a@example.com', '');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(UserCreated::class))
            ->willReturnArgument(0);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, $dispatcher);
        $result = $mgr->register('alice', 'a@example.com', 'longenough');

        self::assertArrayHasKey('access_token', $result);
        self::assertArrayHasKey('refresh_token', $result);
        self::assertArrayHasKey('claims', $result);
        self::assertSame('u-new', $result['user']['id'] ?? null);
        self::assertArrayNotHasKey('password_hash', $result['user']);
    }

    public function testRegisterAutoPromotesFirstUserToAdmin(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(0);
        $repo->method('create')->willReturn('u-first');
        $repo->method('findById')->willReturn(['id' => 'u-first', 'username' => 'admin', 'password_hash' => 'h']);

        $repo->expects(self::once())
            ->method('setAdmin')
            ->with('u-first', true);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $mgr->register('admin', 'a@example.com', 'longenough');
    }

    public function testRegisterDoesNotPromoteSecondUser(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        // S-hub-identity-17: the db-less fallback arm now reads POST-insert
        // semantics (the count includes the row just created), mirroring
        // electFirstAdminAtomically(). A second registration counts 2.
        $repo->method('countUsers')->willReturn(2);
        $repo->method('create')->willReturn('u-second');
        $repo->method('findById')->willReturn(['id' => 'u-second', 'username' => 'bob']);

        $repo->expects(self::never())->method('setAdmin');

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $mgr->register('bob', 'b@example.com', 'longenough');
    }

    /**
     * Builds the exception shape workerman/mysql Connection::execute()
     * re-wraps into on a duplicate-key failure: int SQLSTATE code plus the
     * full INSERT (password digest included) embedded in the message.
     */
    private function duplicateIndexViolation(string $value, string $key): PDOException
    {
        return new PDOException(
            "SQL:INSERT INTO users (`username`, `email`, `password_hash`)"
            . " VALUES ('{$value}', '{$value}@example.com',"
            . " '\$argon2id\$m=65536\$t=4\$p=1\$fake-sodium-digest', '{$value}', 'u-race')"
            . " #23000: SQLSTATE[23000]: Integrity constraint violation: 1062"
            . " Duplicate entry '{$value}' for key 'users.{$key}'",
            23000
        );
    }

    /**
     * Mock Connection pinned to the race path: transaction opens, the insert
     * dies, rollback runs, nothing commits.
     */
    private function transactionRolledBackOnRace(): Connection&\PHPUnit\Framework\MockObject\MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('beginTrans');
        $db->expects(self::never())->method('commitTrans');
        $db->expects(self::once())->method('rollBackTrans');

        return $db;
    }

    /**
     * @return array{
     *     0: UserRepository&\PHPUnit\Framework\MockObject\MockObject,
     *     1: JwtHandler,
     *     2: AuditLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     3: StructuredLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     4: RateLimiter
     * }
     */
    private function raceDeps(string $value, string $key): array
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('create')->willThrowException($this->duplicateIndexViolation($value, $key));

        return [$repo, $jwt, $audit, $logger, $rl];
    }

    public function testRegisterDuplicateEnvelopeUsernameRaceUsesProbeVocabulary(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->raceDeps('alice', 'uk_users_username');
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, null, $this->transactionRolledBackOnRace());

        try {
            $mgr->register('alice', 'alice@example.com', 'longenough');
            self::fail('Expected the unique-index race to surface an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Username already taken', $e->getMessage());
            // The acceptance clause: no raw SQL state, no digest leak.
            self::assertStringNotContainsString('SQL:', $e->getMessage());
            self::assertStringNotContainsString('argon2id', $e->getMessage());
        }
    }

    public function testRegisterDuplicateEnvelopeEmailRaceUsesProbeVocabulary(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->raceDeps('bob', 'uk_users_email');
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, null, $this->transactionRolledBackOnRace());

        try {
            $mgr->register('bob', 'bob@example.com', 'longenough');
            self::fail('Expected the unique-index race to surface an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Email already registered', $e->getMessage());
            self::assertStringNotContainsString('SQL:', $e->getMessage());
            self::assertStringNotContainsString('argon2id', $e->getMessage());
        }
    }

    public function testRegisterDuplicateEnvelopeProbeAndRaceShareOneByteIdenticalMessage(): void
    {
        // Probe path (read-before-insert caught it): the 400 vocabulary word.
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(true);
        $probe = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $probeMessage = null;
        try {
            $probe->register('alice', 'alice@example.com', 'longenough');
        } catch (InvalidArgumentException $e) {
            $probeMessage = $e->getMessage();
        }
        self::assertSame('Username already taken', $probeMessage);

        // Race path (probe passed, unique index arbitrated): byte-identical.
        [$raceRepo, $raceJwt, $raceAudit, $raceLogger, $raceRl] = $this->raceDeps('alice', 'uk_users_username');
        $raceDb = $this->transactionRolledBackOnRace();
        $race = new AuthManager($raceRepo, $raceJwt, $raceAudit, $raceLogger, $raceRl, null, $raceDb);

        $raceMessage = null;
        try {
            $race->register('alice', 'alice@example.com', 'longenough');
        } catch (InvalidArgumentException $e) {
            $raceMessage = $e->getMessage();
        }
        self::assertSame($probeMessage, $raceMessage);
    }

    public function testRegisterDuplicateEnvelopeKeepsForeignFailuresLoud(): void
    {
        // An unrecognised duplicate key (forward-schema shadow) must NOT be
        // laundered into the 400 vocabulary: the raw fault escapes untouched.
        $unrecognised = $this->duplicateIndexViolation('dave', 'uk_users_future_shadow');
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('create')->willThrowException($unrecognised);
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, null, $this->transactionRolledBackOnRace());

        try {
            $mgr->register('dave', 'dave@example.com', 'longenough');
            self::fail('Expected the unrecognised duplicate to rethrow raw.');
        } catch (Throwable $caught) {
            self::assertSame($unrecognised, $caught);
        }

        // A 23000 that is not a duplicate-key fault (FK refusal) likewise
        // escapes: the mapping recognizes exactly the two unique indexes.
        $foreignState = new PDOException(
            "SQL:INSERT INTO users (`role_id`) VALUES (7)"
            . ' #23000: SQLSTATE[23000]: Integrity constraint violation: 1452'
            . " Cannot add or update a child row: a foreign key constraint fails",
            23000
        );
        [$repo2, $jwt2, $audit2, $logger2, $rl2] = $this->deps();
        $repo2->method('usernameExists')->willReturn(false);
        $repo2->method('emailExists')->willReturn(false);
        $repo2->method('create')->willThrowException($foreignState);
        $mgr2 = new AuthManager($repo2, $jwt2, $audit2, $logger2, $rl2, null, $this->transactionRolledBackOnRace());

        try {
            $mgr2->register('erin', 'erin@example.com', 'longenough');
            self::fail('Expected the foreign constraint failure to rethrow raw.');
        } catch (Throwable $caught) {
            self::assertSame($foreignState, $caught);
        }
    }

    public function testRegisterDuplicateEnvelopeFallbackArmCrownsFirstUserCountingOwnRow(): void
    {
        // S-hub-identity-17 fallback-arm threshold: the db-less path runs
        // AFTER create(), so a lone first user sees count 1 (its own row).
        // The old '=== 0' read crowned nobody on this path; it must now be
        // '<= 1', mirroring electFirstAdminAtomically()'s denominator.
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(1);
        $repo->method('create')->willReturn('u-first-fallback');
        $repo->method('findById')->willReturn([
            'id' => 'u-first-fallback',
            'username' => 'admin',
            'password_hash' => 'h',
        ]);

        $repo->expects(self::once())->method('setAdmin')->with('u-first-fallback', true);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $mgr->register('admin', 'a@example.com', 'longenough');
    }

    public function testLoginValidatesPasswordAndReturnsTokens(): void
    {
        $hash = password_hash('correct-pw', PASSWORD_ARGON2ID);
        self::addToAssertionCount(1);

        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(['id' => 'u-1', 'username' => 'alice']);
        $repo->method('findById')->willReturn(['id' => 'u-1', 'username' => 'alice', 'password_hash' => $hash]);
        $repo->method('verifyPassword')->with('u-1', 'correct-pw')->willReturn(true);

        $audit->expects(self::once())->method('logLogin')->with('u-1', 'device-7', true, null, '1.2.3.4');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(UserLoggedIn::class))
            ->willReturnArgument(0);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, $dispatcher);
        $result = $mgr->login('alice', 'correct-pw', '1.2.3.4', 'device-7');

        self::assertSame('Bearer', $result['token_type']);
        $claims = $jwt->validateAccessToken($result['access_token']);
        self::assertNotNull($claims);
        self::assertSame('u-1', $claims->sub);
    }

    public function testLoginFallsBackToEmailLookup(): void
    {
        $hash = password_hash('correct-pw', PASSWORD_ARGON2ID);
        self::addToAssertionCount(1);

        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(['id' => 'u-2', 'email' => 'a@example.com']);
        $repo->method('findById')->willReturn(['id' => 'u-2', 'email' => 'a@example.com']);
        $repo->method('verifyPassword')->willReturn(true);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $result = $mgr->login('a@example.com', 'correct-pw', '10.0.0.5', 'device-1');
        self::assertArrayHasKey('access_token', $result);
    }

    public function testLoginWithBadPasswordReturnsNullAndAudits(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(['id' => 'u-1', 'username' => 'alice']);
        $repo->method('verifyPassword')->willReturn(false);

        $audit->expects(self::once())->method('logLogin')->with('u-1', 'device-1', false, 'bad_password', '10.0.0.6');

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $mgr->login('alice', 'wrong-pw', '10.0.0.6', 'device-1');
    }

    public function testLoginWithUnknownIdentifierAudits(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        // S-hub-once-08 pin: the tried identifier reaches the audit layer only
        // as its truncated-SHA-256 fingerprint, and the client IP rides along.
        // S-hub-identity-22: the username/email shape boolean joins the row.
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'unknown_user',
            [
                'identifier_fp' => AuditLogger::identifierFingerprint('ghost'),
                'identifier_is_email' => false,
                'device_id' => 'device-1',
            ],
            '10.0.0.7',
        );

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $mgr->login('ghost', 'any-pw', '10.0.0.7', 'device-1');
    }

    public function testFailedLoginAuditPseudonymizesEmailShapedIdentifier(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        // S-hub-identity-22: an email-shaped submission records the fingerprint
        // plus identifier_is_email=true — enough to profile email-spraying vs
        // username-guessing without ever storing the address.
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'unknown_user',
            [
                'identifier_fp' => AuditLogger::identifierFingerprint('someone@acme.test'),
                'identifier_is_email' => true,
                'device_id' => 'device-9',
            ],
            '10.0.0.9',
        );

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $mgr->login('someone@acme.test', 'any-pw', '10.0.0.9', 'device-9');
    }

    public function testFailedLoginAuditPseudonymContextCarriesNoRawIdentifier(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        /** @var array<string,mixed>|null $captured */
        $captured = null;
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'unknown_user',
            self::callback(static function (array $context) use (&$captured): bool {
                $captured = $context;

                return true;
            }),
            '10.0.0.10',
        );

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $tried = 'victim.person@corp.example';

        try {
            $mgr->login($tried, 'any-pw', '10.0.0.10', 'device-10');
            self::fail('unknown identifier must throw');
        } catch (InvalidArgumentException) {
            // expected failure arm — the audit row is the subject of this pin
        }

        self::assertIsArray($captured);
        self::assertSame(AuditLogger::identifierFingerprint($tried), $captured['identifier_fp']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', AuditLogger::identifierFingerprint($tried));
        self::assertTrue($captured['identifier_is_email']);
        self::assertStringNotContainsString($tried, json_encode($captured, JSON_THROW_ON_ERROR));
    }

    public function testRefreshIssuesNewAccessToken(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findById')->willReturn(['id' => 'u-3', 'username' => 'carol']);

        $refresh = $jwt->createRefreshToken('u-3');
        $mgr = new AuthManager(
            $repo,
            $jwt,
            $audit,
            $logger,
            $rl,
            legacyRefreshCutoff: self::FUTURE_LEGACY_CUTOFF,
        );

        $result = $mgr->refresh($refresh);
        $claims = $jwt->validateAccessToken($result['access_token']);
        self::assertNotNull($claims);
        self::assertSame('u-3', $claims->sub);
    }

    public function testRefreshRejectsInvalidToken(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $mgr->refresh('not-a-jwt');
    }

    public function testLogoutDispatchesUserLoggedOutEvent(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $audit->expects(self::once())->method('logLogout')->with('u-1', 'session-9');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(UserLoggedOut::class))
            ->willReturnArgument(0);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, $dispatcher);
        $mgr->logout('u-1', 'session-9');
    }

    public function testGetCurrentUserStripsPasswordHash(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findById')->willReturn(['id' => 'u-1', 'username' => 'alice', 'password_hash' => 'secret']);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $user = $mgr->getCurrentUser('u-1');

        self::assertNotNull($user);
        self::assertArrayNotHasKey('password_hash', $user);
        self::assertSame('alice', $user['username']);
    }

    public function testGetCurrentUserReturnsNullForUnknown(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findById')->willReturn(null);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        self::assertNull($mgr->getCurrentUser('nobody'));
    }

    public function testCreatedClaimsArePresentInResponse(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(7);
        $repo->method('create')->willReturn('u-x');
        $repo->method('findById')->willReturn(['id' => 'u-x', 'username' => 'x']);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $result = $mgr->register('xanthe', 'x@example.com', 'longenough-pw');

        $claims = $result['claims'];
        self::assertSame(JwtClaims::ISS_PHLIX_HUB, $claims['iss']);
        self::assertSame(JwtClaims::AUD_HUB, $claims['aud']);
        self::assertSame('u-x', $claims['sub']);
        self::assertSame(JwtClaims::TYPE_ACCESS, $claims['type']);
    }

    /**
     * S1/B1: a single client IP is locked out after the configured number of
     * failed attempts within the window — the next attempt is rejected with a
     * {@see RateLimitException} BEFORE credentials are checked.
     */
    public function testLoginLocksOutSingleIpAfterFiveFailures(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(['id' => 'u-1', 'username' => 'alice']);
        $repo->method('verifyPassword')->willReturn(false);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        // Five bad-password attempts from the same IP record five failures.
        for ($i = 0; $i < 5; $i++) {
            try {
                $mgr->login('alice', 'wrong-pw', '198.51.100.1', 'dev');
                self::fail('Bad password must throw.');
            } catch (InvalidArgumentException) {
                // expected — wrong credentials
            }
        }

        // The sixth attempt from the SAME IP is blocked by the limiter,
        // regardless of credentials.
        $this->expectException(RateLimitException::class);
        $mgr->login('alice', 'wrong-pw', '198.51.100.1', 'dev');
    }

    /**
     * S1: the per-IP legs are independent, so a second IP is unaffected by
     * another IP's exhausted bucket. NOTE (S-hub-identity-01): the SAME
     * account across IPs is deliberately NOT independent any more — the
     * per-account leg follows the member everywhere. This test therefore
     * finishes with a DIFFERENT account from the fresh IP.
     */
    public function testDifferentIpsGetIndependentRateLimitBuckets(): void
    {
        $hash = password_hash('correct-pw', PASSWORD_ARGON2ID);
        self::addToAssertionCount(1);

        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturnCallback(
            static fn (string $username): ?array => match ($username) {
                'alice' => ['id' => 'u-1', 'username' => 'alice'],
                'bob' => ['id' => 'u-2', 'username' => 'bob'],
                default => null,
            }
        );
        $repo->method('findById')->willReturnCallback(
            static fn (string $id): ?array => match ($id) {
                'u-1' => ['id' => 'u-1', 'username' => 'alice', 'password_hash' => $hash],
                'u-2' => ['id' => 'u-2', 'username' => 'bob', 'password_hash' => $hash],
                default => null,
            }
        );
        // Wrong password fails; correct password succeeds.
        $repo->method('verifyPassword')->willReturnCallback(
            static fn (string $id, string $pw): bool => $pw === 'correct-pw'
        );

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        // Exhaust IP-A's bucket with five failures.
        for ($i = 0; $i < 5; $i++) {
            try {
                $mgr->login('alice', 'wrong-pw', '203.0.113.10', 'dev-a');
                self::fail('Bad password must throw.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        // IP-A is now locked out.
        $lockedOut = false;
        try {
            $mgr->login('alice', 'wrong-pw', '203.0.113.10', 'dev-a');
        } catch (RateLimitException) {
            $lockedOut = true;
        } catch (InvalidArgumentException) {
            // not reached
        }
        self::assertTrue($lockedOut, 'IP-A must be locked out after five failures.');

        // A DIFFERENT IP has its own fresh bucket and a DIFFERENT account can
        // still log in through it (alice's own per-account leg is exhausted —
        // that is the point of S-hub-identity-01, tested in (b) of
        // LoginAttemptBudgetNoResetTest).
        $result = $mgr->login('bob', 'correct-pw', '203.0.113.99', 'dev-b');
        self::assertArrayHasKey('access_token', $result);
    }

    /**
     * S-hub-identity-01: a successful login clears ONLY that account's
     * per-account leg. The shared per-IP bucket keeps its charge — one
     * member's success must never wash away another member's failures.
     */
    public function testSuccessfulLoginClearsAccountLegNotTheIpBucket(): void
    {
        $hash = password_hash('correct-pw', PASSWORD_ARGON2ID);
        self::addToAssertionCount(1);

        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(['id' => 'u-1', 'username' => 'alice']);
        $repo->method('findById')->willReturn(['id' => 'u-1', 'username' => 'alice', 'password_hash' => $hash]);
        $repo->method('verifyPassword')->willReturnCallback(
            static fn (string $id, string $pw): bool => $pw === 'correct-pw'
        );

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $ipKey = 'auth:login:192.0.2.5';
        $acctKey = 'auth:login:acct:' . AuditLogger::identifierFingerprint('alice');

        // Four failures (one short of the lockout threshold): both legs charge.
        for ($i = 0; $i < 4; $i++) {
            try {
                $mgr->login('alice', 'wrong-pw', '192.0.2.5', 'dev');
                self::fail('Bad password must throw.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        self::assertSame(4, $rl->peek($acctKey)->count, 'the per-account leg charges every failure');
        self::assertSame(4, $rl->peek($ipKey)->count, 'the shared IP leg charges every failure');

        // A successful login clears THIS account's leg — and nothing else.
        $ok = $mgr->login('alice', 'correct-pw', '192.0.2.5', 'dev');
        self::assertArrayHasKey('access_token', $ok);
        self::assertSame(0, $rl->peek($acctKey)->count, 'the account that succeeded starts clean');
        self::assertSame(4, $rl->peek($ipKey)->count, 'the shared IP bucket is NOT washed by a success');

        // One more failure tops the shared bucket; the next attempt from this
        // IP is refused even though alice's own leg is still only at one.
        try {
            $mgr->login('alice', 'wrong-pw', '192.0.2.5', 'dev');
            self::fail('Bad password must throw.');
        } catch (InvalidArgumentException) {
            // expected
        }
        self::assertSame(5, $rl->peek($ipKey)->count);

        $this->expectException(RateLimitException::class);
        $mgr->login('alice', 'wrong-pw', '192.0.2.5', 'dev');
    }

    // ------------------------------------------------------------------
    // Auth audit fixes (2026-09-28): regression guards.
    // ------------------------------------------------------------------

    public function testRegisterRejectsOverlongPassword(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 4096');
        $mgr->register('alice', 'a@example.com', str_repeat('x', 4097));
    }

    public function testRegisterThrowsSignupsDisabledBeforeAnyWork(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        // Nothing on the repo may be touched while signups are closed.
        $repo->expects(self::never())->method('usernameExists');
        $repo->expects(self::never())->method('create');

        $mgr = new AuthManager(
            $repo,
            $jwt,
            $audit,
            $logger,
            $rl,
            null,
            null,
            null,
            false,
        );

        $this->expectException(SignupsDisabledException::class);
        $mgr->register('alice', 'a@example.com', 'longenough-pw');
    }

    /**
     * Wire the manager with an explicit live-gate resolver, leaving every
     * other optional collaborator at its default.
     *
     * @param (callable(): ?bool)|null  $resolver
     * @param array{
     *     0: UserRepository&\PHPUnit\Framework\MockObject\MockObject,
     *     1: JwtHandler,
     *     2: AuditLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     3: StructuredLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     4: RateLimiter
     * } $deps
     */
    private function managerWithResolver(
        bool $bootEnabled,
        ?callable $resolver,
        array $deps,
    ): AuthManager {
        [$repo, $jwt, $audit, $logger, $rl] = $deps;
        return new AuthManager(
            $repo,
            $jwt,
            $audit,
            $logger,
            $rl,
            null,
            null,
            null,
            $bootEnabled,
            null,
            $resolver,
        );
    }

    /**
     * Stub the repo so a register() call would SUCCEED if the gate opens.
     */
    private function stubOpenSignupRepo(
        UserRepository&\PHPUnit\Framework\MockObject\MockObject $repo,
    ): void {
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(2);
        $repo->method('create')->willReturn('u-live');
        $repo->method('findById')->willReturn([
            'id'            => 'u-live',
            'username'      => 'live',
            'email'         => 'l@example.com',
            'password_hash' => 'secret',
        ]);
    }

    public function testLiveResolverClosesSignupsEvenWhenBootFlagIsOpen(): void
    {
        $deps = $this->deps();
        $deps[0]->expects(self::never())->method('usernameExists');
        $deps[0]->expects(self::never())->method('create');

        $mgr = $this->managerWithResolver(true, static fn(): bool => true, $deps);

        $this->expectException(SignupsDisabledException::class);
        $mgr->register('alice', 'a@example.com', 'longenough-pw');
    }

    public function testLiveResolverOpensSignupsEvenWhenBootFlagIsClosed(): void
    {
        $deps = $this->deps();
        $this->stubOpenSignupRepo($deps[0]);

        // The admin setting (resolver → false = not disabled) overrides the
        // closed HUB_SIGNUPS_ENABLED boot flag — live re-open, no restart.
        $mgr = $this->managerWithResolver(false, static fn(): bool => false, $deps);

        $result = $mgr->register('alice', 'a@example.com', 'longenough-pw');
        self::assertArrayHasKey('access_token', $result);
    }

    public function testResolverReturningNullDefersToBootFlag(): void
    {
        // Null = "the store cannot answer" (not booted, non-bool junk row).
        $deps = $this->deps();
        $this->stubOpenSignupRepo($deps[0]);
        $open = $this->managerWithResolver(true, static fn(): ?bool => null, $deps);
        self::assertArrayHasKey('access_token', $open->register('alice', 'a@example.com', 'longenough-pw'));

        $depsClosed = $this->deps();
        $depsClosed[0]->expects(self::never())->method('create');
        $closed = $this->managerWithResolver(false, static fn(): ?bool => null, $depsClosed);
        $this->expectException(SignupsDisabledException::class);
        $closed->register('alice', 'a@example.com', 'longenough-pw');
    }

    public function testThrowingResolverFailsSafeToBootFlag(): void
    {
        // A DB blowing up mid-lookup must NOT silently open (or close)
        // registration — the gate keeps whatever HUB_SIGNUPS_ENABLED said.
        $deps = $this->deps();
        $deps[0]->expects(self::never())->method('create');
        $mgr = $this->managerWithResolver(
            false,
            static function (): bool {
                throw new RuntimeException('db is down');
            },
            $deps,
        );

        $this->expectException(SignupsDisabledException::class);
        $mgr->register('alice', 'a@example.com', 'longenough-pw');
    }

    public function testThrowingResolverDoesNotCloseWhenEnvSaysOpen(): void
    {
        $deps = $this->deps();
        $this->stubOpenSignupRepo($deps[0]);
        $mgr = $this->managerWithResolver(
            true,
            static function (): bool {
                throw new RuntimeException('db is down');
            },
            $deps,
        );

        self::assertArrayHasKey('access_token', $mgr->register('alice', 'a@example.com', 'longenough-pw'));
    }

    public function testSignupRateLimiterCountsEveryAttemptAndTrips(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(5);
        $repo->method('create')->willReturn('u-s');
        $repo->method('findById')->willReturn(['id' => 'u-s', 'username' => 's']);

        // RateLimiter reports limited once count >= max, so with a budget of
        // 2 the SECOND attempt is already refused.
        $signupLimiter = new RateLimiter(windowSeconds: 3600, maxAttempts: 2, cap: 100);
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, null, null, $signupLimiter);

        $mgr->register('alice', 'a@example.com', 'longenough-pw', '198.51.100.7');

        $this->expectException(RateLimitException::class);
        $mgr->register('bob', 'b@example.com', 'longenough-pw', '198.51.100.7');
    }

    public function testRefreshRejectsDeletedUser(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        // Token still verifies cryptographically, but the account is gone.
        $repo->method('findById')->willReturn(null);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid or expired refresh token');
        $mgr->refresh($jwt->createRefreshToken('u-gone'));
    }

    public function testRefreshRejectsRevokedJti(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findById')->willReturn(['id' => 'u-r', 'username' => 'erin']);

        $claims = $jwt->validateRefreshToken($token = $jwt->createRefreshToken('u-r'));
        self::assertNotNull($claims);

        $revocations = $this->createMock(RefreshTokenRevocationService::class);
        $revocations->expects(self::once())
            ->method('isRevoked')
            ->with($claims->jti)
            ->willReturn(true);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, null, null, null, true, $revocations);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid or expired refresh token');
        $mgr->refresh($token);
    }

    public function testLogoutWithRefreshTokenRevokesItsJtiAndAuditsSignedSubject(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $claims = $jwt->validateRefreshToken($token = $jwt->createRefreshToken('u-cut'));
        self::assertNotNull($claims);

        $revocations = $this->createMock(RefreshTokenRevocationService::class);
        $revocations->expects(self::once())
            ->method('revoke')
            ->with($claims->jti, 'u-cut', $claims->exp)
            ->willReturn(true);

        // The signed sub wins even though the caller passed an empty userId
        // (the logout route runs unauthenticated — see AuthController).
        $audit->expects(self::once())->method('logLogout')->with('u-cut', 'ip-1');

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, null, null, null, true, $revocations);
        $mgr->logout('', 'ip-1', UserLoggedOut::REASON_EXPLICIT, $token);
    }

    public function testLogoutWithGarbageTokenIsFriendlyNoOp(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $revocations = $this->createMock(RefreshTokenRevocationService::class);
        $revocations->expects(self::never())->method('revoke');
        $audit->expects(self::once())->method('logLogout')->with('u-1', 'session-1');

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, null, null, null, true, $revocations);
        $mgr->logout('u-1', 'session-1', UserLoggedOut::REASON_EXPLICIT, 'not-a-jwt');
    }

    public function testUnknownUserLoginStillPaysOnePasswordVerify(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);
        // The real verifyPassword must NOT run (no user row); the timing
        // equalisation happens against the dummy hash instead.
        $repo->expects(self::never())->method('verifyPassword');
        // B-06 hub twin: the burn lives on the repository now — one public,
        // deterministic-const verification regardless of which entry point
        // hits a no-such-user answer.
        $repo->expects(self::once())
            ->method('burnPasswordVerifyTime')
            ->with('some-password');

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);
        try {
            $mgr->login('ghost', 'some-password', '203.0.113.7');
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            // expected
        }
    }
}
