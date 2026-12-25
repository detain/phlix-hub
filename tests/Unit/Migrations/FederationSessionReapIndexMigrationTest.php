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
 * Static pins on migration `069_federation_session_reap_index.sql`
 * (hub-tunnel-017): the 60-second federation session reap
 * (`FederationSessionManager::reapDeadSessions()`, armed by HubServicesProvider)
 * gets a composite `(alive, last_heartbeat_at)` index on `federation_sessions`,
 * applied under the 057/061 replay-safe shape guard.
 *
 * Runs in the unit suite (no DB) so the index columns, the guard's shape string
 * and the least-privilege DDL envelope cannot drift silently. The apply/replay
 * BEHAVIOUR against a real InnoDB — including the reap query's EXPLAIN riding
 * the composite — is
 * {@see \Phlix\Hub\Tests\Integration\Hub\FederationSessionReapIndexRealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class FederationSessionReapIndexMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/069_federation_session_reap_index.sql';
    private const BASE_TABLE = __DIR__ . '/../../../migrations/028_federation.sql';
    private const SHAPE = 'alive,last_heartbeat_at';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    public function testAddsTheCompositeAliveHeartbeatIndexOnFederationSessions(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringStartsWith('-- migration: 069_federation_session_reap_index', $sql);
        self::assertStringContainsString(
            "'ALTER TABLE federation_sessions ADD INDEX"
             . " idx_federation_sessions_alive_heartbeat (alive, last_heartbeat_at)'",
            $sql,
            'the index must lead on the alive EQUALITY and range last_heartbeat_at inside it — '
            . 'the reap predicate carries no peer_id, so 028\'s (peer_id, alive) cannot serve it',
        );
    }

    public function testGuardIsThe057TwoColumnShapeProbe(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringContainsString('FROM information_schema.STATISTICS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'federation_sessions'", $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = '" . self::SHAPE . "'",
            $sql,
        );
        // Present → no-op arm; missing → the ADD INDEX arm. Both branches of the IF.
        self::assertMatchesRegularExpression(
            "/IF\(\s*@phlix_fs_reap_index > 0,\s*'SELECT 0',\s*'ALTER TABLE federation_sessions ADD INDEX/",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_fs_reap_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
    }

    /**
     * The guard must NOT be satisfied by 028's `idx_peer_alive (peer_id, alive)`
     * — alive is its SECOND part, so the key cannot open the reap's range, which
     * is the whole defect. Nor by `idx_last_heartbeat (last_heartbeat_at)`: that
     * single column re-scans the dead-but-unpruned backlog the reap must skip.
     * The concatenations are computed from 028 itself, using the probe's own
     * alphabetical GROUP_CONCAT ordering.
     */
    public function testThe028KeysDoNotSatisfyTheProbeShape(): void
    {
        $base = self::read(self::BASE_TABLE);

        self::assertSame(
            1,
            preg_match('/INDEX\s+idx_peer_alive\s*\(([^)]*)\)/', $base, $peerAlive),
            '028 must still declare idx_peer_alive',
        );
        self::assertSame(
            1,
            preg_match('/INDEX\s+idx_last_heartbeat\s*\(([^)]*)\)/', $base, $heartbeat),
            '028 must still declare idx_last_heartbeat (069 adds beside it, never instead)',
        );
        if (!isset($peerAlive[1], $heartbeat[1])) {
            self::fail('028 index column lists must capture');
        }

        $peerAliveColumns = array_map('trim', explode(',', $peerAlive[1]));
        sort($peerAliveColumns);
        $heartbeatColumns = array_map('trim', explode(',', $heartbeat[1]));
        sort($heartbeatColumns);

        self::assertSame(['alive', 'peer_id'], $peerAliveColumns);
        self::assertSame(['last_heartbeat_at'], $heartbeatColumns);
        self::assertNotSame(self::SHAPE, implode(',', $peerAliveColumns));
        self::assertNotSame(self::SHAPE, implode(',', $heartbeatColumns));
    }

    /**
     * The reap predicate this index exists to serve, pinned from the manager's
     * own source: the guard's shape and the query's equality-plus-range pair must
     * not drift apart silently (a future `reaped_at` column, say, would make the
     * composite serve a predicate nobody wrote).
     */
    public function testThePinnedReapPredicateMatchesTheIndexedShape(): void
    {
        $manager = self::read(__DIR__ . '/../../../src/Federation/FederationSessionManager.php');

        self::assertSame(
            1,
            preg_match(
                '/WHERE alive = 1\s*\n?\s*AND last_heartbeat_at < DATE_SUB\(NOW\(\), INTERVAL :threshold SECOND\)/',
                $manager,
            ),
            'reapDeadSessions() must keep the alive-equality + heartbeat-range pair 069 indexes',
        );
    }

    /**
     * Least-privilege envelope: the README grant set is SELECT, INSERT, UPDATE,
     * DELETE, CREATE, ALTER, INDEX, REFERENCES. The file may only issue the
     * ALTER TABLE ... ADD INDEX that rides those grants — no DROP, no
     * MariaDB-only `IF NOT EXISTS` on the index, no table-copy algorithm that
     * would block federation heartbeat writes for the length of the rebuild.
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
