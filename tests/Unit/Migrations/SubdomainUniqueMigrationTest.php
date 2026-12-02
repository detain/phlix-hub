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
 * Migration 059 converts the plain 008 index on `servers.subdomain` into
 * `uk_servers_subdomain` UNIQUE (phlix-hub-tunnel-031).
 *
 * Pins the guarded shape (049 family): idempotent probes, the loud duplicate
 * guard, the one atomic composite ALTER, the plain-index drop only when that
 * shape survives, no table/primary-key destruction, and the column itself
 * untouched. The {@see \Phlix\Hub\Tests\Integration\Hub\SubdomainUniqueRealDbTest}
 * class proves the post-migration schema shape, the rejected duplicate label,
 * and that NULL subdomains stay freely shared.
 */
final class SubdomainUniqueMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/059_servers_subdomain_unique.sql';
    private const BASE_TABLE = __DIR__ . '/../../../migrations/008_subdomain_allocation.sql';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, "migration {$path} must be readable");

        return $sql;
    }

    public function testBaseTableStillShipsTheNullableColumnAndPlainIndex(): void
    {
        $base = self::read(self::BASE_TABLE);

        // 059 supersedes the plain index at apply time; 008's text — and thus
        // its checksum — stays as originally shipped.
        self::assertStringContainsString(
            "'ALTER TABLE servers ADD COLUMN subdomain VARCHAR(63) NULL AFTER capabilities'",
            $base
        );
        self::assertStringContainsString(
            'ALTER TABLE servers ADD INDEX ix_servers_subdomain (subdomain)',
            $base
        );
    }

    public function testMigrationIsHeaderedAndProbesTheSingleColumnShapes(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringStartsWith('-- migration: 059_servers_subdomain_unique', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'servers'", $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'subdomain'",
            $sql
        );
        self::assertStringContainsString('AND NON_UNIQUE = 0', $sql); // uk_servers_subdomain / successor
        self::assertStringContainsString('AND NON_UNIQUE = 1', $sql); // ix_servers_subdomain / plain survivor
    }

    public function testDuplicateScanExcludesNullSubdomainsAndIsGuardedByTheConstraintProbe(): void
    {
        $sql = self::read(self::MIGRATION);

        // Multiple NULLs are legal under UNIQUE — an unallocated server is NOT
        // a conflict; only repeated non-null labels are.
        self::assertStringContainsString('WHERE subdomain IS NOT NULL', $sql);
        self::assertStringContainsString('GROUP BY subdomain', $sql);
        self::assertStringContainsString('HAVING COUNT(*) > 1', $sql);
        // The scan runs only when no UNIQUE already covers the column: the
        // dupes SET short-circuits to 0 on the `> 0` arm.
        self::assertMatchesRegularExpression('/SET @phlix_sub_dupes = IF\(\s*@phlix_sub_unique > 0,\s*0,/', $sql);
    }

    public function testDuplicatesFailLoudThroughThePreparedFailureChannelAndAlterNothing(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertMatchesRegularExpression('/IF\(\s*@phlix_sub_dupes = 1,/', $sql);
        self::assertStringContainsString(
            'SELECT `servers: duplicate non-null subdomain rows - investigate restore`',
            $sql
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_sub_guard_sql;', $sql);
        // Exactly one EXECUTE in the whole file: the guard is only ever
        // prepared — its long backticked identifier is not a column, so the
        // PREPARE itself raises the loud error 049 established — and the
        // final outcome statement is the only executable arm.
        self::assertSame(1, substr_count($sql, 'EXECUTE stmt;'));
    }

    public function testCleanApplyAddsTheUniqueConstraintAndDropsThePlainIndexAtomically(): void
    {
        $sql = self::read(self::MIGRATION);

        // Comma-placement law: MySQL rejects a comma between the table name and
        // the FIRST alter specification, so the ADD rides comma-free as the
        // leading element and the optional DROP follows as a later
        // comma-separated specification. The venue-proven shape, pinned.
        $commaFreeFirstSpec =
            '/CONCAT\(\s*'
            . "'ALTER TABLE servers ADD UNIQUE KEY uk_servers_subdomain \(subdomain\)',\s*"
            . "IF\(@phlix_sub_plain IS NULL, '', CONCAT\(', DROP INDEX/";
        self::assertMatchesRegularExpression($commaFreeFirstSpec, $sql);
        self::assertStringContainsString('servers ADD UNIQUE KEY uk_servers_subdomain (subdomain)', $sql);
        // The 1064 class this replaced must never come back: a bare
        // 'ALTER TABLE servers' element immediately followed by a comma-prefixed
        // specification.
        self::assertStringNotContainsString("'ALTER TABLE servers',", $sql);
        // One atomic ALTER. Both outcome arms branch on the plain index by
        // IS NULL (present → drop it by its real name; absent → empty-string /
        // no-op arms), never by a hardcoded ix_servers_subdomain — 049's
        // shape-not-name lesson.
        self::assertSame(2, substr_count($sql, '@phlix_sub_plain IS NULL'));
        self::assertStringContainsString("IF(@phlix_sub_plain IS NULL, '',", $sql);
        self::assertStringContainsString("CONCAT('ALTER TABLE servers DROP INDEX `', @phlix_sub_plain, '`')", $sql);
        self::assertStringNotContainsString('DROP INDEX ix_servers_subdomain', $sql);
        self::assertStringContainsString('PREPARE stmt FROM @phlix_sub_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
        self::assertStringContainsString("'SELECT 0'", $sql);
    }

    public function testMigrationNeverDestroysDataOrAltersTheColumn(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringNotContainsString('DROP TABLE', $sql);
        self::assertStringNotContainsString('DROP PRIMARY KEY', $sql);
        self::assertStringNotContainsString('MODIFY COLUMN', $sql);
        self::assertStringNotContainsString('DELETE FROM', $sql);
        // Duplicate rows are never resolved by picking a winner (unlike 049's
        // id-collapsing): a conflict must be investigated by an operator.
        self::assertStringNotContainsString('INSERT IGNORE', $sql);
    }
}
