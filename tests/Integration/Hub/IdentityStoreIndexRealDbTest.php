<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Common\Database\MigrationRunner;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/**
 * hub-identity-012 / hub-identity-013 against a real InnoDB: migration 073's
 * composite `(status, revoked_at)` index on `auth_token_sessions`, migration
 * 074's `(is_admin)` key on `users`, both arms of their replay guards, and the
 * lock-radius claim 074 exists to deliver.
 *
 *  - the full chain leaves exactly ONE index per table with the new column
 *    shape, next to (not instead of) the per-user composites and the 001
 *    unique keys;
 *  - the sweep scan 073 exists to serve (`pruneRevokedSessions()`,
 *    `status = 'revoked' AND revoked_at < NOW() - INTERVAL ...`) and the
 *    locking read 074 exists to serve (`lockedAdminIds()`,
 *    `WHERE is_admin = 1 FOR UPDATE`) each list their new index in EXPLAIN's
 *    `possible_keys`: the structural fact the defects were missing;
 *  - PRESENT arm: re-running both files through the real runner over schemas
 *    that already carry the indexes is a no-op (no duplicate key, no error);
 *  - MISSING arm: with each index gone, re-running its file recreates it;
 *  - the contrast that makes 074 real: with the key, a signup INSERT proceeds
 *    while another connection holds `WHERE is_admin = 1 FOR UPDATE`; with the
 *    key dropped, the SAME INSERT blocks behind the table-wide locking scan
 *    (1205 under the probe timeout). A probe that passed both ways would prove
 *    nothing, so both arms land.
 *
 * Deliberately NOT asserted in-suite: the optimizer's chosen `key` — at test
 * row counts a full scan of a near-empty table is a legitimate choice and
 * says nothing about the index's production value (ServerClaimsDedupeIndex
 * RealDbTest precedent); the key=EXPLAIN legs are captured against a seeded
 * database in the step's proof record.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 */
#[Group('integration')]
final class IdentityStoreIndexRealDbTest extends RealDatabaseTestCase
{
    private const SWEEP_MIGRATION = '073_identity_index_sweep.sql';
    private const ADMIN_MIGRATION = '074_users_is_admin_index.sql';
    private const SWEEP_INDEX = 'idx_ats_status_revoked';
    private const ADMIN_INDEX = 'idx_users_is_admin';

    /** Signup id that sorts before every seeded row (see the probe tests). */
    private const SIGNUP_ID = '00000000-0000-4000-8000-000000000000';

    private ?PDO $holder = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->holder !== null) {
            if ($this->holder->inTransaction()) {
                $this->holder->rollBack();
            }
            $this->holder = null;
        }

        parent::tearDown();
    }

    public function testTheChainLeavesBothIndexesWithTheirShapes(): void
    {
        self::assertSame([self::SWEEP_INDEX], $this->shapeIndexes('auth_token_sessions', 'revoked_at,status'));
        self::assertSame([self::ADMIN_INDEX], $this->shapeIndexes('users', 'is_admin'));

        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME IN ('" . self::SWEEP_INDEX . "',"
                . " '" . self::ADMIN_INDEX . "')"
                . ' ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        );
        $shape = array_map(
            static fn (array $r): string => sprintf(
                '%s:%s:%s:%s',
                (string) $r['INDEX_NAME'],
                (string) $r['SEQ_IN_INDEX'],
                (string) $r['COLUMN_NAME'],
                (string) $r['NON_UNIQUE'],
            ),
            $rows,
        );
        self::assertSame(
            [
                self::SWEEP_INDEX . ':1:status:1',
                self::SWEEP_INDEX . ':2:revoked_at:1',
                self::ADMIN_INDEX . ':1:is_admin:1',
            ],
            $shape,
        );
    }

    public function testTheRevokedSweepScanCanUseTheComposite(): void
    {
        // TokenSessionRepository::pruneRevokedSessions() phase 1 verbatim
        // (KeySweeper selectBatchIds), literal interval instead of the
        // constant's concatenation; possible_keys is a structural fact
        // independent of the value.
        $select = 'SELECT id FROM auth_token_sessions'
            . " WHERE status = 'revoked' AND revoked_at < NOW() - INTERVAL 7776000 SECOND"
            . ' ORDER BY id LIMIT 1000';

        // row(), not query(): the pooled driver's query() only fetches for
        // SELECT/SHOW and would return null for EXPLAIN.
        /** @var array<string, mixed>|false|null $plan */
        $plan = $this->db->row('EXPLAIN ' . $select);
        self::assertIsArray($plan);
        $keys = $plan['possible_keys'] ?? '';
        $possible = explode(',', is_string($keys) ? $keys : '');
        self::assertContains(self::SWEEP_INDEX, $possible, 'possible_keys for: ' . $select);
    }

    public function testTheAdminLockScanCanUseTheKey(): void
    {
        // UserRepository::lockedAdminIds() verbatim.
        $select = 'SELECT id FROM users WHERE is_admin = 1 FOR UPDATE';

        /** @var array<string, mixed>|false|null $plan */
        $plan = $this->db->row('EXPLAIN ' . $select);
        self::assertIsArray($plan);
        $keys = $plan['possible_keys'] ?? '';
        $possible = explode(',', is_string($keys) ? $keys : '');
        self::assertContains(self::ADMIN_INDEX, $possible, 'possible_keys for: ' . $select);
    }

    public function testReplayOverPresentIndexesIsANoOp(): void
    {
        $this->forgetLedgerRow(self::SWEEP_MIGRATION);
        $this->forgetLedgerRow(self::ADMIN_MIGRATION);

        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

        self::assertSame([self::SWEEP_MIGRATION, self::ADMIN_MIGRATION], $executed);
        self::assertSame([self::SWEEP_INDEX], $this->shapeIndexes('auth_token_sessions', 'revoked_at,status'));
        self::assertSame([self::ADMIN_INDEX], $this->shapeIndexes('users', 'is_admin'));
    }

    public function testReplayOverMissingIndexesRecreatesThem(): void
    {
        $this->db->query('ALTER TABLE auth_token_sessions DROP INDEX ' . self::SWEEP_INDEX);
        $this->db->query('ALTER TABLE users DROP INDEX ' . self::ADMIN_INDEX);
        try {
            self::assertSame([], $this->shapeIndexes('auth_token_sessions', 'revoked_at,status'));
            self::assertSame([], $this->shapeIndexes('users', 'is_admin'));
            $this->forgetLedgerRow(self::SWEEP_MIGRATION);
            $this->forgetLedgerRow(self::ADMIN_MIGRATION);

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::SWEEP_MIGRATION, self::ADMIN_MIGRATION], $executed);
            self::assertSame([self::SWEEP_INDEX], $this->shapeIndexes('auth_token_sessions', 'revoked_at,status'));
            self::assertSame([self::ADMIN_INDEX], $this->shapeIndexes('users', 'is_admin'));
        } finally {
            // The harness fingerprint hashes columns, not indexes, so lost
            // indexes would NOT trigger a rebuild for the next test — restore.
            if ($this->shapeIndexes('auth_token_sessions', 'revoked_at,status') === []) {
                $this->db->query(
                    'ALTER TABLE auth_token_sessions ADD INDEX ' . self::SWEEP_INDEX . ' (status, revoked_at)',
                );
            }
            if ($this->shapeIndexes('users', 'is_admin') === []) {
                $this->db->query('ALTER TABLE users ADD INDEX ' . self::ADMIN_INDEX . ' (is_admin)');
            }
        }
    }

    public function testSignupProceedsWhileAdminLockIsHeldUnderTheIndex(): void
    {
        $this->seedAdminAndCrowd();

        // Leg A: the guard's locking read, open — under 074 this is a
        // key-range scan of the is_admin = 1 region, not a table walk.
        $this->holdAdminLock();

        // Leg B: an unrelated signup INSERT (is_admin = 0) on a second
        // connection. A 1-second probe timeout: the INSERT must COMPLETE,
        // not wait — proceeding is the whole claim.
        $this->db->query('SET SESSION innodb_lock_wait_timeout = 1');
        $this->insertSignup();

        self::assertSame(1, $this->signupVisible(), 'the signup landed while the admin lock was held');

        $this->holder?->commit();
        self::assertSame(2, $this->adminCount(), 'the locked admin set is unchanged by the probe');
    }

    public function testSignupBlocksBehindTheTableWideScanWithoutTheIndex(): void
    {
        // The CONTRAST arm — what 074 replaced. Same seed, same lock holder,
        // same probe timeout; the only difference is the missing key, so the
        // locking read next-key-locks every row and the supremum. If this
        // leg completed, the proceed-arm above would prove nothing.
        $this->seedAdminAndCrowd();

        $this->db->query('ALTER TABLE users DROP INDEX ' . self::ADMIN_INDEX);
        try {
            $this->holdAdminLock();

            $this->db->query('SET SESSION innodb_lock_wait_timeout = 1');
            $threw = false;
            $caught = null;
            try {
                $this->insertSignup();
            } catch (Throwable $e) {
                $caught = get_class($e) . ': ' . $e->getMessage();
                $threw = $e instanceof PDOException
                    && (str_contains($e->getMessage(), 'Lock wait timeout')
                        || str_contains($e->getMessage(), '1205'));
            }
            self::assertTrue(
                $threw,
                'without idx_users_is_admin the FOR UPDATE scan must block the signup; caught: '
                . (string) $caught,
            );
            self::assertSame(0, $this->signupVisible(), 'the blocked signup persisted nothing');
        } finally {
            $this->holder?->rollBack();
            $this->holder = null;
            $this->db->query('ALTER TABLE users ADD INDEX ' . self::ADMIN_INDEX . ' (is_admin)');
        }
    }

    /**
     * Two admins plus a crowd of non-admins whose ids all sort AFTER the
     * signup id: the locking read's next-key lock covers the gap below the
     * first is_admin = 1 entry, and the signup must land outside it — in the
     * is_admin = 0 region ahead of every seeded key — exactly like a real
     * registration arriving while an admin demote is open.
     */
    private function seedAdminAndCrowd(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $id = sprintf('f0000000-0000-4000-8000-%012d', $i);
            $this->insertUser($id, 0, 'crowd-' . $i);
        }
        $this->insertUser('f1000000-0000-4000-8000-000000000001', 1, 'admin-one');
        $this->insertUser('f2000000-0000-4000-8000-000000000002', 1, 'admin-two');
    }

    /** Open a transaction holding the guard's own locking read, verbatim. */
    private function holdAdminLock(): void
    {
        $this->holder = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) getenv('HUB_TEST_DB_HOST'),
                (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
                (string) getenv('HUB_TEST_DB_NAME'),
            ),
            (string) (getenv('HUB_TEST_DB_USER') ?: 'root'),
            (string) (getenv('HUB_TEST_DB_PASSWORD') ?: ''),
        );
        $this->holder->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->holder->beginTransaction();
        $lock = $this->holder->prepare('SELECT id FROM users WHERE is_admin = 1 FOR UPDATE');
        $lock->execute();
        $locked = $lock->fetchAll(PDO::FETCH_ASSOC);
        $lock->closeCursor();
        self::assertCount(2, $locked, 'the holder must actually lock the admin pair');
    }

    /** Signup-shaped row: the columns AuthManager registration writes, is_admin at its default 0. */
    private function insertSignup(): void
    {
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash) VALUES (:id, :u, :e, :p)',
            [
                'id' => self::SIGNUP_ID,
                'u' => 'signup-probe',
                'e' => 'signup-probe@example.com',
                'p' => password_hash('irrelevant', PASSWORD_BCRYPT),
            ],
        );
    }

    private function insertUser(string $id, int $isAdmin, string $marker): void
    {
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, is_admin) VALUES (:id, :u, :e, :p, :a)',
            [
                'id' => $id,
                'u' => $marker,
                'e' => $marker . '@example.com',
                'p' => 'x',
                'a' => $isAdmin,
            ],
        );
    }

    private function signupVisible(): int
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT COUNT(*) AS cnt FROM users WHERE id = :id',
            ['id' => self::SIGNUP_ID],
        );
        /** @var mixed $count */
        $count = $rows[0]['cnt'] ?? null;

        return is_numeric($count) ? (int) $count : 0;
    }

    private function adminCount(): int
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query('SELECT COUNT(*) AS cnt FROM users WHERE is_admin = 1');
        /** @var mixed $count */
        $count = $rows[0]['cnt'] ?? null;

        return is_numeric($count) ? (int) $count : 0;
    }

    private function forgetLedgerRow(string $filename): void
    {
        $this->db->query(
            'DELETE FROM `' . MigrationRunner::TRACKING_TABLE . '` WHERE filename = :f',
            ['f' => $filename],
        );
    }

    /**
     * Index names on the table whose column set is exactly the shape the
     * migration's guard probes — the same concatenation the runner reads.
     *
     * @return list<string>
     */
    private function shapeIndexes(string $table, string $shape): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table"
                . ' GROUP BY INDEX_NAME'
                . " HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = :shape"
                . ' ORDER BY INDEX_NAME',
            ['table' => $table, 'shape' => $shape],
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['INDEX_NAME'], $rows));
    }
}
