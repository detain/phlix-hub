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
 * hub-tunnel-047 against a real InnoDB: migration 070's composite
 * `(claimed_by, expires_at)` index on `server_claims`, and both arms of its
 * replay guard.
 *
 *  - the full chain leaves exactly ONE index whose column set is
 *    {claimed_by, expires_at}, next to (not instead of) 002's
 *    `ix_server_claims_status_expires (status, expires_at)` and 052's
 *    `uk_server_claims_code_hash`;
 *  - the dedupe scan this index exists to serve
 *    (`ClaimRequestHandler::findExistingPendingClaim()`, `claimed_by IS NULL
 *    AND expires_at > ... ORDER BY created_at DESC LIMIT 50`) lists the new
 *    index in EXPLAIN's `possible_keys`: the structural fact the defect was
 *    missing. Before 070 the scan had no key leading on the claimed_by NULL
 *    equality at all, so every pairing request full-scanned the table;
 *  - the floor legs the finding names stay CORRECT under the new key: the
 *    pressure DELETE (`WHERE expires_at <= :now`) removes exactly the expired
 *    rows whether claimed or not, and the pre-INSERT COUNT
 *    (`SELECT COUNT(*) AS cnt FROM server_claims`) still counts the whole
 *    table — neither leg's plan was promised to change, both were promised
 *    to stay right;
 *  - PRESENT arm: re-running 070 through the real runner over a schema that
 *    already has the index is a no-op (no duplicate key, no error);
 *  - MISSING arm: with the index gone, re-running 070 recreates it.
 *
 * Deliberately NOT asserted: the optimizer's chosen `key` — at test row
 * counts a full scan of an empty table is a legitimate choice and says
 * nothing about the index's production value (TokenPruneRealDbTest
 * precedent).
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 */
#[Group('integration')]
final class ServerClaimsDedupeIndexRealDbTest extends RealDatabaseTestCase
{
    private const MIGRATION = '070_server_claims_dedupe_index.sql';
    private const INDEX = 'idx_server_claims_claimed_expires';

    public function testTheChainLeavesOneClaimedExpiresIndexBesideTheExistingKeys(): void
    {
        self::assertSame([self::INDEX], $this->claimedExpiresIndexes());

        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'server_claims'"
                . " AND INDEX_NAME IN ('" . self::INDEX . "', 'ix_server_claims_status_expires',"
                . " 'uk_server_claims_code_hash')"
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
                self::INDEX . ':1:claimed_by:1',
                self::INDEX . ':2:expires_at:1',
                'ix_server_claims_status_expires:1:status:1',
                'ix_server_claims_status_expires:2:expires_at:1',
                'uk_server_claims_code_hash:1:claim_code_hash:0',
            ],
            $shape,
        );
    }

    public function testTheDedupeScanCanUseTheComposite(): void
    {
        // ClaimRequestHandler::findExistingPendingClaim() — every pairing
        // request. Literal unix-time instead of the :now bind; possible_keys
        // is a structural fact independent of the value.
        $select = 'SELECT id FROM server_claims'
            . ' WHERE claimed_by IS NULL'
            . '   AND expires_at > 1735689600'
            . ' ORDER BY created_at DESC LIMIT 50';

        // row(), not query(): the pooled driver's query() only fetches for
        // SELECT/SHOW and would return null for EXPLAIN.
        /** @var array<string, mixed>|false|null $plan */
        $plan = $this->db->row('EXPLAIN ' . $select);
        self::assertIsArray($plan);
        $keys = $plan['possible_keys'] ?? '';
        $possible = explode(',', is_string($keys) ? $keys : '');
        self::assertContains(self::INDEX, $possible, 'possible_keys for: ' . $select);
    }

    public function testTheFloorDeleteAndCountRemainCorrectUnderTheNewKey(): void
    {
        $now = time();
        // Expired + unclaimed: reapable garbage.
        $this->insertClaim('expired-unclaimed', $now - 60, null, $now - 700);
        // Expired + claimed: a stale claimed row is ALSO reapable garbage —
        // the floor DELETE carries no claimed_by condition and must not start
        // sparing it because a new index happens to lead on that column.
        $this->insertClaim('expired-claimed', $now - 60, 'claimed-by-uuid', $now - 700);
        // Live + unclaimed: the only row both floor legs must still see.
        $this->insertClaim('live-unclaimed', $now + 600, null, $now);

        // The handler's floor legs verbatim (assertRoomForNewClaim /
        // countClaimRows), :now bind included.
        $pending = $this->countClaimRows();
        self::assertSame(3, $pending, 'COUNT is the unqualified whole-table aggregate');

        $this->db->query(
            'DELETE FROM server_claims WHERE expires_at <= :now',
            ['now' => $now],
        );
        self::assertSame(1, $this->countClaimRows(), 'the DELETE reaps exactly the expired rows');

        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT server_name FROM server_claims WHERE expires_at > :now',
            ['now' => $now],
        );
        self::assertSame(
            ['live-unclaimed'],
            array_map(static fn (array $r): string => $r['server_name'], $rows),
            'the surviving row is the live unclaimed pairing, by name',
        );
    }

    public function testReplayOverAPresentIndexIsANoOp(): void
    {
        $this->forgetLedgerRow();

        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

        self::assertSame([self::MIGRATION], $executed);
        self::assertSame([self::INDEX], $this->claimedExpiresIndexes());
    }

    public function testReplayOverAMissingIndexRecreatesIt(): void
    {
        $this->db->query('ALTER TABLE server_claims DROP INDEX ' . self::INDEX);
        try {
            self::assertSame([], $this->claimedExpiresIndexes());
            $this->forgetLedgerRow();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::MIGRATION], $executed);
            self::assertSame([self::INDEX], $this->claimedExpiresIndexes());
        } finally {
            // The harness fingerprint hashes columns, not indexes, so a lost
            // index would NOT trigger a rebuild for the next test — restore it.
            if ($this->claimedExpiresIndexes() === []) {
                $this->db->query(
                    'ALTER TABLE server_claims ADD INDEX ' . self::INDEX . ' (claimed_by, expires_at)',
                );
            }
        }
    }

    /**
     * One server_claims row in the shape the handler's own INSERT writes
     * (052 hash column, 030 unix-time stamps, 007 claimed_by); the
     * claim_code_hash is derived from the marker so rows never collide.
     */
    private function insertClaim(string $marker, int $expiresAt, ?string $claimedBy, int $createdAt): void
    {
        $this->db->query(
            'INSERT INTO server_claims
                (id, claim_code_hash, server_name, version, jwks_json, hostname_candidates_json,
                 public_key_jwk, protocol_version, claimed_by, expires_at, created_at)
             VALUES (:id, :claim_code_hash, :server_name, :version, :jwks, :hosts, :jwk, :pv, :claimed_by, :exp, :now)',
            [
                'id' => 'claim-' . $marker,
                'claim_code_hash' => hash('sha256', $marker),
                'server_name' => $marker,
                'version' => '0.12.0',
                'jwks' => '{}',
                'hosts' => '[]',
                'jwk' => json_encode(['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'aaa'], JSON_THROW_ON_ERROR),
                'pv' => 'v1',
                'claimed_by' => $claimedBy,
                'exp' => $expiresAt,
                'now' => $createdAt,
            ],
        );
    }

    /**
     * The handler's floor COUNT verbatim (countClaimRows).
     */
    private function countClaimRows(): int
    {
        /** @var list<array<string, mixed>> $countRows */
        $countRows = $this->db->query('SELECT COUNT(*) AS cnt FROM server_claims', []);
        /** @var mixed $count */
        $count = $countRows[0]['cnt'] ?? null;

        return is_numeric($count) ? (int) $count : 0;
    }

    private function forgetLedgerRow(): void
    {
        $this->db->query(
            'DELETE FROM `' . MigrationRunner::TRACKING_TABLE . '` WHERE filename = :f',
            ['f' => self::MIGRATION],
        );
    }

    /**
     * Index names on server_claims whose column set is exactly
     * {claimed_by, expires_at} — the same shape 070's guard probes.
     *
     * @return list<string>
     */
    private function claimedExpiresIndexes(): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'server_claims'"
                . ' GROUP BY INDEX_NAME'
                . " HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'claimed_by,expires_at'"
                . ' ORDER BY INDEX_NAME',
        );

        return array_values(array_map(static fn (array $r): string => (string) $r['INDEX_NAME'], $rows));
    }
}
