<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\PasswordResetService;
use RuntimeException;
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

        $update = $this->firstCallContaining('UPDATE auth_password_resets SET consumed_at = NOW()');
        self::assertStringContainsString('WHERE id = :id AND consumed_at IS NULL', $update['sql']);
        self::assertSame(['id' => 'row-1'], $update['params']);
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

        // Capture the janitor line via ini_set(error_log) — the sibling
        // TokenSessionFamilyTest idiom — so the run stays output-clean under
        // failOnRisky + beStrictAboutOutputDuringTests, AND the line itself
        // is asserted (the catch arm must actually speak, not just stay silent).
        $previousLog = ini_get('error_log');
        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-reset-');
        ini_set('error_log', $logFile);

        try {
            $raw = $service->issue('user-1');
            $written = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($logFile);
        }

        self::assertSame(64, strlen($raw), 'the mint still landed despite the failed sweep');
        $this->firstCallContaining('INSERT INTO auth_password_resets');
        self::assertStringContainsString('expiry prune failed during token mint', $written);
        self::assertStringContainsString('prune exploded', $written);
    }
}
