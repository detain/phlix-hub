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
 * hub-tunnel-017 against a real InnoDB: migration 069's composite
 * `(alive, last_heartbeat_at)` index on `federation_sessions`, and both arms
 * of its replay guard.
 *
 *  - the full chain leaves exactly ONE index whose column set is
 *    {alive, last_heartbeat_at}, next to (not instead of) 028's
 *    `idx_peer_alive (peer_id, alive)` and `idx_last_heartbeat`;
 *  - the two timer predicates the composite exists to serve — the liveness reap
 *    (`FederationSessionManager::reapDeadSessions()`, `alive = 1 AND
 *    last_heartbeat_at < ...`) and the retention sweep
 *    (`ServerReaper::sweepDeadFederationSessions()`, `alive = 0 AND
 *    last_heartbeat_at < ... ORDER BY last_heartbeat_at`) — list the new index
 *    in EXPLAIN's `possible_keys`: the structural fact the defect was missing.
 *    Before 069 the reap had no key leading on `alive` at all, so the
 *    dead-but-unpruned backlog rode every 60-second tick;
 *  - PRESENT arm: re-running 069 through the real runner over a schema that
 *    already has the index is a no-op (no duplicate key, no error);
 *  - MISSING arm: with the index gone, re-running 069 recreates it.
 *
 * Deliberately NOT asserted: the optimizer's chosen `key` — at test row counts
 * a full scan of an empty table is a legitimate choice and says nothing about
 * the index's production value (TokenPruneRealDbTest precedent).
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 */
#[Group('integration')]
final class FederationSessionReapIndexRealDbTest extends RealDatabaseTestCase
{
    private const MIGRATION = '069_federation_session_reap_index.sql';
    private const INDEX = 'idx_federation_sessions_alive_heartbeat';

    public function testTheChainLeavesOneAliveHeartbeatIndexBesideThe028Keys(): void
    {
        self::assertSame([self::INDEX], $this->aliveHeartbeatIndexes());

        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'federation_sessions'"
                . " AND INDEX_NAME IN ('" . self::INDEX . "', 'idx_peer_alive', 'idx_last_heartbeat')"
                . ' ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        );
        $shape = array_map(
            static fn (array $r): string => sprintf(
                '%s:%s:%s:%s',
                (string) $r['INDEX_NAME'],
                (string) $r['SEQ_IN_INDEX'],
                (string) $r['COLUMN_NAME'],
                (string) $r['NON_UNIQUE'],
            ),
            $rows,
        );
        self::assertSame(
            [
                self::INDEX . ':1:alive:1',
                self::INDEX . ':2:last_heartbeat_at:1',
                'idx_last_heartbeat:1:last_heartbeat_at:1',
                'idx_peer_alive:1:peer_id:1',
                'idx_peer_alive:2:alive:1',
            ],
            $shape,
        );
    }

    public function testBothTimerPredicatesCanUseTheComposite(): void
    {
        foreach (
            [
                // FederationSessionManager::reapDeadSessions() — the 60s tick.
                'SELECT id, peer_id FROM federation_sessions'
                    . ' WHERE alive = 1'
                    . "   AND last_heartbeat_at < DATE_SUB(NOW(), INTERVAL 60 SECOND)",
                // ServerReaper::sweepDeadFederationSessions() — the retention leg.
                'SELECT id FROM federation_sessions'
                    . ' WHERE alive = 0'
                    . '   AND last_heartbeat_at < NOW() - INTERVAL 1 DAY'
                    . ' ORDER BY last_heartbeat_at',
            ] as $select
        ) {
            // row(), not query(): the pooled driver's query() only fetches for
            // SELECT/SHOW and would return null for EXPLAIN.
            /** @var array<string, mixed>|false|null $plan */
            $plan = $this->db->row('EXPLAIN ' . $select);
            self::assertIsArray($plan);
            $keys = $plan['possible_keys'] ?? '';
            $possible = explode(',', is_string($keys) ? $keys : '');
            self::assertContains(self::INDEX, $possible, 'possible_keys for: ' . $select);
        }
    }

    public function testReplayOverAPresentIndexIsANoOp(): void
    {
        $this->forgetLedgerRow();

        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

        self::assertSame([self::MIGRATION], $executed);
        self::assertSame([self::INDEX], $this->aliveHeartbeatIndexes());
    }

    public function testReplayOverAMissingIndexRecreatesIt(): void
    {
        $this->db->query('ALTER TABLE federation_sessions DROP INDEX ' . self::INDEX);
        try {
            self::assertSame([], $this->aliveHeartbeatIndexes());
            $this->forgetLedgerRow();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::MIGRATION], $executed);
            self::assertSame([self::INDEX], $this->aliveHeartbeatIndexes());
        } finally {
            // The harness fingerprint hashes columns, not indexes, so a lost
            // index would NOT trigger a rebuild for the next test — restore it.
            if ($this->aliveHeartbeatIndexes() === []) {
                $this->db->query(
                    'ALTER TABLE federation_sessions ADD INDEX ' . self::INDEX . ' (alive, last_heartbeat_at)',
                );
            }
        }
    }

    private function forgetLedgerRow(): void
    {
        $this->db->query(
            'DELETE FROM `' . MigrationRunner::TRACKING_TABLE . '` WHERE filename = :f',
            ['f' => self::MIGRATION],
        );
    }

    /**
     * Index names on federation_sessions whose column set is exactly
     * {alive, last_heartbeat_at} — the same shape 069's guard probes.
     *
     * @return list<string>
     */
    private function aliveHeartbeatIndexes(): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'federation_sessions'"
                . ' GROUP BY INDEX_NAME'
                . " HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'alive,last_heartbeat_at'"
                . ' ORDER BY INDEX_NAME',
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['INDEX_NAME'], $rows));
    }
}
