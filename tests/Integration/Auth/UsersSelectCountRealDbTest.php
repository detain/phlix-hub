<?php

/**
 * Phlix hub test: Auth.
 *
 * S-hub-identity-028 (phlix-hub__identity::S-identity-025) at the real-DB
 * layer: login and refresh each cost EXACTLY ONE SELECT against `users`,
 * counted out of a live statement log over the real schema.
 *
 * The Unit twin ({@see \Phlix\Hub\Tests\Unit\Auth\UsersSelectCountUnitTest})
 * proves the law where no database exists; this file proves it where the
 * reads are real, so a statement that only the driver can shape (or a read
 * that hides behind a mock's blanket answer) cannot slip through. The count
 * is taken from recorded SQL text, never from a call list — a cure that
 * merely reorders the lookups still shows two users reads here (S-identity-002).
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set, like every case in this
 * corpus; `scripts/assert-integration-tests-ran.php` reds the build on that
 * skip, so a green CI run means these legs actually executed.
 *
 * @package Phlix\Hub\Tests\Integration\Auth
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use Phlix\Hub\Tests\Support\UsersSelectCountConnection;
use PHPUnit\Framework\Attributes\Group;

/**
 * @copyright Copyright (c) 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
#[Group('integration')]
final class UsersSelectCountRealDbTest extends RealDatabaseTestCase
{
    private const SECRET = 'integration-test-secret-32-bytes-minimum';

    /**
     * Pinned far ahead so the dated legacy-retirement gate never fires: this
     * suite counts reads, it does not adjudicate the cutoff.
     */
    private const FUTURE_LEGACY_CUTOFF = PHP_INT_MAX;

    private UsersSelectCountConnection $recording;
    private AuthManager $auth;
    private JwtHandler $jwt;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // A SECOND connection to the same schema, dedicated to recording. The
        // harness's own handle keeps serving its schema bookkeeping untouched,
        // so nothing here can perturb the isolation contract of the parent.
        $this->recording = new UsersSelectCountConnection(
            (string) getenv('HUB_TEST_DB_HOST'),
            (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            (string) (getenv('HUB_TEST_DB_USER') ?: 'root'),
            (string) (getenv('HUB_TEST_DB_PASSWORD') ?: ''),
            (string) getenv('HUB_TEST_DB_NAME'),
        );

        $loggerConfig = [
            'handlers' => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            'processors' => [],
        ];

        $this->jwt = new JwtHandler(self::SECRET);
        $this->auth = new AuthManager(
            new UserRepository($this->recording),
            $this->jwt,
            new AuditLogger(new StructuredLogger('test-audit', $loggerConfig)),
            new StructuredLogger('test', $loggerConfig),
            new RateLimiter(windowSeconds: 900, maxAttempts: 50, cap: 1000),
            null,
            $this->recording,
            legacyRefreshCutoff: self::FUTURE_LEGACY_CUTOFF,
        );
    }

    public function testLoginCostsExactlyOneUsersSelectAgainstTheRealSchema(): void
    {
        $this->auth->register('alice', 'a@example.com', 'correct-horse-battery');
        $this->recording->resetRecorded();

        $result = $this->auth->login('alice', 'correct-horse-battery', '1.2.3.4');

        self::assertSame(
            1,
            count($this->recording->usersSelects()),
            'a login must read the users row exactly once; statements: '
            . implode(' || ', $this->recording->statements),
        );
        self::assertSame(
            [],
            $this->recording->idKeyedUsersSelects(),
            'the row the username lookup already holds must not be re-fetched by id',
        );
        self::assertStringStartsWith('ey', (string) $result['access_token']);
        $user = $result['user'];
        self::assertIsArray($user);
        self::assertSame('alice', $user['username'] ?? null);
        self::assertArrayNotHasKey('password_hash', $user);
    }

    public function testLoginByEmailCostsNoIdKeyedRereadAgainstTheRealSchema(): void
    {
        $this->auth->register('bob', 'b@example.com', 'correct-horse-battery');
        $this->recording->resetRecorded();

        $this->auth->login('b@example.com', 'correct-horse-battery', '1.2.3.4');

        // The identifier probe legitimately runs both unique keys (username
        // miss, then email hit); what the cure removes is every read of the
        // row the request already holds.
        self::assertSame(
            [],
            $this->recording->idKeyedUsersSelects(),
            'no id-keyed users read may follow the email lookup: '
            . implode(' || ', $this->recording->statements),
        );
        self::assertSame(2, count($this->recording->usersSelects()));
    }

    public function testRefreshCostsExactlyOneUsersSelectAgainstTheRealSchema(): void
    {
        $minted = $this->auth->register('carol', 'c@example.com', 'correct-horse-battery');
        $this->recording->resetRecorded();

        $rotated = $this->auth->refresh((string) $minted['refresh_token']);

        self::assertSame(
            1,
            count($this->recording->usersSelects()),
            'a refresh must read the users row exactly once; statements: '
            . implode(' || ', $this->recording->statements),
        );
        self::assertStringStartsWith('ey', (string) $rotated['access_token']);
    }

    public function testFailedLoginCostsOneUsersSelectAndNoTouch(): void
    {
        $this->auth->register('dave', 'd@example.com', 'correct-horse-battery');
        $this->recording->resetRecorded();

        try {
            $this->auth->login('dave', 'wrong-password', '1.2.3.4');
            self::fail('a bad password must be refused');
        } catch (InvalidArgumentException) {
            // expected
        }

        self::assertSame(1, count($this->recording->usersSelects()));
        self::assertSame(
            [],
            $this->recording->idKeyedUsersSelects(),
            'the failure arm never held a second read either',
        );
        self::assertSame(
            [],
            $this->writes(),
            'a wrong guess must not write — the last-activity touch is success-only',
        );
    }

    /**
     * Every UPDATE/DELETE the recorder saw against `users`, for the
     * no-write-on-failure arm.
     *
     * @return list<string>
     */
    private function writes(): array
    {
        $out = [];
        foreach ($this->recording->statements as $sql) {
            if (preg_match('/^(UPDATE|DELETE)\b.*\busers\b/i', $sql) === 1) {
                $out[] = $sql;
            }
        }

        return $out;
    }
}
