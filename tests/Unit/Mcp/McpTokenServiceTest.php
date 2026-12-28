<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Mcp;

use PDOException;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpTokenLimitExceededException;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Shared\Database\MysqlError;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_slice;
use function hash;
use function preg_match;
use function sprintf;
use function str_contains;
use function strlen;
use function time;

/**
 * Unit tests for {@see McpTokenService}.
 *
 * @package Phlix\Hub\Tests\Unit\Mcp
 */
final class McpTokenServiceTest extends TestCase
{
    public function testMintPersistsOnlyAHashNeverThePlaintext(): void
    {
        $db = $this->createMock(Connection::class);

        /** @var array<string, mixed> $captured */
        $captured = [];
        // S-identity-024: the ceiling now rides INSIDE the write — mint is a
        // SINGLE self-guarding INSERT ... SELECT, so the double sees one
        // query. The driver's answer for a landed insert on this
        // auto-increment-less CHAR(36) table is the string '0'
        // (lastInsertId), which is what the fake hands back.
        $db->expects(self::exactly(1))
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$captured): string {
                self::assertStringContainsString('INSERT INTO mcp_tokens', $sql);
                self::assertStringContainsString('COUNT(*) AS cnt', $sql);
                $captured = $params;

                return '0';
            });

        $minted = (new McpTokenService($db))->mint('user-1', 'Claude Desktop', McpScopes::all());

        self::assertSame(hash('sha256', $minted['token']), $captured['token_hash']);
        self::assertNotSame($minted['token'], $captured['token_hash']);
        self::assertSame('user-1', $captured['user_id']);
        self::assertSame('Claude Desktop', $captured['name']);

        // Nothing resembling the plaintext reaches the database.
        foreach ($captured as $value) {
            self::assertNotSame($minted['token'], $value);
        }
    }

    public function testAMintedTokenCarriesThePrefixAndEnoughEntropy(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn('0');
        $service = new McpTokenService($db);

        $a = $service->mint('user-1', '', McpScopes::all())['token'];
        $b = $service->mint('user-1', '', McpScopes::all())['token'];

        self::assertStringStartsWith(McpTokenService::TOKEN_PREFIX, $a);
        self::assertNotSame($a, $b);
        // Prefix + 64 hex chars = 256 bits of CSPRNG material.
        self::assertSame(strlen(McpTokenService::TOKEN_PREFIX) + 64, strlen($a));
        self::assertTrue(McpTokenService::looksLikeMcpToken($a));
        self::assertFalse(McpTokenService::looksLikeMcpToken('eyJhbGciOiJIUzI1NiJ9.x'));
    }

    public function testMintDropsUnknownScopesRatherThanStoringThem(): void
    {
        $db = $this->createMock(Connection::class);
        /** @var array<string, mixed> $captured */
        $captured = [];
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params) use (&$captured): string {
                $captured = $params;

                return '0';
            },
        );

        $minted = (new McpTokenService($db))->mint('user-1', '', [McpScopes::SERVERS_READ, 'admin:*']);

        self::assertSame([McpScopes::SERVERS_READ], $minted['scopes']);
        self::assertSame(McpScopes::SERVERS_READ, $captured['scopes']);
    }

    public function testTheDefaultTtlIsLongButFinite(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn('0');

        $before = time();
        $minted = (new McpTokenService($db))->mint('user-1', '', McpScopes::all());

        self::assertGreaterThan($before, $minted['expires_at']);
        self::assertSame($before + McpTokenService::DEFAULT_TTL_SECONDS, $minted['expires_at']);
        // "Long" means months, not forever: a perpetual token is not on offer.
        self::assertGreaterThan(30 * 86400, McpTokenService::DEFAULT_TTL_SECONDS);
        self::assertLessThan(400 * 86400, McpTokenService::DEFAULT_TTL_SECONDS);
    }

    public function testANonPositiveTtlFallsBackToTheDefault(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn('0');

        $before = time();
        $minted = (new McpTokenService($db, 0))->mint('user-1', '', McpScopes::all());

        self::assertSame($before + McpTokenService::DEFAULT_TTL_SECONDS, $minted['expires_at']);
    }

    public function testValidateRequiresAnActiveUnexpiredUnrevokedRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params): array {
                self::assertStringContainsString('FROM mcp_tokens', $sql);
                self::assertStringContainsString('revoked_at IS NULL', $sql);
                self::assertStringContainsString('expires_at > NOW()', $sql);
                self::assertSame(hash('sha256', 'phlix-mcp-abc'), $params['token_hash']);

                return [[
                    'id' => 'row-1',
                    'user_id' => 'user-1',
                    'scopes' => McpScopes::SERVERS_READ . ' ' . McpScopes::LIBRARY_READ,
                ]];
            });

        $token = (new McpTokenService($db))->validate('phlix-mcp-abc');

        self::assertNotNull($token);
        self::assertSame('row-1', $token->id);
        self::assertSame('user-1', $token->userId);
        self::assertTrue($token->hasScope(McpScopes::LIBRARY_READ));
        self::assertFalse($token->hasScope(McpScopes::PLAYBACK_READ));
    }

    #[DataProvider('unusableRowProvider')]
    public function testValidateFailsClosed(mixed $rows): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn($rows);

        self::assertNull((new McpTokenService($db))->validate('phlix-mcp-abc'));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableRowProvider(): array
    {
        return [
            'no rows' => [[]],
            'not an array' => [false],
            'row is not an array' => [['nonsense']],
            'missing user_id' => [[['id' => 'row-1', 'scopes' => '']]],
            'empty user_id' => [[['id' => 'row-1', 'user_id' => '', 'scopes' => '']]],
            'non-string id' => [[['id' => 7, 'user_id' => 'user-1', 'scopes' => '']]],
        ];
    }

    public function testAnEmptyTokenIsRejectedWithoutAQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        self::assertNull((new McpTokenService($db))->validate(''));
    }

    /**
     * The `user_id` predicate on revoke is load-bearing: without it, learning a
     * token id would let anyone cut somebody else's credential.
     */
    public function testRevokeIsScopedToTheOwningUser(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params): int {
                self::assertStringContainsString('UPDATE mcp_tokens', $sql);
                self::assertStringContainsString('user_id = :user_id', $sql);
                self::assertSame('user-1', $params['user_id']);
                self::assertSame('row-1', $params['id']);

                return 1;
            });

        self::assertTrue((new McpTokenService($db))->revokeForUser('user-1', 'row-1'));
    }

    public function testRevokingNothingReportsFalse(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(0);

        self::assertFalse((new McpTokenService($db))->revokeForUser('user-1', 'row-1'));
    }

    public function testRevokeShortCircuitsOnEmptyIdentifiers(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $service = new McpTokenService($db);
        self::assertFalse($service->revokeForUser('', 'row-1'));
        self::assertFalse($service->revokeForUser('user-1', ''));
    }

    public function testListForUserReturnsMetadataAndNeverTheHash(): void
    {
        $now = time();
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql) use ($now): array {
                if (!str_contains($sql, 'FROM mcp_tokens')) {
                    return [];
                }

                return [
                    [
                        'id' => 'row-1',
                        'name' => 'Claude Desktop',
                        'scopes' => McpScopes::SERVERS_READ,
                        'created_ts' => $now - 100,
                        'expires_ts' => $now + 1000,
                        'last_used_ts' => null,
                        'revoked_at' => null,
                    ],
                    [
                        'id' => 'row-2',
                        'name' => 'Old',
                        'scopes' => '',
                        'created_ts' => (string) ($now - 100000),
                        'expires_ts' => (string) ($now - 10),
                        'last_used_ts' => (string) ($now - 50),
                        'revoked_at' => '2026-01-01 00:00:00',
                    ],
                    'not a row',
                    ['id' => 42],
                ];
            },
        );

        $rows = (new McpTokenService($db))->listForUser('user-1');

        self::assertCount(2, $rows, 'malformed rows must be skipped, not half-read.');
        self::assertSame('row-1', $rows[0]['id']);
        self::assertFalse($rows[0]['revoked']);
        self::assertFalse($rows[0]['expired']);
        self::assertNull($rows[0]['last_used_at']);
        self::assertTrue($rows[1]['revoked']);
        self::assertTrue($rows[1]['expired']);
        self::assertSame($now - 50, $rows[1]['last_used_at']);

        foreach ($rows as $row) {
            self::assertArrayNotHasKey('token_hash', $row);
            self::assertArrayNotHasKey('token', $row);
        }
    }

    /**
     * The sweep must be an OR, not an AND: with AND the common
     * expired-never-revoked row would accumulate forever.
     */
    /**
     * Review hub Minor 42 (mirror of the client-relay-token law): the MCP
     * prune is two independent indexed batch arms — expired-by-30-days and
     * revoked-by-30-days — each a non-locking PK SELECT (capped at 1000)
     * followed by a keyed DELETE. The old joined single DELETE is the shape
     * this pin kills.
     *
     * hub-identity-032: the revoked arm carries the SAME grace as the expired
     * arm (one shared width), so a freshly revoked PAT survives the next tick
     * and stays listable; at day-30 it goes. The bare `revoked_at IS NOT NULL`
     * arm that deleted at the next sweep is the shape this half kills.
     */
    public function testPruneRemovesLongExpiredOrRevokedRows(): void
    {
        $now = time();
        $day = 86400;
        $rows = [
            'expired' => ['id' => 'expired', 'expires_at' => $now - 31 * $day, 'revoked_at' => null],
            'revoked' => ['id' => 'revoked', 'expires_at' => $now + 86400,     'revoked_at' => $now - 31 * $day],
            'fresh-revoked' => ['id' => 'fresh-revoked', 'expires_at' => $now + 86400, 'revoked_at' => $now - 60],
            'active'  => ['id' => 'active',  'expires_at' => $now + 86400,     'revoked_at' => null],
        ];

        $survivors = $rows;
        /** @var list<string> $seen */
        $seen = [];

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param mixed $params */
            function (string $sql, $params = null) use (&$seen, &$survivors, $now, $day): mixed {
                $seen[] = $sql;

                if (preg_match('/^SELECT id FROM mcp_tokens WHERE (.+) ORDER BY id LIMIT 1000$/', $sql, $arm) === 1) {
                    $ids = [];
                    foreach ($survivors as $row) {
                        $hit = match ($arm[1]) {
                            'expires_at < NOW() - INTERVAL 30 DAY' => $row['expires_at'] < $now - 30 * $day,
                            'revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 30 DAY'
                                => $row['revoked_at'] !== null && $row['revoked_at'] < $now - 30 * $day,
                            default => self::fail('unexpected prune arm: ' . $arm[1]),
                        };
                        if ($hit) {
                            $ids[] = ['id' => $row['id']];
                        }
                    }
                    return $ids;
                }

                if (preg_match('/^DELETE FROM mcp_tokens WHERE id IN \(([^)]+)\)$/', $sql) === 1) {
                    /** @var array<string, string> $params */
                    $count = 0;
                    foreach ($params as $id) {
                        unset($survivors[$id]);
                        $count++;
                    }
                    return $count;
                }

                self::fail(
                    'prune must speak the two-phase keyed-sweep protocol; got: ' . $sql
                    . ' (joined single-DELETE shape = Minor 42 regression)'
                );
            },
        );

        self::assertSame(2, (new McpTokenService($db))->pruneExpiredTokens());
        self::assertSame([
            'SELECT id FROM mcp_tokens WHERE expires_at < NOW() - INTERVAL 30 DAY ORDER BY id LIMIT 1000',
            'DELETE FROM mcp_tokens WHERE id IN (:id_0)',
            'SELECT id FROM mcp_tokens WHERE revoked_at IS NOT NULL'
                . ' AND revoked_at < NOW() - INTERVAL 30 DAY'
                . ' ORDER BY id LIMIT 1000',
            'DELETE FROM mcp_tokens WHERE id IN (:id_0)',
        ], $seen);
        self::assertSame(['fresh-revoked', 'active'], array_keys($survivors));
    }

    /**
     * hub-identity-029: touch() still issues exactly one statement per call
     * (the empty-id short-circuit is unaffected), but the statement is the
     * guarded shape — the SET plus the minute-window arm — pinned verbatim so
     * a future edit that drops the guard or re-interpolates the id reddens here.
     */
    public function testTouchIssuesOneGuardedStatementAndIgnoresAnEmptyId(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params): int {
                self::assertSame(
                    'UPDATE mcp_tokens SET last_used_at = NOW()'
                        . ' WHERE id = :id'
                        . ' AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 60 SECOND)',
                    $sql,
                );
                self::assertSame(['id' => 'row-1'], $params);

                return 1;
            });

        $service = new McpTokenService($db);
        $service->touch('');
        $service->touch('row-1');
    }

    /**
     * hub-identity-029 acceptance: two touches inside the window ⇒ the second
     * statement affects 0 rows. The fake below emulates MySQL's UPDATE
     * semantics — WHERE is evaluated against the STORED row and SET applies
     * only to rows that match — so the guard is under test, not narrated: a
     * touch() that dropped the window arm would return 1 twice and redden the
     * middle assertion. The `IS NULL` arm is exercised too: a never-used token
     * is writable on its first touch, keeping "never used" distinguishable
     * from "used this minute" for the admin list.
     */
    public function testTwoTouchesInsideTheWindowAndTheSecondAffectsZeroRows(): void
    {
        $now = time();
        /** @var array<string, int|null> $stored row id => stored last_used_at (unix seconds, null = never used) */
        $stored = ['row-1' => null];

        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(3))
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$stored, $now): int {
                self::assertSame(
                    'UPDATE mcp_tokens SET last_used_at = NOW()'
                        . ' WHERE id = :id'
                        . ' AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 60 SECOND)',
                    $sql,
                );
                /** @var array<string, string> $params */
                $id = $params['id'];
                $prev = $stored[$id];
                if ($prev !== null && $prev >= $now - 60) {
                    // Inside the window: MySQL matches no row, writes nothing.
                    return 0;
                }

                $stored[$id] = $now;

                return 1;
            });

        $service = new McpTokenService($db);

        $service->touch('row-1');
        self::assertSame($now, $stored['row-1'], 'first touch of a never-used token must write');

        $service->touch('row-1');
        self::assertSame($now, $stored['row-1'], 'a second touch inside the window must affect 0 rows');

        $stored['row-1'] = $now - 61;
        $service->touch('row-1');
        self::assertSame($now, $stored['row-1'], 'once the window lapses the next touch writes again');
    }

    /**
     * S-hub-identity-04, law parity with TokenSessionRepository's
     * MAX_LISTED_SESSIONS page: an account seeded past the cap lists the
     * bounded NEWEST page, never the whole history. The fake below HONOURS
     * the SQL's LIMIT, so stripping the LIMIT from the service returns all
     * 201 rows and reddens this test — the cap is under test, not narrated.
     */
    public function testMcpTokenBoundsSeededAccountListsTheCappedNewestPage(): void
    {
        self::assertSame(200, McpTokenService::MAX_LISTED_TOKENS, 'parity pin: the page cap is the session-picker cap');

        $now = time();
        /** @var list<array<string, mixed>> $seeded */
        $seeded = [];
        for ($i = 0; $i < 201; $i++) {
            $seeded[] = [
                'id' => sprintf('row-%03d', $i),
                'name' => 'token',
                'scopes' => '',
                'created_ts' => $now - $i,
                'expires_ts' => $now + 1000,
                'last_used_ts' => null,
                'revoked_at' => null,
            ];
        }

        /** @var string $lastSql */
        $lastSql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<array<string, mixed>> $seeded */
            static function (string $sql, array $params) use ($seeded, &$lastSql): array {
                $lastSql = $sql;
                if (preg_match('/LIMIT (\d+)$/', $sql, $cap) === 1) {
                    return array_slice($seeded, 0, (int) $cap[1]);
                }

                return $seeded;
            },
        );

        $rows = (new McpTokenService($db))->listForUser('user-1');

        self::assertStringEndsWith(' LIMIT ' . McpTokenService::MAX_LISTED_TOKENS, $lastSql);
        self::assertCount(200, $rows, '201 seeded rows must come back as the 200-row page.');
        self::assertSame('row-000', $rows[0]['id'], 'the page is newest-first.');
        self::assertSame('row-199', $rows[199]['id'], 'the dropped tail is the OLDEST history row.');
    }

    /**
     * Minting a 21st standing token is refused and writes nothing (the
     * refusal, not an eviction, is the finding's cure). S-identity-024 moved
     * the enforcement INTO the write: the guarded INSERT selects its one row
     * out of the standing-count and matches nothing at the ceiling, so the
     * driver answers the zero-row INSERT with null — and that null IS the
     * refusal. The message names the ceiling AND the remedy (Minor 59's
     * clarity law carries into exception prose even though only the human
     * frame reaches the wire).
     */
    public function testMcpTokenBoundsMintRefusesAtTheActiveTokenCeiling(): void
    {
        /** @var list<string> $seen */
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param mixed $params */
            static function (string $sql, $params = null) use (&$seen): ?string {
                $seen[] = $sql;

                // The driver's measured answer for a zero-row INSERT (vendor
                // Connection::query() falls through to null when rowCount
                // is 0): the guard matched nothing, nothing was written.
                return null;
            },
        );

        try {
            (new McpTokenService($db))->mint('user-1', 'one too many', McpScopes::all());
            self::fail('mint at the standing-token ceiling must refuse');
        } catch (McpTokenLimitExceededException $failure) {
            self::assertStringContainsString('20 active tokens', $failure->getMessage());
            self::assertStringContainsString('revoking one frees a slot', $failure->getMessage());
        }

        self::assertSame(1, count($seen), 'the refusal is ONE statement — no check-then-insert window.');
        self::assertStringContainsString('INSERT INTO mcp_tokens', $seen[0]);
        self::assertStringContainsString('SELECT COUNT(*) AS cnt FROM mcp_tokens', $seen[0]);
        self::assertStringContainsString('user_id = :guard_user_id', $seen[0]);
        self::assertStringContainsString('revoked_at IS NULL', $seen[0]);
        self::assertStringContainsString('expires_at > NOW()', $seen[0]);
        self::assertStringContainsString(
            'standing.cnt < ' . McpTokenService::MAX_ACTIVE_TOKENS_PER_USER,
            $seen[0],
        );
    }

    /**
     * Dark rows (revoked or expired) never occupy a slot: the guard's COUNT
     * predicate is exactly the standing condition validate() enforces, so a
     * user who revokes 19 of 20 tokens frees those slots and can mint again
     * immediately. S-identity-024: the predicate rides INSIDE the single
     * guarded INSERT — the exact derived-table shape is pinned so a future
     * edit that loosens it to count all rows reddens here.
     */
    public function testMcpTokenBoundsCeilingCountsOnlyStandingRows(): void
    {
        $sql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param mixed $params */
            static function (string $query, $params = null) use (&$sql): string {
                $sql = $query;

                return '0';
            },
        );

        (new McpTokenService($db))->mint('user-1', 'ok', McpScopes::all());

        self::assertStringContainsString(
            'FROM (SELECT COUNT(*) AS cnt FROM mcp_tokens'
                . ' WHERE user_id = :guard_user_id AND revoked_at IS NULL AND expires_at > NOW()) AS standing',
            $sql,
        );
        // A mint proceeds on the driver's landed answer even though the
        // ceiling arm never matched zero (fail-open on an abuse bound was
        // never the point once the bound became structural).
        self::assertStringNotContainsString('revoked_at =', $sql);
    }

    /**
     * S-identity-024 driver-shape pin: the landed-vs-refused signal is the
     * INSERT's own answer, and the LANDED answer on this auto-increment-less
     * CHAR(36) table is the falsy string '0' (lastInsertId). A truthiness
     * regression (`if (!$landed)`) would refuse every successful mint on
     * that '0' and redden the first leg; the strict `=== null` keeps the
     * refusal honest on the second.
     */
    public function testMcpTokenBoundsHonoursTheFalsyStringLandedAnswer(): void
    {
        $landedDb = $this->createMock(Connection::class);
        $landedDb->method('query')->willReturn('0');

        $minted = (new McpTokenService($landedDb))->mint('user-1', 'x', McpScopes::all());
        self::assertStringStartsWith(McpTokenService::TOKEN_PREFIX, $minted['token']);

        $refusedDb = $this->createMock(Connection::class);
        $refusedDb->method('query')->willReturn(null);

        $this->expectException(McpTokenLimitExceededException::class);
        (new McpTokenService($refusedDb))->mint('user-1', 'x', McpScopes::all());
    }

    /**
     * THE CONCURRENCY CURE (hub-identity-027): a racing loser of the guarded
     * INSERT can be killed as the InnoDB deadlock victim (40001/1213) rather
     * than blocked to a refusal — measured live on the real-DB race leg.
     * The victim wrote NOTHING, so mint re-runs the identical statement up
     * to three times: here the first answer is a wire deadlock and the
     * second is the driver's landed '0', and the mint must return normally
     * after exactly two queries.
     */
    public function testMintRetriesAWireDeadlockAndLandsOnTheSecondAttempt(): void
    {
        $deadlock = new PDOException(
            'SQL:INSERT INTO mcp_tokens ... SQLSTATE[40001]: Serialization failure: 1213 '
                . 'Deadlock found when trying to get lock; try restarting transaction',
            40001,
        );
        $deadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(
                /** @param mixed $params */
                static function (string $sql, $params = null) use (&$calls, $deadlock): string {
                    $calls++;
                    if ($calls === 1) {
                        throw $deadlock;
                    }

                    return '0';
                },
            );

        $minted = (new McpTokenService($db))->mint('user-1', 'race loser', McpScopes::all());

        self::assertStringStartsWith(McpTokenService::TOKEN_PREFIX, $minted['token']);
        self::assertSame(2, $calls, 'the retried mint re-issues the SAME guarded statement');
    }

    /**
     * The retry arm is wire-identified ONLY: a gone-away (2006) may have
     * LANDED server-side, and re-issuing the mint would collide on its own
     * PRIMARY KEY — so it propagates untouched on the first throw, exactly
     * as the ServerReaper/KeySweeper family pins demand.
     */
    public function testMintNeverRetriesANonDeadlockFailure(): void
    {
        $gone = new PDOException('SQL:INSERT INTO mcp_tokens ... MySQL server has gone away', 2006);
        $gone->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->willThrowException($gone);

        $this->expectException(PDOException::class);
        (new McpTokenService($db))->mint('user-1', 'x', McpScopes::all());
    }

    /**
     * The ladder is BOUNDED: three wire deadlocks exhaust it and the last
     * failure propagates — a persistently contended ceiling must surface
     * honestly, never spin.
     */
    public function testMintDeadlockRetryIsBounded(): void
    {
        $deadlock = static function (): PDOException {
            $e = new PDOException(
                'SQL:INSERT INTO mcp_tokens ... SQLSTATE[40001]: Serialization failure: 1213 '
                    . 'Deadlock found when trying to get lock; try restarting transaction',
                40001,
            );
            $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

            return $e;
        };

        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(3))
            ->method('query')
            ->willReturnCallback(
                /** @param mixed $params */
                static function (string $sql, $params = null) use (&$calls, $deadlock): string {
                    $calls++;

                    throw $deadlock();
                },
            );

        try {
            (new McpTokenService($db))->mint('user-1', 'x', McpScopes::all());
            self::fail('an exhausted deadlock ladder must propagate the last failure');
        } catch (PDOException $failure) {
            self::assertSame(1213, MysqlError::driverCode($failure->errorInfo));
        }
    }

    public function testMcpTokenBoundsOneBelowTheCeilingStillMints(): void
    {
        /** @var list<string> $seen */
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param mixed $params */
            static function (string $sql, $params = null) use (&$seen): string {
                $seen[] = $sql;

                // 19 standing tokens ⇒ the guard's WHERE matches the derived
                // row, the INSERT writes it, and the driver answers with the
                // string '0' (lastInsertId on an auto-increment-less table).
                return '0';
            },
        );

        $minted = (new McpTokenService($db))->mint('user-1', 'last slot', McpScopes::all());

        self::assertStringStartsWith(McpTokenService::TOKEN_PREFIX, $minted['token']);
        self::assertSame(1, count($seen), 'the whole mint is one self-guarded statement.');
        self::assertStringContainsString('INSERT INTO mcp_tokens', $seen[0]);
    }
}
