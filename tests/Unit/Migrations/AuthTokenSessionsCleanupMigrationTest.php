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
 * Static pins on migration `068_auth_token_sessions_cleanup.sql`
 * (phlix-hub-edge-034 + phlix-hub-edge-037): 055's standalone `(user_id)`
 * key is a strict left-prefix of `(user_id, status)` and is dropped under the
 * 054/058 shape guard, and `auth_refresh_grants.jti` is widened from CHAR(32)
 * to VARCHAR(64) under the 065 COLUMNS-shape guard so it matches the width
 * 047 declared for its revoked-token ledger. Apply/replay behaviour against a
 * real InnoDB is
 * {@see \Phlix\Hub\Tests\Integration\Auth\TokenSessionFamilyMigration055RealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class AuthTokenSessionsCleanupMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/068_auth_token_sessions_cleanup.sql';
    private const BASE_TABLE = __DIR__ . '/../../../migrations/055_auth_token_sessions.sql';
    private const TWIN_WIDTH = __DIR__ . '/../../../migrations/047_auth_admin_election_and_refresh_revocation.sql';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    public function testBaseTableCarriesTheRedundantKeyAndTheNarrowCharAsAuthored(): void
    {
        $base = self::read(self::BASE_TABLE);

        // The dropped key and the widened column must still be visible in
        // 055's text: this migration is a follow-on, not a rewrite of 055.
        self::assertStringContainsString('INDEX idx_ats_user (user_id)', $base);
        self::assertStringContainsString('INDEX idx_ats_user_status (user_id, status)', $base);
        self::assertStringContainsString('jti CHAR(32) NOT NULL PRIMARY KEY', $base);

        // The shape edge-037 standardizes ONTO: 047's revoked-token ledger
        // declares jti VARCHAR(64) (column-aligned text), and that width is
        // now the hub's only one. The declaration is pinned whitespace-
        // tolerant on purpose: the alignment is typography, the shape is law.
        self::assertMatchesRegularExpression(
            '/jti\s+VARCHAR\(64\) NOT NULL/',
            self::read(self::TWIN_WIDTH),
            '047 must keep declaring the revoked-token ledger jti at width 64',
        );
    }

    public function testDropLegProbesTheSingleColumnNonUniqueShapeOnly(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringStartsWith('-- migration: 068_auth_token_sessions_cleanup', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'auth_token_sessions'", $sql);
        self::assertStringContainsString('AND NON_UNIQUE = 1', $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'user_id'",
            $sql,
        );
    }

    public function testWidenLegProbesTheDeclaredColumnShape(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringContainsString("AND TABLE_NAME = 'auth_refresh_grants'", $sql);
        self::assertStringContainsString("AND COLUMN_NAME = 'jti'", $sql);
        self::assertStringContainsString("AND DATA_TYPE = 'varchar'", $sql);
        self::assertStringContainsString('AND CHARACTER_MAXIMUM_LENGTH = 64', $sql);
    }

    public function testBothLegsTakeBothArmsWithTheGuardedEnvelope(): void
    {
        $sql = self::read(self::MIGRATION);

        // Leg A: gone -> no-op, present -> DROP under its real name.
        self::assertMatchesRegularExpression(
            "/IF\(\s*\@phlix_ats_redundant IS NULL,\s*'SELECT 0',\s*"
            . "CONCAT\('ALTER TABLE auth_token_sessions DROP INDEX /",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_ats_sql;', $sql);

        // Leg B: already varchar(64) -> no-op; off-shape -> one plain MODIFY
        // restating the column's declared nullability verbatim.
        self::assertMatchesRegularExpression(
            "/IF\(\s*\@phlix_arg_jti64 > 0,\s*'SELECT 0',\s*"
            . "'ALTER TABLE auth_refresh_grants MODIFY COLUMN jti VARCHAR\(64\) NOT NULL'/",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_arg_jti_sql;', $sql);

        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
    }

    public function testTheLossArmRefusesInsteadOfTruncating(): void
    {
        $sql = self::read(self::MIGRATION);

        // 065 law: the width scan runs only when the shape probe does not
        // already prove the column; a losing shape gets an operator-described
        // failure, never a silent truncation.
        self::assertMatchesRegularExpression(
            "/IF\(\s*\@phlix_arg_jti64 > 0,\s*0,\s*\(/",
            $sql,
        );
        self::assertStringContainsString('WHERE CHAR_LENGTH(jti) > 64', $sql);
        self::assertStringContainsString(
            "'SELECT `auth_refresh_grants: jti values wider than 64 chars - investigate rows`'",
            $sql,
        );
    }

    public function testNothingDestructiveBeyondTheGuardedIndexDrop(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringNotContainsString('DROP TABLE', $sql);
        self::assertStringNotContainsString('DROP PRIMARY KEY', $sql);
        self::assertStringNotContainsString('DROP FOREIGN KEY', $sql);
        self::assertStringNotContainsString('DROP COLUMN', $sql);
        // The only DROP INDEX is the guarded CONCAT arm of Leg A.
        self::assertSame(1, substr_count($sql, 'DROP INDEX'));
        // No MariaDB-only conditional DDL idiom (AGENTS law; 1064 on MySQL 8).
        self::assertStringNotContainsString('IF EXISTS', $sql);
        self::assertStringNotContainsString('IF NOT EXISTS', $sql);
    }
}
