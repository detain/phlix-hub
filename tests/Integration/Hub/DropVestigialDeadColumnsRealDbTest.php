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
use PHPUnit\Framework\Attributes\Group;

/**
 * hub-tunnel-049 against a real InnoDB: migration
 * `072_drop_vestigial_dead_columns.sql` retires three dead columns, and both
 * arms of each replay guard.
 *
 *  - the END state of the full chain carries no `servers.jwks_json`, no
 *    `server_claims.jwks_json` and no `relay_user_quotas.throttle_bps` —
 *    002/042 still create them mid-chain (applied migrations are immutable
 *    under the 041 checksum law; 043's backfill reads the throttle column while
 *    it still exists), 072 removes them as the chain lands;
 *  - GONE arm: re-running 072 through the real runner over a schema whose
 *    columns are already gone is a `SELECT 0` no-op on all three guards — this
 *    is the state every boot and every checksum re-apply after the first meets;
 *  - PRESENT arm: with the columns recreated, re-running 072 drops them again —
 *    the guards' ALTER TABLE ... DROP COLUMN statements actually execute on a
 *    real server, proving the assembled SQL is valid (a MariaDB-style
 *    `IF EXISTS` would have died 1064 here, and the plain form is what
 *    AGENTS.md demands).
 *
 * The recreated probe columns are deliberately minimal (the 042 shape for the
 * throttle, plain TEXT NULL for the blobs): the guards probe COLUMN existence
 * in information_schema.COLUMNS, not column shape, and the arm under test is
 * "column present -> the real ALTER runs". The test leaves the columns dropped,
 * which is the chain's end state, so the per-process schema fingerprint the
 * harness re-validates stays intact.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 * @package Phlix\Hub\Tests\Integration\Hub
 */
#[Group('integration')]
final class DropVestigialDeadColumnsRealDbTest extends RealDatabaseTestCase
{
    private const MIGRATION = '072_drop_vestigial_dead_columns.sql';

    /** @var array<array{0: string, 1: string}> table + column pairs 072 retires */
    private const RETIRED = [
        ['servers', 'jwks_json'],
        ['server_claims', 'jwks_json'],
        ['relay_user_quotas', 'throttle_bps'],
    ];

    public function testTheChainEndStateCarriesNoneOfTheRetiredColumns(): void
    {
        foreach (self::RETIRED as [$table, $column]) {
            self::assertFalse(
                $this->columnPresent($table, $column),
                "the chain includes 002/042 (create {$table}.{$column}) and 072 (drops it)"
                    . ' — the end state must be gone',
            );
        }
    }

    public function testReplayOverTheGoneColumnsIsANoOp(): void
    {
        $this->forgetLedgerRow();

        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

        self::assertSame([self::MIGRATION], $executed, 'only 072 may execute on this replay');
        foreach (self::RETIRED as [$table, $column]) {
            self::assertFalse(
                $this->columnPresent($table, $column),
                "the gone arm must stay gone — SELECT 0, no error ({$table}.{$column})",
            );
        }
    }

    public function testReplayOverPresentColumnsDropsThemAgain(): void
    {
        $this->recreateRetiredColumns();
        try {
            foreach (self::RETIRED as [$table, $column]) {
                self::assertTrue(
                    $this->columnPresent($table, $column),
                    "the recreated probe column must exist before the run ({$table}.{$column})",
                );
            }
            $this->forgetLedgerRow();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::MIGRATION], $executed);
            foreach (self::RETIRED as [$table, $column]) {
                self::assertFalse(
                    $this->columnPresent($table, $column),
                    "the present arm must run the real ALTER DROP ({$table}.{$column})",
                );
            }
        } finally {
            // Belt for the fingerprint: whatever happened above, leave the
            // chain's end state (columns absent) for the next test in-process.
            $this->dropRetiredColumns();
        }
    }

    private function recreateRetiredColumns(): void
    {
        $this->db->query('ALTER TABLE servers ADD COLUMN jwks_json TEXT NULL');
        $this->db->query('ALTER TABLE server_claims ADD COLUMN jwks_json TEXT NULL');
        $this->db->query(
            'ALTER TABLE relay_user_quotas'
            . ' ADD COLUMN throttle_bps BIGINT UNSIGNED NOT NULL DEFAULT 3000000',
        );
    }

    private function dropRetiredColumns(): void
    {
        foreach (self::RETIRED as [$table, $column]) {
            $rows = $this->db->query(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :tbl AND COLUMN_NAME = :col',
                ['schema' => self::testDatabaseName(), 'tbl' => $table, 'col' => $column],
            );
            if (is_array($rows) && $rows !== []) {
                $this->db->query("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
            }
        }
    }

    /**
     * @param string $table
     * @param string $column
     */
    private function columnPresent(string $table, string $column): bool
    {
        $rows = $this->db->query(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :tbl AND COLUMN_NAME = :col',
            ['schema' => self::testDatabaseName(), 'tbl' => $table, 'col' => $column],
        );

        return is_array($rows) && $rows !== [];
    }

    private function forgetLedgerRow(): void
    {
        $this->db->query(
            'DELETE FROM `' . MigrationRunner::TRACKING_TABLE . '` WHERE filename = :f',
            ['f' => self::MIGRATION],
        );
    }
}
