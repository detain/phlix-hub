<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\ServerReaper;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see ServerReaper}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class ServerReaperTest extends TestCase
{
    public function testMarkStaleServersOfflineUpdatesStatusToOffline(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): int {
                $capturedSql = $sql;
                $capturedParams = $params;
                return 3; // 3 servers marked offline
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        $count = $reaper->markStaleServersOffline();

        self::assertSame(3, $count);
        self::assertStringContainsString("UPDATE servers", $capturedSql);
        self::assertStringContainsString("status = 'offline'", $capturedSql);
        self::assertStringContainsString("status != 'offline'", $capturedSql);
        self::assertStringContainsString('last_seen_at < NOW() - INTERVAL :threshold SECOND', $capturedSql);
        self::assertStringContainsString('id NOT IN', $capturedSql);
        self::assertStringContainsString('relay_sessions', $capturedSql);
        self::assertSame(['threshold' => 180], $capturedParams);
    }

    public function testMarkStaleServersOfflineUsesDefaultThreshold(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedParams): int {
                $capturedParams = $params;
                return 0;
            },
        );

        $reaper = new ServerReaper($db, $logger); // default threshold 180
        $reaper->markStaleServersOffline();

        self::assertSame(['threshold' => 180], $capturedParams);
    }

    public function testMarkStaleServersOfflineReturnsZeroWhenResultNotNumeric(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturn(null);

        $reaper = new ServerReaper($db, $logger);
        self::assertSame(0, $reaper->markStaleServersOffline());
    }

    public function testSweepHeartbeatsSelectsExpiredIdsThenDeletesByPrimaryKey(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $selectSql = '';
        $selectParams = null;
        $deleteSql = '';
        $deleteParams = null;
        $db->method('query')->willReturnCallback(
            function (
                string $sql,
                $params = null
            ) use (
                &$selectSql,
                &$selectParams,
                &$deleteSql,
                &$deleteParams,
            ): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    $selectSql = $sql;
                    $selectParams = $params;
                    // Three expired rows, returned PK-ordered.
                    return [['id' => 'aaa'], ['id' => 'bbb'], ['id' => 'ccc']];
                }
                // DELETE phase.
                $deleteSql = $sql;
                $deleteParams = $params;
                return 3;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        $count = $reaper->sweepHeartbeats();

        self::assertSame(3, $count);

        // Phase 1: a non-locking, PK-ordered SELECT of expired ids.
        self::assertStringContainsString('SELECT id FROM server_heartbeats', $selectSql);
        self::assertStringContainsString('received_at < NOW() - INTERVAL :retention DAY', $selectSql);
        self::assertStringContainsString('ORDER BY id', $selectSql);
        self::assertSame(['retention' => 7], $selectParams);

        // Phase 2: a keyed DELETE by PRIMARY KEY — NOT a range DELETE on
        // received_at (that is the gap-locking query that deadlocked).
        self::assertStringContainsString('DELETE FROM server_heartbeats WHERE id IN (', $deleteSql);
        self::assertStringNotContainsString('received_at', $deleteSql);
        self::assertSame(
            ['id_0' => 'aaa', 'id_1' => 'bbb', 'id_2' => 'ccc'],
            $deleteParams,
        );
    }

    public function testSweepHeartbeatsUsesDefaultRetention(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $selectParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$selectParams): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    $selectParams = $params;
                    return [];
                }
                return 0;
            },
        );

        $reaper = new ServerReaper($db, $logger); // default retention 7
        $reaper->sweepHeartbeats();

        self::assertSame(['retention' => 7], $selectParams);
    }

    public function testSweepHeartbeatsSkipsDeleteWhenNothingExpired(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deleteIssued = false;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteIssued): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return []; // no expired rows
                }
                $deleteIssued = true;
                return 0;
            },
        );

        $reaper = new ServerReaper($db, $logger);
        self::assertSame(0, $reaper->sweepHeartbeats());
        self::assertFalse($deleteIssued, 'No DELETE should run when nothing is expired');
    }

    public function testSweepHeartbeatsReturnsZeroWhenSelectResultNotArray(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturn(null);

        $reaper = new ServerReaper($db, $logger);
        self::assertSame(0, $reaper->sweepHeartbeats());
    }

    /**
     * Realistic pdo_mysql deadlock exception — the shape the wire actually
     * carries: SQLSTATE '40001' as the exception code plus the populated
     * `errorInfo` triple (['40001', 1213, 'Deadlock found ...']). HUB-m56
     * [review hub__srphp]: the retry-vs-abort decision runs off these
     * machine-visible fields, never off the English message text.
     */
    private static function realisticDeadlockException(): \PDOException
    {
        $deadlock = new \PDOException(
            'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found '
            . 'when trying to get lock; try restarting transaction',
            40001,
        );
        $deadlock->errorInfo = [
            '40001',
            1213,
            'Deadlock found when trying to get lock; try restarting transaction',
        ];

        return $deadlock;
    }

    public function testSweepHeartbeatsRetriesOnDeadlockThenSucceeds(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deadlock = self::realisticDeadlockException();
        $deleteAttempts = 0;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteAttempts, $deadlock): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [['id' => 'aaa'], ['id' => 'bbb']];
                }
                $deleteAttempts++;
                if ($deleteAttempts === 1) {
                    throw $deadlock;
                }
                return 2;
            },
        );

        // The preserved debug contract (HUB-m56 rotation): sweep label in the
        // composed message, plus the attempt/max_retries context keys.
        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'ServerReaper: heartbeat sweep deadlock, retrying',
                self::callback(static fn (array $context): bool => $context['attempt'] === 1
                    && $context['max_retries'] === 3),
            );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        $count = $reaper->sweepHeartbeats();

        self::assertSame(2, $count);
        self::assertSame(2, $deleteAttempts, 'Expected exactly one retry after the deadlock');
    }

    /**
     * D-16 normalisation pin (behaviour-equivalent, not a conviction): a
     * numeric-string errorInfo[1] ('1213') with a localized driver message is
     * still the wire deadlock. The canonical driverCode() reads the legacy
     * numeric-string shape the hand-rolled strict `=== 1213` arm would have
     * missed; the SQLSTATE fallback rescues it, and this pin locks both arms
     * to the same wire reading.
     */
    public function testSweepHeartbeatsRetriesOnNumericStringWireCode(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deadlock = new \PDOException('Kilit çarpışması, işlemi yeniden başlatın', 40001);
        $deadlock->errorInfo = ['40001', '1213', 'Kilit çarpışması, işlemi yeniden başlatın'];

        $deleteAttempts = 0;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteAttempts, $deadlock): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [['id' => 'aaa']];
                }
                $deleteAttempts++;
                if ($deleteAttempts === 1) {
                    throw $deadlock;
                }
                return 1;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);

        self::assertSame(1, $reaper->sweepHeartbeats());
        self::assertSame(2, $deleteAttempts, 'numeric-string wire code must enter the retry ladder');
    }

    public function testSweepHeartbeatsRethrowsAfterMaxDeadlockRetries(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deadlock = self::realisticDeadlockException();
        $deleteAttempts = 0;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteAttempts, $deadlock): array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [['id' => 'aaa']];
                }
                $deleteAttempts++;
                throw $deadlock;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        $this->expectException(\PDOException::class);
        try {
            $reaper->sweepHeartbeats();
        } finally {
            // The ladder must have been EXHAUSTED before the throw — 3 total
            // attempts — not bypassed on the first one (HUB-m56: distinguish
            // 'rethrown after retries' from 'never recognized as deadlock').
            self::assertSame(3, $deleteAttempts);
        }
    }

    /**
     * HUB-m56 second discriminator arm: a driver path that carries only the
     * SQLSTATE serialization class ('40001') with an empty errorInfo is still
     * a deadlock and still gets its retry.
     */
    public function testSweepHeartbeatsRetriesOnSqlStateAloneWithoutErrorInfo(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $sqlStateOnly = new \PDOException('Serialization failure: try restarting transaction', 40001);
        $sqlStateOnly->errorInfo = [];

        $deleteAttempts = 0;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteAttempts, $sqlStateOnly): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [['id' => 'aaa']];
                }
                $deleteAttempts++;
                if ($deleteAttempts === 1) {
                    throw $sqlStateOnly;
                }
                return 1;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        self::assertSame(1, $reaper->sweepHeartbeats());
        self::assertSame(2, $deleteAttempts);
    }

    /**
     * HUB-m56 teeth: the English sentence is NO LONGER the trigger. A bare
     * hand-rolled PDOException('1213 Deadlock found') — the exact message the
     * old substring check retried on — must abort immediately when it carries
     * neither errorInfo 1213 nor SQLSTATE 40001. Retrying on text the server
     * never promised to speak is what this cure removes.
     */
    public function testSweepHeartbeatsDoesNotRetryOnDeadlockProseWithoutWireCodes(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $proseOnly = new \PDOException('1213 Deadlock found');

        $deleteAttempts = 0;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteAttempts, $proseOnly): array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [['id' => 'aaa']];
                }
                $deleteAttempts++;
                throw $proseOnly;
            },
        );

        // Zero retry debug lines: the exception never enters the ladder.
        $logger->expects(self::never())->method('debug');

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        $this->expectException(\PDOException::class);
        try {
            $reaper->sweepHeartbeats();
        } finally {
            self::assertSame(1, $deleteAttempts, 'Non-deadlock wire shape must not be retried');
        }
    }

    /**
     * HUB-m56 shared-ladder proof: the second call site (audit sweep) got the
     * same typed-discriminator ladder — a realistic deadlock retries once and
     * succeeds. (The federation-sweep site is pinned against REAL deadlocks
     * by tests/Integration/Hub/FederationSessionSweepRealDbTest.)
     */
    public function testSweepAuditLogsRetriesOnDeadlockThenSucceeds(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deadlock = self::realisticDeadlockException();
        $deleteAttempts = 0;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteAttempts, $deadlock): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [['id' => 'uuid-a']];
                }
                $deleteAttempts++;
                if ($deleteAttempts === 1) {
                    throw $deadlock;
                }
                return 1;
            },
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with('ServerReaper: audit sweep deadlock, retrying', self::anything());

        $reaper = new ServerReaper($db, $logger, 60, 180, 7, 90);
        self::assertSame(1, $reaper->sweepAuditLogs());
        self::assertSame(2, $deleteAttempts);
    }

    public function testSweepAuditLogsSelectsExpiredIdsThenDeletesByPrimaryKey(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $selectSql = '';
        $selectParams = null;
        $deleteSql = '';
        $deleteParams = null;
        $db->method('query')->willReturnCallback(
            function (
                string $sql,
                $params = null
            ) use (
                &$selectSql,
                &$selectParams,
                &$deleteSql,
                &$deleteParams,
            ): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    $selectSql = $sql;
                    $selectParams = $params;
                    return [['id' => 'uuid-a'], ['id' => 'uuid-b']];
                }
                $deleteSql = $sql;
                $deleteParams = $params;
                return 2;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7, 90);
        $count = $reaper->sweepAuditLogs();

        self::assertSame(2, $count);

        // Phase 1: DB-clock cutoff, non-locking PK-ordered SELECT (R19-11).
        self::assertStringContainsString('SELECT id FROM audit_logs', $selectSql);
        self::assertStringContainsString('created_at < NOW() - INTERVAL :retention DAY', $selectSql);
        self::assertStringContainsString('ORDER BY id', $selectSql);
        self::assertStringContainsString('LIMIT 1000', $selectSql);
        self::assertSame(['retention' => 90], $selectParams);

        // Phase 2: keyed DELETE by PRIMARY KEY, never a range delete on
        // created_at (that is the gap-locking shape the heartbeat sweep fixed).
        self::assertStringContainsString('DELETE FROM audit_logs WHERE id IN (', $deleteSql);
        self::assertStringNotContainsString('created_at', $deleteSql);
        self::assertSame(['id_0' => 'uuid-a', 'id_1' => 'uuid-b'], $deleteParams);
    }

    public function testSweepAuditLogsUsesDefaultRetentionOf365Days(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $selectParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$selectParams): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    $selectParams = $params;
                    return [];
                }
                return 0;
            },
        );

        $reaper = new ServerReaper($db, $logger);
        $reaper->sweepAuditLogs();

        self::assertSame(['retention' => 365], $selectParams);
        self::assertSame(365, $reaper->getAuditRetentionDays());
    }

    /**
     * REVIEW-FIX (audit-retention footgun): a zero/negative window must NEVER
     * reach SQL. `created_at < NOW() - INTERVAL 0 DAY` matches EVERY row, so
     * HUB_AUDIT_RETENTION_DAYS=0 used to arm a wipe-audit_logs-everything
     * sweep, 1000 rows per tick. The constructor clamps to the default and
     * logs loudly; this pins both halves.
     */
    public function testZeroAuditRetentionIsClampedToDefaultAndLogged(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('audit-log retention window'),
                $this->callback(static fn (array $context): bool => $context['provided_days'] === 0
                    && $context['effective_days'] === 365),
            );

        $selectParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$selectParams): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    $selectParams = $params;
                    return [];
                }
                return 0;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7, 0);
        self::assertSame(365, $reaper->getAuditRetentionDays());
        $reaper->sweepAuditLogs();
        self::assertSame(['retention' => 365], $selectParams, 'SQL must never see retention 0');
    }

    public function testNegativeAuditRetentionIsClampedToDefault(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $reaper = new ServerReaper($db, $logger, 60, 180, 7, -5);
        self::assertSame(365, $reaper->getAuditRetentionDays());
    }

    public function testRetentionOfExactlyOneDayIsHonored(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $logger->expects($this->never())->method('warning');

        $reaper = new ServerReaper($db, $logger, 60, 180, 1, 1);
        self::assertSame(1, $reaper->getHeartbeatRetentionDays());
        self::assertSame(1, $reaper->getAuditRetentionDays());
    }

    public function testZeroHeartbeatRetentionIsClampedToItsOwnDefault(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('heartbeat retention window'),
                $this->callback(static fn (array $context): bool => $context['provided_days'] === 0
                    && $context['effective_days'] === 7),
            );

        $reaper = new ServerReaper($db, $logger, 60, 180, 0, 90);
        self::assertSame(7, $reaper->getHeartbeatRetentionDays());
        // The sibling window stays untouched: one bad dial must not censor good ones.
        self::assertSame(90, $reaper->getAuditRetentionDays());
    }

    public function testOversizedRetentionIsCapped(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $reaper = new ServerReaper($db, $logger, 60, 180, 40000, 40000);
        self::assertSame(ServerReaper::RETENTION_DAYS_CAP, $reaper->getHeartbeatRetentionDays());
        self::assertSame(ServerReaper::RETENTION_DAYS_CAP, $reaper->getAuditRetentionDays());
    }

    /**
     * The shared normalization function, pinned directly (mirrors the server
     * StatsCollector::retentionDays() table the reviewer asked to mirror).
     */
    public function testNormalizeRetentionDaysCoercionTable(): void
    {
        // Non-numeric / missing → default.
        self::assertSame(365, ServerReaper::normalizeRetentionDays(null, 365));
        self::assertSame(365, ServerReaper::normalizeRetentionDays('abc', 365));
        self::assertSame(365, ServerReaper::normalizeRetentionDays([], 365));
        // Non-positive → default (the wipe-the-table shapes).
        self::assertSame(365, ServerReaper::normalizeRetentionDays(0, 365));
        self::assertSame(365, ServerReaper::normalizeRetentionDays('0', 365));
        self::assertSame(365, ServerReaper::normalizeRetentionDays(-5, 365));
        // Valid → honored.
        self::assertSame(1, ServerReaper::normalizeRetentionDays(1, 365));
        self::assertSame(90, ServerReaper::normalizeRetentionDays('90', 365));
        self::assertSame(36500, ServerReaper::normalizeRetentionDays(36500, 365));
        // Oversized → cap.
        self::assertSame(36500, ServerReaper::normalizeRetentionDays(40000, 365));
    }

    public function testSweepAuditLogsSkipsDeleteWhenNothingExpired(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deleteIssued = false;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteIssued): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [];
                }
                $deleteIssued = true;
                return 0;
            },
        );

        $reaper = new ServerReaper($db, $logger);
        self::assertSame(0, $reaper->sweepAuditLogs());
        self::assertFalse($deleteIssued, 'No DELETE should run when nothing is expired');
    }

    public function testTickCallsEveryMaintenanceSweep(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var list<string> $sqlCalls */
        $sqlCalls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$sqlCalls): int|array {
                $sqlCalls[] = $sql;
                if (str_starts_with(ltrim($sql), 'SELECT id FROM server_heartbeats')) {
                    return [['id' => 'aaa']];
                }
                if (str_starts_with(ltrim($sql), 'SELECT id FROM audit_logs')) {
                    return [['id' => 'bbb']];
                }
                if (str_starts_with(ltrim($sql), 'SELECT id FROM federation_sessions')) {
                    return [['id' => 'ccc']];
                }
                return 1;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        $reaper->tick();

        // tick() should call markStaleServersOffline, sweepHeartbeats,
        // sweepAuditLogs (R19-11) and sweepDeadFederationSessions (M-HUB-26).
        // Renamed from testTickCallsBothMaintenanceMethods when the third and
        // fourth sweeps landed; the positive-assertion shape is the point —
        // a new sweep joining the tick must be visible here.
        $hasOfflineUpdate = false;
        $hasDelete = false;
        $hasAuditDelete = false;
        $hasFederationDelete = false;
        foreach ($sqlCalls as $sql) {
            if (str_contains($sql, "status = 'offline'")) {
                $hasOfflineUpdate = true;
            }
            if (str_contains($sql, 'DELETE FROM server_heartbeats')) {
                $hasDelete = true;
            }
            if (str_contains($sql, 'DELETE FROM audit_logs')) {
                $hasAuditDelete = true;
            }
            if (str_contains($sql, 'DELETE FROM federation_sessions')) {
                $hasFederationDelete = true;
            }
        }

        self::assertTrue($hasOfflineUpdate, 'Expected an UPDATE to mark servers offline');
        self::assertTrue($hasDelete, 'Expected a DELETE from server_heartbeats');
        self::assertTrue($hasAuditDelete, 'Expected a DELETE from audit_logs');
        self::assertTrue($hasFederationDelete, 'Expected a DELETE from federation_sessions (M-HUB-26)');
    }

    public function testSweepDeadFederationSessionsSelectsClosedExpiredIdsThenDeletesByPrimaryKey(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $selectSql = '';
        $selectParams = null;
        $deleteSql = '';
        $deleteParams = null;
        $db->method('query')->willReturnCallback(
            function (
                string $sql,
                $params = null
            ) use (
                &$selectSql,
                &$selectParams,
                &$deleteSql,
                &$deleteParams
            ): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    $selectSql = $sql;
                    $selectParams = $params;
                    return [['id' => 'sess-1'], ['id' => 'sess-2']];
                }
                $deleteSql = $sql;
                $deleteParams = $params;
                return 2;
            },
        );

        $reaper = new ServerReaper($db, $logger);
        $count = $reaper->sweepDeadFederationSessions();

        self::assertSame(2, $count);
        // The predicate must only ever target CLOSED sessions — a live row is
        // the peer manager's, and this sweep has no business erasing it.
        self::assertStringContainsString('FROM federation_sessions', $selectSql);
        self::assertStringContainsString('alive = 0', $selectSql);
        self::assertStringContainsString(
            'last_heartbeat_at < NOW() - INTERVAL :retention DAY',
            $selectSql,
        );
        // hub-tunnel-050: ordered by `last_heartbeat_at`, the column
        // `idx_last_heartbeat` scans, not by `id` (a filesort over the expired
        // set). The heartbeat/audit sweeps above keep their PK order.
        self::assertStringContainsString('ORDER BY last_heartbeat_at', $selectSql);
        self::assertStringNotContainsString('ORDER BY id', $selectSql);
        self::assertSame(
            ['retention' => ServerReaper::DEFAULT_FEDERATION_SESSION_RETENTION_DAYS],
            $selectParams,
        );
        self::assertStringContainsString('DELETE FROM federation_sessions WHERE id IN (:id_0, :id_1)', $deleteSql);
        self::assertSame(['id_0' => 'sess-1', 'id_1' => 'sess-2'], $deleteParams);
    }

    public function testSweepDeadFederationSessionsSkipsDeleteWhenNothingExpired(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deleteIssued = false;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$deleteIssued): int|array {
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return [];
                }
                $deleteIssued = true;
                return 0;
            },
        );

        $reaper = new ServerReaper($db, $logger);
        self::assertSame(0, $reaper->sweepDeadFederationSessions());
        self::assertFalse($deleteIssued, 'No DELETE should run when nothing is expired');
    }

    public function testGettersReturnConfiguredValues(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $reaper = new ServerReaper($db, $logger, 30, 300, 14, 45);

        self::assertSame(30, $reaper->getIntervalSeconds());
        self::assertSame(300, $reaper->getOfflineThresholdSeconds());
        self::assertSame(14, $reaper->getHeartbeatRetentionDays());
        self::assertSame(45, $reaper->getAuditRetentionDays());
    }

    // =====================================================================
    //  S-hub-once-057 — independent guarded sweep slots
    // =====================================================================

    public function testSweepJobsCoverEveryMaintenanceSweepInOrder(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var list<string> $sqlCalls */
        $sqlCalls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$sqlCalls): int|array {
                $sqlCalls[] = $sql;
                return str_starts_with(ltrim($sql), 'SELECT') ? [['id' => 'x']] : 1;
            },
        );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);

        self::assertSame(
            ['mark_stale_servers_offline', 'heartbeat_sweep', 'audit_sweep', 'federation_session_sweep'],
            array_keys($reaper->sweepJobs()),
            'The named job list is the scheduled contract; a sweep added to the aggregate must '
            . 'be added here as its own slot, or it silently re-joins a sequential chain.',
        );

        $perJobFirstSql = [];
        $issued = 0;
        foreach ($reaper->sweepJobs() as $job => $sweep) {
            $sweep();
            $slice = array_slice($sqlCalls, $issued);
            self::assertNotEmpty($slice, "sweep job '{$job}' issued no SQL");
            $perJobFirstSql[$job] = $slice[0];
            $issued = count($sqlCalls);
        }

        self::assertStringContainsString('UPDATE servers', $perJobFirstSql['mark_stale_servers_offline']);
        self::assertStringContainsString('SELECT id FROM server_heartbeats', $perJobFirstSql['heartbeat_sweep']);
        self::assertStringContainsString('SELECT id FROM audit_logs', $perJobFirstSql['audit_sweep']);
        self::assertStringContainsString(
            'SELECT id FROM federation_sessions',
            $perJobFirstSql['federation_session_sweep'],
        );
    }

    /**
     * THE acceptance pin: one throwing sweep must not starve the others.
     *
     * Under the old single chained callback the UPDATE throw aborted tick()
     * and no heartbeat/audit/federation SQL ever ran in that cycle. Here each
     * job runs through its own guard exactly as its Timer slot does; the three
     * siblings must all still execute, and the cycle reporter must see the
     * failure on every slot (sticky-worst, see runSweepGuarded docblock).
     */
    public function testThrowingSweepDoesNotStarveSiblingSweeps(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $failure = new \RuntimeException('cycle-057 test failure');

        /** @var list<string> $sqlCalls */
        $sqlCalls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$sqlCalls, $failure): int|array {
                $sqlCalls[] = $sql;
                if (str_contains($sql, 'UPDATE servers')) {
                    throw $failure;
                }
                return str_starts_with(ltrim($sql), 'SELECT') ? [['id' => 'x']] : 1;
            },
        );

        // Exactly ONE error log: the failing sweep. Siblings succeeded and
        // must not spam; the starved ones no longer exist.
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'ServerReaper: mark_stale_servers_offline sweep failed',
                self::callback(
                    static fn (array $ctx): bool => ($ctx['job'] ?? null) === 'mark_stale_servers_offline'
                        && ($ctx['error'] ?? null) === 'cycle-057 test failure'
                        && ($ctx['exception'] ?? null) === \RuntimeException::class,
                ),
            );

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);

        /** @var list<\Throwable|null> $reports */
        $reports = [];
        foreach (array_keys($reaper->sweepJobs()) as $job) {
            $reaper->runSweepGuarded($job, static function (?\Throwable $f) use (&$reports): void {
                $reports[] = $f;
            });
        }

        // Siblings ran AFTER the throw: the UPDATE is the first statement,
        // and every later sweep still reached its own SQL.
        self::assertStringContainsString('UPDATE servers', $sqlCalls[0]);
        $siblings = implode("\n", array_slice($sqlCalls, 1));
        self::assertStringContainsString('SELECT id FROM server_heartbeats', $siblings);
        self::assertStringContainsString('SELECT id FROM audit_logs', $siblings);
        self::assertStringContainsString('SELECT id FROM federation_sessions', $siblings);

        // Sticky-worst reporting: one report per slot, all carrying the
        // cycle's failure, so the final heartbeat stamp of the window stays
        // DEGRADED instead of being masked by later clean siblings.
        self::assertCount(4, $reports);
        self::assertSame([$failure, $failure, $failure, $failure], $reports);
    }

    /**
     * A clean cycle clears the sticky failure: the next window's first slot
     * resets it, and every slot of that window reports success again.
     */
    public function testStickyCycleFailureResetsOnTheNextCleanCycle(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var bool $failUpdate toggled between the two report windows below */
        $failUpdate = true;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$failUpdate): int|array {
                if (str_contains($sql, 'UPDATE servers') && $failUpdate) {
                    throw new \RuntimeException('window one');
                }
                return str_starts_with(ltrim($sql), 'SELECT') ? [] : 0;
            },
        );

        $logger->expects(self::once())->method('error');

        $reaper = new ServerReaper($db, $logger, 60, 180, 7);
        $jobs = array_keys($reaper->sweepJobs());

        /** @var list<\Throwable|null> $reports */
        $reports = [];
        $report = static function (?\Throwable $f) use (&$reports): void {
            $reports[] = $f;
        };

        foreach ($jobs as $job) {
            $reaper->runSweepGuarded($job, $report);
        }
        self::assertCount(4, $reports);
        self::assertNotNull($reports[3]);

        // Window two: the UPDATE recovers before the cycle restarts.
        $failUpdate = false;
        $reports = [];
        foreach ($jobs as $job) {
            $reaper->runSweepGuarded($job, $report);
        }
        self::assertSame([null, null, null, null], $reports, 'A recovered cycle must report clean '
            . 'on every slot; a stuck sticky failure would keep the heartbeat DEGRADED forever.');
    }

    public function testRunSweepGuardedRejectsUnknownJob(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->expects(self::never())->method('query');

        $reaper = new ServerReaper($db, $logger);

        $this->expectException(\InvalidArgumentException::class);
        $reaper->runSweepGuarded('no_such_sweep');
    }

    /**
     * Source-shape pin (MaintenanceSweepGuardTest:353 idiom): the SCHEDULED
     * path — what the Timer callback actually holds — must route each slot
     * through the per-sweep guard. If someone re-chains start() back onto
     * runTickGuarded()/tick(), this reds even though every behavioural test
     * above would still pass.
     */
    public function testScheduledSlotsRouteThroughThePerSweepGuard(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/src/ServerReaper.php');
        self::assertIsString($src);
        self::assertMatchesRegularExpression(
            '/Timer::add\(\s*\$this->intervalSeconds,\s*function \(\) use \(\$job, \$onSweep\): void \{\s*'
            . '\$this->runSweepGuarded\(\$job, \$onSweep\);/',
            $src,
            'start() must arm each slot with the guarded per-job callback.',
        );
    }
}
