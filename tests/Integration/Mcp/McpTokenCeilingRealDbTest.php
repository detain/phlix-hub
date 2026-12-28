<?php

/**
 * Phlix hub test: Integration.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Mcp;

use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpTokenLimitExceededException;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use Workerman\MySQL\Connection;

/**
 * S-identity-024 (finding hub-identity-027) against a real InnoDB with the
 * real 044 schema: the MCP standing-token ceiling is enforced BY THE WRITE.
 *
 * The unit venue (McpTokenServiceTest) pins the statement shape and the
 * driver's landed-vs-null contract under a doubled Connection. What only a
 * real database can prove is the two properties the finding is actually
 * about:
 *
 *  - the guarded `INSERT ... SELECT ... WHERE cnt < 20` binds as ONE
 *    statement on the wire (no 1093 same-table subquery rejection, no HY093
 *    duplicate-name bind failure on the vendored positional driver) and
 *    enforces the bound single-threaded: the 20th standing token lands, the
 *    21st is refused and writes nothing;
 *  - under GENUINE two-process contention at the boundary — both mints
 *    starting from 19 standing tokens, their guarded INSERTs overlapping in
 *    time on the same user's index range — exactly ONE lands. The old
 *    check-then-insert shape is precisely what this leg convicts: two
 *    racing COUNT probes could both see 19 and both write.
 *  - dark rows never occupy a slot against real TIMESTAMP arithmetic: a
 *    user who revokes one of twenty can mint again immediately.
 *
 * The concurrency leg uses the estate's child-process idiom
 * ({@see \Phlix\Hub\Tests\Integration\Common\RateLimit\Fixtures\concurrent_hit_worker.php}):
 * real MySQL sessions, a shared near-future start epoch, a bounded
 * microtime busy-wait. No coroutines inside PHPUnit (the nested-Swoole
 * shutdown segfault the fixtures avoid).
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 * @package Phlix\Hub\Tests\Integration\Mcp
 */
#[Group('integration')]
final class McpTokenCeilingRealDbTest extends RealDatabaseTestCase
{
    private const USER_ID = '11111111-2222-4333-8444-cccccccccccc';

    public function testTheGuardedInsertEnforcesTheCeilingSingleThreaded(): void
    {
        $service = new McpTokenService($this->db);

        // 19 standing tokens: the last slot is still open.
        for ($i = 0; $i < McpTokenService::MAX_ACTIVE_TOKENS_PER_USER - 1; $i++) {
            $this->seedActiveToken($i);
        }
        self::assertSame(19, $this->countActiveTokens());

        $twentieth = $service->mint(self::USER_ID, 'the twentieth', McpScopes::all());
        self::assertSame(20, $this->countActiveTokens(), 'the 20th standing token lands');
        self::assertStringStartsWith(McpTokenService::TOKEN_PREFIX, $twentieth['token']);

        // The 21st: the guard's WHERE matches nothing, the INSERT writes zero
        // rows, and the typed refusal is what the caller sees.
        $refused = false;
        try {
            $service->mint(self::USER_ID, 'one too many', McpScopes::all());
        } catch (McpTokenLimitExceededException $failure) {
            $refused = true;
            self::assertStringContainsString('20 active tokens', $failure->getMessage());
        }
        self::assertTrue($refused, 'mint at the ceiling must refuse against real MySQL');
        self::assertSame(20, $this->countActiveTokens(), 'the refusal wrote no row');

        // Cutting one frees the slot: revocation is the documented remedy and
        // it works against the same guarded write.
        self::assertTrue(
            $service->revokeForUser(self::USER_ID, $twentieth['id']),
            'the twentieth row must be revocable by its owner',
        );
        $afterRelease = $service->mint(self::USER_ID, 'after a release', McpScopes::all());
        self::assertSame(20, $this->countActiveTokens(), 'the freed slot accepts exactly one mint');
        self::assertNotSame($twentieth['token'], $afterRelease['token']);
    }

    public function testExpiredRowsFreeSlotsInTheGuardCount(): void
    {
        // 18 active + 2 EXPIRED rows: the guard counts only the standing
        // condition validate() enforces, so a dark row never occupies a slot
        // and the 20th ACTIVE mint still lands.
        for ($i = 0; $i < 18; $i++) {
            $this->seedActiveToken($i);
        }
        $this->seedExpiredToken('eeeeeeee-0000-4000-8000-000000000001');
        $this->seedExpiredToken('eeeeeeee-0000-4000-8000-000000000002');

        $service = new McpTokenService($this->db);
        $minted = $service->mint(self::USER_ID, 'against dark rows', McpScopes::all());

        self::assertStringStartsWith(McpTokenService::TOKEN_PREFIX, $minted['token']);
        self::assertSame(19, $this->countActiveTokens(), 'expired seeds never entered the count');
    }

    #[Group('slow')]
    public function testTwoParallelMintsAtTheBoundaryLandExactlyOne(): void
    {
        // Seed to 19 — one slot open — then race two independent OS processes
        // (two real MySQL sessions) through production mint(). InnoDB
        // serialises the rival guarded scans on this user's range: the loser
        // resumes after the winner's commit, counts 20, and writes nothing.
        // The pre-cure check-then-insert shape is convicted by this leg: two
        // probes both reading 19 would both land and leave 21 rows.
        for ($i = 0; $i < McpTokenService::MAX_ACTIVE_TOKENS_PER_USER - 1; $i++) {
            $this->seedActiveToken($i);
        }
        self::assertSame(19, $this->countActiveTokens());

        $worker = __DIR__ . '/Fixtures/mcp_mint_worker.php';
        self::assertFileExists($worker);

        // Shared near-future start epoch so both guarded INSERTs overlap.
        $startEpoch = microtime(true) + 0.4;

        $env = [
            'HUB_TEST_DB_HOST'     => (string) getenv('HUB_TEST_DB_HOST'),
            'HUB_TEST_DB_PORT'     => (string) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            'HUB_TEST_DB_USER'     => (string) getenv('HUB_TEST_DB_USER'),
            'HUB_TEST_DB_PASSWORD' => (string) getenv('HUB_TEST_DB_PASSWORD'),
            'HUB_TEST_DB_NAME'     => (string) getenv('HUB_TEST_DB_NAME'),
            'PATH'                 => (string) (getenv('PATH') ?: ''),
        ];

        /** @var list<array{proc: resource, pipes: array<int, resource>}> $running */
        $running = [];
        for ($i = 0; $i < 2; $i++) {
            $cmd = [
                PHP_BINARY,
                $worker,
                self::USER_ID,
                'race-' . $i,
                sprintf('%.6f', $startEpoch),
            ];
            $pipes = [];
            $proc = proc_open(
                $cmd,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
                $env,
            );
            self::assertIsResource($proc, 'Failed to launch concurrent minter.');
            $running[] = ['proc' => $proc, 'pipes' => $pipes];
        }

        $verdicts = [];
        foreach ($running as $idx => $entry) {
            $stdout = stream_get_contents($entry['pipes'][1]);
            $stderr = stream_get_contents($entry['pipes'][2]);
            fclose($entry['pipes'][1]);
            fclose($entry['pipes'][2]);
            $exit = proc_close($entry['proc']);
            if ($exit !== 0 || !is_string($stdout)) {
                $this->fail(
                    "minter {$idx} died: exit={$exit} stdout=" . trim((string) $stdout)
                    . ' stderr=' . trim((string) $stderr),
                );
            }
            $verdicts[] = trim($stdout);
        }

        // The verdict-to-writer mapping is exactly what the race decides, so
        // compare the SORTED multiset: one landed, one refused, whichever
        // process won the boundary.
        sort($verdicts);
        self::assertSame(
            ['landed', 'refused'],
            $verdicts,
            'two parallel mints at the 20 boundary must land exactly one — '
                . 'the ceiling is firm, not advisory',
        );
        self::assertSame(
            McpTokenService::MAX_ACTIVE_TOKENS_PER_USER,
            $this->countActiveTokens(),
            'exactly one row crossed the boundary',
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Seed one ACTIVE (unrevoked, unexpired) mcp_tokens row directly — the
     * harness starts every test from an empty data set and mcp_tokens
     * carries no users FK (044), so no parent row is needed.
     */
    private function seedActiveToken(int $index): void
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO mcp_tokens (id, token_hash, user_id, name, scopes, expires_at)'
                . ' VALUES (:id, :hash, :uid, :name, :scopes, NOW() + INTERVAL 3600 SECOND)',
            [
                'id' => $id,
                'hash' => hash('sha256', 'ceiling-seed-' . $index . '-' . $id),
                'uid' => self::USER_ID,
                'name' => 'seed-' . $index,
                'scopes' => McpScopes::SERVERS_READ,
            ],
        );
    }

    /** Seed one EXPIRED row: a dark row that must never occupy a slot. */
    private function seedExpiredToken(string $id): void
    {
        $this->db->query(
            'INSERT INTO mcp_tokens (id, token_hash, user_id, name, scopes, expires_at)'
                . ' VALUES (:id, :hash, :uid, :name, :scopes, NOW() - INTERVAL 3600 SECOND)',
            [
                'id' => $id,
                'hash' => hash('sha256', 'ceiling-dark-' . $id),
                'uid' => self::USER_ID,
                'name' => 'dark',
                'scopes' => McpScopes::SERVERS_READ,
            ],
        );
    }

    /** How many ACTIVE tokens the ceiling user holds right now. */
    private function countActiveTokens(): int
    {
        $rows = Narrow::rows($this->db->query(
            'SELECT COUNT(*) AS cnt FROM mcp_tokens'
                . ' WHERE user_id = :uid AND revoked_at IS NULL AND expires_at > NOW()',
            ['uid' => self::USER_ID],
        ));

        return Narrow::castInt($rows[0]['cnt']);
    }
}
