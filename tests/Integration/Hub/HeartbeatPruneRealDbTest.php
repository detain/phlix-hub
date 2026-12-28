<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * hub-tunnel-016 against a real InnoDB with the real 002 schema: the semantic
 * proof that the set-based retention prune keeps EXACTLY the most-recent-k
 * rows per server, fleet-wide, in one sweep.
 *
 * The unit twins ({@see \Phlix\Hub\Tests\Unit\Hub\HeartbeatHandlerTest}) fake
 * the driver — they pin the STATEMENT COUNT (the N+1 cure: two statements per
 * tick regardless of server count) and the discovery SQL's retain-k SHAPE.
 * Only a real database proves the ranking's SEMANTICS:
 *
 *  - a server with more than k rows loses exactly its oldest overflow,
 *  - a server with EXACTLY k rows survives untouched (the boundary the old
 *    COUNT probe short-circuited, now folded into `rn > :keep_last`),
 *  - a server with fewer than k rows survives untouched,
 *  - one tick prunes across ALL servers at once (the PARTITION BY is real),
 *  - the second tick is a clean zero,
 *  - the double-nested ranked derived table is accepted by MySQL 8 exactly as
 *    the old per-server ring-delete relied on (DELETE target appearing inside
 *    a MATERIALIZED subquery of the same table).
 *
 * Deliberately NOT asserted: EXPLAIN index-choice — at these row counts the
 * optimizer may legitimately full-scan the derived table, which says nothing
 * about the `ix_server_heartbeats_server_time` index's production value.
 *
 * The twin sweep in {@see \Phlix\Hub\ServerReaper::sweepHeartbeats()} purges a
 * DIFFERENT law (time-based retention) and is covered by its own tests; this
 * file proves only the per-server row window.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 */
#[Group('integration')]
final class HeartbeatPruneRealDbTest extends RealDatabaseTestCase
{
    private const USER_ID = '11111111-2222-4333-8444-hhhh00000001';
    private const SERVER_A = '11111111-2222-4333-8444-shhh0000000a';
    private const SERVER_B = '11111111-2222-4333-8444-shhh0000000b';
    private const SERVER_C = '11111111-2222-4333-8444-shhh0000000c';

    private const KEEP_LAST = 3;

    public function testSetBasedPruneKeepsExactlyTheMostRecentKRowsPerServer(): void
    {
        $this->seedUser();
        $this->seedServer(self::SERVER_A, 'prune-a');
        $this->seedServer(self::SERVER_B, 'prune-b');
        $this->seedServer(self::SERVER_C, 'prune-c');

        // Server A: 7 rows, one per distinct older second (a0 newest … a6 oldest)
        // → keep a0,a1,a2; prune a3,a4,a5,a6.
        for ($i = 0; $i < 7; $i++) {
            $this->insertHeartbeat(self::SERVER_A, $i, $i * 60);
        }
        // Server B: exactly KEEP_LAST rows → all survive (boundary).
        for ($i = 0; $i < self::KEEP_LAST; $i++) {
            $this->insertHeartbeat(self::SERVER_B, $i, $i * 60);
        }
        // Server C: fewer than KEEP_LAST → survives.
        $this->insertHeartbeat(self::SERVER_C, 0, 0);

        $handler = $this->createHandler();

        self::assertSame(
            4,
            $handler->pruneAllServerHeartbeats(self::KEEP_LAST),
            'only server A overflows the window: ranks 4..7 go, fleet-wide in ONE sweep',
        );

        self::assertSame(
            ['hb-a-0', 'hb-a-1', 'hb-a-2', 'hb-b-0', 'hb-b-1', 'hb-b-2', 'hb-c-0'],
            $this->remainingHeartbeatIds(),
            'each server keeps exactly its newest KEEP_LAST rows',
        );

        self::assertSame(
            0,
            $handler->pruneAllServerHeartbeats(self::KEEP_LAST),
            'second tick must be a clean zero',
        );
    }

    private function createHandler(): HeartbeatHandler
    {
        return new HeartbeatHandler(
            $this->db,
            $this->createMock(EnrollmentJwtService::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(60, 30),
        );
    }

    private function seedUser(): void
    {
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash)'
                . ' VALUES (:id, :username, :email, :pwd)',
            [
                'id' => self::USER_ID,
                'username' => 'heartbeat-prune-user',
                'email' => 'heartbeat-prune@example.com',
                'pwd' => password_hash('irrelevant', PASSWORD_ARGON2ID),
            ],
        );
    }

    private function seedServer(string $id, string $name): void
    {
        $this->db->query(
            'INSERT INTO servers
                (id, user_id, server_name, version, public_key_jwk, last_seen_at, status,
                 hostname_candidates_json, created_at)
             VALUES
                (:id, :user_id, :server_name, :version, :public_key_jwk, NOW(),
                 :status, :hostname_candidates_json, NOW())',
            [
                'id' => $id,
                'user_id' => self::USER_ID,
                'server_name' => $name,
                'version' => '1.0.0',
                'public_key_jwk' => json_encode([
                    'kty' => 'OKP',
                    'crv' => 'Ed25519',
                    'x' => rtrim(strtr(base64_encode(str_repeat("\x01", 32)), '+/', '-_'), '='),
                ], JSON_THROW_ON_ERROR),
                'status' => 'online',
                'hostname_candidates_json' => json_encode([$name . '.example.com'], JSON_THROW_ON_ERROR),
            ],
        );
    }

    /**
     * One heartbeat row: distinct id, distinct second (newest = index 0), so
     * the ranking never depends on the id tie-break here.
     */
    private function insertHeartbeat(string $serverId, int $index, int $ageSeconds): void
    {
        $slot = strtolower(substr($serverId, -1));
        $this->db->query(
            'INSERT INTO server_heartbeats
                (id, server_id, version, uptime_seconds, active_sessions,
                 active_transcodes, hostname_candidates_json, received_at)
             VALUES
                (:id, :server_id, :version, :uptime, 0, 0, :hosts,'
                . ' NOW() - INTERVAL :age SECOND)',
            [
                'id' => sprintf('hb-%s-%d', $slot, $index),
                'server_id' => $serverId,
                'version' => '1.0.0',
                'uptime' => $index,
                'hosts' => '[]',
                'age' => $ageSeconds,
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function remainingHeartbeatIds(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query('SELECT id FROM server_heartbeats ORDER BY id');

        $ids = [];
        foreach ($rows as $row) {
            $raw = $row['id'];
            if (!is_string($raw)) {
                throw new \RuntimeException('heartbeat id column must be a string, got: ' . gettype($raw));
            }
            $ids[] = $raw;
        }

        return $ids;
    }
}
