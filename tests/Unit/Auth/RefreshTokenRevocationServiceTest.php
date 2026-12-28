<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use Phlix\Hub\Auth\RefreshTokenRevocationService;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Behaviour tests for {@see RefreshTokenRevocationService} — the jti registry
 * behind the auth audit's logout-revocation fix (migration 047, table
 * `auth_revoked_refresh_tokens`).
 *
 * Modelled on {@see \Phlix\Hub\Tests\Unit\Common\RateLimit\DbRateLimiterTest}:
 * a mock {@see Connection} whose `query()` callback models the table's
 * semantics from the SQL keywords, so the tests pin behaviour (idempotency,
 * the expiry cutoff, the prune grace window) and not just query strings.
 * Time is injected so the cutoffs advance without sleeping.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class RefreshTokenRevocationServiceTest extends TestCase
{
    /**
     * @var list<array{sql: string, params: array<string, mixed>|null}> Captured queries.
     */
    private array $log = [];

    /**
     * @var array<string, array{user_id: string, expires_at: int}> In-memory table.
     */
    private array $table = [];

    private int $now = 10_000_000;

    #[\Override]
    protected function setUp(): void
    {
        $this->log = [];
        $this->table = [];
        // hub-identity-026: the write-time prune is latched per PROCESS, so
        // every case here starts from an unclaimed window — otherwise the
        // first test's revoke would hold the latch and the sweep-ordering
        // pins below would see only the INSERT.
        RefreshTokenRevocationService::resetPruneLatchForTests();
    }

    public function testRevokeRejectsEmptyJtiWithoutTouchingTheDb(): void
    {
        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        self::assertFalse($service->revoke('', 'u-1', $this->now + 3600));
        self::assertSame([], $this->log);
    }

    public function testIsRevokedRejectsEmptyJtiWithoutTouchingTheDb(): void
    {
        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        self::assertFalse($service->isRevoked(''));
        self::assertSame([], $this->log);
    }

    public function testRevokePrunesFirstThenInsertsBoundRow(): void
    {
        // Seed one stale row so the sweep speaks BOTH phases — on an empty
        // table the protocol correctly stops after the key SELECT, and the
        // ordering law would go unpinned.
        $this->table['stale-jti'] = ['user_id' => 'u-0', 'expires_at' => $this->now - 86_400 - 1];

        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        self::assertTrue($service->revoke('abc123', 'u-9', $this->now + 7200));

        // SH-053: the prune is the two-phase keyed sweep (non-locking key
        // SELECT, then DELETE by PK), then the write — three statements.
        self::assertSame(
            [
                'SELECT jti FROM auth_revoked_refresh_tokens'
                    . ' WHERE expires_at < NOW() - INTERVAL 86400 SECOND ORDER BY jti LIMIT 1000',
                'DELETE FROM auth_revoked_refresh_tokens WHERE jti IN (:id_0)',
            ],
            [$this->log[0]['sql'], $this->log[1]['sql']],
            'revoke() must sweep stale rows by key before writing',
        );
        self::assertSame(['id_0' => 'stale-jti'], $this->log[1]['params']);

        $insert = $this->log[2];
        self::assertStringContainsString('INSERT IGNORE INTO auth_revoked_refresh_tokens', $insert['sql']);
        // Never interpolate the values into SQL: expiry travels as a bound
        // unix int rendered by FROM_UNIXTIME.
        self::assertStringContainsString('FROM_UNIXTIME(:expires_at)', $insert['sql']);
        self::assertStringNotContainsString((string) ($this->now + 7200), $insert['sql']);
        self::assertSame(
            ['jti' => 'abc123', 'user_id' => 'u-9', 'expires_at' => $this->now + 7200],
            $insert['params'],
        );
    }

    public function testIsRevokedAnswersForRegisteredJtiOnly(): void
    {
        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        self::assertFalse($service->isRevoked('never-seen'));

        $service->revoke('burned-jti', 'u-1', $this->now + 3600);

        self::assertTrue($service->isRevoked('burned-jti'));
        self::assertFalse($service->isRevoked('sibling-jti'));
    }

    public function testRevokeIsIdempotentAndKeepsSingleRow(): void
    {
        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        self::assertTrue($service->revoke('twice', 'u-1', $this->now + 3600));
        self::assertTrue(
            $service->revoke('twice', 'u-1', $this->now + 3600),
            're-logout of an already-revoked jti must still report success',
        );

        self::assertCount(1, $this->table);
    }

    /**
     * A revoked row whose token has ALREADY expired is answered `false`: the
     * token is dead either way, and the cutoff is what keeps the table — and
     * every `refresh()` consult — from growing past the tokens it can affect.
     */
    public function testIsRevokedHonoursTheTokenExpiryCutoff(): void
    {
        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        // Seed a row directly (bypassing revoke's own pre-prune) that is
        // expired but inside the 1-day prune grace: invisible to isRevoked,
        // still on disk until the sweep.
        $this->table['expired-but-unpruned'] = [
            'user_id'    => 'u-1',
            'expires_at' => $this->now - 60,
        ];

        self::assertFalse($service->isRevoked('expired-but-unpruned'));
    }

    public function testPruneExpiredDeletesOnlyRowsPastTheGrace(): void
    {
        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        $this->table['ancient']  = ['user_id' => 'u-1', 'expires_at' => $this->now - 86_400 - 10];
        $this->table['recent']   = ['user_id' => 'u-1', 'expires_at' => $this->now - 3_600];
        $this->table['alive']    = ['user_id' => 'u-1', 'expires_at' => $this->now + 3_600];

        self::assertSame(1, $service->pruneExpired());
        self::assertArrayNotHasKey('ancient', $this->table);
        self::assertArrayHasKey('recent', $this->table, 'the 1-day grace must keep recently-expired rows');
        self::assertArrayHasKey('alive', $this->table);
    }

    public function testRefreshRevocationLoggingSweepFailureRidesTheAuthChannel(): void
    {
        // HUB-5.2 (bug #8): the registry INSERT is the security-bearing
        // write of a logout; the sweep is housekeeping. A throwing sweep
        // must therefore never preempt the jti row — otherwise a failed
        // prune would "log the user out" while leaving the refresh token
        // mintable.
        // identity-014: the announcement rides the AUTH channel through
        // LoggerFactory (a WARNING, not a silent note) — captured below
        // through the same temp-config idiom as the federation suite. The
        // raw error log must stay EMPTY: the builtin escaped HUB_LOG_LEVEL
        // and HUB_LOG_DIR routing, which is exactly what the cure closed.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             */
            function (string $sql, ?array $params = null): int|null {
                $params ??= [];
                /** @var array<string, mixed> $params */
                $this->log[] = ['sql' => $sql, 'params' => $params];

                if (str_starts_with(ltrim($sql), 'SELECT jti FROM auth_revoked_refresh_tokens')) {
                    throw new RuntimeException('simulated sweep outage: connection reset');
                }
                if (str_starts_with(ltrim($sql), 'INSERT')) {
                    return $this->applyInsert($params);
                }
                $this->fail('unexpected SQL in fake: ' . $sql);
            }
        );
        $service = new RefreshTokenRevocationService($db);

        $tmp = sys_get_temp_dir() . '/phlix-hub-rtr-logger-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700, true);
        file_put_contents(
            $tmp . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $tmp . "/capture.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($tmp . '/logger.php');
        // Build the AUTH channel logger NOW: autoload chatter from the very
        // first get() must not land in the raw-error-log witness file.
        LoggerFactory::get(LogChannels::AUTH);

        $previousLog = ini_get('error_log');
        $rawFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-014-');
        ini_set('error_log', $rawFile);
        try {
            self::assertTrue(
                $service->revoke('j-logout', 'u-1', $this->now + 3600),
                'a failing sweep must not fail the revoke',
            );
            $capture = is_file($tmp . '/capture.log') ? (string) file_get_contents($tmp . '/capture.log') : '';
            $rawWritten = (string) file_get_contents($rawFile);
        } finally {
            ini_set('error_log', (string) $previousLog);
            LoggerFactory::reset();
            foreach ([$tmp . '/logger.php', $tmp . '/capture.log', $rawFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($tmp);
        }

        // The sweep is still ATTEMPTED first (the ordering law of the
        // happy-path suite holds); what changed is that its failure no
        // longer aborts the write that follows.
        self::assertCount(2, $this->log, 'failed sweep + surviving registry write');
        self::assertStringStartsWith('SELECT', ltrim($this->log[0]['sql']));
        $write = $this->log[1];
        self::assertStringStartsWith('INSERT', ltrim($write['sql']));
        self::assertSame(
            ['jti' => 'j-logout', 'user_id' => 'u-1', 'expires_at' => $this->now + 3600],
            $write['params'],
        );

        self::assertStringContainsString(
            'auth.WARNING',
            $capture,
            'identity-014: a sweep hiccup is a WARNING on the AUTH channel',
        );
        self::assertStringContainsString('expiry prune failed during revoke', $capture);
        self::assertStringContainsString(
            'simulated sweep outage',
            $capture,
            'PsrLogMessageProcessor interpolates {error} into the line',
        );
        self::assertStringNotContainsString(
            '[phlix-hub]',
            $capture,
            'the channel names the source; no hand-rolled prefix survives the cure',
        );
        self::assertSame('', $rawWritten, 'identity-014: nothing reaches the raw error log any more');
    }

    /**
     * identity-028: the contract this suite now pins (and the revoke()
     * docblock now tells): the driver answers a zero-row INSERT IGNORE with
     * NULL, so the duplicate arm falls through to isRevoked() — which
     * honours the expiry cutoff. Re-logout of an EXPIRED-but-unpruned jti
     * therefore reports false (a dead token cannot be killed twice), while
     * re-logout inside a live token's lifetime still reports true.
     * AuthManager::logout() ignores the return, so no wire ever observed
     * the old unconditional promise.
     */
    public function testRefreshRevocationLoggingRevokeOfExpiredUnprunedRowReportsFalse(): void
    {
        $service = new RefreshTokenRevocationService($this->makeFakeDb());

        // Expired, but inside the prune grace: the sweep leaves the row,
        // the duplicate INSERT takes the null arm, and the registry is
        // honest that the token was already dead.
        $this->table['dead-lineage'] = ['user_id' => 'u-1', 'expires_at' => $this->now - 60];

        self::assertFalse(
            $service->revoke('dead-lineage', 'u-1', $this->now - 60),
            'expired-unpruned re-revoke answers false through the null arm — the truth, not the old promise',
        );
        self::assertArrayHasKey(
            'dead-lineage',
            $this->table,
            'the write is a no-op; the sweep, not revoke, owns removal',
        );
        self::assertStringStartsWith(
            'SELECT 1 AS revoked',
            ltrim($this->log[2]['sql']),
            'the null arm must fall back to isRevoked()',
        );

        // The live duplicate keeps reporting success through the same arm.
        self::assertTrue($service->revoke('live-jti', 'u-1', $this->now + 3600));
        self::assertTrue(
            $service->revoke('live-jti', 'u-1', $this->now + 3600),
            'a re-logout inside the token lifetime is still a no-op-true',
        );
    }

    /**
     * identity-014 census law, pinned at the post-cure state: both identity
     * files' request-path catches announce through the AUTH channel via
     * LoggerFactory — neither may carry a raw error log call site again.
     * The grep asserts on the builtin with its opening paren, so prose that
     * merely names the builtin (as these files' comments do) stays honest.
     */
    public function testRefreshRevocationLoggingKeepsIdentityFilesOffRawErrorLog(): void
    {
        $authDir = dirname(__DIR__, 3) . '/src/Auth/';

        foreach (['TokenSessionRepository.php', 'RefreshTokenRevocationService.php'] as $file) {
            $contents = (string) file_get_contents($authDir . $file);

            self::assertStringNotContainsString(
                'error_log(',
                $contents,
                $file . ': identity-014 — request-path announcements ride LoggerFactory, never the raw builtin',
            );
            self::assertStringContainsString(
                'LoggerFactory::get(LogChannels::AUTH)->warning(',
                $contents,
                $file . ': the cured call site must stay channel-routed at WARNING',
            );
        }
    }

    // ------------------------------------------------------------------
    // Fake Connection: models `auth_revoked_refresh_tokens` from SQL keywords.
    // ------------------------------------------------------------------

    private function makeFakeDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             * @return list<array<string, mixed>>|int|null
             */
            function (string $sql, ?array $params = null): array|int|null {
                $params ??= [];
                /** @var array<string, mixed> $params */
                $this->log[] = ['sql' => $sql, 'params' => $params];

                if (str_starts_with(ltrim($sql), 'DELETE FROM auth_revoked_refresh_tokens WHERE jti IN')) {
                    return $this->applyKeyedDelete($sql, $params);
                }
                if (str_starts_with(ltrim($sql), 'SELECT jti FROM auth_revoked_refresh_tokens')) {
                    return $this->applyKeySelect($sql);
                }
                if (str_starts_with(ltrim($sql), 'INSERT')) {
                    return $this->applyInsert($params);
                }
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return $this->applySelect($params);
                }

                $this->fail('unexpected SQL in fake: ' . $sql);
            }
        );

        return $db;
    }

    /**
     * Bound-parameter values arrive as `mixed` (exactly what a fake of
     * `Connection::query()` must tolerate); parse them into the table's row
     * shape at this boundary and trust them internally.
     */
    private static function asString(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function applyInsert(array $params): int|null
    {
        $jti = self::asString($params['jti'] ?? '');
        if ($jti === '' || isset($this->table[$jti])) {
            // identity-028: the REAL driver shape. workerman/mysql
            // Connection::query() answers an INSERT with lastInsertId()
            // only when rows changed; a zero-row INSERT IGNORE comes back
            // NULL, not 0. The fake once returned 0 — numeric, so it hid
            // the null arm revoke() must survive. Now the duplicate path
            // walks exactly the vendor behaviour the docblock describes.
            return null;
        }
        $this->table[$jti] = [
            'user_id'    => self::asString($params['user_id'] ?? ''),
            'expires_at' => self::asInt($params['expires_at'] ?? 0),
        ];
        return 1;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{revoked: int}>
     */
    private function applySelect(array $params): array
    {
        $row = $this->table[self::asString($params['jti'] ?? '')] ?? null;
        if ($row === null || $row['expires_at'] <= $this->now) {
            return [];
        }
        return [['revoked' => 1]];
    }

    /**
     * Phase 1 of the keyed sweep (SH-053). The DELETE/SELECT literals embed
     * the grace as an `INTERVAL 86400 SECOND` constant and the batch as a
     * `LIMIT n`; parse both back out rather than re-hardcoding them, so a
     * service change to either is honoured by the fake instead of
     * contradicted.
     *
     * @return list<array{jti: string}>
     */
    private function applyKeySelect(string $sql): array
    {
        preg_match('/INTERVAL (\d+) SECOND/', $sql, $graceMatch);
        preg_match('/LIMIT (\d+)$/', $sql, $limitMatch);
        $grace = isset($graceMatch[1]) ? (int) $graceMatch[1] : 0;
        $limit = isset($limitMatch[1]) ? (int) $limitMatch[1] : 0;

        $keys = [];
        foreach ($this->table as $jti => $row) {
            if ($row['expires_at'] < $this->now - $grace) {
                $keys[] = $jti;
                if ($limit > 0 && count($keys) >= $limit) {
                    break;
                }
            }
        }

        return array_map(static fn (string $jti): array => ['jti' => $jti], $keys);
    }

    /**
     * Phase 2: the DELETE names its PKs through `:id_<n>` placeholders — the
     * fake resolves them from the bound params, never re-derives the sweep
     * predicate (that is phase 1's job; re-deriving here would let a bug in
     * phase 1 hide).
     *
     * @param array<string, mixed> $params
     */
    private function applyKeyedDelete(string $sql, array $params): int
    {
        preg_match_all('/:(id_\d+)/', $sql, $placeholders);
        $removed = 0;
        foreach ($placeholders[1] as $name) {
            $jti = $params[$name] ?? null;
            if (is_string($jti) && isset($this->table[$jti])) {
                unset($this->table[$jti]);
                $removed++;
            }
        }
        return $removed;
    }
}
