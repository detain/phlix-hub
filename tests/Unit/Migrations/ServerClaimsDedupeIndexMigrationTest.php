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
 * Static pins on migration `070_server_claims_dedupe_index.sql`
 * (hub-tunnel-047): the per-request pairing dedupe scan
 * (`ClaimRequestHandler::findExistingPendingClaim()`) gets a composite
 * `(claimed_by, expires_at)` index on `server_claims`, applied under the
 * 057/061/069 replay-safe shape guard.
 *
 * Runs in the unit suite (no DB) so the index columns, the guard's shape
 * string and the least-privilege DDL envelope cannot drift silently. The
 * apply/replay BEHAVIOUR against a real InnoDB — including the dedupe scan's
 * EXPLAIN riding the composite and the floor COUNT/DELETE legs staying
 * correct — is
 * {@see \Phlix\Hub\Tests\Integration\Hub\ServerClaimsDedupeIndexRealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class ServerClaimsDedupeIndexMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/070_server_claims_dedupe_index.sql';
    private const BASE_TABLE = __DIR__ . '/../../../migrations/002_servers.sql';
    private const SHAPE = 'claimed_by,expires_at';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    public function testAddsTheCompositeClaimedExpiresIndexOnServerClaims(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringStartsWith('-- migration: 070_server_claims_dedupe_index', $sql);
        self::assertStringContainsString(
            "'ALTER TABLE server_claims ADD INDEX"
             . " idx_server_claims_claimed_expires (claimed_by, expires_at)'",
            $sql,
            'the index must lead on the claimed_by IS NULL equality and range expires_at '
            . 'inside it — the dedupe scan carries no status equality, so 002\'s '
            . '(status, expires_at) cannot serve it',
        );
    }

    public function testGuardIsThe057TwoColumnShapeProbe(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringContainsString('FROM information_schema.STATISTICS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'server_claims'", $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = '" . self::SHAPE . "'",
            $sql,
        );
        // Present → no-op arm; missing → the ADD INDEX arm. Both branches of the IF.
        self::assertMatchesRegularExpression(
            "/IF\(\s*@phlix_sc_dedupe_index > 0,\s*'SELECT 0',\s*'ALTER TABLE server_claims ADD INDEX/",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_sc_dedupe_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
    }

    /**
     * The guard must NOT be satisfied by 002's `ix_server_claims_status_expires
     * (status, expires_at)` — expires_at is its SECOND part, so the key cannot
     * open the dedupe scan's range without a status equality the scan does not
     * carry, which is the whole defect. The concatenation is computed from 002
     * itself, using the probe's own alphabetical GROUP_CONCAT ordering.
     */
    public function testThe002KeyDoesNotSatisfyTheProbeShape(): void
    {
        $base = self::read(self::BASE_TABLE);

        self::assertSame(
            1,
            preg_match('/KEY\s+ix_server_claims_status_expires\s*\(([^)]*)\)/', $base, $statusExpires),
            '002 must still declare ix_server_claims_status_expires',
        );
        if (!isset($statusExpires[1])) {
            self::fail('002 index column list must capture');
        }

        $columns = array_map('trim', explode(',', $statusExpires[1]));
        sort($columns);

        self::assertSame(['expires_at', 'status'], $columns);
        self::assertNotSame(self::SHAPE, implode(',', $columns));
    }

    /**
     * The dedupe predicate this index exists to serve, pinned from the
     * handler's own source: the guard's shape and the query's
     * NULL-equality-plus-expiry-range pair must not drift apart silently (a
     * future `reaped_at` column, say, would make the composite serve a
     * predicate nobody wrote).
     */
    public function testThePinnedDedupePredicateMatchesTheIndexedShape(): void
    {
        $handler = self::read(__DIR__ . '/../../../src/Hub/ClaimRequestHandler.php');

        self::assertStringContainsString(
            'WHERE claimed_by IS NULL AND expires_at > :now',
            $handler,
            'findExistingPendingClaim() must keep the claimed_by-NULL-equality + '
            . 'expires_at-range pair 070 indexes',
        );
        self::assertStringContainsString(
            'ORDER BY created_at DESC LIMIT ',
            $handler,
            'the bounded newest-window the composite feeds must stay a created_at DESC LIMIT',
        );
    }

    /**
     * The floor legs the finding names alongside the scan (floor DELETE of
     * expired rows, COUNT before INSERT). They deliberately do NOT ride the
     * composite — the DELETE cannot range past a claimed_by lead and the
     * COUNT is a whole-table aggregate — so what must not drift is their
     * exact text; ServerClaimsDedupeIndexRealDbTest proves their behaviour.
     */
    public function testTheFloorLegsKeepTheirPinnedText(): void
    {
        $handler = self::read(__DIR__ . '/../../../src/Hub/ClaimRequestHandler.php');

        self::assertStringContainsString(
            'DELETE FROM server_claims WHERE expires_at <= :now',
            $handler,
            'assertRoomForNewClaim() must keep reaping by the expires_at cutoff alone',
        );
        self::assertStringContainsString(
            'SELECT COUNT(*) AS cnt FROM server_claims',
            $handler,
            'countClaimRows() must keep the unqualified whole-table COUNT the floor compares against',
        );
    }

    /**
     * Least-privilege envelope: the README grant set is SELECT, INSERT, UPDATE,
     * DELETE, CREATE, ALTER, INDEX, REFERENCES. The file may only issue the
     * ALTER TABLE ... ADD INDEX that rides those grants — no DROP, no
     * MariaDB-only `IF NOT EXISTS` on the index, no table-copy algorithm that
     * would block pairing traffic for the length of the rebuild.
     */
    public function testStaysInsideTheLeastPrivilegeOnlineDdlEnvelope(): void
    {
        $sql = self::read(self::MIGRATION);
        $code = (string) preg_replace('/^\s*--.*$/m', '', $sql);

        self::assertDoesNotMatchRegularExpression('/\bDROP\b/i', $code);
        self::assertDoesNotMatchRegularExpression('/\bIF\s+(NOT\s+)?EXISTS\b/i', $code);
        self::assertDoesNotMatchRegularExpression('/ALGORITHM\s*=\s*COPY|LOCK\s*=\s*(SHARED|EXCLUSIVE)/i', $code);
        self::assertDoesNotMatchRegularExpression('/\b(GRANT|SUPER|PARTITION)\b/i', $code);
    }
}
