<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use FilesystemIterator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\PasswordResetService;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Tests\Support\PasswordResetStoreConnection;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see PasswordResetService} (S-hub-once-16, Phase 1).
 *
 * Pins the store laws the acceptance names: the raw token is NEVER persisted
 * (only its SHA-256 rides the INSERT), lookups can only match unspent AND
 * unexpired rows (SQL-side truth), the spend is the atomic `consumed_at IS
 * NULL` verdict (refresh-grant law), and the janitor sweep runs prune-first
 * with bounded batches. MySQL clock functions keep time truth server-side;
 * these tests pin the STATEMENTS, not wall-clock behaviour.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class PasswordResetServiceTest extends TestCase
{
    use TempLoggerCapture;

    /** @var list<array{sql: string, params: array<string, mixed>}> */
    private array $calls = [];

    /**
     * @param list<array<string, mixed>> $selectRows rows returned by any SELECT
     */
    private function connection(array $selectRows = [], int $updateAffects = 1): Connection&MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use ($selectRows, $updateAffects): mixed {
                $this->calls[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    return $selectRows;
                }

                return $updateAffects;
            },
        );

        return $db;
    }

    /**
     * First captured statement whose SQL contains the needle.
     *
     * @return array{sql: string, params: array<string, mixed>}
     */
    private function firstCallContaining(string $needle): array
    {
        foreach ($this->calls as $call) {
            if (str_contains($call['sql'], $needle)) {
                return $call;
            }
        }

        $this->fail("no captured statement contains '{$needle}'");
    }

    public function testIssueStoresOnlyTheHashAndReturnsTheRawToken(): void
    {
        // Sweep arm sees nothing to delete; the mint must still land cleanly.
        $db = $this->connection();
        $service = new PasswordResetService($db);

        $raw = $service->issue('user-1');

        self::assertSame(64, strlen($raw), '32 CSPRNG bytes, hex-encoded');
        $insert = $this->firstCallContaining('INSERT INTO auth_password_resets');
        self::assertStringStartsWith('INSERT INTO auth_password_resets', $insert['sql']);
        self::assertStringContainsString('FROM_UNIXTIME(:expires_at)', $insert['sql']);
        self::assertSame('user-1', $insert['params']['user_id']);
        self::assertSame(hash('sha256', $raw), $insert['params']['token_hash'], 'hashed at rest');
        self::assertStringNotContainsString($raw, $insert['sql'], 'raw token never reaches the statement');
        foreach ($insert['params'] as $bound) {
            self::assertNotSame($raw, $bound, 'raw token never reaches a bound value');
        }

        $rowId = $insert['params']['id'];
        self::assertIsString($rowId);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $rowId,
            'row id is a uuid minted before the write',
        );

        $expiresAt = $insert['params']['expires_at'];
        self::assertIsInt($expiresAt);
        self::assertEqualsWithDelta(
            time() + PasswordResetService::RESET_TTL_SECONDS,
            $expiresAt,
            5,
            'one-hour window, MySQL-side clock via FROM_UNIXTIME',
        );
    }

    public function testIssuePrunesBeforeMinting(): void
    {
        // With the sweep arms seeing a stale row, the DELETE lands BEFORE the
        // INSERT — the prune-first ordering is what this pins.
        $db = $this->connection([['id' => 'stale-id']]);
        $service = new PasswordResetService($db);

        $service->issue('user-1');

        self::assertNotEmpty($this->calls);
        self::assertStringStartsWith('SELECT', $this->calls[0]['sql'], 'the janitor sweep runs before the write');
        self::assertStringContainsString('auth_password_resets', $this->calls[0]['sql']);
        self::assertStringContainsString('expires_at < NOW()', $this->calls[0]['sql']);

        $insertAt = null;
        $deleteAt = null;
        foreach ($this->calls as $index => $call) {
            if ($insertAt === null && str_starts_with($call['sql'], 'INSERT')) {
                $insertAt = $index;
            }

            if ($deleteAt === null && str_starts_with($call['sql'], 'DELETE')) {
                $deleteAt = $index;
            }
        }

        self::assertNotNull($deleteAt, 'the stale row was deleted');
        self::assertNotNull($insertAt, 'the mint landed');
        self::assertLessThan($insertAt, $deleteAt, 'prune completes before the mint');
    }

    public function testFindOnlyEverSelectsLiveRows(): void
    {
        $db = $this->connection([['id' => 'row-1', 'user_id' => 'user-1']]);
        $service = new PasswordResetService($db);

        $row = $service->findByToken('raw-token');

        self::assertSame(['id' => 'row-1', 'user_id' => 'user-1'], $row);
        $select = $this->firstCallContaining('WHERE token_hash = :token_hash');
        self::assertStringContainsString('AND consumed_at IS NULL', $select['sql']);
        self::assertStringContainsString('AND expires_at > NOW()', $select['sql']);
        self::assertSame(['token_hash' => hash('sha256', 'raw-token')], $select['params']);
    }

    public function testFindMissesCollapseToNull(): void
    {
        $db = $this->connection([]);
        $service = new PasswordResetService($db);

        self::assertNull($service->findByToken('raw-token'));
    }

    public function testFindRejectsMalformedRows(): void
    {
        $db = $this->connection([['id' => 'row-1']]);
        $service = new PasswordResetService($db);

        self::assertNull($service->findByToken('raw-token'));
    }

    public function testConsumeIsTheAtomicSingleUseVerdict(): void
    {
        $serviceWon = new PasswordResetService($this->connection([], 1));
        self::assertTrue($serviceWon->consume('row-1'));

        $serviceLost = new PasswordResetService($this->connection([], 0));
        self::assertFalse($serviceLost->consume('row-1'));

        // identity-004: the claiming UPDATE is the SOLE validity arbiter, so
        // it must carry BOTH guards. Dropping either one reddens the
        // read-then-expire-then-spend case below, which is the behavioural
        // conviction; this pins the shape for the same reason the house pins
        // both on the read arm.
        $update = $this->firstCallContaining('UPDATE auth_password_resets SET consumed_at = NOW()');
        self::assertStringContainsString('WHERE id = :id AND consumed_at IS NULL', $update['sql']);
        self::assertStringContainsString('AND expires_at > NOW()', $update['sql']);
        self::assertSame(['id' => 'row-1'], $update['params']);
    }

    /**
     * identity-004 acceptance — the TOCTOU window between the live read and
     * the spend, closed inside the spend.
     *
     * The row is live when findByToken() reads it and expires on the DB clock
     * before consume() runs. With the expiry arm in the claiming UPDATE the
     * spend answers false and stamps nothing, which is the exact verdict
     * AuthManagerPasswordResetTest pins as the refusal arm (a lost consume
     * throws PasswordResetInvalidException and audits
     * 'password_reset_token_spent'), so the reset is refused.
     *
     * Delete `AND expires_at > NOW()` from consume() and this reddens: the
     * double reads the guards out of the captured statement rather than
     * hard-coding them, so an UPDATE that stopped asking about expiry stops
     * being blocked by it. See PasswordResetStoreConnection.
     */
    public function testConsumeRefusesARowThatExpiredAfterTheLiveRead(): void
    {
        $raw = 'raw-token';
        $store = new PasswordResetStoreConnection(tokenHash: hash('sha256', $raw));
        $service = new PasswordResetService($store);

        $row = $service->findByToken($raw);
        self::assertIsArray($row, 'the row is live at read time — the read is not what this test cures');

        $store->expireOnDbClock();

        self::assertFalse(
            $service->consume((string) $row['id']),
            'identity-004: expiry between the read and the spend loses the spend',
        );
        self::assertNull($store->consumedAt(), 'the refused spend stamped nothing');

        // Control: the same double, a row still inside its window, still
        // spends — so the refusal above is the expiry arm firing and not a
        // store that has stopped accepting anything.
        $live = new PasswordResetStoreConnection(tokenHash: hash('sha256', $raw));
        $liveRow = (new PasswordResetService($live))->findByToken($raw);
        self::assertIsArray($liveRow);
        self::assertTrue((new PasswordResetService($live))->consume((string) $liveRow['id']));
        self::assertIsInt($live->consumedAt(), 'the live row took its stamp');
    }

    /**
     * identity-004 parity census: the single-use credential stores that spend
     * inside one conditional UPDATE carry the expiry arm in that statement,
     * not only in their read. Pinned from source text so a future edit that
     * strips one of them is a deliberate act, not silent drift.
     *
     * The scan is anchored on `UPDATE <table>` specifically because the READ
     * arm already tests expiry — a test that merely asked "does this file
     * guard expiry somewhere" would be satisfied by the SELECT and convict
     * nothing.
     */
    public function testEverySingleUseSpendStatementCarriesTheExpiryArm(): void
    {
        $sources = [
            'password reset' => [
                dirname(__DIR__, 3) . '/src/Auth/PasswordResetService.php',
                'auth_password_resets',
            ],
            'authorization code' => [
                dirname(__DIR__, 3) . '/src/OAuth/AuthorizationCodeService.php',
                'oauth_authorization_codes',
            ],
            'refresh grant' => [
                dirname(__DIR__, 3) . '/src/OAuth/OAuthTokenService.php',
                'oauth_tokens',
            ],
        ];

        foreach ($sources as $label => [$path, $table]) {
            self::assertFileExists($path, "the census must read the real {$label} source");

            $spends = self::singleUseSpendStatements((string) file_get_contents($path), $table);
            self::assertNotEmpty($spends, "{$label} carries no single-use spend statement to census");

            $withExpiry = array_values(array_filter(
                $spends,
                static fn (string $sql): bool => str_contains($sql, 'expires_at > NOW()'),
            ));
            self::assertNotEmpty(
                $withExpiry,
                "{$label}: no spend statement in this file also tests expiry on the DB clock — "
                    . 'the spend, not the read, is the validity arbiter',
            );
        }
    }

    /**
     * Every `UPDATE <table>` statement in the source whose WHERE carries a
     * single-use guard, with the PHP string glue normalised away so each
     * entry reads as one SQL statement.
     *
     * The span runs from the UPDATE to the bind array that follows it, capped
     * so a statement that takes no bind array cannot swallow its neighbours
     * into one false verdict.
     *
     * @return list<string>
     */
    private static function singleUseSpendStatements(string $src, string $table): array
    {
        $found = [];
        $offset = 0;
        while (($start = strpos($src, 'UPDATE ' . $table, $offset)) !== false) {
            $offset = $start + 1;
            $bindAt = strpos($src, '[', $start);
            $end = $bindAt === false
                ? min($start + 400, strlen($src))
                : min($bindAt, $start + 400);

            $sql = (string) preg_replace("/['\".\\s]+/", ' ', substr($src, $start, $end - $start));
            if (str_contains($sql, 'consumed_at IS NULL') || str_contains($sql, 'revoked_at IS NULL')) {
                $found[] = trim($sql);
            }
        }

        return $found;
    }

    public function testRevokeOutstandingRetiresEveryLiveTokenOfTheAccount(): void
    {
        $db = $this->connection();
        $service = new PasswordResetService($db);

        $service->revokeOutstandingFor('user-1');

        $update = $this->firstCallContaining('WHERE user_id = :user_id AND consumed_at IS NULL');
        self::assertStringStartsWith('UPDATE auth_password_resets SET consumed_at = NOW()', $update['sql']);
        self::assertSame(['user_id' => 'user-1'], $update['params']);
    }

    public function testPruneSweepsExpiredAndConsumedArmsThroughTheBoundedSweeper(): void
    {
        $db = $this->connection();
        $service = new PasswordResetService($db);

        $pruned = $service->pruneExpired();

        self::assertSame(0, $pruned, 'empty result sets prune nothing');
        $selects = array_values(array_filter(
            $this->calls,
            static fn (array $c): bool => str_starts_with($c['sql'], 'SELECT'),
        ));
        self::assertGreaterThanOrEqual(2, count($selects), 'two sweep arms (expired, consumed) each batched');
        $sqls = array_map(static fn (array $c): string => $c['sql'], $selects);
        self::assertMatchesRegularExpression('/expires_at < NOW\(\) - INTERVAL \d+ SECOND/', implode("\n", $sqls));
        self::assertMatchesRegularExpression(
            '/consumed_at IS NOT NULL AND consumed_at < NOW\(\) - INTERVAL \d+ SECOND/',
            implode("\n", $sqls),
        );
        foreach ($selects as $select) {
            self::assertMatchesRegularExpression('/LIMIT \d+/', $select['sql'], 'KeySweeper batches are bounded');
        }
    }

    public function testMintSurvivesAJanitorFailure(): void
    {
        // The prune arm throwing must NEVER 500 the credential write (janitor
        // law mirrored from TokenSessionRepository::recordGrant).
        // identity-010: the announcement rides the AUTH channel through
        // LoggerFactory (a WARNING, mirror shape of the revoke() catch in
        // RefreshTokenRevocationService) — captured below through the house
        // TempLoggerCapture idiom. The raw error log must stay EMPTY: the
        // builtin escaped HUB_LOG_LEVEL and HUB_LOG_DIR routing, which is
        // exactly what the cure closed.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []): mixed {
                $this->calls[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    throw new RuntimeException('prune exploded');
                }

                return 1;
            },
        );
        $service = new PasswordResetService($db);

        $this->startLoggerCapture();
        // Build the AUTH channel logger NOW: autoload chatter from the very
        // first get() must not land in the raw-error-log witness file.
        LoggerFactory::get(LogChannels::AUTH);

        $previousLog = ini_get('error_log');
        $rawFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-010-');
        ini_set('error_log', $rawFile);

        try {
            $raw = $service->issue('user-1');
            $capture = $this->capturedLoggerOutput();
            $rawWritten = (string) file_get_contents($rawFile);
        } finally {
            ini_set('error_log', (string) $previousLog);
            $this->stopLoggerCapture();
            if (is_file($rawFile)) {
                unlink($rawFile);
            }
        }

        self::assertSame(64, strlen($raw), 'the mint still landed despite the failed sweep');
        $this->firstCallContaining('INSERT INTO auth_password_resets');

        self::assertStringContainsString(
            'auth.WARNING',
            $capture,
            'identity-010: a sweep hiccup is a WARNING on the AUTH channel',
        );
        self::assertStringContainsString('expiry prune failed during token mint', $capture);
        self::assertStringContainsString(
            'prune exploded',
            $capture,
            'PsrLogMessageProcessor interpolates {error} into the line',
        );
        self::assertStringNotContainsString(
            '[phlix-hub]',
            $capture,
            'the channel names the source; no hand-rolled prefix survives the cure',
        );
        self::assertSame('', $rawWritten, 'identity-010: nothing reaches the raw error log any more');
    }

    /**
     * identity-010 census law, pinned at the post-cure state: every catch-arm
     * announcement under src/Auth/ rides a LoggerFactory channel — no file in
     * the Auth surface may carry a bare error_log( call site. The cure
     * swapped PasswordResetService::issue()'s prune swallow and
     * UserRepository::mutateRemovingAdmin()'s rollback secondary; a planted
     * error_log( anywhere under src/Auth/ reddens this test.
     * The needle carries the opening paren, so prose that merely names the
     * builtin (as these files' comments do) stays honest.
     */
    public function testAuthSurfaceCarriesNoBareErrorLogCallSites(): void
    {
        $authDir = dirname(__DIR__, 3) . '/src/Auth';
        self::assertDirectoryExists($authDir, 'the census must scan the real Auth surface');

        $offenders = [];
        $scanned = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($authDir, FilesystemIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $scanned++;
            if (str_contains((string) file_get_contents($file->getPathname()), 'error_log(')) {
                $offenders[] = $file->getFilename();
            }
        }

        self::assertGreaterThan(0, $scanned, 'an empty scan convicts no one; the walk must have run');
        self::assertSame(
            [],
            $offenders,
            'identity-010: request-path announcements under src/Auth/ ride LoggerFactory '
                . 'channels, never the bare error_log builtin',
        );
    }
}
