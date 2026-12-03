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
 * Migration 066 adds the durable `revoked_at` column and its prune-supporting
 * index to `invite_links` — phlix-hub-tunnel-018.
 *
 * Pins the 036/051/056 guard idiom this file follows: a COLUMNS probe decides
 * the column, a STATISTICS shape probe decides the index, each armed statement
 * runs through its own PREPARE/EXECUTE/DEALLOCATE trio, a present object skips
 * with a plain SELECT 0, and no MariaDB-only `IF [NOT] EXISTS` shorthand (and
 * no destructive statement) ever appears. The {@see
 * \Phlix\Hub\Tests\Unit\Hub\InviteLinkHandlerTest} class pins the application
 * half: the burn/refund `revoked_at IS NULL` guards and the COALESCE revoke.
 */
final class InviteLinksRevokedAtMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/066_invite_links_revoked_at.sql';

    private static function read(): string
    {
        $sql = file_get_contents(self::MIGRATION);
        self::assertNotFalse($sql, 'migration 066 must be readable');

        return $sql;
    }

    public function testMigrationIsHeaderedForItsObjects(): void
    {
        $sql = self::read();

        self::assertTrue(str_starts_with($sql, '-- migration: 066_invite_links_revoked_at'));
    }

    public function testColumnProbeTargetsTheExactObjectItCreates(): void
    {
        $sql = self::read();

        // COLUMNS probe for invite_links.revoked_at — the guard decides THE
        // column the ALTER creates, under its exact name.
        self::assertStringContainsString('information_schema.COLUMNS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'invite_links'", $sql);
        self::assertStringContainsString("AND COLUMN_NAME = 'revoked_at'", $sql);
        // The armed ALTER is the exact shipped DDL: an epoch column typed
        // like the table's other time columns, NULL until revoked.
        self::assertStringContainsString(
            "'ALTER TABLE invite_links ADD COLUMN revoked_at INT UNSIGNED NULL'",
            $sql,
        );
    }

    public function testIndexProbeIsShapeBasedNotNameBased(): void
    {
        $sql = self::read();

        // The 049/057/064 shape-probe law: the guard asks whether SOME index
        // on invite_links covers exactly the (revoked_at) column tuple, so a
        // hand-patched database whose equivalent index carries a different
        // name is still recognised as already covered.
        self::assertStringContainsString('information_schema.STATISTICS', $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'revoked_at'",
            $sql,
        );
        self::assertStringContainsString(
            "'ALTER TABLE invite_links ADD INDEX idx_invite_revoked_at (revoked_at)'",
            $sql,
        );
    }

    public function testBothGuardsExecuteViaTheirOwnPreparedTrio(): void
    {
        $sql = self::read();

        self::assertStringContainsString('PREPARE phlix_guard FROM @phlix_guard_invite_revoked;', $sql);
        self::assertStringContainsString('EXECUTE phlix_guard;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE phlix_guard;', $sql);
        self::assertStringContainsString(
            'PREPARE phlix_guard_index FROM @phlix_guard_invite_revoked_index_sql;',
            $sql,
        );
        self::assertStringContainsString('EXECUTE phlix_guard_index;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE phlix_guard_index;', $sql);
        // Two skip arms, no more (column skip + index skip): the already-done
        // replay is exactly two visible SELECT 0 results.
        self::assertSame(2, substr_count($sql, 'SELECT 0'));
    }

    public function testMigrationNeverUsesMariaDbOnlyExistsShorthand(): void
    {
        $sql = self::read();

        // AGENTS law: MySQL (the deployed engine) rejects `ADD COLUMN IF
        // NOT EXISTS` — replay safety rides the probes, never the shorthand.
        self::assertStringNotContainsString('IF NOT EXISTS', $sql);
        self::assertStringNotContainsString('IF EXISTS', $sql);
    }

    public function testMigrationIsPureAdditiveDdl(): void
    {
        $sql = self::read();

        foreach (['DROP', 'DELETE', 'TRUNCATE', 'UPDATE ', 'INSERT '] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sql);
        }
    }
}
