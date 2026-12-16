<?php

/**
 * Phlix hub test: Auth.
 *
 * S-hub-identity-14 (findings hub-identity-012 + hub-identity-013) — the
 * first-admin election decided on the REAL database, and actually raced.
 *
 * The unit venue (AuthManagerTest) pins the countUsers() matrix under the
 * `db === null` FALLBACK arm, and SignupLoginFlowTest covers the
 * pre-seeded-guard LOSER arm at the SQL layer. What nothing pinned before
 * this file is the hinge itself: the `countUsers() <= 1` comparison INSIDE
 * electFirstAdminAtomically — the post-insert denominator that decides
 * whether a fresh install crowns its lone registrant and an upgraded
 * install refuses its first newcomer. A regression there (the historical
 * pre-insert `=== 0` shape, or an off-by-one widening to `<= 2`) would ship
 * green everywhere else, so each neighbour of the boundary is convicted
 * here against real InnoDB rows.
 *
 * And the crown's whole safety story — "the duplicate-key check serialises
 * rival inserters until the winner commits" (migrations/047) — was
 * simulated, never exercised. The last test drives it live: one connection
 * holds the guard row's INSERT uncommitted, the rival's production
 * register() path blocks on the duplicate-key check and dies on a
 * one-second innodb_lock_wait_timeout (the estate's sync-probe idiom,
 * ServerClaimCapLockRealDbTest / TokenSessionFamilyMigration055RealDbTest),
 * is never crowned, and after the holder commits loses cleanly as a plain
 * registration.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 * @package Phlix\Hub\Tests\Integration\Auth
 *
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use PDOException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Real-DB pins for the first-admin election arms and the live two-connection
 * guard race. See the file docblock for the coverage map.
 */
#[Group('integration')]
final class FirstAdminElectionRealDbTest extends RealDatabaseTestCase
{
    private const SECRET = 'integration-test-secret-32-bytes-minimum';

    /**
     * The guard key AuthManager elects on (its FIRST_ADMIN_GUARD_KEY
     * constant is private; this is the same literal SignupLoginFlowTest
     * names at the SQL layer).
     */
    private const GUARD_KEY = 'first-admin-election';

    private const PASSWORD = 'correct-horse-battery';

    private AuthManager $auth;

    private UserRepository $users;

    /** The rival connection holding the guard row uncommitted; unwound in tearDown. */
    private ?Connection $holder = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $loggerConfig = [
            'handlers' => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            'processors' => [],
        ];
        $logger = new StructuredLogger('test', $loggerConfig);
        $auditLogger = new StructuredLogger('test-audit', $loggerConfig);

        $this->users = new UserRepository($this->db);
        $this->auth = new AuthManager(
            $this->users,
            new JwtHandler(self::SECRET),
            new AuditLogger($auditLogger),
            $logger,
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
            null,
            $this->db,
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        // A red mid-race must not strand the holder's open transaction — the
        // harness's DELETE-FROM reset would hang on the guard row's locks.
        if ($this->holder !== null) {
            try {
                $this->holder->rollBackTrans();
            } catch (Throwable) {
                // Already committed or the connection died: nothing to unwind.
            }
            $this->holder = null;
        }

        parent::tearDown();
    }

    public function testFreshInstallLoneRegistrantIsCrownedThroughTheDbPath(): void
    {
        // The positive side of the `<= 1` comparison — and the mutation
        // catcher: reverting to the historical pre-insert `=== 0` denominator
        // could never crown anybody, because create() has already written the
        // registrant's row. That regression reddens HERE, not anywhere else
        // on the DB path.
        self::assertSame(0, $this->countRows('users'));
        self::assertNull($this->guardHolder(), 'precondition: the guard table is empty on a fresh install');

        $result = $this->auth->register('solo', 'solo@example.test', self::PASSWORD);
        self::assertIsString($result['access_token'], 'the lone registrant completes signup');

        self::assertSame(
            1,
            $this->isAdminOf('solo'),
            'the post-insert denominator counts itself (1 <= 1) and crowns the bootstrap admin',
        );
        self::assertSame(
            $this->userIdOf('solo'),
            $this->guardHolder(),
            'the crown arrives with the guard row naming its holder',
        );
    }

    public function testCrownIsRefusedWhenExactlyOneOtherUserExists(): void
    {
        // The boundary neighbour that kills an off-by-one widening of the
        // comparison: one prior non-admin plus the registrant is TWO, and
        // `<= 1` must refuse. A `<= 2` mutation would crown this newcomer and
        // upgrade-install attackers would get an admin account for free.
        $this->seedNonAdminUser('precursor');
        self::assertSame(
            0,
            $this->countRows('auth_signup_guard'),
            'precondition: upgraded installs lack the guard row',
        );

        $result = $this->auth->register('eve', 'eve@example.test', self::PASSWORD);
        self::assertIsString($result['access_token']);

        self::assertSame(
            $this->userIdOf('eve'),
            $this->guardHolder(),
            'eve WON the guard — the empty guard row is taken by the first INSERT IGNORE',
        );
        self::assertSame(
            0,
            $this->isAdminOf('eve'),
            'arm (c) on the DB path: guard won, but countUsers() = 2 > 1 refuses the crown',
        );
    }

    public function testUpgradedInstallRegistrantWinsGuardButIsNotCrowned(): void
    {
        // The identity-012 scenario as filed: seed 2 non-admin users, empty
        // guard table → the registrant wins the guard AND is not admin; the
        // second registration is the plain loser arm (guard already held).
        $this->seedNonAdminUser('precursor-one');
        $this->seedNonAdminUser('precursor-two');

        $result = $this->auth->register('grace', 'grace@example.test', self::PASSWORD);
        self::assertIsString($result['access_token']);
        $graceId = $this->userIdOf('grace');

        self::assertSame($graceId, $this->guardHolder(), 'the first INSERT IGNORE wins the empty guard');
        self::assertSame(
            0,
            $this->isAdminOf('grace'),
            'arm (c) with 2 prior users: guard won, denominator 3 > 1 refuses the crown',
        );

        // Second registration: the plain loser arm — the guard is held, the
        // INSERT IGNORE is silently dropped, the crown is unreachable.
        $second = $this->auth->register('frank', 'frank@example.test', self::PASSWORD);
        self::assertIsString($second['access_token'], 'the loser still registers normally');
        self::assertSame($graceId, $this->guardHolder(), 'the second registration cannot move the guard');
        self::assertSame(0, $this->isAdminOf('frank'), 'the guard loser is a plain user');
        self::assertSame(4, $this->countUsers(), 'both registrations persisted their rows');
    }

    public function testRivalBlocksOnUncommittedGuardHolderAndIsNeverCrowned(): void
    {
        // identity-013: the serialisation migration 047 promises —
        // "the duplicate-key check serialises rival inserters until the
        // winner commits" — driven LIVE. Holder A keeps the guard row's
        // INSERT uncommitted; rival B goes through production register() and
        // must BLOCK (1205 on the one-second probe timeout), never be
        // crowned, and after A commits fall through to a plain registration.
        $ancestorId = Ids::uuidV4();

        $this->holder = $this->secondConnection();
        $this->holder->beginTrans();
        $this->holder->query(
            'INSERT INTO auth_signup_guard (guard_key, user_id) VALUES (:guard_key, :user_id)',
            ['guard_key' => self::GUARD_KEY, 'user_id' => $ancestorId],
        );

        // Sync probe on B's own session: the rival must NOT wait A out.
        $this->db->query('SET SESSION innodb_lock_wait_timeout = 1');

        $blocked = false;
        try {
            $this->auth->register('rival', 'rival@example.test', self::PASSWORD);
        } catch (Throwable $e) {
            // The lock-wait surface is a PDOException (the vendored MySQL
            // connection sets PDO::ERRMODE_EXCEPTION internally even though
            // it does not extend PDO) — assert the type AND the reason so a
            // different failure mode can never satisfy this leg (same
            // conviction shape as ServerClaimCapLockRealDbTest).
            $blocked = $e instanceof PDOException
                && (str_contains($e->getMessage(), 'Lock wait timeout')
                    || str_contains($e->getMessage(), '1205'));
        }
        self::assertTrue(
            $blocked,
            "rival's INSERT IGNORE must block on the uncommitted guard row and surface 1205",
        );

        // B is never crowned: register()'s catch rolled the whole transaction
        // back, so even the rival's users row is gone.
        self::assertSame(0, $this->countRows('users'), 'the blocked rival persisted no user row (txn rolled back)');
        self::assertNull($this->guardHolder(), 'an uncommitted holder is not an election result — B sees no guard row');

        // A commits. The settled guard names the ancestor and nobody else.
        $this->holder->commitTrans();
        self::assertSame($ancestorId, $this->guardHolder(), 'the committed holder owns the election');

        // B retries against the committed truth: the INSERT IGNORE is now a
        // silent no-op, the read-back loses, and the rival lands as a plain
        // user — which is the fail-safe shape the design documents.
        $retry = $this->auth->register('rival_two', 'rival2@example.test', self::PASSWORD);
        self::assertIsString($retry['access_token'], 'the rival still registers normally');
        self::assertSame(0, $this->isAdminOf('rival_two'), 'the post-commit loser is never crowned');
        self::assertSame($ancestorId, $this->guardHolder(), 'the loser left the committed guard row untouched');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * A SECOND real connection to the same schema with a one-second InnoDB
     * lock-wait: the rival in the election race above. Deliberate mirror of
     * the harness's own connection parameters (055's twin idiom).
     */
    private function secondConnection(): Connection
    {
        $db = new Connection(
            (string) getenv('HUB_TEST_DB_HOST'),
            (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            (string) (getenv('HUB_TEST_DB_USER') ?: 'root'),
            (string) (getenv('HUB_TEST_DB_PASSWORD') ?: ''),
            (string) getenv('HUB_TEST_DB_NAME'),
        );
        $db->query('SET SESSION innodb_lock_wait_timeout = 1');

        return $db;
    }

    /** A committed non-admin user, written the way an upgraded install already has them. */
    private function seedNonAdminUser(string $username): string
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin) '
            . 'VALUES (:id, :u, :e, :p, :d, 0)',
            [
                'id' => $id,
                'u' => $username,
                'e' => $username . '@example.test',
                'p' => password_hash('Str0ng-Passw0rd!', PASSWORD_ARGON2ID),
                'd' => $username,
            ],
        );

        return $id;
    }

    private function countUsers(): int
    {
        return $this->users->countUsers();
    }

    private function countRows(string $table): int
    {
        $rows = Narrow::rows($this->db->query("SELECT COUNT(*) AS c FROM {$table}"));

        return Narrow::castInt($rows[0]['c']);
    }

    private function userIdOf(string $username): string
    {
        $row = $this->users->findByUsername($username);
        self::assertNotNull($row, "user {$username} must exist");

        return Narrow::castString($row['id']);
    }

    private function isAdminOf(string $username): int
    {
        $row = $this->users->findByUsername($username);
        self::assertNotNull($row, "user {$username} must exist");

        return Narrow::castInt($row['is_admin']);
    }

    private function guardHolder(): ?string
    {
        $rows = Narrow::rows($this->db->query(
            'SELECT user_id FROM auth_signup_guard WHERE guard_key = :k',
            ['k' => self::GUARD_KEY],
        ));
        if ($rows === []) {
            return null;
        }

        return Narrow::castString($rows[0]['user_id']);
    }
}
