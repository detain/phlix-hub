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
 * Migration 064 replaces the bare-triple `uk_library_share` UNIQUE on
 * `library_shares` with the server-scoped
 * uk_library_share_server_scoped (owner_user_id, collaborator_user_id,
 * server_id, library_id) — phlix-hub-tunnel-001.
 *
 * Pins the guarded 049/059-family shape: idempotent STATISTICS probes for
 * BOTH tuple shapes (shape-not-name), the one atomic composite ALTER with
 * the ADD as the comma-free first specification (MySQL rejects a comma
 * straight after the table name), the bare-triple drop only when that shape
 * actually exists, the loud 1062 on a hand-patched database whose bare
 * triple was removed out of band, and no table/column/data destruction
 * anywhere. The {@see \Phlix\Hub\Tests\Unit\Hub\LibrarySharingHandlerTest}
 * class pins the application half: the server-scoped tuple lookup, the
 * cross-server INSERT paths, and the never-re-home invariant.
 */
final class LibrarySharesServerScopedUkMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/064_library_shares_server_scoped_uk.sql';
    private const BASE_TABLE = __DIR__ . '/../../../migrations/009_library_shares.sql';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, "migration {$path} must be readable");

        return $sql;
    }

    public function testBaseTableStillShipsTheBareTripleAsOriginallyCreated(): void
    {
        $base = self::read(self::BASE_TABLE);

        // 064 widens the enforced tuple at apply time; 009's text — and thus
        // its checksum — keeps the original DDL so fresh installs create the
        // historical key and 064 expands it on every applied chain after.
        self::assertStringContainsString(
            'UNIQUE KEY uk_library_share (owner_user_id, collaborator_user_id, library_id),',
            $base,
        );
        // The header records the successor constraint as fact.
        self::assertStringContainsString('Migration 064', $base);
    }

    public function testMigrationIsHeaderedAndProbesBothTupleShapes(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertTrue(str_starts_with($sql, '-- migration: 064_library_shares_server_scoped_uk'));
        self::assertStringContainsString("AND TABLE_NAME = 'library_shares'", $sql);
        // The server-scoped 4-tuple probe, sorted column set.
        self::assertStringContainsString(
            "GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = "
            . "'collaborator_user_id,library_id,owner_user_id,server_id'",
            $sql,
        );
        // The bare-triple probe whose name feeds the conditional drop.
        self::assertStringContainsString(
            "GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'collaborator_user_id,library_id,owner_user_id'",
            $sql,
        );
        // Both probes are UNIQUE-shape probes (NON_UNIQUE = 0), never either
        // alone: two, no more (a stray non-unique probe could match the FK
        // auto-index on server_id and feed a survivor-free drop).
        self::assertSame(2, substr_count($sql, 'AND NON_UNIQUE = 0'));
    }

    public function testCleanApplyAddsTheServerScopedKeyAndDropsTheBareTripleAtomically(): void
    {
        $sql = self::read(self::MIGRATION);

        // The ADD carries the exact 4-column order the application manages.
        self::assertStringContainsString(
            'library_shares ADD UNIQUE KEY uk_library_share_server_scoped '
            . '(owner_user_id, collaborator_user_id, server_id, library_id)',
            $sql,
        );
        // Comma-placement law (059): the ADD rides as the comma-free FIRST
        // specification — the bare 'ALTER TABLE library_shares,' shape is a
        // 1064 syntax error and must never appear.
        self::assertStringNotContainsString("'ALTER TABLE library_shares',", $sql);
        // The drop only rides along when a bare triple exists; the IS NULL
        // arm supplies the empty-string else so a clean database never
        // sprouts a trailing comma.
        self::assertSame(2, substr_count($sql, '@phlix_ls_bare IS NULL'));
        self::assertStringContainsString("IF(@phlix_ls_bare IS NULL, '',", $sql);
        // Shape-not-name (049): the DROP honours whatever index carries the
        // three-column shape, under any name — never the literal name.
        self::assertStringContainsString(
            "CONCAT('ALTER TABLE library_shares DROP INDEX `', @phlix_ls_bare, '`')",
            $sql,
        );
        self::assertStringNotContainsString('DROP INDEX uk_library_share', $sql);
        // Exactly one execution channel: PREPARE/EXECUTE/DEALLOCATE the
        // assembled statement, and the no-op arm is a plain SELECT 0.
        self::assertStringContainsString('PREPARE stmt FROM @phlix_ls_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
        self::assertSame(1, substr_count($sql, 'EXECUTE stmt;'));
        self::assertSame(1, substr_count($sql, 'SELECT 0'));
    }

    public function testAddPrecedesDropInEveryExecutableArm(): void
    {
        $sql = self::read(self::MIGRATION);

        // 059 lesson, load-bearing here too: in the arm that performs BOTH
        // operations, the ADD must ride as the comma-free FIRST
        // specification — a leading 'ALTER TABLE library_shares, DROP ...'
        // is a 1064 syntax error, and reversing the halves would let a
        // mid-ALTER 1062 strand the table with the bare triple gone and no
        // constraint in place. The bare survivor-drop arm (b) is a separate
        // single-specification statement and carries no order risk.
        $add = strpos($sql, 'ADD UNIQUE KEY uk_library_share_server_scoped');
        $commaDrop = strpos($sql, "CONCAT(', DROP INDEX `");
        self::assertIsInt($add, 'the server-scoped ADD specification must exist');
        self::assertIsInt($commaDrop, 'the conditional comma DROP suffix must exist');
        self::assertLessThan($commaDrop, $add);
    }

    public function testMigrationNeverDestroysDataOrAltersColumns(): void
    {
        $sql = self::read(self::MIGRATION);

        $forbiddenStatements = [
            'DROP TABLE',
            'DROP PRIMARY KEY',
            'DROP COLUMN',
            'MODIFY COLUMN',
            'ADD COLUMN',
            'DELETE FROM',
            'UPDATE library_shares SET',
            'INSERT IGNORE',
            'CREATE TABLE',
        ];
        foreach ($forbiddenStatements as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sql);
        }
    }
}
