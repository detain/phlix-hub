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
 * hub-tunnel-052 against a real InnoDB: migration
 * `071_drop_shared_libraries.sql` retires the dead 003 grant table, and both
 * arms of its replay guard.
 *
 *  - the END state of the full chain carries no `shared_libraries` table —
 *    003 still creates it mid-chain (applied migrations are immutable under
 *    the 041 checksum law), 071 removes it as the chain lands;
 *  - GONE arm: re-running 071 through the real runner over a schema whose
 *    table is already gone is a `SELECT 0` no-op — this is the state every
 *    boot and every checksum re-apply after the first meets;
 *  - PRESENT arm: with the table recreated, re-running 071 drops it again —
 *    the guard's DROP TABLE statement actually executes on a real server,
 *    proving the assembled SQL is valid (a MariaDB-style `IF EXISTS` would
 *    have died 1064 here, and the plain form is what AGENTS.md demands).
 *
 * The recreated probe table is deliberately minimal (no FKs, no 003 shape):
 * the guard probes TABLE existence in information_schema.TABLES, not column
 * shape, and the arm under test is "table present -> DROP TABLE runs". The
 * test leaves the table dropped, which is the chain's end state, so the
 * per-process schema fingerprint the harness re-validates stays intact.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 * @package Phlix\Hub\Tests\Integration\Hub
 */
#[Group('integration')]
final class DropSharedLibrariesRealDbTest extends RealDatabaseTestCase
{
    private const MIGRATION = '071_drop_shared_libraries.sql';
    private const TABLE = 'shared_libraries';

    public function testTheChainEndStateCarriesNoSharedLibrariesTable(): void
    {
        self::assertFalse(
            $this->tablePresent(),
            'the chain includes 003 (creates the table) and 071 (drops it) — the end state must be gone',
        );
    }

    public function testReplayOverTheGoneTableIsANoOp(): void
    {
        $this->forgetLedgerRow();

        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

        self::assertSame([self::MIGRATION], $executed, 'only 071 may execute on this replay');
        self::assertFalse($this->tablePresent(), 'the gone arm must stay gone — SELECT 0, no error');
    }

    public function testReplayOverAPresentTableDropsItAgain(): void
    {
        $this->db->query('CREATE TABLE ' . self::TABLE . ' (id CHAR(36) NOT NULL, PRIMARY KEY (id))');
        try {
            self::assertTrue($this->tablePresent(), 'the recreated probe table must exist before the run');
            $this->forgetLedgerRow();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::MIGRATION], $executed);
            self::assertFalse($this->tablePresent(), 'the present arm must run the real DROP TABLE');
        } finally {
            // Belt for the fingerprint: whatever happened above, leave the
            // chain's end state (table absent) for the next test in-process.
            $this->db->query('DROP TABLE IF EXISTS ' . self::TABLE);
        }
    }

    private function tablePresent(): bool
    {
        $rows = $this->db->query(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :tbl',
            ['schema' => self::testDatabaseName(), 'tbl' => self::TABLE],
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
