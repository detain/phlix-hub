<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Federation\FederationSessionManager;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see FederationSessionManager}.
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationSessionManagerTest extends TestCase
{
    public function testRegisterSessionRetiresStaleLiveRowsThenInsertsAndUpdatesPeer(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $sqls = [];

        // C-1(2)/L-6 hygiene: registerSession now FIRST marks any previous
        // live session of the same peer dead, so a re-hello cannot leave an
        // orphan alive=1 row behind. 3 queries total.
        $db->expects(self::exactly(3))
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$sqls) {
                $sqls[] = $sql;
                if (str_contains($sql, 'SET alive = 0 WHERE peer_id')) {
                    self::assertSame('peer-123', $params['peer_id']);
                    return [];
                }
                if (str_contains($sql, 'INSERT INTO federation_sessions')) {
                    self::assertSame('peer-123', $params['peer_id']);
                    return [];
                }
                if (str_contains($sql, 'UPDATE federation_peers')) {
                    self::assertSame('peer-123', $params['id']);
                    self::assertSame('connected', $params['status']);
                    return [];
                }
                return [];
            });

        $logger->expects(self::once())
            ->method('info');

        // hub-tunnel-048 (S-tunnel-031): the three writes are one unit of work
        // — BEGIN before the first statement, COMMIT after the last, exactly
        // like the relay sibling RelaySessionManager::registerServer().
        $db->expects(self::once())->method('beginTrans');
        $db->expects(self::once())->method('commitTrans');
        $db->expects(self::never())->method('rollBackTrans');

        $manager = new FederationSessionManager($db, $logger);
        $sessionId = $manager->registerSession('peer-123');

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $sessionId
        );
        self::assertStringContainsString('alive = 0', $sqls[0]);
    }

    /**
     * hub-tunnel-048 (S-tunnel-031) mid-failure arm: when the INSERT throws
     * after the supersede UPDATE has already run, the whole unit of work is
     * rolled back — no skew between federation_sessions (old row dead, new row
     * absent) and federation_peers (status never moved). The original error
     * propagates unchanged.
     */
    public function testRegisterSessionRollsBackMidSequenceFailureLeavingNoSkew(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')
            ->willReturnCallback(function (string $sql): int {
                if (str_contains($sql, 'INSERT INTO federation_sessions')) {
                    throw new RuntimeException('socket died mid-insert');
                }
                return 1;
            });

        $db->expects(self::once())->method('beginTrans');
        $db->expects(self::never())->method('commitTrans');
        // The peers UPDATE (third statement) must never run: the throw
        // happened inside the txn, so the BEGIN..COMMIT window closed at the
        // rollback. 2 queries attempted: supersede UPDATE + INSERT.
        $db->expects(self::exactly(2))->method('query');
        $db->expects(self::once())->method('rollBackTrans');

        $logger->expects(self::never())->method('info');

        $manager = new FederationSessionManager($db, $logger);

        $thrown = null;
        try {
            $manager->registerSession('peer-123');
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'the original diagnosable error must propagate');
        self::assertSame('socket died mid-insert', $thrown->getMessage());
    }

    /**
     * hub-tunnel-006 lesson carried into the new txn (mirrors
     * RelaySessionManager::registerServer): when the pooled connection died
     * first, rollBackTrans() itself throws — that secondary failure must be
     * announced, not allowed to mask the original error.
     */
    public function testRegisterSessionRethrowsOriginalWhenRollbackAlsoFails(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')
            ->willReturnCallback(function (string $sql): int {
                if (str_contains($sql, 'INSERT INTO federation_sessions')) {
                    throw new RuntimeException('original insert failure');
                }
                return 1;
            });
        $db->method('rollBackTrans')
            ->willThrowException(new RuntimeException('connection already gone'));

        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Failed to roll back failed federation session registration',
                self::callback(function (array $context): bool {
                    return $context['peer_id'] === 'peer-123'
                        && $context['rollback_error'] === 'connection already gone';
                }),
            );

        $manager = new FederationSessionManager($db, $logger);

        $this->expectExceptionMessage('original insert failure');
        $manager->registerSession('peer-123');
    }

    /**
     * H-2 regression: by-peer heartbeat resolves the peer's LIVE session row
     * and touches it by its own id — the bug was hub UUIDs being fed to the
     * session-UUID WHERE clause (0 rows, reaper ate live links).
     */
    public function testTouchHeartbeatByPeerIdUpdatesTheLiveSessionRow(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $calls = [];
        $db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$calls) {
                $calls[] = [$sql, $params];
                if (str_contains($sql, 'SELECT id FROM federation_sessions')) {
                    self::assertSame('peer-777', $params['peer_id']);
                    self::assertStringContainsString('alive = 1', $sql);
                    return [['id' => 'sess-live-1']];
                }
                self::assertStringContainsString('UPDATE federation_sessions', $sql);
                self::assertSame('sess-live-1', $params['id']);
                return [];
            });

        $manager = new FederationSessionManager($db, $logger);

        self::assertTrue($manager->touchHeartbeatByPeerId('peer-777'));
    }

    public function testTouchHeartbeatByPeerIdReturnsFalseWithoutLiveSession(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('SELECT id FROM federation_sessions'),
                ['peer_id' => 'peer-dead'],
            )
            ->willReturn([]);

        $manager = new FederationSessionManager($db, $logger);

        self::assertFalse($manager->touchHeartbeatByPeerId('peer-dead'));
    }

    public function testTouchHeartbeatUpdatesSession(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        // S-tunnel-27 (phlix-hub-tunnel-032): the touch updates the heartbeat
        // column ONLY. Historically the same SQL also incremented bytes_sent and
        // bytes_received by 1 per touch, turning session volumes into a fabricated
        // tick counter; real byte volumes now arrive exclusively through the
        // recordBytes* sinks wired at the actual send/receive sites.
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(
                    fn (string $sql): bool => str_contains($sql, 'UPDATE federation_sessions')
                        && str_contains($sql, 'SET last_heartbeat_at = NOW()')
                        && !str_contains($sql, 'bytes_sent')
                        && !str_contains($sql, 'bytes_received')
                ),
                ['id' => 'session-456']
            )
            ->willReturn([]);

        $manager = new FederationSessionManager($db, $logger);
        $manager->touchHeartbeat('session-456');
    }

    public function testRecordBytesOutUpdatesBytesSent(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(fn (string $sql) => str_contains($sql, 'bytes_sent')),
                ['bytes' => 1024, 'id' => 'session-789']
            )
            ->willReturn([]);

        $manager = new FederationSessionManager($db, $logger);
        $manager->recordBytesOut('session-789', 1024);
    }

    public function testRecordBytesInUpdatesBytesReceived(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(fn (string $sql) => str_contains($sql, 'bytes_received')),
                ['bytes' => 2048, 'id' => 'session-abc']
            )
            ->willReturn([]);

        $manager = new FederationSessionManager($db, $logger);
        $manager->recordBytesIn('session-abc', 2048);
    }

    public function testCloseSessionMarksSessionDeadAndUpdatesPeer(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $sqls = [];
        $db->expects(self::exactly(3))
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$sqls) {
                $sqls[] = $sql;
                if (str_contains($sql, 'SELECT peer_id')) {
                    return [['peer_id' => 'peer-xyz']];
                }
                if (str_contains($sql, 'UPDATE federation_sessions') && str_contains($sql, 'alive = 0')) {
                    // hub-tunnel-051: the close is a compare-and-set, and the
                    // driver answers an UPDATE with its rowCount (int), not an
                    // array — the honest contract WriteResult documents.
                    self::assertStringContainsString('AND alive = 1', $sql);
                    return 1;
                }
                if (str_contains($sql, 'UPDATE federation_peers')) {
                    self::assertSame('peer-xyz', $params['id']);
                    self::assertSame('disconnected', $params['status']);
                    return 1;
                }
                return 0;
            });

        $logger->expects(self::once())
            ->method('info')
            ->with(
                'Federation session closed',
                self::callback(function (array $context) {
                    return $context['session_id'] === 'session-close'
                        && $context['peer_id'] === 'peer-xyz';
                })
            );

        $manager = new FederationSessionManager($db, $logger);
        $manager->closeSession('session-close');
    }

    /**
     * hub-tunnel-051 (S-tunnel-031): the second close of one session must
     * write NOTHING downstream. The guarded UPDATE matches no live row, so
     * MySQL answers rowCount 0 and the peer-status write is skipped — a
     * stale close arm (late onClose, admin disconnect) can no longer
     * re-stamp federation_peers.status behind a newer live link.
     */
    public function testCloseSessionTwiceIsANoOpForThePeerWrite(): void
    {
        $alive = 1;
        $peerStatusWrites = 0;
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$alive, &$peerStatusWrites): int|array {
                if (str_contains($sql, 'SELECT peer_id')) {
                    return $alive === 1 ? [['peer_id' => 'peer-xyz']] : [];
                }
                if (str_contains($sql, 'UPDATE federation_sessions')) {
                    self::assertStringContainsString('AND alive = 1', $sql, 'close must be guarded on live state');
                    if ($alive !== 1) {
                        return 0; // rowCount of a changed-rows UPDATE: nothing flipped.
                    }
                    $alive = 0;
                    return 1;
                }
                if (str_contains($sql, 'UPDATE federation_peers')) {
                    $peerStatusWrites++;
                    return 1;
                }
                return 0;
            });

        /** @var list<array{0: string, 1: array<string, mixed>}> $logLines */
        $logLines = [];
        $logger->expects(self::exactly(2))
            ->method('info')
            ->willReturnCallback(function (string $message, array $context) use (&$logLines): void {
                $logLines[] = [$message, $context];
            });

        $manager = new FederationSessionManager($db, $logger);
        $manager->closeSession('session-double');
        $manager->closeSession('session-double');

        self::assertSame(1, $peerStatusWrites, 'a double close must not replay the peer-status write');
        self::assertSame('Federation session closed', $logLines[0][0]);
        self::assertSame(
            ['Federation session close skipped: row was not live', ['session_id' => 'session-double']],
            $logLines[1],
            'the losing close arm reports the no-op instead of pretending it closed'
        );
    }

    /**
     * A close whose row is already dead (reaped, or closed by another arm)
     * leaves the peers table alone — the guard answers 0 rows even when the
     * SELECT still resolves a peer id.
     */
    public function testCloseSessionSkipsPeerWriteWhenRowAlreadyDead(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(function (string $sql): int|array {
                if (str_contains($sql, 'SELECT peer_id')) {
                    return [['peer_id' => 'peer-xyz']];
                }
                if (str_contains($sql, 'UPDATE federation_peers')) {
                    self::fail('the peers write must not run when no live row was flipped');
                }
                return 0; // alive = 0 already: compare-and-set matched nothing.
            });

        $logger->expects(self::once())
            ->method('info')
            ->with('Federation session close skipped: row was not live', ['session_id' => 'session-dead']);

        $manager = new FederationSessionManager($db, $logger);
        $manager->closeSession('session-dead');
    }

    public function testGetActiveSessionReturnsSessionWhenFound(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $expectedSession = [
            'id' => 'session-active',
            'peer_id' => 'peer-active',
            'alive' => 1,
        ];

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(fn (string $sql) => str_contains($sql, 'FROM federation_sessions')),
                ['peer_id' => 'peer-active']
            )
            ->willReturn([$expectedSession]);

        $manager = new FederationSessionManager($db, $logger);
        $session = $manager->getActiveSession('peer-active');

        self::assertSame($expectedSession, $session);
    }

    public function testGetActiveSessionReturnsNullWhenNotFound(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->expects(self::once())
            ->method('query')
            ->willReturn([]);

        $manager = new FederationSessionManager($db, $logger);
        $session = $manager->getActiveSession('peer-inactive');

        self::assertNull($session);
    }

    public function testReapDeadSessionsMarksStaleSessionsDead(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deadSessions = [
            ['id' => 'dead-session-1', 'peer_id' => 'dead-peer-1'],
            ['id' => 'dead-session-2', 'peer_id' => 'dead-peer-2'],
        ];

        // 1 select + ONE batched sessions UPDATE + ONE batched peers UPDATE = 3.
        // The reaper's statement count no longer grows per dead row — the old
        // shape (2 UPDATEs PER session) serialised a mass eviction through
        // thousands of single-row round-trips.
        /** @var list<array{0: string, 1: array<int|string, mixed>|null}> $calls */
        $calls = [];
        $db->expects(self::exactly(3))
            ->method('query')
            ->willReturnCallback(function (string $sql, ?array $bind = null) use ($deadSessions, &$calls): array {
                $calls[] = [$sql, $bind];
                if (str_contains($sql, 'SELECT id, peer_id FROM federation_sessions')) {
                    return $deadSessions;
                }
                return [];
            });

        $logger->expects(self::once())
            ->method('info')
            ->with(
                'Reaped dead federation sessions',
                self::callback(function (array $context) {
                    return $context['count'] === 2 && $context['threshold_seconds'] === 60;
                })
            );

        $manager = new FederationSessionManager($db, $logger);
        $count = $manager->reapDeadSessions(60);

        self::assertSame(2, $count);
        self::assertStringContainsString(
            'UPDATE federation_sessions SET alive = 0 WHERE id IN (:sid0, :sid1)',
            $calls[1][0],
            'both session ids must be reaped by ONE batched statement'
        );
        self::assertEquals(
            ['sid0' => 'dead-session-1', 'sid1' => 'dead-session-2'],
            $calls[1][1],
            'ids travel as named binds — never interpolated into the SQL'
        );
        self::assertStringContainsString(
            'UPDATE federation_peers SET status = :status WHERE id IN (:peer0, :peer1)',
            $calls[2][0]
        );
        self::assertEquals(
            ['status' => 'disconnected', 'peer0' => 'dead-peer-1', 'peer1' => 'dead-peer-2'],
            $calls[2][1]
        );
    }

    /**
     * N dead sessions of ONE peer used to rewrite that peer's status N times.
     * The batched law de-duplicates peer ids: the peers UPDATE carries each
     * distinct peer exactly once, while the session count still logs every row.
     */
    public function testReapDeadSessionsBatchesAndDeduplicatesPeerUpdates(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $deadSessions = [
            ['id' => 's-1', 'peer_id' => 'peer-a'],
            ['id' => 's-2', 'peer_id' => 'peer-a'],
            ['id' => 's-3', 'peer_id' => 'peer-b'],
        ];

        /** @var list<array{0: string, 1: array<int|string, mixed>|null}> $calls */
        $calls = [];
        $db->expects(self::exactly(3))
            ->method('query')
            ->willReturnCallback(function (string $sql, ?array $bind = null) use ($deadSessions, &$calls): array {
                $calls[] = [$sql, $bind];
                if (str_contains($sql, 'SELECT id, peer_id FROM federation_sessions')) {
                    return $deadSessions;
                }
                return [];
            });

        $logger->expects(self::once())
            ->method('info')
            ->with(
                'Reaped dead federation sessions',
                self::callback(function (array $context) {
                    return $context['count'] === 3 && $context['threshold_seconds'] === 60;
                })
            );

        $manager = new FederationSessionManager($db, $logger);
        self::assertSame(3, $manager->reapDeadSessions(60));

        self::assertStringContainsString(
            'WHERE id IN (:sid0, :sid1, :sid2)',
            $calls[1][0]
        );
        self::assertStringContainsString(
            'UPDATE federation_peers SET status = :status WHERE id IN (:peer0, :peer1)',
            $calls[2][0],
            'peer-a held two dead sessions but appears exactly once in the batch'
        );
        self::assertEquals(
            ['status' => 'disconnected', 'peer0' => 'peer-a', 'peer1' => 'peer-b'],
            $calls[2][1]
        );
    }

    public function testReapDeadSessionsWithCustomThreshold(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(fn (string $sql) => str_contains($sql, 'DATE_SUB(NOW(), INTERVAL')),
                ['threshold' => 120]
            )
            ->willReturn([]);

        $manager = new FederationSessionManager($db, $logger);
        $count = $manager->reapDeadSessions(120);

        self::assertSame(0, $count);
    }

    public function testReapDeadSessionsNoLogWhenNoDeadSessions(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->expects(self::once())
            ->method('query')
            ->willReturn([]);

        $logger->expects(self::never())
            ->method('info');

        $manager = new FederationSessionManager($db, $logger);
        $count = $manager->reapDeadSessions();

        self::assertSame(0, $count);
    }

    // --------------------------------- H-4 single-use handshake nonce state

    public function testBeginAndConsumeHandshakeReturnsStateOnce(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        // Pure in-process state: no DB writes for begin/consume.
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $logger);
        $manager->beginHandshake('sess-1', 'peer-1', 'nonce-abc');

        $pending = $manager->consumeHandshake('sess-1');
        self::assertIsArray($pending);
        self::assertSame('peer-1', $pending['peer_id']);
        self::assertSame('nonce-abc', $pending['nonce']);
        // Minors campaign M-HUB-11: ceremonies are age-stamped; the field is
        // part of the consumed shape (the frame handler rides peer_id/nonce).
        self::assertIsInt($pending['begun_at']);
        self::assertLessThanOrEqual(1, time() - $pending['begun_at']);
        // Single-use: a second read (the replay vector) finds nothing.
        self::assertNull($manager->consumeHandshake('sess-1'), 'handshake nonce must be consumed exactly once');
    }

    public function testConsumeHandshakeUnknownSessionIsNull(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $logger);

        self::assertNull($manager->consumeHandshake('never-begun'));
    }

    public function testBeginHandshakeSupersedesPriorHandshakeForSamePeer(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $logger);
        $manager->beginHandshake('sess-old', 'peer-1', 'nonce-old');
        // A re-hello mints a fresh ceremony; the old session's nonce is gone.
        $manager->beginHandshake('sess-new', 'peer-1', 'nonce-new');

        self::assertNull($manager->consumeHandshake('sess-old'), 'stale handshake must be abandoned');
        $pending = $manager->consumeHandshake('sess-new');
        self::assertIsArray($pending);
        self::assertSame('peer-1', $pending['peer_id']);
        self::assertSame('nonce-new', $pending['nonce']);
    }

    public function testAbandonHandshakesForPeerClearsOnlyThatPeer(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $logger);
        $manager->beginHandshake('sess-a', 'peer-a', 'n-a');
        $manager->beginHandshake('sess-b', 'peer-b', 'n-b');

        $manager->abandonHandshakesForPeer('peer-a');

        self::assertNull($manager->consumeHandshake('sess-a'));
        self::assertNotNull($manager->consumeHandshake('sess-b'), 'other peers are untouched');
    }

    /**
     * hub-tunnel-023 (S-tunnel-031): the dead `unset($pendingHandshakes[$sessionId])`
     * line is retired, and this pins WHY it could never have worked in
     * production: beginHandshake is keyed by the CEREMONY id (the in-memory
     * handle FederationFrameHandler mints at HELLO), while closeSession is
     * handed the DB session UUID — two different ids for the same link. A
     * pending ceremony therefore survives closeSession and retires on the
     * paths that hold its key: consume (proof leg), abandon (supersede /
     * stale-heartbeat arm), or its own timeout.
     */
    public function testCloseSessionDoesNotPretendToBurnTheCeremonyKeyedHandshake(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $db->method('query')->willReturnCallback(static function (string $sql): int|array {
            if (str_contains($sql, 'SELECT peer_id FROM federation_sessions')) {
                return [['peer_id' => 'peer-1']];
            }
            return 1; // guarded close flips the live row
        });

        $manager = new FederationSessionManager($db, $logger);
        // Production keying: ceremony id 'cer-1' is never the session row id.
        $manager->beginHandshake('cer-1', 'peer-1', 'nonce-1');

        $manager->closeSession('sess-db-row-1');

        $pending = $manager->consumeHandshake('cer-1');
        self::assertIsArray($pending, 'closeSession cannot reach a ceremony-keyed entry — the dead line is gone');
        self::assertSame('nonce-1', $pending['nonce']);
    }

    /**
     * Minors campaign M-HUB-11: a ceremony whose `hub_hello_auth` never lands
     * must not stay pending forever. Past the timeout, consume reports it
     * absent — a very late proof is refused exactly like a replay — and the
     * aged entry is burned either way.
     */
    public function testConsumeHandshakeReportsAgedOutCeremonyAsAbsent(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $logger);
        $manager->beginHandshake('sess-1', 'peer-1', 'n');

        $future = time() + FederationSessionManager::PENDING_HANDSHAKE_TIMEOUT_SECONDS + 1;
        self::assertNull($manager->consumeHandshake('sess-1', $future), 'aged handshake is dead on arrival');
        self::assertNull($manager->consumeHandshake('sess-1'), 'the aged entry must be burned, not left squatting');
    }

    /**
     * Boundary pin (inclusive window): exactly at the timeout age the ceremony
     * is still alive — refusal starts only when the age EXCEEDS the bound,
     * mirroring the stale-check cutoff.
     */
    public function testConsumeHandshakeAllowsCeremonyAtTheTimeoutBoundary(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $logger);
        $manager->beginHandshake('sess-1', 'peer-1', 'n');

        $boundary = time() + FederationSessionManager::PENDING_HANDSHAKE_TIMEOUT_SECONDS;
        self::assertNotNull($manager->consumeHandshake('sess-1', $boundary));
    }

    /**
     * Minors campaign M-HUB-11, staleness probe: per-peer, age-aware, and
     * cleared by abandon — the exact queries the heartbeat arm depends on.
     */
    public function testIsPendingHandshakeStaleTracksAgeAndPeer(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $logger);
        $manager->beginHandshake('sess-a', 'peer-a', 'n-a');

        self::assertFalse($manager->isPendingHandshakeStale('peer-a'), 'fresh ceremony is not stale');
        self::assertFalse($manager->isPendingHandshakeStale('peer-none'), 'no pending is never stale');

        $future = time() + FederationSessionManager::PENDING_HANDSHAKE_TIMEOUT_SECONDS + 1;
        self::assertTrue($manager->isPendingHandshakeStale('peer-a', $future), 'aged ceremony is stale');
        self::assertFalse($manager->isPendingHandshakeStale('peer-b', $future), 'staleness is per-peer');

        $manager->abandonHandshakesForPeer('peer-a');
        self::assertFalse($manager->isPendingHandshakeStale('peer-a', $future), 'abandon clears staleness');
    }

    /**
     * hub-tunnel-009 (S-tunnel-009) — THE LOAD-BEARING QUERY-COUNT PIN.
     *
     * The finding was a SELECT (live-row resolve) + UPDATE PER inbound frame.
     * A scripted N-frame exchange now touches the byte columns ZERO times in
     * steady state: every charge lands in the in-memory accumulator. The
     * first flush boundary (a heartbeat) writes the whole window in ONE
     * guarded UPDATE — so the statement count is 0 across N frames and
     * exactly 1 across the flush, never N. This is the real write path: the
     * DB double counts every query() the manager issues.
     */
    public function testSteadyStateFrameExchangeIssuesZeroByteQueriesUntilFlush(): void
    {
        $queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, ?array $params = null) use (&$queries): array {
                $queries[] = [$sql, $params];
                if (str_contains($sql, 'SELECT id FROM federation_sessions')) {
                    return [['id' => 'sess-live-1']];
                }
                return [];
            },
        );

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));

        // 10 inbound frames + 10 outbound ACKs on the same peer: the OLD shape
        // paid 20 SELECTs + 20 UPDATEs. The accumulator pays NOTHING here.
        for ($i = 0; $i < 10; $i++) {
            $manager->recordBytesInByPeerId('peer-1', 482);
            $manager->recordBytesOutByPeerId('peer-1', 120);
        }

        $byteQueries = $this->byteColumnQueries($queries);
        self::assertSame(
            0,
            $byteQueries,
            'steady-state frames must not touch the byte columns once per frame',
        );

        // The heartbeat is the periodic flush boundary. It issues the resolve
        // SELECT + touch UPDATE it always did, PLUS exactly one accumulator
        // UPDATE carrying the WHOLE window's totals (in+out), not per-frame.
        $beforeFlush = count($queries);
        self::assertTrue($manager->touchHeartbeatByPeerId('peer-1'));

        $flushWindow = array_slice($queries, $beforeFlush);
        $accumUpdates = array_values(array_filter(
            $flushWindow,
            static fn (array $c): bool => str_contains($c[0], 'bytes_sent = bytes_sent + :sent')
                && str_contains($c[0], 'bytes_received = bytes_received + :received'),
        ));

        self::assertCount(1, $accumUpdates, 'one flush UPDATE carries the entire window, never 20');
        $flushParams = $accumUpdates[0][1];
        self::assertIsArray($flushParams);
        self::assertSame(1200, $flushParams['sent'], 'sum of the 10 outbound charges');
        self::assertSame(4820, $flushParams['received'], 'sum of the 10 inbound charges');
        self::assertSame('peer-1', $flushParams['peer_id']);
        self::assertStringContainsString('AND alive = 1', $accumUpdates[0][0], 'flush is guarded on the live row');
    }

    /**
     * hub-tunnel-009 (S-tunnel-009) — PER-PEER ISOLATION (the classic bug).
     *
     * Two peers charged different volumes must flush their OWN totals, not a
     * global sum. A shared accumulator (or a flush that forgot the peer_id
     * bind) is exactly the cross-contamination this pins against.
     */
    public function testPerPeerTotalsAreIsolatedAcrossAFlush(): void
    {
        /** @var list<array{0: string, 1: array<string, mixed>|null}> $queries */
        $queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, ?array $params = null) use (&$queries): array {
                $queries[] = [$sql, $params];
                return [];
            },
        );

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));

        $manager->recordBytesInByPeerId('peer-a', 1000);
        $manager->recordBytesOutByPeerId('peer-a', 250);
        $manager->recordBytesInByPeerId('peer-b', 77);
        $manager->recordBytesOutByPeerId('peer-b', 9999);

        // Flush everything (the reapDeadSessions sweep path does exactly this).
        $written = $manager->flushPendingBytes();
        self::assertSame(2, $written, 'one UPDATE per peer that had pending bytes');

        $byPeer = [];
        foreach ($queries as [$sql, $params]) {
            if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                self::assertIsArray($params);
                $byPeer[$params['peer_id']] = [$params['sent'], $params['received']];
            }
        }

        self::assertSame(
            ['peer-a' => [250, 1000], 'peer-b' => [9999, 77]],
            $byPeer,
            'each peer flushes its own totals — never a global sum',
        );
    }

    /**
     * hub-tunnel-009 (S-tunnel-009) — CLOSE-PATH FLUSH (the tail must not be
     * lost). A close between the last heartbeat and teardown must write the
     * pending tail onto the still-alive row before the alive=0 flip.
     */
    public function testCloseSessionFlushesPendingTailBeforeTheDeadFlip(): void
    {
        /** @var list<array{0: string, 1: array<string, mixed>|null}> $queries */
        $queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, ?array $params = null) use (&$queries): int|array {
                $queries[] = [$sql, $params];
                if (str_contains($sql, 'SELECT peer_id FROM federation_sessions')) {
                    return [['peer_id' => 'peer-tail']];
                }
                if (str_contains($sql, 'UPDATE federation_sessions') && str_contains($sql, 'alive = 0')) {
                    return 1; // guarded close flips the live row
                }
                return 0;
            },
        );

        $logger = $this->createMock(StructuredLogger::class);
        $manager = new FederationSessionManager($db, $logger);

        $manager->recordBytesInByPeerId('peer-tail', 4096);
        $manager->recordBytesOutByPeerId('peer-tail', 2048);

        $manager->closeSession('sess-tail');

        // The accumulator UPDATE must appear BEFORE the alive=0 flip, and must
        // carry the tail totals.
        $flushIndex = null;
        $deadFlipIndex = null;
        foreach ($queries as $i => [$sql, $params]) {
            if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                $flushIndex = $i;
                self::assertIsArray($params);
                self::assertSame(2048, $params['sent']);
                self::assertSame(4096, $params['received']);
                self::assertSame('peer-tail', $params['peer_id']);
            }
            if (str_contains($sql, 'SET alive = 0 WHERE id = :id AND alive = 1')) {
                $deadFlipIndex = $i;
            }
        }

        self::assertNotNull($flushIndex, 'close must flush the pending tail');
        self::assertNotNull($deadFlipIndex, 'close must still flip the row dead');
        self::assertLessThan($deadFlipIndex, $flushIndex, 'the tail lands while the row is still alive');
    }

    /**
     * hub-tunnel-009 (S-tunnel-009): a re-hello (registerSession) flushes the
     * OLD session's pending tail before the supersede retires it, so the
     * previous link's bytes are never stranded on a row about to go dead.
     */
    public function testRegisterSessionFlushesPriorTailBeforeSupersede(): void
    {
        /** @var list<array{0: string, 1: array<string, mixed>|null}> $queries */
        $queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, ?array $params = null) use (&$queries): array {
                $queries[] = [$sql, $params];
                return [];
            },
        );
        $db->method('beginTrans')->willReturnSelf();
        $db->method('commitTrans')->willReturnSelf();

        $logger = $this->createMock(StructuredLogger::class);
        $manager = new FederationSessionManager($db, $logger);

        // Bytes accrued against the peer's (about-to-be-superseded) session.
        $manager->recordBytesOutByPeerId('peer-123', 512);

        $manager->registerSession('peer-123');

        $supersedeIndex = null;
        $flushIndex = null;
        foreach ($queries as $i => [$sql, $params]) {
            if (str_contains($sql, 'SET alive = 0 WHERE peer_id')) {
                $supersedeIndex = $i;
            }
            if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                $flushIndex = $i;
                self::assertIsArray($params);
                self::assertSame(512, $params['sent']);
            }
        }

        self::assertNotNull($flushIndex, 'registerSession flushes the prior tail');
        self::assertNotNull($supersedeIndex, 'the supersede UPDATE still runs');
        self::assertLessThan($supersedeIndex, $flushIndex, 'the tail lands before the old row is marked dead');
    }

    /**
     * Regression pin (S-tunnel-27, phlix-hub-tunnel-045) reframed for the
     * accumulator: the by-peer outbound sink no longer resolves a live row per
     * frame — it only stages the bytes. The flush (exercised above) is what
     * touches the row.
     */
    public function testRecordBytesOutByPeerIdStagesInMemoryWithoutQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));

        // void return, zero DB calls — the whole point of the step.
        $manager->recordBytesOutByPeerId('peer-1', 4820);
    }

    /**
     * Frames charged before any live row exists ride the accumulator and are
     * dropped (entry cleared, no query) at the next flush when the peer still
     * has no live session — the honest-unattributed outcome, now paid in
     * memory rather than a per-frame SELECT that found nothing.
     */
    public function testUnattributedPeerBytesAreClearedOnFlushWithoutThrowing(): void
    {
        $queries = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, ?array $params = null) use (&$queries): array {
                $queries++;
                return [];
            },
        );

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));
        $manager->recordBytesInByPeerId('peer-ghost', 512);

        // A heartbeat flush for a peer with no live row: the flush UPDATE runs
        // once (guarded alive=1, matches nothing) and the entry is cleared.
        self::assertFalse($manager->touchHeartbeatByPeerId('peer-ghost'));

        // The accumulator is empty now: a second flush issues nothing.
        $afterFirst = $queries;
        self::assertSame(0, $manager->flushPendingBytes('peer-ghost'), 'entry cleared even on a zero-match flush');
        self::assertSame($afterFirst, $queries, 'a cleared peer must not re-flush');
    }

    /**
     * hub-tunnel-009 r1 (verdict MAJOR, manager half): the close net.
     *
     * registerSession() mints a row IN this container; the maintenance
     * worker's reap then flips it alive=0 from a different process; the
     * socket closes and flushPendingBytesOnClose() must land the staged tail
     * on the DEAD row — the alive=1-guarded periodic flush can no longer
     * match it, and pre-cure nothing in the close chain ran at all. The
     * statement is the close-net shape: no `AND alive = 1`, one row, newest
     * first, alive preferred.
     */
    public function testCloseNetLandsTheTailOnTheReapedDeadRowAfterRegistration(): void
    {
        /** @var list<array{0: string, 1: array<string, mixed>|null}> $queries */
        $queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, ?array $params = null) use (&$queries): array {
                $queries[] = [$sql, $params];
                return [];
            },
        );
        $db->method('beginTrans')->willReturnSelf();
        $db->method('commitTrans')->willReturnSelf();

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));

        // Ceremony completes here (arms the attribution gate), then the tail
        // stages after the beats stop.
        $manager->registerSession('peer-reaped');
        $manager->recordBytesInByPeerId('peer-reaped', 4096);
        $manager->recordBytesOutByPeerId('peer-reaped', 2048);

        self::assertSame(1, $manager->flushPendingBytesOnClose('peer-reaped'));

        $net = null;
        foreach ($queries as [$sql, $params]) {
            if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                $net = [$sql, $params];
            }
        }

        self::assertNotNull($net, 'the close must issue exactly one byte UPDATE');
        self::assertStringNotContainsString(
            'AND alive = 1',
            $net[0],
            'the close net must NOT ride the alive guard — the reaper already flipped the row',
        );
        self::assertStringContainsString(
            'ORDER BY alive DESC, established_at DESC',
            $net[0],
            'the live row first, else the newest dead one — the row that actually carried these bytes',
        );
        self::assertStringContainsString('LIMIT 1', $net[0], 'one row only: never bill a foreign session');
        self::assertIsArray($net[1]);
        self::assertSame('peer-reaped', $net[1]['peer_id']);
        self::assertSame(2048, $net[1]['sent']);
        self::assertSame(4096, $net[1]['received']);

        // Entry cleared: the flush is once-per-tail, never a replay.
        self::assertSame(0, $manager->flushPendingBytesOnClose('peer-reaped'), 'second close flushes nothing');
    }

    /**
     * hub-tunnel-009 r1 — attribution honesty of the close net. A peer this
     * process NEVER registered (pre-ceremony frames on a socket that dies)
     * must NOT gain a dead-row write: the net degrades to the alive-guarded
     * shape and drops unattributed, exactly as every other flush does.
     * Deleting the peersWithMintedRow gate reddens this by name.
     */
    public function testCloseNetStaysAliveGuardedForAPeerThisProcessNeverRegistered(): void
    {
        /** @var list<array{0: string, 1: array<string, mixed>|null}> $queries */
        $queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, ?array $params = null) use (&$queries): array {
                $queries[] = [$sql, $params];
                return [];
            },
        );

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));
        $manager->recordBytesInByPeerId('peer-stranger', 777);

        self::assertSame(1, $manager->flushPendingBytesOnClose('peer-stranger'));

        self::assertCount(1, $queries, 'no minted row means no extra statements');
        self::assertStringContainsString(
            'AND alive = 1',
            $queries[0][0],
            'an unregistered peer keeps the alive guard — the net must never fabricate onto a foreign row',
        );
        self::assertStringNotContainsString('ORDER BY alive DESC', $queries[0][0]);
    }

    /**
     * Count only the statements that write the byte columns (the per-frame
     * cost the finding is about), ignoring lifecycle/heartbeat reads.
     *
     * @param list<array{0: string, 1: array<string, mixed>|null}> $queries
     */
    private function byteColumnQueries(array $queries): int
    {
        $n = 0;
        foreach ($queries as [$sql, $params]) {
            if (str_contains($sql, 'bytes_sent') || str_contains($sql, 'bytes_received')) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Regression pin (S-tunnel-27, phlix-hub-tunnel-032): heartbeat touches move
     * last_heartbeat_at and leave BOTH byte accumulators at zero. Before this
     * step, three ticks would have inflated bytes_sent/bytes_received by +3 each.
     */
    public function testHeartbeatTouchesDoNotFabricateByteVolumes(): void
    {
        $row = ['last_heartbeat_at' => 'old', 'bytes_sent' => 0, 'bytes_received' => 0];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params) use (&$row): array {
                if (str_contains($sql, 'SELECT id FROM federation_sessions')) {
                    return [['id' => 'sess-1']];
                }
                if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                    $row['bytes_sent'] += (int) $params['sent'];
                }
                if (str_contains($sql, 'bytes_received = bytes_received + :received')) {
                    $row['bytes_received'] += (int) $params['received'];
                }
                if (str_contains($sql, 'UPDATE federation_sessions') && !str_contains($sql, 'bytes_')) {
                    $row['last_heartbeat_at'] = 'NOW()';
                }
                return [];
            }
        );

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));

        self::assertTrue($manager->touchHeartbeatByPeerId('peer-1'));
        $manager->touchHeartbeat('sess-1');
        self::assertTrue($manager->touchHeartbeatByPeerId('peer-1'));

        self::assertSame('NOW()', $row['last_heartbeat_at'], 'the heartbeat column still moves');
        self::assertSame(0, $row['bytes_sent'], 'touches must never fabricate outbound volume');
        self::assertSame(0, $row['bytes_received'], 'touches must never fabricate inbound volume');
    }

    /**
     * Acceptance ceremony (S-tunnel-27 + S-tunnel-009): a bounded pair of real
     * handshake/share frames flows through the peer-id sinks and, once the
     * window flushes, the recorded volumes equal the exact sum of strlen() on
     * the wire — byte-for-byte, no approximations. The accumulator is the
     * staging ground; the flush is what lands it.
     */
    public function testCeremonyVolumesMatchRealWireBytesExactly(): void
    {
        $outbound = [
            '{"type":"hub_hello","hub_id":"hub-1","name":"M","public_key":"k","version":"1.0.0"}',
            '{"type":"hub_hello_auth","hub_id":"hub-1","signature":"sig","signed_proof":"proof"}',
            '{"type":"library_share_offer","offer_id":"offer-1","source_library_id":"lib-1",'
            . '"target_peer_id":"hub-1","media_type":"movie","scope":"full"}',
        ];
        $inbound = '{"type":"library_share_offer_ack","offer_id":"offer-1","accepted":true}';

        $accumulated = ['bytes_sent' => 0, 'bytes_received' => 0];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params) use (&$accumulated): array {
                if (str_contains($sql, 'SELECT id FROM federation_sessions')) {
                    return [['id' => 'sess-1']];
                }
                if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                    $accumulated['bytes_sent'] += (int) $params['sent'];
                }
                if (str_contains($sql, 'bytes_received = bytes_received + :received')) {
                    $accumulated['bytes_received'] += (int) $params['received'];
                }
                return [];
            }
        );

        $manager = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));

        $sessionId = $manager->registerSession('peer-1');
        self::assertNotSame('', $sessionId, 'the ceremony row must carry a real id');

        foreach ($outbound as $frame) {
            $manager->recordBytesOutByPeerId('peer-1', strlen($frame));
        }
        $manager->recordBytesInByPeerId('peer-1', strlen($inbound));

        // Steady state: nothing on the byte columns yet.
        self::assertSame(0, $accumulated['bytes_sent'], 'no per-frame write before the flush');

        // The flush boundary lands the whole window.
        $manager->flushPendingBytes('peer-1');

        self::assertSame(array_sum(array_map('strlen', $outbound)), $accumulated['bytes_sent']);
        self::assertSame(strlen($inbound), $accumulated['bytes_received']);
    }
}
