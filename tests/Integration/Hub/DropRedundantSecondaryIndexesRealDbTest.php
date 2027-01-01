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
 * The three guarded DROP INDEX migrations of phlix-hub-edge-008 / -034 / -035
 * against a real InnoDB, on both halves of the acceptance:
 *
 *  - a FRESH install (every table built from scratch by the chain) lands with
 *    the redundant secondary keys already gone — the chain creates them
 *    (033/009/029) and 075/076/077 retire them, so the end state is the same
 *    one a migrated database reaches;
 *  - a REPLAY over a schema where the keys are present drops them under their
 *    real names, and a replay over a schema where they are already gone is a
 *    clean no-op (the 054/058 both-arms contract).
 *
 * Alongside the drops, the two claims the drops rest on are measured rather
 * than argued: the retention/window queries still pick a PRIMARY-K prefix plan
 * with the secondary gone, and `idx_collaborator` — the key edge-034 explicitly
 * carves out of the drop, because its column is the server-scoped UNIQUE's
 * SECOND part — provably survives.
 *
 * @package Phlix\Hub\Tests\Integration\Hub
 */
#[Group('integration')]
final class DropRedundantSecondaryIndexesRealDbTest extends RealDatabaseTestCase
{
    private const ROLLUP_MIGRATION = '075_drop_redundant_rollup_bucket_indexes.sql';
    private const OWNER_MIGRATION = '076_drop_redundant_library_shares_owner_index.sql';
    private const AUDIT_MIGRATION = '077_drop_redundant_audit_session_index.sql';

    /** @var list<string> the three files, in chain order */
    private const MIGRATIONS = [
        self::ROLLUP_MIGRATION,
        self::OWNER_MIGRATION,
        self::AUDIT_MIGRATION,
    ];

    /**
     * The four shapes this change retires: table, its single column, and the
     * legacy name the creating file ships (used to re-plant them).
     *
     * @var array<int, array{table: string, column: string, legacy: string}>
     */
    private const REDUNDANT = [
        ['table' => 'metrics_rollup', 'column' => 'bucket_started_at', 'legacy' => 'idx_metrics_rollup_bucket'],
        [
            'table' => 'metrics_route_rollup',
            'column' => 'bucket_started_at',
            'legacy' => 'idx_metrics_route_rollup_bucket',
        ],
        ['table' => 'library_shares', 'column' => 'owner_user_id', 'legacy' => 'idx_owner'],
        ['table' => 'audit_logs', 'column' => 'session_id', 'legacy' => 'idx_session_id'],
    ];

    /**
     * Chain end state on the migrated schema: no redundant single-column
     * secondary survives on any of the four shapes.
     */
    public function testMigratedChainEndStateCarriesNoRedundantSecondaryKey(): void
    {
        foreach (self::REDUNDANT as $shape) {
            self::assertSame(
                [],
                $this->redundantIndexes($shape['table'], $shape['column']),
                $shape['table'] . ' still carries a standalone (' . $shape['column'] . ') key',
            );
        }
    }

    /**
     * The same end state reached by a FRESH install: the chain creates the
     * legacy keys and 075/076/077 drop them as they land, so a database that
     * never had them and one that migrated forward agree.
     */
    public function testFreshInstallEndStateCarriesNoRedundantSecondaryKey(): void
    {
        $this->applyMigrationChainToEmptyDatabase();

        foreach (self::REDUNDANT as $shape) {
            self::assertSame(
                [],
                $this->redundantIndexes($shape['table'], $shape['column']),
                'a from-scratch apply left a standalone (' . $shape['column'] . ') key on ' . $shape['table'],
            );
        }
    }

    /**
     * edge-034's carve-out, measured: `idx_collaborator` is NOT a prefix of the
     * server-scoped unique (collaborator_user_id is its second key part), so the
     * owner drop must leave it standing — dropping it is the next full-table
     * scan bug waiting to be filed.
     */
    public function testCollaboratorKeyProvablySurvivesTheOwnerDrop(): void
    {
        self::assertSame(
            ['collaborator_user_id'],
            $this->columns('library_shares', 'idx_collaborator'),
        );

        // And the key that subsumes the dropped one is intact and leads at owner.
        self::assertSame(
            ['owner_user_id', 'collaborator_user_id', 'server_id', 'library_id'],
            $this->columns('library_shares', 'uk_library_share_server_scoped'),
        );
    }

    /**
     * The audit keys the surviving readers ride stay, and the provenance COLUMN
     * stays with them — only the unusable index left.
     */
    public function testAuditReadersKeepTheirKeysAndTheColumnStays(): void
    {
        foreach (['idx_event', 'idx_user_id', 'idx_created_at'] as $kept) {
            self::assertSame(
                [$kept],
                $this->indexNames('audit_logs', $kept),
                'audit_logs.' . $kept . ' is a real reader key and must not be dropped',
            );
        }

        self::assertSame(
            ['session_id'],
            $this->columnDefinition('audit_logs', 'session_id'),
            'the session_id column is provenance and must outlive its index',
        );
    }

    /**
     * The claim the rollup drops rest on: with the standalone bucket key gone,
     * the retention DELETE and the windowed aggregates still choose a PRIMARY
     * prefix plan — the PKs start at bucket_started_at, which is the whole
     * argument for the drop.
     */
    public function testRetentionAndWindowQueriesStillPlanOnThePkPrefix(): void
    {
        $statements = [
            "DELETE FROM metrics_rollup WHERE bucket_started_at < '2020-01-01 00:00:00' LIMIT 100",
            "SELECT COUNT(*) FROM metrics_rollup WHERE bucket_started_at >= (NOW() - INTERVAL 300 SECOND)",
            "SELECT COUNT(*) FROM metrics_route_rollup WHERE bucket_started_at >= (NOW() - INTERVAL 60 MINUTE)",
        ];

        foreach ($statements as $sql) {
            /** @var array<string, mixed>|false|null $plan */
            $plan = $this->db->row('EXPLAIN ' . $sql);
            self::assertIsArray($plan, 'EXPLAIN returned no row for: ' . $sql);

            $keys = $plan['possible_keys'] ?? '';
            self::assertContains(
                'PRIMARY',
                explode(',', is_string($keys) ? $keys : ''),
                $sql . ' no longer plans on the PRIMARY prefix',
            );
        }
    }

    /**
     * Owner-scoped share listings ride the server-scoped unique's prefix with
     * idx_owner gone — the same proof 058 demands of its heartbeat reads.
     */
    public function testOwnerScopedListingStillPlansOnTheUniqueKey(): void
    {
        /** @var array<string, mixed>|false|null $plan */
        $plan = $this->db->row(
            "EXPLAIN SELECT COUNT(*) FROM library_shares WHERE owner_user_id = 'x' AND revoked_at IS NULL",
        );
        self::assertIsArray($plan);

        $keys = $plan['possible_keys'] ?? '';
        self::assertContains(
            'uk_library_share_server_scoped',
            explode(',', is_string($keys) ? $keys : ''),
            'the owner listing lost its index path when idx_owner went',
        );
    }

    /**
     * Replay arm one: with every key already absent (steady state), re-running
     * the three files is a no-op that still reports them as executed.
     */
    public function testReplayOverAbsentIndexesIsANoOp(): void
    {
        $this->forgetLedgerRows();

        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

        self::assertSame(self::MIGRATIONS, $executed);
        foreach (self::REDUNDANT as $shape) {
            self::assertSame([], $this->redundantIndexes($shape['table'], $shape['column']));
        }
    }

    /**
     * Replay arm two: re-plant all four legacy keys under their shipped names
     * and the chain drops them again, under the names that actually answer to
     * the shape. This is the arm a hand-patched or pre-drop database faces.
     */
    public function testReplayOverPresentIndexesDropsThem(): void
    {
        foreach (self::REDUNDANT as $shape) {
            $this->db->query(
                'ALTER TABLE `' . $shape['table'] . '` ADD INDEX `' . $shape['legacy']
                    . '` (`' . $shape['column'] . '`)',
            );
        }

        try {
            foreach (self::REDUNDANT as $shape) {
                self::assertSame(
                    [$shape['legacy']],
                    $this->redundantIndexes($shape['table'], $shape['column']),
                );
            }

            $this->forgetLedgerRows();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame(self::MIGRATIONS, $executed);
            foreach (self::REDUNDANT as $shape) {
                self::assertSame(
                    [],
                    $this->redundantIndexes($shape['table'], $shape['column']),
                    $shape['table'] . '.' . $shape['legacy'] . ' survived the replay',
                );
            }
        } finally {
            foreach (self::REDUNDANT as $shape) {
                foreach ($this->redundantIndexes($shape['table'], $shape['column']) as $name) {
                    $this->db->query(
                        'ALTER TABLE `' . $shape['table'] . '` DROP INDEX `' . $name . '`',
                    );
                }
            }
        }
    }

    /**
     * The drops must not strand the FK that made idx_owner look load-bearing:
     * fk_ls_owner stays enabled and its index requirement is met by the
     * server-scoped unique.
     */
    public function testOwnerForeignKeyStaysSatisfiedWithoutTheStandaloneKey(): void
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'library_shares'"
                . " AND CONSTRAINT_NAME = 'fk_ls_owner'",
        );

        self::assertCount(1, $rows, 'fk_ls_owner vanished with its standalone index');
        self::assertSame('users', $rows[0]['REFERENCED_TABLE_NAME']);
    }

    private function forgetLedgerRows(): void
    {
        foreach (self::MIGRATIONS as $filename) {
            $this->db->query(
                'DELETE FROM `' . MigrationRunner::TRACKING_TABLE . '` WHERE filename = :f',
                ['f' => $filename],
            );
        }
    }

    /**
     * Non-unique indexes whose column set is exactly the one column — the shape
     * the migrations probe, so the assertion cannot be fooled by a rename.
     *
     * @return list<string>
     */
    private function redundantIndexes(string $table, string $column): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND NON_UNIQUE = 1'
                . ' GROUP BY INDEX_NAME'
                . ' HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = :c'
                . ' ORDER BY INDEX_NAME',
            ['t' => $table, 'c' => $column],
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['INDEX_NAME'], $rows));
    }

    /**
     * @return list<string>
     */
    private function indexNames(string $table, string $index): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
            ['t' => $table, 'i' => $index],
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['INDEX_NAME'], $rows));
    }

    /**
     * @return list<string> index columns in key-part order
     */
    private function columns(string $table, string $index): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i'
                . ' ORDER BY SEQ_IN_INDEX',
            ['t' => $table, 'i' => $index],
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['COLUMN_NAME'], $rows));
    }

    /**
     * The column's name, only when it is still defined — proves the audit
     * migration shed an index without shedding the data beside it.
     *
     * @return list<string>
     */
    private function columnDefinition(string $table, string $column): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column],
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['COLUMN_NAME'], $rows));
    }
}
