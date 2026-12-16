<?php

/**
 * Phlix hub component: OAuth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\OAuth;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthTokenService;
use Workerman\MySQL\Connection;

/**
 * SH-053 (review hub__dba-code #3): the three OAuth stores' pruners speak the
 * two-phase keyed-sweep protocol — one {@see \Phlix\Hub\Common\Database\KeySweeper}
 * batch per arm, never a wide unbounded `DELETE` (Minor 42's law, extended
 * from the relay/MCP stores to the OAuth siblings).
 *
 * phlix-hub-identity-011 extends the SAME protocol to the OAuth family's
 * keyed revocation: `OAuthTokenService::revokeForClient()` stamps
 * `revoked_at` through a two-phase PK batch (non-locking key SELECT, then a
 * PK-IN UPDATE, drained to exhaustion), pinned here by the
 * `RevokeForClientKeyedSweep` arms — including the static pins on migration
 * 062, the client_id-leading index that makes the key read a range scan.
 *
 * The integration behaviour tests (OAuthPruneTimerTest,
 * AuthorizationCodeFlowTest) stay agnostic to HOW rows leave the table; this
 * file pins the HOW, mirroring ClientRelayTokenServiceTest's protocol arms:
 * exact statement sequences, batch ceiling, and the shape-not-value rule that
 * the fake never re-derives predicates.
 *
 * @package Phlix\Hub\Tests\Unit\OAuth
 */
final class OAuthPruneKeyedSweepTest extends TestCase
{
    /**
     * @var list<string> Captured statement texts.
     */
    private array $sqls = [];

    /**
     * @var list<array<string, mixed>|null> Captured bind params, aligned with $sqls.
     */
    private array $binds = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->sqls = [];
        $this->binds = [];
    }

    public function testTokenPruneSweepsTheTwoArmsAsSeparateKeyedBatches(): void
    {
        $service = new OAuthTokenService($this->makeFakeDb([
            'SELECT id FROM oauth_tokens WHERE expires_at < NOW() - INTERVAL 1 DAY ORDER BY id LIMIT 1000'
                => [['id' => 'tok-expired']],
            'SELECT id FROM oauth_tokens'
                . ' WHERE revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 1 DAY'
                . ' ORDER BY id LIMIT 1000'
                => [['id' => 'tok-revoked'], ['id' => 'tok-revoked-2']],
        ]));

        self::assertSame(3, $service->pruneExpired(), 'one batch row on arm A, two on arm B');
        self::assertSame(
            [
                'SELECT id FROM oauth_tokens WHERE expires_at < NOW() - INTERVAL 1 DAY ORDER BY id LIMIT 1000',
                'DELETE FROM oauth_tokens WHERE id IN (:id_0)',
                'SELECT id FROM oauth_tokens'
                    . ' WHERE revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 1 DAY'
                    . ' ORDER BY id LIMIT 1000',
                'DELETE FROM oauth_tokens WHERE id IN (:id_0, :id_1)',
            ],
            $this->sqls,
            'each arm must be its own non-locking key SELECT then a PK-named DELETE'
                . ' — the OR-fused wide DELETE must not return',
        );
        self::assertSame(['id_0' => 'tok-expired'], $this->binds[1]);
        self::assertSame(
            ['id_0' => 'tok-revoked', 'id_1' => 'tok-revoked-2'],
            $this->binds[3],
        );
    }

    public function testCodePruneSweepsTheSingleExpiryArm(): void
    {
        $service = new AuthorizationCodeService($this->makeFakeDb([
            'SELECT id FROM oauth_authorization_codes'
                . ' WHERE expires_at < NOW() - INTERVAL 1 DAY ORDER BY id LIMIT 1000'
                => [['id' => 'code-spent']],
        ]));

        self::assertSame(1, $service->pruneExpired());
        self::assertSame(
            [
                'SELECT id FROM oauth_authorization_codes'
                    . ' WHERE expires_at < NOW() - INTERVAL 1 DAY ORDER BY id LIMIT 1000',
                'DELETE FROM oauth_authorization_codes WHERE id IN (:id_0)',
            ],
            $this->sqls,
        );
    }

    public function testConsentPruneSweepsExpiryAndConsumedArmsSeparately(): void
    {
        $service = new ConsentTicketService($this->makeFakeDb([
            'SELECT id FROM oauth_consent_requests'
                . ' WHERE expires_at < NOW() - INTERVAL 1 DAY ORDER BY id LIMIT 1000'
                => [],
            'SELECT id FROM oauth_consent_requests'
                . ' WHERE consumed_at IS NOT NULL ORDER BY id LIMIT 1000'
                => [['id' => 'ticket-burned']],
        ]));

        self::assertSame(1, $service->pruneExpired());
        self::assertSame(
            [
                'SELECT id FROM oauth_consent_requests'
                    . ' WHERE expires_at < NOW() - INTERVAL 1 DAY ORDER BY id LIMIT 1000',
                'SELECT id FROM oauth_consent_requests'
                    . ' WHERE consumed_at IS NOT NULL ORDER BY id LIMIT 1000',
                'DELETE FROM oauth_consent_requests WHERE id IN (:id_0)',
            ],
            $this->sqls,
            'an empty key SELECT must short-circuit phase 2 (no DELETE for a zero batch)',
        );
    }

    public function testIdleTickTouchesEveryArmButDeletesNothing(): void
    {
        $service = new OAuthTokenService($this->makeFakeDb([]));

        self::assertSame(0, $service->pruneExpired());
        self::assertCount(
            2,
            $this->sqls,
            'the healthy steady tick is exactly one key SELECT per arm and zero DELETEs',
        );
    }

    // ------------------------------------------------------------------
    // identity-011: the keyed revocation family — same protocol, UPDATE
    // instead of DELETE, drained across successive batches.
    // ------------------------------------------------------------------

    public function testRevokeForClientKeyedSweepIsTwoPhaseAndBatchBounded(): void
    {
        $service = new OAuthTokenService($this->makeFakeDb([
            'SELECT id FROM oauth_tokens WHERE client_id = :client_id AND revoked_at IS NULL'
                . ' ORDER BY id LIMIT 1000'
                => [['id' => 'tok-live-1'], ['id' => 'tok-live-2']],
        ]));

        self::assertSame(2, $service->revokeForClient('client-abc'));
        self::assertSame(
            [
                'SELECT id FROM oauth_tokens WHERE client_id = :client_id AND revoked_at IS NULL'
                    . ' ORDER BY id LIMIT 1000',
                'UPDATE oauth_tokens SET revoked_at = NOW() WHERE id IN (:id_0, :id_1)',
            ],
            $this->sqls,
            'a short batch must be ONE key SELECT then ONE PK-IN stamp — no wide'
                . ' UPDATE ... WHERE client_id = ? may remain, and a short batch ends the drain',
        );
        self::assertSame(['client_id' => 'client-abc'], $this->binds[0]);
        self::assertSame(
            ['id_0' => 'tok-live-1', 'id_1' => 'tok-live-2'],
            $this->binds[1],
        );
    }

    public function testRevokeForClientKeyedSweepEmptyClientNeverTouchesTheTable(): void
    {
        $service = new OAuthTokenService($this->makeFakeDb([]));

        self::assertSame(0, $service->revokeForClient(''));
        self::assertSame([], $this->sqls, 'the empty guard must short-circuit before any SQL');
    }

    public function testRevokeForClientKeyedSweepIdleTickSelectsOnceAndStampsNothing(): void
    {
        $service = new OAuthTokenService($this->makeFakeDb([]));

        self::assertSame(0, $service->revokeForClient('client-none'));
        self::assertCount(
            1,
            $this->sqls,
            'a client with no live tokens is one non-locking key SELECT and zero UPDATEs',
        );
    }

    /**
     * The drain is the decommission contract: a FULL batch (the
     * PRUNE_BATCH_SIZE ceiling) must be followed by the next batch, and the
     * sweep only stops on a short batch or an empty key read — so
     * `oauth:client:disable --revoke-tokens` can report a complete cut-off.
     * The stateful fake answers successive key SELECTs from a queue (the
     * text-keyed {@see self::makeFakeDb()} answers every repeat identically
     * and could never express batch 2).
     */
    public function testRevokeForClientKeyedSweepDrainsSuccessiveFullBatches(): void
    {
        $full = array_map(
            static fn (int $i): array => ['id' => sprintf('tok-%04d', $i)],
            range(1, 1000),
        );
        $db = $this->createMock(Connection::class);
        /** @var list<list<array<string, mixed>>> $batchQueue successive SELECT batches, drained in order */
        $batchQueue = [$full, [['id' => 'tok-tail']]];
        $selects = 0;
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             * @return list<array<string, mixed>>|int
             */
            function (string $sql, ?array $params = null) use ($batchQueue, &$selects): array|int {
                $this->sqls[] = $sql;
                $this->binds[] = $params;

                if (str_starts_with($sql, 'SELECT ')) {
                    return $batchQueue[$selects++] ?? [];
                }
                if (str_starts_with($sql, 'UPDATE ')) {
                    return substr_count($sql, ':id_');
                }

                $this->fail('unexpected SQL in fake: ' . $sql);
            }
        );

        $service = new OAuthTokenService($db);

        self::assertSame(1001, $service->revokeForClient('client-bulk'));
        self::assertSame(
            [
                'SELECT',
                'UPDATE',
                'SELECT',
                'UPDATE',
            ],
            array_map(
                static fn (string $sql): string => substr($sql, 0, strcspn($sql, ' ')),
                $this->sqls,
            ),
            'exactly one key SELECT / PK stamp pair per non-final batch, and the'
                . ' short batch must not trigger a further SELECT',
        );
        self::assertSame(1000, substr_count($this->sqls[1], ':id_'), 'batch one stamps the full ceiling');
        self::assertStringContainsString('WHERE id IN (:id_0)', $this->sqls[3]);
    }

    // ------------------------------------------------------------------
    // Static pins on the migration that makes the key read a range scan
    // (identity-011). Text-level so the unit suite catches drift without
    // a live InnoDB.
    // ------------------------------------------------------------------

    public function testRevokeForClientKeyedSweepMigrationPinsTheClientIdLeadingIndex(): void
    {
        $sql = self::migrationSql(
            __DIR__ . '/../../../migrations/062_oauth_tokens_client_id_index.sql',
        );

        self::assertStringStartsWith('-- migration: 062_oauth_tokens_client_id_index', $sql);
        self::assertStringContainsString(
            "'ALTER TABLE oauth_tokens ADD INDEX idx_oauth_tokens_client_id (client_id)'",
            $sql,
            'the index must lead on client_id ALONE — it serves the revokeForClient key read',
        );
        self::assertStringContainsString('FROM information_schema.STATISTICS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'oauth_tokens'", $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'client_id'",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_oauth_client_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);

        $code = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        self::assertDoesNotMatchRegularExpression('/\bDROP\b/i', $code);
        self::assertDoesNotMatchRegularExpression('/\bIF\s+(NOT\s+)?EXISTS\b/i', $code);
        self::assertDoesNotMatchRegularExpression('/ALGORITHM\s*=\s*COPY|LOCK\s*=\s*(SHARED|EXCLUSIVE)/i', $code);
        self::assertDoesNotMatchRegularExpression('/\b(GRANT|SUPER|PARTITION)\b/i', $code);
    }

    /**
     * 045's `idx_oauth_tokens_user_client (user_id, client_id)` must NOT
     * satisfy the guard probe: its alphabetised column concatenation is
     * 'client_id,user_id', not 'client_id' — the composite cannot range a
     * predicate that leaves the leading column free, which is the defect.
     */
    public function testRevokeForClientKeyedSweepMigrationProbeIsNotSatisfiedByThe045Composite(): void
    {
        $base = self::migrationSql(
            __DIR__ . '/../../../migrations/045_oauth_authorization_server.sql',
        );

        self::assertSame(
            1,
            preg_match('/INDEX\s+idx_oauth_tokens_user_client\s*\(([^)]*)\)/', $base, $m),
            '045 must still declare idx_oauth_tokens_user_client',
        );
        if (!isset($m[1])) {
            self::fail('045 idx_oauth_tokens_user_client column list must capture');
        }
        $columns = array_map('trim', explode(',', $m[1]));
        sort($columns);

        self::assertSame(['client_id', 'user_id'], $columns);
        self::assertNotSame('client_id', implode(',', $columns));
    }

    private static function migrationSql(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    // ------------------------------------------------------------------
    // Fake Connection: answers seeded key-SELECT results verbatim and
    // resolves phase-2 DELETEs/UPDATEs from their bound PKs only.
    // ------------------------------------------------------------------

    /**
     * @param array<string, list<array<string, string>>> $keySelectAnswers
     */
    private function makeFakeDb(array $keySelectAnswers): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             * @return list<array<string, mixed>>|int
             */
            function (string $sql, ?array $params = null) use ($keySelectAnswers): array|int {
                $this->sqls[] = $sql;
                $this->binds[] = $params;

                if (str_starts_with($sql, 'SELECT ')) {
                    return $keySelectAnswers[$sql] ?? [];
                }
                if (str_starts_with($sql, 'DELETE FROM ')) {
                    return substr_count($sql, ':id_');
                }
                if (str_starts_with($sql, 'UPDATE ')) {
                    return substr_count($sql, ':id_');
                }

                $this->fail('unexpected SQL in fake: ' . $sql);
            }
        );

        return $db;
    }
}
