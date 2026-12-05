<?php

/**
 * Migration 067 (requests arr-dedup) against a real MySQL database.
 *
 * Finding phlix-hub-edge-018: approving a request that dies mid-flight left
 * no trace of the add the backend may already have accepted, so re-approving
 * re-issued it. Migration 067 gives the requests table the memory that makes
 * approval idempotent: an arr_item_id column (the accepted add's id, the dedup
 * key) and 'unknown' in the status enum (the banked transport-uncertain state
 * that must NOT be silently reverted to pending).
 *
 * This test pins the real-DB shape and its replay-safety two-sided: the
 * fresh-apply leg runs through the base-class chain (all 067 migrations), the
 * replay leg re-executes the raw 067 statements twice against the already
 * migrated schema — every guarded arm must degrade to its no-op and rows must
 * survive untouched.
 *
 * Phlix hub test: Requests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Requests;

use Phlix\Hub\Common\Database\MigrationRunner;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

use function file_get_contents;
use function password_hash;
use function preg_split;
use function trim;

#[Group('integration')]
final class RequestsArrDedupMigration067RealDbTest extends RealDatabaseTestCase
{
    /**
     * The chain apply (fresh-database leg) must leave the exact widened
     * shape: the enum carrying 'unknown' and the nullable item id.
     */
    public function testTheArrDedupColumnsArriveWithTheMigrationChain(): void
    {
        /** @var mixed $columns */
        $columns = $this->db->query(
            "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'requests'
                AND COLUMN_NAME IN (:status_column, :item_column)
              ORDER BY ORDINAL_POSITION",
            ['status_column' => 'status', 'item_column' => 'arr_item_id']
        );

        $shape = [];
        foreach (Narrow::rows($columns) as $row) {
            /** @var array<array-key, mixed> $row */
            $shape[] = Narrow::castString($row['COLUMN_NAME']) . ':'
                . Narrow::castString($row['COLUMN_TYPE']) . ':'
                . Narrow::castString($row['IS_NULLABLE']);
        }

        self::assertSame(
            [
                // 'status' predates 067 (created in 011), 'arr_item_id' was appended.
                "status:enum('pending','approved','available','rejected','unknown'):NO",
                'arr_item_id:int unsigned:YES',
            ],
            $shape,
            'migration 067 must widen the enum in place and bank the add id as a nullable column.'
        );
    }

    /**
     * The fresh-apply leg is proven by the chain: the runner finds 067 already
     * recorded and executes nothing.
     */
    public function testTheRunnerSkipsAlreadyRecordedMigrationsOnReplay(): void
    {
        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

        self::assertSame([], $executed);
    }

    /**
     * Re-applying the raw statements on an already migrated database is a
     * no-op — twice over, so a runner that forgets its ledger cannot corrupt
     * the schema — and existing rows survive untouched.
     */
    public function testTheRawStatementsReExecuteIdempotentlyWithoutLosingRows(): void
    {
        $user = $this->seedUser('e16replay');
        $this->seedRequest($user, 'req-e16-replay', 'approved');

        $sql = (string) file_get_contents(self::migrationsDirectory() . '/067_requests_arr_dedup.sql');
        $statements = preg_split('/;\s*\n/', $sql) ?: [];

        for ($pass = 1; $pass <= 2; $pass++) {
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if ($statement === '') {
                    continue;
                }

                self::assertNotFalse(
                    $this->db->query($statement),
                    'raw re-execute pass ' . $pass . ' must not throw: ' . $statement
                );
            }
        }

        self::assertSame(1, $this->countRows('requests'));

        $row = $this->requestRow('req-e16-replay');
        self::assertSame('approved', $row['status']);
        self::assertNull($row['arr_item_id'], 'replay must not disturb existing rows.');
    }

    /**
     * The enum genuinely carries the new state and the column genuinely holds
     * ids: a real row can be banked 'unknown' with an item id, and the legacy
     * states remain writable (the widen added, it did not replace).
     */
    public function testTheUnknownStateAndItemIdRoundTripThroughTheRealEnum(): void
    {
        $user = $this->seedUser('e16bank');
        $this->seedRequest($user, 'req-e16-bank', 'pending');

        $this->db->query(
            'UPDATE requests SET status = :status, arr_item_id = :item_id WHERE id = :id',
            ['status' => 'unknown', 'item_id' => 42, 'id' => 'req-e16-bank']
        );

        $row = $this->requestRow('req-e16-bank');
        self::assertSame('unknown', $row['status'], 'the banked transport-uncertain state must persist.');
        self::assertSame(42, Narrow::castInt($row['arr_item_id']), 'the dedup key must persist.');

        $this->db->query(
            'UPDATE requests SET status = :status WHERE id = :id',
            ['status' => 'approved', 'id' => 'req-e16-bank']
        );

        $row = $this->requestRow('req-e16-bank');
        self::assertSame('approved', $row['status'], 'legacy states stay writable after the widen.');
    }

    private function seedUser(string $username): string
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin)
             VALUES (:id, :username, :email, :password_hash, :display_name, 0)',
            [
                'id' => $id,
                'username' => $username,
                'email' => $username . '@example.test',
                'password_hash' => password_hash('Str0ng-Passw0rd!', PASSWORD_ARGON2ID),
                'display_name' => $username,
            ]
        );

        return $id;
    }

    /**
     * A minimal requests row (the NOT NULL columns only); the nullable legacy
     * columns default NULL exactly as migration 011 defined them.
     */
    private function seedRequest(string $userId, string $requestId, string $status): void
    {
        $this->db->query(
            "INSERT INTO requests (id, user_id, type, tmdb_id, title, status)
             VALUES (:id, :user_id, 'movie', 7, 'Edge16 Title', :status)",
            ['id' => $requestId, 'user_id' => $userId, 'status' => $status]
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function requestRow(string $requestId): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, status, arr_item_id FROM requests WHERE id = :id',
            ['id' => $requestId]
        );

        $rows = Narrow::rows($rows);

        self::assertArrayHasKey(0, $rows, 'the seeded request row must exist: ' . $requestId);

        return $rows[0];
    }

    private function countRows(string $table): int
    {
        $table = match ($table) {
            'users', 'requests' => $table,
            default => throw new \InvalidArgumentException('Unlisted table: ' . $table),
        };

        /** @var mixed $rows */
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM ' . $table);
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }
}
