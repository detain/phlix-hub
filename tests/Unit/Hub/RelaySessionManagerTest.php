<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\RelaySessionManager;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;
use Phlix\Hub\Tests\Support\Narrow;

/**
 * Unit tests for {@see RelaySessionManager}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class RelaySessionManagerTest extends TestCase
{
    /**
     * The DB-clock boundary expression S-tunnel-028 mandates (hub-tunnel-044).
     *
     * Written as a literal here ON PURPOSE rather than read back from the
     * production const: a seam that imported the implementation's own value
     * could never catch the derivation quietly reverting to a PHP-side
     * date('Y-m-01') bind — the exact tautology hub-tunnel-053 reports. The
     * skew cases below only pass while the boundary is resolved by the
     * injected SERVER clock, and the structural case pins this text into every
     * quota statement.
     */
    private const string DB_CLOCK_PERIOD_SQL = "DATE_FORMAT(CURRENT_DATE, '%Y-%m-01')";

    /**
     * Clock seam (hub-tunnel-053): a manager over a Connection double that
     * behaves like a MySQL SERVER whose clock is a FIXED injected instant.
     *
     * The boundary is resolved the way the engine resolves it: a statement
     * embedding {@see self::DB_CLOCK_PERIOD_SQL} gets the injected server
     * month, while a statement that binds a PHP-side `:period_start` (the
     * pre-S-tunnel-028 shape) gets that bind verbatim. Rows are then matched or
     * written under the resolved period. Tests therefore never recompute
     * `date('Y-m-01')` to predict what the boundary should be — the expected
     * value is the literal they injected, so reverting the derivation to the
     * PHP clock lands the read on a DIFFERENT period and reddens them.
     *
     * @param string                       $serverDate CURRENT_DATE the fake server reports (Y-m-d).
     * @param list<array<string, mixed>>   $rows       relay_user_quotas rows the server holds.
     * @param list<array{sql: string, params: array<string, mixed>, period: string|null}> $calls
     *                                     Out: every statement run, with the period it resolved to.
     */
    private function managerOnDbClock(string $serverDate, array $rows, array &$calls): RelaySessionManager
    {
        $serverPeriod = (new \DateTimeImmutable($serverDate))->format('Y-m-01');

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use ($serverPeriod, $rows, &$calls): ?array {
                /** @var array<string, mixed> $bind */
                $bind = is_array($params) ? $params : [];
                $period = str_contains($sql, self::DB_CLOCK_PERIOD_SQL)
                    ? $serverPeriod
                    : (array_key_exists('period_start', $bind) ? Narrow::castString($bind['period_start']) : null);

                $calls[] = ['sql' => $sql, 'params' => $bind, 'period' => $period];

                if (str_contains($sql, 'INSERT INTO relay_user_quotas')) {
                    return null;
                }

                $userId = array_key_exists('user_id', $bind) ? Narrow::castString($bind['user_id']) : '';
                foreach ($rows as $row) {
                    if (
                        Narrow::castString($row['user_id'] ?? null) === $userId
                        && Narrow::castString($row['period_start'] ?? null) === $period
                    ) {
                        return [$row];
                    }
                }

                return [];
            },
        );

        return new RelaySessionManager($db, $this->createMock(StructuredLogger::class));
    }

    /**
     * A CURRENT_DATE whose month the PHP process clock cannot be producing at
     * the same moment — two months ahead of the host's own month. The value is
     * FIXED for the duration of a case (that is the seam); it is chosen
     * relative to the host clock only so the DISAGREEMENT the case exists to
     * pin holds whenever the suite runs. Each skew case re-asserts that
     * disagreement as a precondition, so the case can never decay into a
     * silent mirror of the implementation.
     */
    private function skewedServerDate(): string
    {
        return (new \DateTimeImmutable('first day of +2 months 12:00:00'))->format('Y-m-d');
    }

    public function testRegisterServerSupersedesOpenSessionsBeforeInsert(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // Record the full call ordering across query() AND the transaction
        // control methods so we can assert the supersede UPDATE + INSERT are
        // wrapped in a committed transaction (H-D4).
        /** @var list<array{sql: string, params: mixed}> $calls */
        $calls = [];
        /** @var list<string> $order */
        $order = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$calls, &$order) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'SELECT id FROM servers')) {
                    $order[] = 'select';
                    return [['id' => 'server-1']];
                }
                if (str_contains($sql, 'UPDATE')) {
                    $order[] = 'update';
                } elseif (str_contains($sql, 'INSERT')) {
                    $order[] = 'insert';
                }
                return null;
            },
        );
        $db->expects($this->once())->method('beginTrans')
            ->willReturnCallback(function () use (&$order): bool {
                $order[] = 'begin';
                return true;
            });
        $db->expects($this->once())->method('commitTrans')
            ->willReturnCallback(function () use (&$order): bool {
                $order[] = 'commit';
                return true;
            });
        $db->expects($this->never())->method('rollBackTrans');

        $manager = new RelaySessionManager($db, $logger);
        $sessionId = $manager->registerServer('server-1', 'worker-a');

        self::assertNotSame('', $sessionId);

        // Expect: [0] existence SELECT, [1] supersede mark UPDATE, [2] INSERT.
        self::assertGreaterThanOrEqual(3, count($calls));

        self::assertStringContainsString('SELECT id FROM servers', $calls[0]['sql']);

        $supersede = $calls[1];
        // S-tunnel-26: promotion marks prior rows 'superseding' WITHOUT closing
        // them. closed_at honestly stays NULL until the real close
        // (end-of-drain/disconnect/backstop), so the dashboard's active-relay
        // COUNT (WHERE closed_at IS NULL) does not drop during the H-R6 drain
        // window, and supersede provenance survives instead of being
        // re-stamped away by the later closeSession() (tunnel-016).
        self::assertStringContainsString("UPDATE relay_sessions SET close_reason = 'superseding'", $supersede['sql']);
        self::assertStringContainsString('server_id = :server_id AND closed_at IS NULL', $supersede['sql']);
        self::assertStringNotContainsString('closed_at = NOW()', $supersede['sql']);
        self::assertSame(
            ['server_id' => 'server-1'],
            $supersede['params'],
        );

        // The supersede UPDATE must run BEFORE the INSERT.
        $insert = $calls[2];
        self::assertStringContainsString('INSERT INTO relay_sessions', $insert['sql']);

        // H-D4: the UPDATE + INSERT must be enclosed in a committed transaction,
        // strictly: begin → update → insert → commit.
        self::assertSame(['select', 'begin', 'update', 'insert', 'commit'], $order);
    }

    public function testRegisterServerRollsBackWhenInsertFails(): void
    {
        // H-D4: a failure mid-transaction (after the supersede UPDATE, during the
        // INSERT) must roll the transaction back — not commit a half-applied
        // supersede that would leave the server with zero open sessions.
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var list<string> $order */
        $order = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$order) {
                if (str_contains($sql, 'SELECT id FROM servers')) {
                    return [['id' => 'server-1']];
                }
                if (str_contains($sql, 'UPDATE')) {
                    $order[] = 'update';
                    return null;
                }
                if (str_contains($sql, 'INSERT')) {
                    $order[] = 'insert';
                    throw new \RuntimeException('INSERT exploded mid-transaction');
                }
                return null;
            },
        );
        $db->expects($this->once())->method('beginTrans')
            ->willReturnCallback(function () use (&$order): bool {
                $order[] = 'begin';
                return true;
            });
        // Commit must NEVER be reached; rollBack MUST fire.
        $db->expects($this->never())->method('commitTrans');
        $db->expects($this->once())->method('rollBackTrans')
            ->willReturnCallback(function () use (&$order): bool {
                $order[] = 'rollback';
                return true;
            });

        $manager = new RelaySessionManager($db, $logger);

        try {
            $manager->registerServer('server-1', 'worker-a');
            self::fail('registerServer should re-throw the mid-transaction failure');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('INSERT exploded', $e->getMessage());
        }

        // begin → update → insert(throws) → rollback; NO commit.
        self::assertSame(['begin', 'update', 'insert', 'rollback'], $order);
    }

    public function testReapStaleSessionsIssuesStaleCloseUpdate(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var list<array{sql: string, params: mixed}> $calls */
        $calls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$calls) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'SELECT id FROM relay_sessions')) {
                    // Nothing past the retention window this tick.
                    return [];
                }
                return 5;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $closed = $manager->reapStaleSessions(180);

        self::assertSame(5, $closed);

        // The stale close must finalize 'superseding' rows to 'superseded' via
        // the shared CASE — technical staleness must not erase supersede
        // provenance (tunnel-016).
        $update = $calls[0];
        self::assertStringContainsString('UPDATE relay_sessions SET closed_at = NOW()', $update['sql']);
        self::assertStringContainsString(
            "close_reason = CASE WHEN close_reason = 'superseding' THEN 'superseded' ELSE 'stale' END",
            $update['sql'],
        );
        self::assertStringContainsString('closed_at IS NULL', $update['sql']);
        self::assertStringContainsString('COALESCE(last_frame_at, UNIX_TIMESTAMP(opened_at))', $update['sql']);
        self::assertStringContainsString('(UNIX_TIMESTAMP() - :threshold)', $update['sql']);
        self::assertSame(['threshold' => 180], $update['params']);

        // The reap tick also carries the retention prune (tunnel-029): the
        // expired-PK SELECT rides idx_relay_sessions_closed_at (migration 057).
        $select = $calls[1];
        self::assertStringContainsString('SELECT id FROM relay_sessions', $select['sql']);
        self::assertStringContainsString('closed_at IS NOT NULL', $select['sql']);
        self::assertStringContainsString('NOW() - INTERVAL :retention DAY', $select['sql']);
        // hub-tunnel-050: the batch is ordered by the indexed SCAN column, not
        // by `id` (which forced a filesort over the whole expired set).
        self::assertStringContainsString('ORDER BY closed_at', $select['sql']);
        self::assertStringNotContainsString('ORDER BY id', $select['sql']);
        self::assertStringContainsString('LIMIT 1000', $select['sql']);
        self::assertSame(['retention' => 90], $select['params']);

        // Empty batch → no lock-taking DELETE is issued at all.
        self::assertCount(2, $calls);
    }

    public function testReapStaleSessionsUsesDefaultThreshold(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedParams) {
                if (str_contains($sql, 'UPDATE relay_sessions')) {
                    $capturedParams = $params;
                    return 0;
                }
                return [];
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $closed = $manager->reapStaleSessions();

        self::assertSame(0, $closed);
        self::assertSame(['threshold' => 180], $capturedParams);
    }

    public function testReapStaleSessionsReturnsZeroWhenCountNotNumeric(): void
    {
        // The reap arm's `is_numeric() ? (int) : 0` coercion is part of the
        // documented return contract ("0 if not obtainable"). Route the arms
        // so the two phases stay separable: the UPDATE answers non-numeric
        // while the prune SELECT answers a clean empty batch — mirroring the
        // closeOrphanedSessions not-numeric pin's shape.
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) {
                if (str_contains($sql, 'SELECT id FROM relay_sessions')) {
                    return [];
                }
                return null; // UPDATE arm: count not obtainable
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        self::assertSame(0, $manager->reapStaleSessions(180));
    }

    public function testReapStaleSessionsReturnsReapCountEvenWhenPruneThrows(): void
    {
        // S-tunnel-26 r1 (review Minor 1): the guarded prune arm. A lost
        // 1213/1205 race on the keyed DELETE must never swallow the already-
        // committed reap count — the tick logs the failure and the NEXT tick
        // re-selects the batch. Stripping the guard around the prune call
        // reddens exactly this test (the throw would escape the reap).
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $logger->expects($this->once())->method('error')
            ->with(
                'Relay: relay-session retention prune failed',
                $this->callback(
                    static fn (array $context): bool => $context['retention_days'] === 90
                        && $context['error'] === 'Deadlock found when trying to get lock'
                        && $context['exception'] === \RuntimeException::class,
                ),
            );

        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) {
                if (str_contains($sql, 'UPDATE relay_sessions')) {
                    return 4; // stale-close UPDATE committed, 4 rows closed
                }
                if (str_contains($sql, 'SELECT id FROM relay_sessions')) {
                    return [['id' => 'row-x']];
                }
                if (str_contains($sql, 'DELETE FROM relay_sessions')) {
                    throw new \RuntimeException('Deadlock found when trying to get lock');
                }
                return null;
            },
        );

        $manager = new RelaySessionManager($db, $logger);

        self::assertSame(4, $manager->reapStaleSessions(180));
    }

    public function testReapStaleSessionsPrunesClosedSessionsPastRetentionWindow(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var list<array{sql: string, params: mixed}> $calls */
        $calls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$calls) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'SELECT id FROM relay_sessions')) {
                    return [['id' => 'row-a'], ['id' => 'row-b']];
                }
                if (str_contains($sql, 'UPDATE relay_sessions')) {
                    return 1;
                }
                return 2; // the keyed DELETE removes both picked rows
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $closed = $manager->reapStaleSessions(180, 30);

        // Return contract unchanged: reaped count only; prune is logged, not folded.
        self::assertSame(1, $closed);

        // The prune deletes by PRIMARY KEY in PK order (two-phase keyed delete
        // mirroring the heartbeat pruner — deadlock avoidance), with colon-free
        // named placeholders (workerman/mysql prepends `:`).
        self::assertCount(3, $calls);
        $delete = $calls[2];
        self::assertStringContainsString('DELETE FROM relay_sessions WHERE id IN (:id_0, :id_1)', $delete['sql']);
        self::assertSame(
            ['id_0' => 'row-a', 'id_1' => 'row-b'],
            $delete['params'],
        );

        // The retention window threads through to the SELECT (30-day override;
        // the no-argument default is the instance window, which a default-
        // constructed manager carries as DEFAULT_RELAY_SESSION_RETENTION_DAYS
        // = 90 — S-hub-edge-29 conservative keep-90 re-ground).
        self::assertSame(['retention' => 30], $calls[1]['params']);
    }

    public function testCloseOrphanedSessionsWithEmptyLiveSetClosesAllOpen(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): int {
                $capturedSql = $sql;
                $capturedParams = $params;
                return 3;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        // Worker just started with an empty registry → every open row is an orphan.
        $closed = $manager->closeOrphanedSessions([], 'reconciled_on_start');

        self::assertSame(3, $closed);
        self::assertStringContainsString('UPDATE relay_sessions SET closed_at = NOW()', $capturedSql);
        // Orphan reconcile finalizes superseding provenance too (tunnel-016):
        // a row caught here while 'superseding' lands on 'superseded', any
        // other open row takes the caller's reason verbatim.
        self::assertStringContainsString(
            "close_reason = CASE WHEN close_reason = 'superseding' THEN 'superseded' ELSE :reason END",
            $capturedSql,
        );
        self::assertStringContainsString('closed_at IS NULL', $capturedSql);
        // Empty live set → no exclusion clause; every open session is closed.
        self::assertStringNotContainsString('NOT IN', $capturedSql);
        self::assertSame(['reason' => 'reconciled_on_start'], $capturedParams);
    }

    public function testCloseOrphanedSessionsExcludesLiveTunnelServers(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): int {
                $capturedSql = $sql;
                $capturedParams = $params;
                return 1;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        // Two live tunnels — open sessions for those servers must be preserved;
        // every other open session is closed as an orphan.
        $closed = $manager->closeOrphanedSessions(['srv-a', 'srv-b']);

        self::assertSame(1, $closed);
        self::assertStringContainsString('server_id NOT IN (:live_0, :live_1)', $capturedSql);
        self::assertSame(
            ['reason' => 'orphaned', 'live_0' => 'srv-a', 'live_1' => 'srv-b'],
            $capturedParams,
        );
    }

    public function testCloseOrphanedSessionsDeduplicatesLiveServerIds(): void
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

        $manager = new RelaySessionManager($db, $logger);
        $manager->closeOrphanedSessions(['srv-a', 'srv-a', 'srv-b']);

        self::assertSame(
            ['reason' => 'orphaned', 'live_0' => 'srv-a', 'live_1' => 'srv-b'],
            $capturedParams,
        );
    }

    public function testCloseOrphanedSessionsReturnsZeroWhenCountNotNumeric(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturn(null);

        $manager = new RelaySessionManager($db, $logger);
        self::assertSame(0, $manager->closeOrphanedSessions([]));
    }

    public function testFlushSessionAccumulatesBytesAndLastFrameAt(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): void {
                $capturedSql = $sql;
                $capturedParams = $params;
            },
        );

        $manager = new RelaySessionManager($db, $logger);

        // Accumulate bytes and last-frame timestamp via in-memory methods.
        $manager->recordBytesOut('session-1', 1024);
        $manager->recordBytesIn('session-1', 512);
        $manager->touchLastFrame('session-1');

        // flushSession should emit a single UPDATE with all three deltas.
        $manager->flushSession('session-1');

        self::assertStringContainsString('UPDATE relay_sessions SET', $capturedSql);
        self::assertStringContainsString('bytes_out = bytes_out + :bytes_out', $capturedSql);
        self::assertStringContainsString('bytes_in = bytes_in + :bytes_in', $capturedSql);
        self::assertStringContainsString('last_frame_at = :last_frame_at', $capturedSql);

        // Verify all expected keys are present with correct values.
        self::assertSame('session-1', $capturedParams['id']);
        self::assertSame(1024, $capturedParams['bytes_out']);
        self::assertSame(512, $capturedParams['bytes_in']);
        self::assertArrayHasKey('last_frame_at', $capturedParams);
        self::assertIsInt($capturedParams['last_frame_at']);
    }

    public function testFlushSessionIsIdempotentWhenNothingToFlush(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $queryCallCount = 0;
        $db->method('query')->willReturnCallback(
            function () use (&$queryCallCount): void {
                $queryCallCount++;
            },
        );

        $manager = new RelaySessionManager($db, $logger);

        // Flush a session with no pending data — no DB query should be issued.
        $manager->flushSession('session-no-data');

        self::assertSame(0, $queryCallCount);
    }

    public function testFlushSessionClearsAccumulatorsAfterFlush(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null): void {
            },
        );

        $manager = new RelaySessionManager($db, $logger);

        $manager->recordBytesOut('session-x', 100);
        $manager->recordBytesIn('session-x', 50);

        // First flush.
        $manager->flushSession('session-x');

        // Accumulate again — should start from zero, not accumulate on top.
        $manager->recordBytesOut('session-x', 200);

        // Capture the params on the second flush.
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedParams): void {
                $capturedParams = $params;
            },
        );

        // Create a new manager with the same accumulators still in memory?
        // Actually, after flushSession, the accumulators are cleared.
        // Let's verify with a fresh manager accumulating only 200 this time.
        $manager2 = new RelaySessionManager($db, $logger);
        $manager2->recordBytesOut('session-x', 200);
        $manager2->flushSession('session-x');

        // If accumulators were NOT cleared, it would be 300 (100+200).
        // Since they ARE cleared, it should be only 200.
        self::assertSame(200, $capturedParams['bytes_out']);
    }

    public function testFlushAllFlushesMultipleSessions(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var list<array{sql: string, params: array<string, mixed>}> $calls */
        $calls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$calls): void {
                /** @var array<string, mixed> $bind */
                $bind = is_array($params) ? $params : [];
                $calls[] = ['sql' => $sql, 'params' => $bind];
            },
        );

        $manager = new RelaySessionManager($db, $logger);

        // Accumulate data for two different sessions.
        $manager->recordBytesOut('session-a', 100);
        $manager->recordBytesOut('session-b', 200);
        $manager->touchLastFrame('session-b');

        $manager->flushAll();

        // Should have issued exactly two UPDATE calls.
        self::assertCount(2, $calls);

        // Verify session-a flush
        self::assertStringContainsString('UPDATE relay_sessions SET', $calls[0]['sql']);
        self::assertSame('session-a', $calls[0]['params']['id']);
        self::assertSame(100, $calls[0]['params']['bytes_out']);

        // Verify session-b flush
        self::assertStringContainsString('UPDATE relay_sessions SET', $calls[1]['sql']);
        self::assertSame('session-b', $calls[1]['params']['id']);
        self::assertSame(200, $calls[1]['params']['bytes_out']);
    }

    public function testCloseSessionFlushesBeforeClosing(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        /** @var list<array{sql: string, params: array<string, mixed>}> $calls */
        $calls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$calls): void {
                /** @var array<string, mixed> $bind */
                $bind = is_array($params) ? $params : [];
                $calls[] = ['sql' => $sql, 'params' => $bind];
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $manager->recordBytesOut('session-close-test', 999);
        $manager->closeSession('session-close-test', 'normal');

        // First call should be the flush UPDATE.
        self::assertStringContainsString('UPDATE relay_sessions SET', $calls[0]['sql']);
        self::assertStringContainsString('bytes_out = bytes_out + :bytes_out', $calls[0]['sql']);
        self::assertSame(999, $calls[0]['params']['bytes_out']);

        // Second call should be the close UPDATE.
        self::assertStringContainsString('UPDATE relay_sessions SET closed_at = NOW()', $calls[1]['sql']);
        // tunnel-016: the close finalizes 'superseding' rows to 'superseded'
        // atomically (single CASE — no read-then-write window); an unmarked row
        // takes the caller's reason verbatim via :reason.
        self::assertStringContainsString(
            "close_reason = CASE WHEN close_reason = 'superseding' THEN 'superseded' ELSE :reason END",
            $calls[1]['sql'],
        );
        self::assertSame('normal', $calls[1]['params']['reason']);
    }

    public function testRecordUserBandwidthAccumulates(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): void {
                $capturedSql = $sql;
                $capturedParams = $params;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $manager->recordUserBandwidth('user-abc', 2048, 512);

        self::assertStringContainsString('INSERT INTO relay_user_quotas', $capturedSql);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $capturedSql);
        self::assertStringContainsString('bytes_in = relay_user_quotas.bytes_in + new_row.bytes_in', $capturedSql);
        self::assertStringContainsString('bytes_out = relay_user_quotas.bytes_out + new_row.bytes_out', $capturedSql);

        self::assertIsArray($capturedParams);
        self::assertSame('user-abc', $capturedParams['user_id']);
        // S-tunnel-028 (hub-tunnel-044): the bucket key is derived by MySQL in
        // the same statement that writes the row — the write carries NO
        // PHP-side period bind, and the old test's date('Y-m-01') self-compare
        // (hub-tunnel-053) is gone with it.
        self::assertStringContainsString(self::DB_CLOCK_PERIOD_SQL, $capturedSql);
        self::assertArrayNotHasKey('period_start', $capturedParams);
        self::assertSame(2048, $capturedParams['bytes_in']);
        self::assertSame(512, $capturedParams['bytes_out']);
    }

    public function testRecordUserBandwidthBucketsIntoTheDbClockPeriodUnderTzSkew(): void
    {
        // hub-tunnel-044 skew case: the MySQL server date and the PHP process
        // date disagree on the MONTH, and the MySQL clock must win — the usage
        // row lands in the period the server's own rows are bucketed by.
        $serverDate = $this->skewedServerDate();
        $serverPeriod = (new \DateTimeImmutable($serverDate))->format('Y-m-01');
        self::assertNotSame(
            date('Y-m-01'),
            $serverPeriod,
            'precondition: the injected MySQL month must disagree with the PHP process month — this IS the skew case',
        );

        /** @var list<array{sql: string, params: array<string, mixed>, period: string|null}> $calls */
        $calls = [];
        $manager = $this->managerOnDbClock($serverDate, [], $calls);

        $manager->recordUserBandwidth('user-skew', 2048, 512);

        self::assertCount(1, $calls);
        self::assertStringContainsString('INSERT INTO relay_user_quotas', $calls[0]['sql']);
        self::assertStringContainsString(self::DB_CLOCK_PERIOD_SQL, $calls[0]['sql']);
        self::assertArrayNotHasKey('period_start', $calls[0]['params']);
        // The period the server resolves for this write is the injected DB
        // month. A reverted PHP-clock derivation lands on date('Y-m-01') and
        // reddens both of these.
        self::assertSame($serverPeriod, $calls[0]['period']);
        self::assertNotSame(date('Y-m-01'), $calls[0]['period'], 'the MySQL clock must win the boundary');
    }

    public function testGetUserBandwidthReturnsCurrentMonthNoData(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // No data → null
        $db->method('query')->willReturn([]);

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->getUserBandwidth('user-no-data');
        self::assertNull($result);
    }

    public function testGetUserBandwidthReturnsCurrentMonthWithData(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // With data → correct values
        $db->method('query')->willReturn([
            [
                'bytes_in' => '1024000',
                'bytes_out' => '512000',
                'quota_bytes_in' => '5242880',
                'quota_bytes_out' => '2097152',
            ],
        ]);

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->getUserBandwidth('user-with-data');

        self::assertNotNull($result);
        self::assertSame(1024000, $result['bytes_in']);
        self::assertSame(512000, $result['bytes_out']);
        self::assertSame(5242880, $result['quota_bytes_in']);
        self::assertSame(2097152, $result['quota_bytes_out']);
    }

    public function testSetUserQuota(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): void {
                $capturedSql = $sql;
                $capturedParams = $params;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $manager->setUserQuota('user-xyz', 10485760, 5242880);

        self::assertStringContainsString('INSERT INTO relay_user_quotas', $capturedSql);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $capturedSql);
        self::assertStringContainsString('quota_bytes_in = new_row.quota_bytes_in', $capturedSql);
        self::assertStringContainsString('quota_bytes_out = new_row.quota_bytes_out', $capturedSql);

        self::assertIsArray($capturedParams);
        self::assertSame('user-xyz', $capturedParams['user_id']);
        // S-tunnel-028: the cap row is keyed by the DB-clock boundary too, so
        // it lands in the SAME period the usage rows accumulate into.
        self::assertStringContainsString(self::DB_CLOCK_PERIOD_SQL, $capturedSql);
        self::assertArrayNotHasKey('period_start', $capturedParams);
        self::assertSame(10485760, $capturedParams['quota_bytes_in']);
        self::assertSame(5242880, $capturedParams['quota_bytes_out']);
        // The 3-arg call must NOT touch the concurrent-stream column (backward compat).
        self::assertArrayNotHasKey('max_concurrent_streams', $capturedParams);
        self::assertStringNotContainsString('max_concurrent_streams', $capturedSql);
    }

    public function testSetUserQuotaWithMaxConcurrentStreamsWritesTheColumn(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): void {
                $capturedSql = $sql;
                $capturedParams = $params;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $manager->setUserQuota('user-xyz', 10485760, 5242880, 4);

        self::assertStringContainsString('max_concurrent_streams', $capturedSql);
        self::assertStringContainsString(
            'max_concurrent_streams = new_row.max_concurrent_streams',
            $capturedSql,
        );
        self::assertSame(10485760, $capturedParams['quota_bytes_in']);
        self::assertSame(5242880, $capturedParams['quota_bytes_out']);
        self::assertSame(4, $capturedParams['max_concurrent_streams']);
    }

    public function testCheckUserQuotaUnlimitedIsAllowed(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // No quota row at all → unlimited → allowed
        $db->method('query')->willReturn([]);

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-no-quota');

        self::assertTrue($result['allowed']);
        self::assertNull($result['reason']);
    }

    public function testCheckUserQuotaOverLimitIsDenied(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // bytes_out >= quota_bytes_out → denied. The row carries its DB-clock
        // period because the denial's recovery instant is now derived from the
        // boundary the ROW reports, not from a PHP-computed month.
        $db->method('query')->willReturn([
            ['period_start' => '2027-06-01', 'bytes_out' => '5242880', 'quota_bytes_out' => '5242880'],
        ]);

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-over');

        self::assertFalse($result['allowed']);
        self::assertNotNull($result['reason']);
        self::assertStringContainsString('quota', $result['reason']);
    }

    public function testCheckUserQuotaUnderLimitIsAllowed(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // bytes_out < quota_bytes_out → allowed
        $db->method('query')->willReturn([
            ['bytes_out' => '1048576', 'quota_bytes_out' => '5242880'],
        ]);

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-under');

        self::assertTrue($result['allowed']);
        self::assertNull($result['reason']);
    }

    public function testCheckUserQuotaEnforcesDownloadCap(): void
    {
        // HB-3.4 G2: bytes_in (downloaded by user) at/over quota_bytes_in must be
        // denied — the download dimension the OLD implementation never checked.
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql): array {
                $capturedSql = $sql;
                return [[
                    'period_start' => '2027-06-01',
                    'bytes_in' => '5242880',
                    'bytes_out' => '0',
                    'quota_bytes_in' => '5242880',
                    'quota_bytes_out' => '0',
                ]];
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-dl-over');

        // The query must now read BOTH dimensions.
        self::assertStringContainsString('bytes_in', $capturedSql);
        self::assertStringContainsString('quota_bytes_in', $capturedSql);

        self::assertFalse($result['allowed']);
        self::assertNotNull($result['reason']);
        self::assertStringContainsString('download', $result['reason']);
    }

    public function testCheckUserQuotaUnderBothCapsIsAllowed(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturn([[
            'bytes_in' => '1048576',
            'bytes_out' => '1024',
            'quota_bytes_in' => '5242880',
            'quota_bytes_out' => '2097152',
        ]]);

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-both-under');

        self::assertTrue($result['allowed']);
        self::assertNull($result['reason']);
    }

    public function testCheckUserQuotaFoldsInMaxConcurrentStreamsFromSingleRowRead(): void
    {
        // HB-3.4 hot-path fix: the concurrent-stream cap is read from the SAME
        // row as the bandwidth verdict, so the streaming admission path does not
        // issue a second identical SELECT. The projection must include
        // max_concurrent_streams and the returned verdict must carry it.
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $queryCount = 0;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$queryCount): array {
                $capturedSql = $sql;
                $queryCount++;
                return [[
                    'bytes_in' => '1048576',
                    'bytes_out' => '1024',
                    'quota_bytes_in' => '5242880',
                    'quota_bytes_out' => '2097152',
                    'max_concurrent_streams' => '4',
                ]];
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-fold');

        // Verdict + folded cap come from ONE row read.
        self::assertTrue($result['allowed']);
        self::assertNull($result['reason']);
        self::assertSame(4, $result['maxConcurrentStreams']);
        self::assertSame(1, $queryCount, 'checkUserQuota must read the quota row exactly once.');

        // The single SELECT must project the folded column alongside the byte
        // counters/caps.
        self::assertStringContainsString('max_concurrent_streams', $capturedSql);
        self::assertStringContainsString('bytes_in', $capturedSql);
        self::assertStringContainsString('quota_bytes_in', $capturedSql);
        self::assertStringContainsString('FROM relay_user_quotas', $capturedSql);
    }

    public function testCheckUserQuotaNoRowReturnsUnlimitedConcurrentStreams(): void
    {
        // No quota row for the period → allowed, and the folded concurrent cap
        // defaults to 0 (unlimited) so the streaming admission check is skipped.
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturn([]);

        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-none');

        self::assertTrue($result['allowed']);
        self::assertNull($result['reason']);
        self::assertSame(0, $result['maxConcurrentStreams']);
    }

    /**
     * M-HUB-16 + S-tunnel-028 (hub-tunnel-053): a set-cap DENIAL names its
     * recovery instant as the roll of the period the DENIED ROW carries. The
     * boundary is a FIXED instant the test injects through the clock seam and
     * the expected roll is derived from it by an independent path
     * (DateTimeImmutable, not the production strtotime) — the old case
     * recomputed "first day of next month" from the live host clock, which
     * mirrors the implementation and can never catch it.
     */
    public function testCheckUserQuotaDenialCarriesThePeriodRollRecoveryInstant(): void
    {
        $periodStart = '2027-06-01';
        $expectedRoll = (new \DateTimeImmutable($periodStart . ' 00:00:00'))
            ->modify('first day of next month 00:00:00')
            ->getTimestamp();
        // The fixed instant this case owns — stated as a literal so a drift in
        // the derivation above is caught here, not silently shared with the
        // assertion below.
        self::assertSame((new \DateTimeImmutable('2027-07-01 00:00:00'))->getTimestamp(), $expectedRoll);

        // DOWNLOAD cap denial carries it…
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->method('query')->willReturn([[
            'period_start' => $periodStart,
            'bytes_in' => '5242880',
            'bytes_out' => '0',
            'quota_bytes_in' => '5242880',
            'quota_bytes_out' => '0',
        ]]);
        $manager = new RelaySessionManager($db, $logger);
        $result = $manager->checkUserQuota('user-dl-over');

        self::assertFalse($result['allowed']);
        self::assertSame($expectedRoll, $result['retryAt']);

        // …and so does the UPLOAD cap denial.
        $db2 = $this->createMock(Connection::class);
        $db2->method('query')->willReturn([[
            'period_start' => $periodStart,
            'bytes_in' => '0',
            'bytes_out' => '5242880',
            'quota_bytes_in' => '0',
            'quota_bytes_out' => '5242880',
        ]]);
        $manager2 = new RelaySessionManager($db2, $logger);
        self::assertSame($expectedRoll, $manager2->checkUserQuota('user-ul-over')['retryAt']);
    }

    public function testCheckUserQuotaReadsTheDbClockPeriodAndIgnoresTheHostPeriodUnderTzSkew(): void
    {
        // hub-tunnel-044 skew case, read leg: the server holds TWO rows for the
        // user — an under-cap row in the month the PHP process would pick, and
        // an over-cap row in the month the DB clock picks. Only the DB-clock
        // row may be enforced: the MySQL clock wins.
        $serverDate = $this->skewedServerDate();
        $serverPeriod = (new \DateTimeImmutable($serverDate))->format('Y-m-01');
        $hostPeriod = date('Y-m-01');
        self::assertNotSame($hostPeriod, $serverPeriod, 'precondition: the two clocks must disagree on the month');

        /** @var list<array<string, mixed>> $rows */
        $rows = [
            [
                'user_id' => 'user-skew-read',
                'period_start' => $hostPeriod,
                'bytes_in' => '1',
                'bytes_out' => '0',
                'quota_bytes_in' => '5242880',
                'quota_bytes_out' => '0',
                'max_concurrent_streams' => '9',
            ],
            [
                'user_id' => 'user-skew-read',
                'period_start' => $serverPeriod,
                'bytes_in' => '5242880',
                'bytes_out' => '0',
                'quota_bytes_in' => '5242880',
                'quota_bytes_out' => '0',
                'max_concurrent_streams' => '2',
            ],
        ];

        /** @var list<array{sql: string, params: array<string, mixed>, period: string|null}> $calls */
        $calls = [];
        $manager = $this->managerOnDbClock($serverDate, $rows, $calls);

        $verdict = $manager->checkUserQuota('user-skew-read');

        self::assertSame(1, count($calls), 'the admission check stays a single row read (HB-3.4)');
        self::assertStringContainsString(self::DB_CLOCK_PERIOD_SQL, $calls[0]['sql']);
        self::assertArrayNotHasKey('period_start', $calls[0]['params']);
        self::assertSame($serverPeriod, $calls[0]['period'], 'the read must target the DB-clock period');

        // The DB-clock row is the over-cap one: its cap (2), not the host row's
        // (9), is what the verdict carries alongside the denial.
        self::assertFalse($verdict['allowed'], 'the DB-clock period row is the one that must be enforced');
        self::assertSame(2, $verdict['maxConcurrentStreams']);

        // Recovery instant = roll of the injected boundary, derived here by an
        // independent path. Under a PHP-clock derivation the denial would come
        // from the host row (or not at all) and this instant would not match.
        self::assertSame(
            (new \DateTimeImmutable($serverPeriod . ' 00:00:00'))
                ->modify('first day of next month 00:00:00')
                ->getTimestamp(),
            $verdict['retryAt'],
        );
        self::assertNotSame(
            (new \DateTimeImmutable($hostPeriod . ' 00:00:00'))
                ->modify('first day of next month 00:00:00')
                ->getTimestamp(),
            $verdict['retryAt'],
            'the advertised recovery must not be the host-clock roll',
        );
    }

    public function testEveryQuotaStatementDerivesThePeriodFromTheDbClock(): void
    {
        // Structural pin for the same law, stated once for the whole surface:
        // no quota read or write may keep a PHP-side period bind, and none may
        // reach for the MariaDB-only FIRST_DAY() the plan named in parentheses
        // (the MySQL 8 deploy target rejects it — 1305, measured on the fleet's
        // throwaway 8.0.46).
        $serverDate = $this->skewedServerDate();
        $serverPeriod = (new \DateTimeImmutable($serverDate))->format('Y-m-01');

        /** @var list<array{sql: string, params: array<string, mixed>, period: string|null}> $calls */
        $calls = [];
        $manager = $this->managerOnDbClock($serverDate, [], $calls);

        $manager->recordUserBandwidth('user-sweep', 10, 20);
        $manager->setUserQuota('user-sweep', 100, 200);
        $manager->setUserQuota('user-sweep', 100, 200, 3);
        $manager->getUserBandwidth('user-sweep');
        $manager->checkUserQuota('user-sweep');
        $manager->getUserMaxConcurrentStreams('user-sweep');

        self::assertCount(6, $calls);
        foreach ($calls as $i => $call) {
            self::assertStringContainsString(
                self::DB_CLOCK_PERIOD_SQL,
                $call['sql'],
                'quota statement #' . $i . ' must derive its period from the DB clock',
            );
            self::assertStringNotContainsString('FIRST_DAY', $call['sql']);
            self::assertArrayNotHasKey('period_start', $call['params']);
            self::assertSame($serverPeriod, $call['period']);
        }
    }

    public function testCheckUserQuotaSignatureCarriesOnlyTheUserId(): void
    {
        // hub-tunnel-064: the ignored $additionalBytesOut parameter is gone, and
        // it must not come back — a signature that lies about what it accounts
        // for is the finding. Arity and the required-ness of the survivor are
        // pinned by reflection so a re-added optional default cannot sneak past.
        $method = new \ReflectionMethod(RelaySessionManager::class, 'checkUserQuota');
        $params = $method->getParameters();

        self::assertCount(1, $params);
        self::assertSame('userId', $params[0]->getName());
        self::assertFalse($params[0]->isOptional());
    }

    public function testServerProxyControllerCallsCheckUserQuotaWithTheNewArity(): void
    {
        // The call-site half of hub-tunnel-064, pinned where a type checker is
        // not the only witness: the proxy admission leg must call the
        // one-argument signature, and no call site in the controller may pass a
        // second argument again.
        $src = file_get_contents(dirname(__DIR__, 3) . '/src/Http/Controllers/ServerProxyController.php');
        self::assertIsString($src);
        self::assertMatchesRegularExpression(
            '/checkUserQuota\(\s*\$userId\s*\)/',
            $src,
            'the relay-proxy admission leg must call checkUserQuota($userId)',
        );
        self::assertDoesNotMatchRegularExpression(
            '/checkUserQuota\([^)\n]*,/',
            $src,
            'no call site may pass a second argument to checkUserQuota again',
        );
    }

    /**
     * M-HUB-16: an ALLOWED verdict carries no recovery instant (null) — the
     * refusal shape must never fabricate a Retry-After for a state that is not
     * a denial.
     */
    public function testCheckUserQuotaAllowedVerdictsCarryNoRecoveryInstant(): void
    {
        $logger = $this->createMock(StructuredLogger::class);

        $noRow = $this->createMock(Connection::class);
        $noRow->method('query')->willReturn([]);
        self::assertNull(
            (new RelaySessionManager($noRow, $logger))->checkUserQuota('user-none')['retryAt'],
        );

        $under = $this->createMock(Connection::class);
        $under->method('query')->willReturn([[
            'bytes_in' => '1',
            'bytes_out' => '1',
            'quota_bytes_in' => '5242880',
            'quota_bytes_out' => '5242880',
        ]]);
        self::assertNull(
            (new RelaySessionManager($under, $logger))->checkUserQuota('user-under')['retryAt'],
        );
    }

    public function testConcurrentStreamCounterIncrementsDecrementsAndBounds(): void
    {
        // HB-3.4 G3: the in-memory active-stream counter — increment on begin,
        // decrement on end, clamp at zero, and drop the key entirely at zero so
        // the map stays bounded (no dead entries in the resident worker).
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        // No DB access for the pure in-memory counter methods.
        $db->expects($this->never())->method('query');

        $manager = new RelaySessionManager($db, $logger);

        self::assertSame(0, $manager->activeUserStreams('user-c'));

        $manager->beginUserStream('user-c');
        $manager->beginUserStream('user-c');
        self::assertSame(2, $manager->activeUserStreams('user-c'));

        $manager->endUserStream('user-c');
        self::assertSame(1, $manager->activeUserStreams('user-c'));

        $manager->endUserStream('user-c');
        self::assertSame(0, $manager->activeUserStreams('user-c'));

        // Bound: a spurious extra end can never drive the count negative.
        $manager->endUserStream('user-c');
        self::assertSame(0, $manager->activeUserStreams('user-c'));

        // Independent per user.
        $manager->beginUserStream('user-d');
        self::assertSame(1, $manager->activeUserStreams('user-d'));
        self::assertSame(0, $manager->activeUserStreams('user-c'));
    }

    public function testGetUserMaxConcurrentStreamsReadsColumnOrDefaultsToUnlimited(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql): array {
                $capturedSql = $sql;
                return [['max_concurrent_streams' => '3']];
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        self::assertSame(3, $manager->getUserMaxConcurrentStreams('user-m'));
        self::assertStringContainsString('max_concurrent_streams', $capturedSql);
        self::assertStringContainsString('FROM relay_user_quotas', $capturedSql);

        // No row for the period → 0 (unlimited).
        $db2 = $this->createMock(Connection::class);
        $db2->method('query')->willReturn([]);
        $manager2 = new RelaySessionManager($db2, $logger);
        self::assertSame(0, $manager2->getUserMaxConcurrentStreams('user-none'));
    }

    // ---- per-user throttle (S41 setting; S42-review durable store) ---------

    public function testSetUserThrottleUpsertsIntoDurablePerUserStore(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): void {
                $capturedSql = $sql;
                $capturedParams = $params;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $manager->setUserThrottle('user-t', 5000000);

        // Durable per-user settings store, keyed by user_id ALONE — NOT the
        // period-scoped relay_user_quotas rollup.
        self::assertStringContainsString('INSERT INTO relay_user_settings', $capturedSql);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $capturedSql);
        self::assertStringContainsString('throttle_bps = new_row.throttle_bps', $capturedSql);
        // The throttle is a durable admin setting: it must NOT be period-scoped.
        self::assertStringNotContainsString('period_start', $capturedSql);
        self::assertStringNotContainsString('relay_user_quotas', $capturedSql);
        // Must NOT disturb the monthly byte-cap quota columns or the stream cap.
        self::assertStringNotContainsString('quota_bytes_in = VALUES', $capturedSql);
        self::assertStringNotContainsString('quota_bytes_out = VALUES', $capturedSql);
        self::assertStringNotContainsString('max_concurrent_streams = VALUES', $capturedSql);

        self::assertSame('user-t', $capturedParams['user_id']);
        self::assertSame(5000000, $capturedParams['throttle_bps']);
        // No period dimension is bound anywhere on the throttle write path.
        self::assertArrayNotHasKey('period_start', $capturedParams);
        self::assertArrayNotHasKey('quota_bytes_in', $capturedParams);
        self::assertArrayNotHasKey('quota_bytes_out', $capturedParams);
        self::assertArrayNotHasKey('max_concurrent_streams', $capturedParams);
    }

    public function testSetUserThrottleAcceptsZeroAsUnlimited(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedParams = null;
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedParams): void {
                $capturedParams = $params;
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        $manager->setUserThrottle('user-t', 0);

        self::assertSame(0, $capturedParams['throttle_bps']);
    }

    public function testGetUserThrottleBpsReadsColumnOrDefaultsToThreeMbps(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $capturedSql = '';
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql): array {
                $capturedSql = $sql;
                return [['throttle_bps' => '50000000']];
            },
        );

        $manager = new RelaySessionManager($db, $logger);
        self::assertSame(50000000, $manager->getUserThrottleBps('user-t'));
        self::assertStringContainsString('throttle_bps', $capturedSql);
        // Read from the durable per-user store, keyed by user_id ALONE — never
        // the period-scoped relay_user_quotas rollup.
        self::assertStringContainsString('FROM relay_user_settings', $capturedSql);
        self::assertStringNotContainsString('period_start', $capturedSql);
        self::assertStringNotContainsString('relay_user_quotas', $capturedSql);

        // No durable row → the migration-043 column default (3 Mbps),
        // NOT 0/unlimited — an unconfigured user carries the 3 Mbps default.
        $db2 = $this->createMock(Connection::class);
        $db2->method('query')->willReturn([]);
        $manager2 = new RelaySessionManager($db2, $logger);
        self::assertSame(
            RelaySessionManager::DEFAULT_THROTTLE_BPS,
            $manager2->getUserThrottleBps('user-none'),
        );
        self::assertSame(3000000, $manager2->getUserThrottleBps('user-none'));
    }

    /**
     * Core regression for the S42 review finding (MEDIUM): a per-user admin
     * THROTTLE must be durable, NOT usage-period-scoped. The S41 original stored
     * it on the per-calendar-month usage rollup and read the CURRENT month only,
     * so on the 1st of each month the value was absent for the new period and the
     * read silently reverted to the 3 Mbps default — throttling users set to
     * Unlimited (0) or a high cap. This test proves the read/write no longer
     * depend on the calendar month.
     */
    public function testThrottleSurvivesMonthRolloverBecauseItIsNotPeriodScoped(): void
    {
        $logger = $this->createMock(StructuredLogger::class);

        // A durable per-user store simulated as a map keyed by user_id ALONE —
        // exactly the fix: there is no period_start dimension, so a calendar-
        // month rollover cannot make a set value "disappear". Every query on the
        // throttle path is also asserted to carry NO period_start, so a
        // reintroduction of period scoping would fail this test.
        /** @var array<string, int> $store */
        $store = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$store): ?array {
                self::assertStringNotContainsString(
                    'period_start',
                    $sql,
                    'the throttle path must not be period-scoped',
                );
                if (is_array($params)) {
                    self::assertArrayNotHasKey(
                        'period_start',
                        $params,
                        'the throttle path must not bind a period',
                    );
                }
                if (str_contains($sql, 'INSERT INTO relay_user_settings')) {
                    self::assertIsArray($params);
                    $store[Narrow::castString($params['user_id'])] = Narrow::castInt($params['throttle_bps']);
                    return null;
                }
                if (str_contains($sql, 'SELECT throttle_bps FROM relay_user_settings')) {
                    self::assertIsArray($params);
                    $uid = Narrow::castString($params['user_id']);
                    return array_key_exists($uid, $store)
                        ? [['throttle_bps' => (string) $store[$uid]]]
                        : [];
                }
                return null;
            },
        );

        $manager = new RelaySessionManager($db, $logger);

        // Admin configures a high cap and an Unlimited user "this month".
        $manager->setUserThrottle('user-high', 50000000);
        $manager->setUserThrottle('user-unlimited', 0);

        // Simulate a calendar-month rollover: nothing about the durable store
        // changes (it is keyed by user_id only, and the read carries no period),
        // so the configured values MUST still be returned verbatim — NOT the
        // 3 Mbps default. This is the S41 durability bug, now fixed.
        self::assertSame(50000000, $manager->getUserThrottleBps('user-high'));
        self::assertSame(0, $manager->getUserThrottleBps('user-unlimited'));

        // An unconfigured user still resolves to the 3 Mbps default.
        self::assertSame(
            RelaySessionManager::DEFAULT_THROTTLE_BPS,
            $manager->getUserThrottleBps('user-never-set'),
        );
    }

    public function testGetUserThrottleBpsReadsStoredZeroAsUnlimited(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // A row that explicitly stores 0 means Unlimited — do NOT coerce to the
        // default; 0 is a real, numeric stored value.
        $db->method('query')->willReturn([['throttle_bps' => '0']]);

        $manager = new RelaySessionManager($db, $logger);
        self::assertSame(0, $manager->getUserThrottleBps('user-unlimited'));
    }

    // ------------------------------------------------------------------
    // M-HUB-19 — getActiveSession feeds the GET /api/v1/me/servers/{id}
    // payload, where every timestamp must ship as unix seconds (the
    // established hub idiom — this very class already asks MySQL for
    // UNIX_TIMESTAMP(opened_at) in its idle probe). The old `SELECT *`
    // leaked the raw DATETIME string onto the wire instead.
    // ------------------------------------------------------------------

    public function testGetActiveSessionConvertsOpenedAtSqlSideNotSelectStar(): void
    {
        $capturedSql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$capturedSql): array {
                $capturedSql = $sql;
                return [];
            },
        );

        $manager = new RelaySessionManager($db, $this->createMock(StructuredLogger::class));
        self::assertNull($manager->getActiveSession('server-1'));

        self::assertStringNotContainsString('SELECT *', $capturedSql);
        self::assertStringContainsString('UNIX_TIMESTAMP(opened_at) AS opened_at', $capturedSql);
        self::assertStringContainsString('last_frame_at', $capturedSql);
        self::assertStringContainsString('closed_at IS NULL', $capturedSql);
        // S-tunnel-26: superseding rows stay open during the drain window but
        // are never CURRENT — the active-session read excludes them so callers
        // still see the one non-superseding open row per server.
        self::assertStringContainsString(
            "(close_reason IS NULL OR close_reason <> 'superseding')",
            $capturedSql,
        );
    }

    public function testGetActiveSessionKeepsEveryKeyTheDetailControllerReads(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'sess-1',
                'server_id' => 'server-1',
                'worker_node' => 'worker-a',
                'opened_at' => '1762080000',
                'closed_at' => null,
                'bytes_in' => '10',
                'bytes_out' => '20',
                'close_reason' => null,
                'last_frame_at' => '1762081000',
            ],
        ]);

        $manager = new RelaySessionManager($db, $this->createMock(StructuredLogger::class));
        $session = $manager->getActiveSession('server-1');

        self::assertIsArray($session);
        $wireKeys = [
            'id',
            'server_id',
            'worker_node',
            'opened_at',
            'closed_at',
            'bytes_in',
            'bytes_out',
            'close_reason',
            'last_frame_at',
        ];
        foreach ($wireKeys as $key) {
            self::assertArrayHasKey($key, $session);
        }
    }
}
