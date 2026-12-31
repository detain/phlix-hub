<?php

/**
 * Phlix hub test: Auth.
 *
 * hub-identity-030 (S-identity-027) — guarded delete paths clear a VANISHED
 * `auth_signup_guard` holder, on the real database, end to end.
 *
 * The defect: `auth_signup_guard` (migration 047) is the first-admin ELECTION
 * MUTEX — a fresh signup self-elects only when its INSERT IGNORE wins the
 * row AND the read-back names it. Deleting the elected first admin (possible
 * whenever the last-admin floor is satisfied — a second admin exists) removed
 * the users row but LEFT the guard row naming the corpse, and from then on
 * every later signup's INSERT IGNORE loses to a holder that can never commit
 * again: self-election is blocked FOREVER, not merely until an operator
 * notices. The cure rides the delete transaction: the BEGIN → LOCK → guard →
 * REVOKE → WRITE → COMMIT protocol that darkens the credentials now also
 * purges `WHERE user_id = :id` from the guard table — surgical (a non-holder
 * delete sweeps no election), atomic (a rollback restores both rows
 * together), and FK-free by design (the guard is a mutex whose row may
 * legitimately name an id absent from `users` — the upgraded-install
 * ancestor case SignupLoginFlowTest pins; see the src docblock).
 *
 * Legs, all against real InnoDB rows:
 *  1. the acceptance cycle: register the first admin through the REAL signup
 *     path, satisfy the floor, guarded-delete the holder — END STATE: no
 *     guard row anywhere — empty the hub, and a FRESH signup self-elects
 *     again through the same real path (pre-cure the mutant dies here: the
 *     dead holder strands the mutex and the newcomer stays plain forever);
 *  2. the surgical arm: deleting a NON-holder leaves the live holder's guard
 *     row byte-intact, and the next signup still loses to it;
 *  3. the atomicity pin: a forced failure on the users DELETE — the
 *     statement immediately after the guard purge — must leave BOTH the user
 *     row and the guard row; the statement record additionally proves the
 *     purge was ISSUED inside the transaction, before the failing statement
 *     (a purge moved after COMMIT convicts itself: absent from the record at
 *     the throw point).
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 * @package Phlix\Hub\Tests\Integration\Auth
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Tests\Support\GuardPurgeFailureConnection;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * Real-DB pins for the vanished-holder guard purge on the delete paths.
 * See the file docblock for the defect story and the leg map.
 */
#[Group('integration')]
final class SignupGuardDeleteRealDbTest extends RealDatabaseTestCase
{
    private const SECRET = 'integration-test-secret-32-bytes-minimum';

    /**
     * The guard key AuthManager elects on (its FIRST_ADMIN_GUARD_KEY
     * constant is private; this is the same literal FirstAdminElectionRealDbTest
     * names at the SQL layer).
     */
    private const GUARD_KEY = 'first-admin-election';

    private const PASSWORD = 'correct-horse-battery';

    private AuthManager $auth;

    private UserRepository $users;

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

    /**
     * Leg 1 — THE acceptance cycle. alice self-elects through the real
     * signup path; the floor is satisfied (bob promoted via the guarded
     * promote path); the guarded delete removes alice AND her guard row;
     * the hub is emptied (the floor still refuses the sole remaining admin —
     * proof the mutex, not the floor, was the thing this fix releases — and
     * the primitive delete(), the documented bypass surface, carries the
     * same purge); a fresh signup through the real register() path
     * self-elects again. Pre-cure, carol stays a plain user forever: the
     * guard row still names the dead alice and every INSERT IGNORE loses to
     * it.
     */
    public function testGuardedDeleteOfElectedFirstAdminReleasesTheElection(): void
    {
        self::assertSame(0, $this->countRows('auth_signup_guard'), 'precondition: fresh install');

        $this->auth->register('alice', 'alice@example.test', self::PASSWORD);
        $aliceId = $this->userIdOf('alice');
        self::assertSame(1, $this->isAdminOf('alice'), 'the lone registrant self-elects');
        self::assertSame($aliceId, $this->guardHolder(), 'and the guard row names the electee');

        // A second admin — the delete floor the seat names. Without it the
        // guarded delete would REFUSE alice and prove nothing.
        $this->auth->register('bob', 'bob@example.test', self::PASSWORD);
        $bobId = $this->userIdOf('bob');
        self::assertTrue(
            $this->users->setAdminGuardingLastAdmin($bobId, true),
            'promoting bob runs the user:promote guarded path (monotone-safe)',
        );

        // The guarded delete of the elected first admin — the seat's path.
        self::assertTrue($this->users->deleteGuardingLastAdmin($aliceId));
        self::assertNull($this->users->findById($aliceId), 'the holder user row is gone');
        self::assertNull(
            $this->guardHolder(),
            'hub-identity-030: deleting the elected admin must leave NO guard row behind',
        );
        self::assertSame(0, $this->countRows('auth_signup_guard'), 'the mutex table is empty end to end');

        // The floor is untouched by the cure: bob, now the SOLE admin, is
        // still refused — the release below rides the primitive delete(),
        // the surface whose bypass the purge also covers.
        self::assertFalse(
            $this->users->deleteGuardingLastAdmin($bobId),
            'the last-admin floor still refuses the guarded path',
        );
        $this->db->beginTrans();
        $this->users->delete($bobId);
        $this->db->commitTrans();
        self::assertSame(0, $this->countUsers(), 'the hub is empty again');

        // The cycle closes through the REAL signup path: with the vanished
        // holder cleared, a fresh registrant self-elects exactly as on a
        // virgin install.
        $carol = $this->auth->register('carol', 'carol@example.test', self::PASSWORD);
        self::assertIsString($carol['access_token'], 'the newcomer completes signup');
        self::assertSame(
            1,
            $this->isAdminOf('carol'),
            'a fresh signup self-elects again once the vanished holder is cleared',
        );
        self::assertSame(
            $this->userIdOf('carol'),
            $this->guardHolder(),
            'the new crown arrives with a fresh guard row',
        );
    }

    /**
     * Leg 2 — the surgical arm: `WHERE user_id = :id` is load-bearing.
     * Deleting a NON-holder must leave the live holder's guard row
     * byte-intact, and the next signup must still lose to it. A purge that
     * dropped the predicate (bare `DELETE FROM auth_signup_guard`) reddens
     * the holder assertions here, not just an efficiency count.
     */
    public function testDeleteOfNonHolderLeavesTheLiveGuardRowUntouched(): void
    {
        $this->auth->register('alice', 'alice@example.test', self::PASSWORD);
        $aliceId = $this->userIdOf('alice');
        self::assertSame($aliceId, $this->guardHolder(), 'precondition: alice holds the election');

        $this->auth->register('bob', 'bob@example.test', self::PASSWORD);
        $bobId = $this->userIdOf('bob');

        // bob is a plain user — the floor never engages, the guarded path
        // runs the full teardown including the guard leg.
        self::assertTrue($this->users->deleteGuardingLastAdmin($bobId));
        self::assertNull($this->users->findById($bobId), 'bob is gone');
        self::assertSame(
            $aliceId,
            $this->guardHolder(),
            'deleting a non-holder must not sweep another user election',
        );
        self::assertSame(1, $this->countRows('auth_signup_guard'), 'exactly the live holder row survives');

        // And the election is still decided by alice's live row: a newcomer
        // loses cleanly — the mutex was released for the DEAD, not for all.
        $this->auth->register('carol', 'carol@example.test', self::PASSWORD);
        self::assertSame($aliceId, $this->guardHolder(), 'the loser cannot move a live holder');
        self::assertSame(0, $this->isAdminOf('carol'), 'the guard loser stays a plain user');
    }

    /**
     * Leg 3 — the atomicity pin (work-shape (b)): a forced failure on the
     * users DELETE, the statement immediately after the guard purge, must
     * leave BOTH the user row and the guard row. Two convictions:
     *
     *  - END STATE through the harness connection: rollback restored both
     *    rows together — a purge staged outside the transaction (autocommit
     *    or after COMMIT) leaves the guard row unrecoverably gone while the
     *    user survives, which is exactly the half-deleted state this pin
     *    holds shut;
     *  - STATEMENT RECORD on the failure connection: the guard DELETE was
     *    ISSUED before the failing statement. The after-COMMIT mutant is
     *    invisible to the end state (its purge never ran either), so the
     *    record is what convicts it: no purge line exists at the throw
     *    point.
     */
    public function testFailureAfterGuardPurgeRollsBackUserAndGuardTogether(): void
    {
        $this->auth->register('alice', 'alice@example.test', self::PASSWORD);
        $aliceId = $this->userIdOf('alice');
        self::assertSame($aliceId, $this->guardHolder());

        $this->auth->register('bob', 'bob@example.test', self::PASSWORD);
        $bobId = $this->userIdOf('bob');
        self::assertTrue($this->users->setAdminGuardingLastAdmin($bobId, true));

        $proxy = new GuardPurgeFailureConnection(
            (string) getenv('HUB_TEST_DB_HOST'),
            (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            (string) (getenv('HUB_TEST_DB_USER') ?: 'root'),
            (string) (getenv('HUB_TEST_DB_PASSWORD') ?: ''),
            (string) getenv('HUB_TEST_DB_NAME'),
        );
        $proxy->failUsersDelete = true;

        $thrown = null;
        try {
            (new UserRepository($proxy))->deleteGuardingLastAdmin($aliceId);
        } catch (RuntimeException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'the armed users DELETE must throw');
        self::assertStringContainsString('forced post-guard-purge failure', $thrown->getMessage());

        // Placement: the purge was issued BEFORE the failing statement —
        // inside the transaction. (The record also pins it after BEGIN/LOCK,
        // but the ordering that matters for the mutant is purge < delete.)
        $purgeAt = null;
        $deleteAt = null;
        foreach ($proxy->statements as $index => $sql) {
            if ($sql === GuardPurgeFailureConnection::SQL_GUARD_PURGE && $purgeAt === null) {
                $purgeAt = $index;
            }
            if ($sql === GuardPurgeFailureConnection::SQL_USERS_DELETE && $deleteAt === null) {
                $deleteAt = $index;
            }
        }
        self::assertNotNull(
            $purgeAt,
            'the guard DELETE must be ISSUED before the transaction dies — an after-COMMIT purge never ran',
        );
        self::assertNotNull($deleteAt, 'the armed statement must have been reached');
        self::assertLessThan($deleteAt, $purgeAt, 'the guard purge must run before the parent DELETE');

        // Atomicity: both rows survived together, or neither path is atomic.
        $alice = $this->users->findById($aliceId);
        self::assertNotNull($alice, 'the user row must survive the rolled-back teardown');
        self::assertSame(
            $aliceId,
            $this->guardHolder(),
            'the guard row must survive with it — never a purged holder on a surviving user',
        );
        self::assertSame(1, $this->countRows('auth_signup_guard'), 'and nothing else moved');
    }

    // ------------------------------------------------------------------
    // Helpers (same shapes FirstAdminElectionRealDbTest pins)
    // ------------------------------------------------------------------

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
