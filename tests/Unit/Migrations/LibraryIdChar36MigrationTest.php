<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Migrations;

use PHPUnit\Framework\TestCase;

/**
 * Migration 065 normalizes every hub `library_id` column to CHAR(36) —
 * phlix-hub-tunnel-033. The width split (VARCHAR(255) on library_shares /
 * invite_links vs CHAR(36) on shared_libraries / server_libraries) made all
 * cross-table library equality ride implicit type coercion.
 *
 * Pins the guarded 049/059/064-family shape: per-table information_schema
 * COLUMNS probes for the CHAR(36) SHAPE, the width-violation scan that runs
 * only when the shape is not already proven, the prepared-never-executed
 * loud-failure channel naming table + column + remedy, the four MODIFY arms
 * with nullability restated VERBATIM (the '' all-libraries sentinel stays a
 * NOT NULL empty string on library_shares; NULL stays "no library picked" on
 * invite_links), the no-on-op arms that make every healthy replay a zero-row
 * SELECT, and the destruction bans. The 064 coexistence contract — narrowing
 * the library_id member of uk_library_share_server_scoped keeps the key
 * valid and InnoDB rebuilds it in place — means no index statement may ever
 * ride along.
 */
final class LibraryIdChar36MigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/065_library_id_char36_normalize.sql';
    private const BASE_SHARES = __DIR__ . '/../../../migrations/009_library_shares.sql';
    private const BASE_INVITES = __DIR__ . '/../../../migrations/010_invite_links.sql';
    private const BASE_SHARED = __DIR__ . '/../../../migrations/003_shared_libraries.sql';
    private const BASE_SERVER_LIBS = __DIR__ . '/../../../migrations/031_server_libraries.sql';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, "migration {$path} must be readable");

        return $sql;
    }

    public function testBaseTablesStillShipTheirHistoricalColumnWidths(): void
    {
        // 065 widens-to-normalize at apply time; the creating files keep
        // their shipped text — and thus their checksums — exactly as born,
        // so fresh installs replay the history and 065 normalizes afterwards
        // (the 064 contract for base-DDL immutability).
        self::assertMatchesRegularExpression(
            '/library_id\s+VARCHAR\(255\) NOT NULL/',
            self::read(self::BASE_SHARES),
        );
        self::assertMatchesRegularExpression(
            '/library_id\s+VARCHAR\(255\) NULL/',
            self::read(self::BASE_INVITES),
        );
        // The by-birth CHAR(36) pair stays untouched too — 065 only carries
        // repair arms for them, never a redefinition in their own files.
        self::assertMatchesRegularExpression(
            '/library_id\s+CHAR\(36\) NOT NULL/',
            self::read(self::BASE_SHARED),
        );
        self::assertMatchesRegularExpression(
            '/library_id\s+CHAR\(36\) NOT NULL/',
            self::read(self::BASE_SERVER_LIBS),
        );
    }

    public function testMigrationIsHeaderedForAllFourTables(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertTrue(
            str_starts_with($sql, '-- migration: 065_library_id_char36_normalize'),
            'the runner keys the ledger on the file name; the header records the same identity',
        );
        foreach (['library_shares', 'invite_links', 'shared_libraries', 'server_libraries'] as $table) {
            self::assertStringContainsString("AND TABLE_NAME = '{$table}'", $sql);
            self::assertStringContainsString("AND COLUMN_NAME = 'library_id'", $sql);
        }
        // One CHAR(36) shape probe per table — and only shape probes: the
        // migration creates no indexes, so no STATISTICS probe may sneak in.
        self::assertSame(4, substr_count($sql, 'AND DATA_TYPE = \'char\''));
        self::assertSame(4, substr_count($sql, 'AND CHARACTER_MAXIMUM_LENGTH = 36'));
        self::assertStringNotContainsString('information_schema.STATISTICS', $sql);
    }

    public function testWidthScansRideTheNotYetConformingCondition(): void
    {
        $sql = self::read(self::MIGRATION);

        // The row-data scan runs only when the shape probe says the column
        // is NOT already CHAR(36) (049's skip-when-proven law): a healthy
        // replay never touches row data at all.
        self::assertSame(4, substr_count($sql, 'CHAR_LENGTH(library_id) > 36'));
        foreach (
            [
                '@phlix_ls_id_wide' => '@phlix_ls_id36',
                '@phlix_il_id_wide' => '@phlix_il_id36',
                '@phlix_sl_id_wide' => '@phlix_sl_id36',
                '@phlix_sv_id_wide' => '@phlix_sv_id36',
            ] as $wideVar => $shapeVar
        ) {
            self::assertMatchesRegularExpression(
                '/SET ' . preg_quote($wideVar, '/') . ' = IF\(\s*' . preg_quote($shapeVar, '/') . ' > 0,\s*0,/',
                $sql,
                "{$wideVar} must short-circuit to 0 when {$shapeVar} already holds",
            );
        }
    }

    public function testLoudFailureChannelNamesEveryTableAndIsNeverExecuted(): void
    {
        $sql = self::read(self::MIGRATION);

        foreach (['library_shares', 'invite_links', 'shared_libraries', 'server_libraries'] as $table) {
            self::assertStringContainsString(
                "SELECT `{$table}: library_id values wider than 36 chars - investigate rows`",
                $sql,
            );
        }
        // Guards are PREPAREd, never EXECUTEd — a violation surfaces as one
        // unknown-column error naming the remedy, exactly like 049/059.
        self::assertSame(8, substr_count($sql, 'PREPARE stmt FROM @'));
        self::assertSame(4, substr_count($sql, 'EXECUTE stmt;'));
        self::assertSame(4, substr_count($sql, 'DEALLOCATE PREPARE stmt;'));
        foreach (
            [
                '@phlix_ls_id_guard_sql',
                '@phlix_il_id_guard_sql',
                '@phlix_sl_id_guard_sql',
                '@phlix_sv_id_guard_sql',
            ] as $guard
        ) {
            self::assertStringContainsString("PREPARE stmt FROM {$guard};", $sql);
        }
        // Every EXECUTE line is immediately preceded by a main-arm PREPARE,
        // never a guard PREPARE: the executed statements are exactly four.
        self::assertSame(
            4,
            preg_match_all(
                '/PREPARE stmt FROM @phlix_(?:ls|il|sl|sv)_id_sql;\s*EXECUTE stmt;/',
                $sql,
            ),
        );
    }

    public function testNarrowingArmsRestateNullabilityVerbatim(): void
    {
        $sql = self::read(self::MIGRATION);

        // The sentinel contract lives in the nullability: library_shares
        // keeps NOT NULL (the all-libraries grant is '' there), invite_links
        // keeps NULL (no library picked). A flipped arm would rewrite the
        // convention, not just the width.
        self::assertStringContainsString(
            "'ALTER TABLE library_shares MODIFY COLUMN library_id CHAR(36) NOT NULL'",
            $sql,
        );
        self::assertStringContainsString(
            "'ALTER TABLE invite_links MODIFY COLUMN library_id CHAR(36) NULL'",
            $sql,
        );
        self::assertStringContainsString(
            "'ALTER TABLE shared_libraries MODIFY COLUMN library_id CHAR(36) NOT NULL'",
            $sql,
        );
        self::assertStringContainsString(
            "'ALTER TABLE server_libraries MODIFY COLUMN library_id CHAR(36) NOT NULL'",
            $sql,
        );
        // The invite_links column must never be narrowed into NOT NULL.
        self::assertStringNotContainsString(
            'ALTER TABLE invite_links MODIFY COLUMN library_id CHAR(36) NOT NULL',
            $sql,
        );
    }

    public function testHealthyChainsReplayAsPureNoops(): void
    {
        $sql = self::read(self::MIGRATION);

        // Eight no-op arms total: one per guard else, one per main else.
        // Shape holds -> guard prepares SELECT 0, main prepares SELECT 0.
        self::assertSame(8, substr_count($sql, "'SELECT 0'"));
    }

    public function testMigrationNeverDestroysDataAndCarriesNoIndexStatement(): void
    {
        $sql = self::read(self::MIGRATION);

        $forbiddenStatements = [
            'DROP TABLE',
            'DROP PRIMARY KEY',
            'DROP COLUMN',
            'DROP INDEX',
            'DELETE FROM',
            'UPDATE library_shares SET',
            'UPDATE invite_links SET',
            'UPDATE shared_libraries SET',
            'UPDATE server_libraries SET',
            'INSERT INTO',
            'REPLACE INTO',
            'TRUNCATE',
            'CREATE TABLE',
            'ADD COLUMN',
            'ADD UNIQUE',
            'ADD INDEX',
            'ADD KEY',
        ];
        foreach ($forbiddenStatements as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sql);
        }
        // MODIFY is the only executable DDL verb the assembled arms can
        // produce, and it appears exactly once per table.
        self::assertSame(4, substr_count($sql, 'MODIFY COLUMN library_id'));
    }
}
