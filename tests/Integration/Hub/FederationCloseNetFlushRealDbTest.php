<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * hub-tunnel-009 r1 (verdict major) against a real InnoDB: the CLOSE NET.
 *
 * The Unit pins prove the call ordering and the accumulator arithmetic against
 * a `Connection` double; nothing but a real engine can prove the close-net
 * STATEMENT itself — an `UPDATE … WHERE peer_id = :peer_id ORDER BY alive DESC,
 * established_at DESC LIMIT 1` — is valid MySQL 8 and lands on the row the
 * reaper already flipped dead. Verdict r1 measured exactly this class of gap on
 * the periodic flush ("the flush SQL was never executed by any test"), so the
 * new statement ships with a real-DB leg rather than a double.
 *
 * The sequence is the defect's own:
 *  - a ceremony registers the peer's row IN THIS PROCESS (registerSession
 *    mints it alive and arms the attribution gate);
 *  - bytes stage after the beats stop;
 *  - the maintenance worker's reap flips the row `alive = 0` (reproduced as the
 *    literal UPDATE that path issues);
 *  - the socket closes and the worker fires `flushPendingBytesOnClose()`.
 *
 * Asserted: the tail lands on the reaped row (the alive=1-guarded periodic
 * flush can no longer match it — that zero-match arm is asserted too, so the
 * pin cannot pass by the old statement quietly doing the work), the net does
 * NOT resurrect liveness while billing, the newest dead row wins when a peer
 * has several, a peer whose rows were retention-deleted matches nothing without
 * error, and the statement's `possible_keys` still ride 028's
 * `idx_peer_alive` composite.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs them against a
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 */
#[Group('integration')]
final class FederationCloseNetFlushRealDbTest extends RealDatabaseTestCase
{
    private const PEER_ID = 'aaaaaaaa-1111-4222-8333-cccccccccccc';
    private const OTHER_PEER_ID = 'aaaaaaaa-9999-4222-8333-cccccccccccc';

    public function testTheCloseNetLandsTheTailOnTheRowTheReaperFlippedDead(): void
    {
        $this->insertPeer(self::PEER_ID);
        $manager = $this->manager();

        $sessionId = $manager->registerSession(self::PEER_ID);

        $manager->recordBytesInByPeerId(self::PEER_ID, 4096);
        $manager->recordBytesOutByPeerId(self::PEER_ID, 2048);

        // The maintenance worker's 60 s reap (a different process, a different
        // container, an accumulator that never saw the bytes above) flips it.
        $this->flipDeadByPeer(self::PEER_ID);

        self::assertNull(
            $manager->getActiveSession(self::PEER_ID),
            'precondition: the alive-gated close chain finds no session any more',
        );

        // The alive-guarded periodic flush is now provably useless: it issues
        // its UPDATE, matches nothing, and clears the entry (the drop is the
        // r1 defect's other half — those bytes are gone for good). Staged
        // separately from the tail below so the net has something left to land.
        $manager->recordBytesInByPeerId(self::PEER_ID, 11);
        $manager->flushPendingBytes(self::PEER_ID);
        self::assertSame(
            [0, 0],
            $this->byteColumns($sessionId),
            'the alive=1-guarded flush must zero-match a reaped row — the hole the close net closes',
        );

        // The close net lands what the socket is holding when it closes.
        $manager->recordBytesInByPeerId(self::PEER_ID, 4096);
        $manager->recordBytesOutByPeerId(self::PEER_ID, 2048);
        self::assertSame(1, $manager->flushPendingBytesOnClose(self::PEER_ID));
        self::assertSame(
            [2048, 4096],
            $this->byteColumns($sessionId),
            'the reaped row still gets the tail it carried',
        );
        self::assertSame(
            0,
            $this->alive($sessionId),
            'billing a dead row must not resurrect liveness',
        );

        // Once-per-tail: the entry was cleared, so a second close writes nothing.
        self::assertSame(0, $manager->flushPendingBytesOnClose(self::PEER_ID));
        self::assertSame([2048, 4096], $this->byteColumns($sessionId), 'no replayed tail');
    }

    public function testTheCloseNetBillsTheNewestDeadRowWhenThePeerHasSeveral(): void
    {
        $this->insertPeer(self::PEER_ID);
        $manager = $this->manager();

        $older = $manager->registerSession(self::PEER_ID);
        $this->flipDeadByPeer(self::PEER_ID);
        // established_at is a TIMESTAMP (second resolution) and both mints can
        // land in the same second, which would leave "newest" to tie-break on
        // nothing. Backdate the first row so the ordering the net relies on is
        // the fact under test, not a coin flip.
        $this->db->query(
            'UPDATE federation_sessions SET established_at = NOW() - INTERVAL 1 HOUR WHERE id = :id',
            ['id' => $older],
        );
        $newest = $manager->registerSession(self::PEER_ID);
        $this->flipDeadByPeer(self::PEER_ID);

        $manager->recordBytesInByPeerId(self::PEER_ID, 1234);
        self::assertSame(1, $manager->flushPendingBytesOnClose(self::PEER_ID));

        self::assertSame([0, 1234], $this->byteColumns($newest), 'the newest row is the one that carried the tail');
        self::assertSame([0, 0], $this->byteColumns($older), 'an older dead row is never billed for it');
    }

    public function testTheCloseNetMatchesNothingAndNeverThrowsForAPeerWithNoRows(): void
    {
        $this->insertPeer(self::OTHER_PEER_ID);
        $manager = $this->manager();

        // Registered here (arms the gate) and then retention-deleted out from
        // under us: the net must degrade to a zero-row UPDATE, not a crash.
        $sessionId = $manager->registerSession(self::OTHER_PEER_ID);
        $this->db->query('DELETE FROM federation_sessions WHERE id = :id', ['id' => $sessionId]);

        $manager->recordBytesInByPeerId(self::OTHER_PEER_ID, 99);

        self::assertSame(1, $manager->flushPendingBytesOnClose(self::OTHER_PEER_ID));

        self::assertSame([], $this->sessionRowsFor(self::OTHER_PEER_ID), 'nothing was minted behind us');
    }

    public function testTheCloseNetStatementRidesThePeerAliveComposite(): void
    {
        $this->insertPeer(self::PEER_ID);

        // row(), not query(): the pooled driver's query() only fetches for
        // SELECT/SHOW and would return null for EXPLAIN. The peer id travels
        // as a named bind (house law: never interpolated).
        /** @var array<string, mixed>|false|null $plan */
        $plan = $this->db->row(
            'EXPLAIN UPDATE federation_sessions'
                . ' SET bytes_sent = bytes_sent + 1, bytes_received = bytes_received + 1'
                . ' WHERE peer_id = :peer_id'
                . ' ORDER BY alive DESC, established_at DESC'
                . ' LIMIT 1',
            ['peer_id' => self::PEER_ID],
        );

        self::assertIsArray($plan, 'the close-net statement must be valid enough to plan');
        $keys = $plan['possible_keys'] ?? '';
        $possible = explode(',', is_string($keys) ? $keys : '');
        self::assertContains(
            'idx_peer_alive',
            $possible,
            'the close net keeps riding migration 028\'s composite — the peer_id equality is the index\'s',
        );
    }

    // ------------------------------------------------------------------ legs

    private function manager(): FederationSessionManager
    {
        return new FederationSessionManager(
            $this->db,
            new StructuredLogger('test', [
                'handlers' => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
                'processors' => [],
            ]),
        );
    }

    /** @return list<array<string, mixed>> */
    private function sessionRowsFor(string $peerId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM federation_sessions WHERE peer_id = :peer_id',
            ['peer_id' => $peerId],
        );

        return $rows;
    }

    private function insertPeer(string $peerId): void
    {
        $this->db->query(
            'INSERT INTO federation_peers (id, name, url, public_key, status)
             VALUES (:id, :name, :url, :key, :status)',
            [
                'id' => $peerId,
                'name' => 'close-net-' . substr($peerId, 0, 8),
                'url' => 'https://close-net-' . substr($peerId, 0, 8) . '.example.com',
                'key' => 'dummy-public-key',
                'status' => 'connected',
            ],
        );
    }

    /**
     * The literal write the maintenance worker's reap issues for this peer —
     * reproduced here because the real reaper runs in another process and the
     * point of the pin is what a cross-process flip leaves behind.
     */
    private function flipDeadByPeer(string $peerId): void
    {
        $this->db->query(
            'UPDATE federation_sessions SET alive = 0 WHERE peer_id = :peer_id AND alive = 1',
            ['peer_id' => $peerId],
        );
    }

    /**
     * @return array{0: int, 1: int} [bytes_sent, bytes_received]
     */
    private function byteColumns(string $sessionId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT bytes_sent, bytes_received FROM federation_sessions WHERE id = :id',
            ['id' => $sessionId],
        );
        $row = $rows[0] ?? null;
        self::assertIsArray($row, 'the session row must still exist to be billed');

        return [
            is_numeric($row['bytes_sent']) ? (int) $row['bytes_sent'] : -1,
            is_numeric($row['bytes_received']) ? (int) $row['bytes_received'] : -1,
        ];
    }

    private function alive(string $sessionId): int
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT alive FROM federation_sessions WHERE id = :id',
            ['id' => $sessionId],
        );
        $row = $rows[0] ?? null;
        self::assertIsArray($row);

        return is_numeric($row['alive']) ? (int) $row['alive'] : -1;
    }
}
