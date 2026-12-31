<?php

/**
 * Phlix hub component: Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Federation;

use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Shared\Database\WriteResult;
use Workerman\MySQL\Connection;

/**
 * Manages federation sessions between hub peers.
 *
 * Responsibilities:
 *   - Register a new federation session when a peer connects
 *   - Track heartbeats and bytes sent/received per session
 *   - Close sessions gracefully
 *   - Reap stale dead sessions
 *   - Hold the single-use `hub_hello_ack` nonce of each pending handshake (H-4):
 *     the master mints a fresh nonce per session at `hub_hello`, and consumes it
 *     exactly once when verifying the leaf's `hub_hello_auth` proof. A replayed
 *     proof therefore has no live nonce left to satisfy.
 *
 * @package Phlix\Hub\Federation
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class FederationSessionManager
{
    /**
     * How long a pending `hub_hello_auth` proof may stay outstanding before the
     * master treats the ceremony as dead (minors campaign M-HUB-11).
     *
     * The leaf arms its own 10-second ACK watchdog (FederationPeerManager::
     * HELLO_ACK_TIMEOUT_SECONDS); 30 s = that bound times three, giving WAN
     * round-trip headroom while still guaranteeing a stuck half-open ceremony
     * retires instead of squatting until the session reaper. Checked on the
     * consume path and from the heartbeat arm — the leaf that received our
     * ACK but never sent its proof keeps heartbeating (the socket is alive),
     * and only this staleness rule closes the link.
     */
    public const int PENDING_HANDSHAKE_TIMEOUT_SECONDS = 30;

    /**
     * Upper bound on the IN-list of each batched statement inside
     * {@see reapDeadSessions()}. A long outage can make thousands of sessions
     * stale at once; chunking keeps every statement's parameter list and
     * packet size bounded instead of growing with the dead-row count.
     */
    private const int REAP_BATCH_SIZE = 500;

    /**
     * session UUID → pending handshake state, in-process (master side only).
     *
     * Lives here — not in the frame handler — because the handshake is
     * session-scoped state, and this manager is the session lifecycle owner.
     * Bounded: at most one entry per peer (beginHandshake prunes the peer's
     * earlier attempts), and every teardown path abandons the peer's entry.
     *
     * @var array<string, array{peer_id: string, nonce: string, begun_at: int}>
     */
    private array $pendingHandshakes = [];

    /**
     * hub-tunnel-009 (S-tunnel-009): in-memory per-peer byte accumulator.
     *
     * peer_id => wire bytes not yet written to the session row's byte
     * columns. This mirrors the relay sibling's design (RelaySessionManager
     * $pendingBytesIn/$pendingBytesOut) exactly: the finding's own fix text
     * pointed at it ("the relay tunnels accumulate in memory and flush
     * periodically"). Keyed by PEER because the frame-path callers address by
     * peer (the H-2 law) — keying by session would force the very
     * resolveLiveSessionId() SELECT this step retires from the hot path.
     *
     * Flush sites (the EXISTING periodic/close paths — no new timer):
     *   - {@see reapDeadSessions()}: the 60-second maintenance sweep, first
     *     statement;
     *   - {@see closeSession()}: the peer's tail lands before the alive=0
     *     flip, so a close never loses the tail;
     *   - {@see registerSession()}: a re-hello supersedes the old live row,
     *     so the old session's tail lands on the OLD row before it dies;
     *   - the federation heartbeat arms on both roles
     *     ({@see FederationFrameHandler::handleHeartbeat()} master side and
     *     FederationPeerManager::sendHeartbeat()/handleHeartbeat() leaf side)
     *     each flush their peer's pending tail on the beat's own cadence;
     *   - {@see flushPendingBytesOnClose()} (verdict r1 major): the socket-close
     *     net FederationWorker fires for its own peer key — the only flush that
     *     can still reach a row the maintenance reaper flipped dead first.
     *
     * Attribution honesty: a periodic/lifecycle flush UPDATE is guarded
     * `alive = 1`, so bytes whose peer has no live row at flush time match
     * nothing and drop — the same honest-unattributed outcome the per-frame
     * resolve produced when it found no live row. The one exception is the
     * close-path net, which may write a dead row and is gated on
     * {@see self::$peersWithMintedRow} instead of on `alive` (see the method).
     * A peer's entry is bounded (one per peer that ever flowed through this
     * process) and cleared on every flush, including a zero-match one, so the
     * map cannot grow without limit.
     *
     * @var array<string, array{sent: int, received: int}>
     */
    private array $pendingBytes = [];

    /**
     * Peers THIS process minted a live session row for (hub-tunnel-009 r1).
     *
     * The honesty gate behind {@see flushPendingBytesOnClose()}: only bytes
     * that crossed a row this container registered may be written to a row the
     * `alive = 1` guard has stopped matching. Set by {@see registerSession()}
     * on a successful commit and never cleared — one bool per peer that ever
     * completed a ceremony here, the same bounded-by-the-peer-count shape as
     * the accumulator above.
     *
     * @var array<string, true>
     */
    private array $peersWithMintedRow = [];

    public function __construct(
        private readonly Connection $db,
        private readonly StructuredLogger $logger,
    ) {
    }

    /**
     * Register a new federation session for a connected peer.
     *
     * Any previously-live session row for the same peer is marked dead first:
     * a re-hello after a crash must not leave the old row `alive = 1`
     * forever (L-6 hygiene — orphan live sessions masked the real state).
     *
     * @param string $peerId Peer UUID.
     *
     * @return string The session UUID.
     */
    public function registerSession(string $peerId): string
    {
        $sessionId = Ids::uuidV4();

        // A fresh session supersedes any handshake still pending under an
        // older attempt for this peer (re-hello without the old conn having
        // been closed out yet).
        $this->abandonHandshakesForPeer($peerId);

        // hub-tunnel-009 (S-tunnel-009): the peer's pending byte tail lands
        // on the OLD live row BEFORE the supersede flips it dead — a
        // re-hello must not strand the previous session's tail.
        $this->flushPendingBytes($peerId);

        // hub-tunnel-048 (S-tunnel-031): the three statements below are ONE
        // unit of work. Uncommitted, a mid-sequence failure skewed the rows —
        // e.g. the UPDATE had already marked the peer's old session dead when
        // the INSERT threw, leaving the peer with no live session at all and
        // its status half-moved. Same transaction shape as the relay sibling
        // RelaySessionManager::registerServer().
        $this->db->beginTrans();
        try {
            $this->db->query(
                'UPDATE federation_sessions SET alive = 0 WHERE peer_id = :peer_id AND alive = 1',
                ['peer_id' => $peerId],
            );

            $this->db->query(
                'INSERT INTO federation_sessions (id, peer_id)
                 VALUES (:id, :peer_id)',
                [
                    'id' => $sessionId,
                    'peer_id' => $peerId,
                ],
            );

            $this->db->query(
                'UPDATE federation_peers SET last_connected_at = NOW(), status = :status
                 WHERE id = :id',
                [
                    'id' => $peerId,
                    'status' => 'connected',
                ],
            );

            $this->db->commitTrans();
        } catch (\Throwable $e) {
            // Mirrors RelaySessionManager::registerServer (hub-tunnel-006
            // lesson): when the pooled connection died first, rollBackTrans()
            // itself throws — that secondary failure must not mask the
            // original, diagnosable error. Roll back best-effort, announce
            // the rollback failure, rethrow $e.
            try {
                $this->db->rollBackTrans();
            } catch (\Throwable $rollbackError) {
                $this->logger->error('Failed to roll back failed federation session registration', [
                    'peer_id'        => $peerId,
                    'rollback_error' => $rollbackError->getMessage(),
                ]);
            }

            throw $e;
        }

        // hub-tunnel-009 r1: this process now OWNS a registered row for the
        // peer, which is what entitles the close-path net (flushPendingBytes-
        // OnClose) to write past the alive guard. Set only after the commit —
        // a rolled-back ceremony minted nothing and must not unlock the net.
        $this->peersWithMintedRow[$peerId] = true;

        $this->logger->info('Federation session registered', [
            'session_id' => $sessionId,
            'peer_id' => $peerId,
        ]);

        return $sessionId;
    }

    /**
     * Refresh the heartbeat timestamp of a session.
     *
     * S-tunnel-27 (finding phlix-hub-tunnel-032): this used to carry
     * `bytes_sent = bytes_sent + 1, bytes_received = bytes_received + 1` —
     * one FABRICATED byte per counter per heartbeat, so the columns labeled
     * as wire volumes actually tracked liveness ticks (~4/day/link, and a
     * value of "5" never meant five bytes). The fabrication is gone; the
     * real accumulators are {@see recordBytesOut()} / {@see recordBytesIn()},
     * now fed by the federation byte sinks (leaf: FederationPeerManager;
     * master inbound: FederationWorker).
     *
     * @param string $sessionId Session UUID.
     *
     * @return void
     */
    public function touchHeartbeat(string $sessionId): void
    {
        $this->db->query(
            'UPDATE federation_sessions
             SET last_heartbeat_at = NOW()
             WHERE id = :id',
            ['id' => $sessionId],
        );
    }

    /**
     * Touch the heartbeat of the peer's LIVE session, addressed by peer.
     *
     * H-2: callers on the frame paths only know the PEER identity (the WS
     * route/`hub_hello` carries hub UUIDs, never the session UUID minted by
     * registerSession). The old code fed a hub UUID to touchHeartbeat(),
     * whose WHERE clause is `id = :id`, so every heartbeat updated 0 rows
     * and the reaper killed live links after 60s.
     *
     * hub-tunnel-009 (S-tunnel-009): the heartbeat is ALSO the in-process
     * periodic flush for the per-peer byte accumulator. This is not a new
     * timer — it is the beat every live link already sends (leaf: 15 s
     * cadence both arms; master: the same frames it already answers) and it
     * is the only periodic path that runs in the process OWNING the counters
     * (the :8805 federation worker). The 60 s maintenance sweep in
     * {@see reapDeadSessions()} flushes too, but that timer arms in the
     * maintenance worker, a different process with its own (always empty)
     * accumulator — the beat is what keeps master-side tallies fresh.
     *
     * @param string $peerId Peer UUID whose alive session should be refreshed.
     *
     * @return bool True when a live session row was refreshed.
     */
    public function touchHeartbeatByPeerId(string $peerId): bool
    {
        $this->flushPendingBytes($peerId);

        $sessionId = $this->resolveLiveSessionId($peerId);
        if ($sessionId === null) {
            return false;
        }

        $this->touchHeartbeat($sessionId);

        return true;
    }

    /**
     * Resolve the peer's LIVE session row id, or null when it has none.
     *
     * Shared H-2 addressing law: frame-path callers know the PEER identity
     * only; the session UUID is minted per registration and (on the leaf) is
     * even a foreign-database id. Single source so heartbeat and byte sinks
     * cannot drift their liveness predicate.
     */
    private function resolveLiveSessionId(string $peerId): ?string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM federation_sessions
             WHERE peer_id = :peer_id AND alive = 1
             ORDER BY established_at DESC
             LIMIT 1',
            ['peer_id' => $peerId],
        );

        /** @psalm-suppress MixedAssignment DB row column; narrowed by the is_string gate below */
        $rawSessionId = $rows[0]['id'] ?? null;

        return is_string($rawSessionId) && $rawSessionId !== '' ? $rawSessionId : null;
    }

    /**
     * Accumulate wire bytes SENT on a session.
     *
     * S-tunnel-27: this was a dead sink (zero callers) while touchHeartbeat()
     * fabricated the counters — the wiring landed where the bytes actually
     * cross: the leaf's FederationPeerManager outbound seam and (inbound)
     * both funnels. $bytes is the frame payload length at the call site
     * (strlen of the encoded frame), mirroring the Tunnel relay idiom.
     *
     * @param string $sessionId Session UUID (a LOCAL row id — see by-peer forms).
     * @param int    $bytes     Number of wire payload bytes sent.
     *
     * @return void
     */
    public function recordBytesOut(string $sessionId, int $bytes): void
    {
        $this->db->query(
            'UPDATE federation_sessions SET bytes_sent = bytes_sent + :bytes WHERE id = :id',
            [
                'bytes' => $bytes,
                'id' => $sessionId,
            ],
        );
    }

    /**
     * Accumulate wire bytes RECEIVED on a session.
     *
     * S-tunnel-27: fed by the leaf's handleInboundLeafFrame seam and the
     * master's FederationWorker inbound funnel (via the by-peer form below).
     * Counting happens at arrival, before policy gates — every byte that
     * crossed an alive link is real received volume, whatever a limiter or
     * shape gate later decides about the frame that carried it.
     *
     * @param string $sessionId Session UUID (a LOCAL row id — see by-peer forms).
     * @param int    $bytes     Number of wire payload bytes received.
     *
     * @return void
     */
    public function recordBytesIn(string $sessionId, int $bytes): void
    {
        $this->db->query(
            'UPDATE federation_sessions SET bytes_received = bytes_received + :bytes WHERE id = :id',
            [
                'bytes' => $bytes,
                'id' => $sessionId,
            ],
        );
    }

    /**
     * Accumulate bytes received on the peer's session, addressed by peer.
     *
     * S-tunnel-27: the master-side funnel (FederationWorker::onMessage) knows
     * only the remote hub id — same H-2 addressing law as
     * {@see touchHeartbeatByPeerId()}.
     *
     * hub-tunnel-009 (S-tunnel-009): this used to pay a SELECT (the live-row
     * resolve) plus an UPDATE per inbound frame. The per-frame round-trips are
     * gone: the bytes land in {@see self::$pendingBytes} and reach the row at
     * the next flush boundary (see the property's docblock for the named
     * sites). Frames charged while the peer has no live row ride the
     * accumulator too, and drop (zero-match, entry cleared) at the next
     * flush: {@see registerSession()} flushes BEFORE the new row is minted, so
     * a pre-ceremony tail never lands on the row minted after it — the honest
     * unattributed outcome S-tunnel-27 demanded, never fabrication onto a row
     * that did not carry the bytes. The one survivor of that drop is the
     * close net ({@see flushPendingBytesOnClose()}): bytes staged for a peer
     * THIS process registered land on its newest row even after the reaper
     * flipped it dead.
     *
     * @param string $peerId Peer UUID.
     * @param int    $bytes  Wire payload bytes of one arrived frame.
     *
     * @return void
     */
    public function recordBytesInByPeerId(string $peerId, int $bytes): void
    {
        $this->pendingBytes[$peerId]['received'] =
            ($this->pendingBytes[$peerId]['received'] ?? 0) + $bytes;
    }

    /**
     * Accumulate bytes sent on the peer's session, addressed by peer.
     *
     * S-tunnel-27: the leaf's FederationPeerManager cannot key by session id
     * — the $sessionId it keeps is the MASTER's row id and matches nothing in
     * this database (the H-2 comment at handleHeartbeat documents exactly
     * that). By-peer addressing is the only honest local sink.
     *
     * hub-tunnel-009 (S-tunnel-009): in-memory since this step, same law and
     * flush sites as {@see recordBytesInByPeerId()}. This is also the sink the
     * master's own ACK, hello-time share-push and heartbeat-teardown zombie
     * close send sites now charge (hub-tunnel-022, see FederationFrameHandler;
     * the steady-state FederationMasterPusher path remains uncharged — the gap
     * is named in getActiveSession()'s docblock, not glossed).
     *
     * @param string $peerId Peer UUID.
     * @param int    $bytes  Wire payload bytes of one taken frame.
     *
     * @return void
     */
    public function recordBytesOutByPeerId(string $peerId, int $bytes): void
    {
        $this->pendingBytes[$peerId]['sent'] =
            ($this->pendingBytes[$peerId]['sent'] ?? 0) + $bytes;
    }

    /**
     * Write the accumulated per-peer byte totals to the live session rows.
     *
     * hub-tunnel-009 (S-tunnel-009): one `alive = 1`-guarded UPDATE per peer
     * that has pending bytes, zero SELECTs — the composite predicate rides
     * the idx_peer_alive(peer_id, alive) index (migration 028) the same way
     * the old per-frame resolve did. The entry is cleared whether or not the
     * UPDATE matched a row: a peer with no live session is the honest
     * unattributed case, and clearing is what bounds the map.
     *
     * Fail-quiet by the byte-accounting barrier law (S-tunnel-27): a lost
     * tally is cheaper than a dead resident process or a broken lifecycle
     * write. A flush failure warns once per call with the peer count.
     *
     * @param string|null $peerId Peer to flush, or null to flush every peer
     *                            with pending bytes.
     *
     * @return int Number of UPDATE statements issued (test seam + log detail).
     */
    public function flushPendingBytes(?string $peerId = null): int
    {
        if ($peerId === null) {
            return $this->flushAllPendingBytes();
        }

        $pending = $this->pendingBytes[$peerId] ?? null;
        if ($pending === null) {
            return 0;
        }

        unset($this->pendingBytes[$peerId]);

        return $this->writePeerByteTotals($peerId, $pending) ? 1 : 0;
    }

    /**
     * Flush one peer's staged tail on the socket-CLOSE path (verdict r1 major).
     *
     * The periodic/lifecycle flushes above all ride the `alive = 1` guard, and
     * that is correct for them — but the guard alone leaves a reachable hole:
     * beats can stop while frames still flow, the maintenance worker's 60 s
     * {@see reapDeadSessions()} then flips the row `alive = 0` from ITS process
     * (a different container, an accumulator that never saw these bytes), and
     * when the socket finally closes the close chain gated on
     * `getActiveSession` (`WHERE … alive = 1`) finds no row and `closeSession`
     * never runs — so nothing flushes, and the tail rides until the next
     * {@see registerSession()}, whose flush lands BEFORE the new row is minted
     * and zero-matches. On the parent those bytes were persisted per-frame;
     * losing them here is a durability regression, so the worker's own
     * onClose (which already caches the peer key) fires this net.
     *
     * Attribution stays honest: the guard bypass is gated on
     * {@see self::$peersWithMintedRow} — bytes may be written past the alive
     * guard ONLY into a row THIS process registered for THIS peer, so the tail
     * can never fabricate onto a foreign or never-minted row. For a peer this
     * process never registered (pre-ceremony frames), the flush degrades to
     * the periodic alive-guarded shape and drops unattributed exactly as the
     * per-frame resolve used to. The write targets the peer's LATEST row
     * (`ORDER BY alive DESC, established_at DESC LIMIT 1`): the live row when
     * one exists (identical outcome to the guarded flush), else the newest
     * dead row — the one that actually carried these bytes.
     *
     * @param string $peerId Peer UUID whose socket just closed.
     *
     * @return int Number of UPDATE statements issued (test seam + log detail).
     */
    public function flushPendingBytesOnClose(string $peerId): int
    {
        $pending = $this->pendingBytes[$peerId] ?? null;
        if ($pending === null) {
            return 0;
        }

        unset($this->pendingBytes[$peerId]);

        if (!isset($this->peersWithMintedRow[$peerId])) {
            return $this->writePeerByteTotals($peerId, $pending) ? 1 : 0;
        }

        return $this->writePeerByteTotalsCloseNet($peerId, $pending) ? 1 : 0;
    }

    /**
     * Flush every peer with pending bytes. See {@see flushPendingBytes()}.
     *
     * @return int Number of UPDATE statements issued.
     */
    private function flushAllPendingBytes(): int
    {
        if ($this->pendingBytes === []) {
            return 0;
        }

        $pending = $this->pendingBytes;
        $this->pendingBytes = [];

        $written = 0;
        foreach ($pending as $peerId => $totals) {
            if ($this->writePeerByteTotals($peerId, $totals)) {
                ++$written;
            }
        }

        return $written;
    }

    /**
     * One peer's accumulated totals as a single guarded UPDATE.
     *
     * @param array{sent?: int, received?: int} $totals
     *
     * @return bool True when the statement ran (regardless of rows matched).
     */
    private function writePeerByteTotals(string $peerId, array $totals): bool
    {
        $sent    = $totals['sent'] ?? 0;
        $received = $totals['received'] ?? 0;
        if ($sent === 0 && $received === 0) {
            return false;
        }

        try {
            $this->db->query(
                'UPDATE federation_sessions
                 SET bytes_sent = bytes_sent + :sent, bytes_received = bytes_received + :received
                 WHERE peer_id = :peer_id AND alive = 1',
                [
                    'sent'     => $sent,
                    'received' => $received,
                    'peer_id'  => $peerId,
                ],
            );

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Federation byte flush failed; tally for this window dropped', [
                'peer_id' => $peerId,
                'sent'    => $sent,
                'received' => $received,
                'error'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * One peer's accumulated totals as the close-net UPDATE (single row,
     * newest first, alive preferred). See {@see flushPendingBytesOnClose()}.
     *
     * The statement is one round-trip like the periodic flush — no SELECT —
     * and rides the same idx_peer_alive(peer_id, alive) composite (migration
     * 028) for the peer_id equality. Fail-quiet by the same S-tunnel-27
     * byte-accounting barrier law as {@see writePeerByteTotals()}.
     *
     * @param array{sent?: int, received?: int} $totals
     *
     * @return bool True when the statement ran (regardless of rows matched).
     */
    private function writePeerByteTotalsCloseNet(string $peerId, array $totals): bool
    {
        $sent     = $totals['sent'] ?? 0;
        $received = $totals['received'] ?? 0;
        if ($sent === 0 && $received === 0) {
            return false;
        }

        try {
            $this->db->query(
                'UPDATE federation_sessions
                 SET bytes_sent = bytes_sent + :sent, bytes_received = bytes_received + :received
                 WHERE peer_id = :peer_id
                 ORDER BY alive DESC, established_at DESC
                 LIMIT 1',
                [
                    'sent'     => $sent,
                    'received' => $received,
                    'peer_id'  => $peerId,
                ],
            );

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Federation close-net byte flush failed; tally for this window dropped', [
                'peer_id'  => $peerId,
                'sent'     => $sent,
                'received' => $received,
                'error'    => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Close a federation session and update peer status.
     *
     * The close is a compare-and-set on `alive = 1`: only the arm that
     * actually flips the row touches `federation_peers.status`, so a double
     * close (a WS onClose racing the reaper, or an admin disconnect after a
     * link flap) is a proven no-op rather than a replayed write.
     *
     * @param string $sessionId Session UUID.
     *
     * @return void
     */
    public function closeSession(string $sessionId): void
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT peer_id FROM federation_sessions WHERE id = :id LIMIT 1',
            ['id' => $sessionId],
        );

        /** @var mixed $peerId */
        $peerId = $rows[0]['peer_id'] ?? null;

        // hub-tunnel-009 (S-tunnel-009) close path: the peer's pending byte
        // tail lands on this row while it is still alive = 1 — a close that
        // skipped the flush would lose the tail between the last heartbeat
        // and teardown. Guarded on the live flip below: a losing double-close
        // arm flushes nothing new because the winning arm already cleared
        // this peer's entry (and the UPDATE is alive=1-guarded either way).
        if (is_string($peerId) && $peerId !== '') {
            $this->flushPendingBytes($peerId);
        }

        // hub-tunnel-051 (S-tunnel-031): `alive = 1` makes the UPDATE a state
        // guard, and MySQL's rowCount reports CHANGED rows — so the second
        // close of one session matches nothing and returns 0. Acting on that
        // count is what keeps the losing arm from re-stamping the peer's
        // status while a NEWER link for the same peer is already live (the
        // hazard the finding names: benign with today's two arms, a lost
        // update the moment the close grows another write).
        /** @var mixed $closed rowCount int for a guarded UPDATE (or null/false shapes WriteResult narrows) */
        $closed = $this->db->query(
            'UPDATE federation_sessions SET alive = 0 WHERE id = :id AND alive = 1',
            ['id' => $sessionId],
        );

        if (WriteResult::affectedRows($closed) !== 1) {
            $this->logger->info('Federation session close skipped: row was not live', [
                'session_id' => $sessionId,
            ]);

            return;
        }

        if ($peerId !== null) {
            $this->db->query(
                'UPDATE federation_peers SET status = :status WHERE id = :id',
                [
                    'id' => $peerId,
                    'status' => 'disconnected',
                ],
            );
        }

        // hub-tunnel-023 (S-tunnel-031): the line retired here was
        // `unset($this->pendingHandshakes[$sessionId])`, and it could never
        // hit — beginHandshake() keys that map by the CEREMONY id minted in
        // FederationFrameHandler::handleHubHello(), an in-memory handle that
        // is never the DB session UUID this method is handed. Re-keying is not
        // an option either: no caller can name the ceremony from a session
        // row, and burning by peer would clobber a fresh in-flight ceremony
        // belonging to a re-hello. Pending ceremonies retire on the paths that
        // DO hold the key: consumeHandshake() burns it on the proof leg,
        // abandonHandshakesForPeer() on supersede and on the heartbeat stale
        // arm, and PENDING_HANDSHAKE_TIMEOUT_SECONDS bounds a ceremony whose
        // proof never arrives.

        $this->logger->info('Federation session closed', [
            'session_id' => $sessionId,
            'peer_id' => $peerId,
        ]);
    }

    /**
     * Record the single-use `hub_hello_ack` nonce minted for a fresh handshake (H-4).
     *
     * Called by the master immediately before sending the signed `hub_hello_ack`;
     * the nonce lives in the pending-handshake state until {@see consumeHandshake()}
     * verifies the leaf's `hub_hello_auth` proof exactly once.
     *
     * @param string $sessionId Session UUID this handshake belongs to.
     * @param string $peerId    Local peer row UUID the session addresses.
     * @param string $nonce     Fresh nonce embedded in the signed `hub_hello_ack`.
     *
     * @return void
     */
    public function beginHandshake(string $sessionId, string $peerId, string $nonce): void
    {
        $this->abandonHandshakesForPeer($peerId);

        $this->pendingHandshakes[$sessionId] = [
            'peer_id' => $peerId,
            'nonce' => $nonce,
            'begun_at' => time(),
        ];
    }

    /**
     * Consume a session's pending handshake exactly once (H-4).
     *
     * The entry is removed whether or not the caller's proof later verifies,
     * which is what makes a replayed `hub_hello_auth` fail: there is no second read
     * of a live nonce.
     *
     * An entry older than {@see PENDING_HANDSHAKE_TIMEOUT_SECONDS} is also
     * removed and reported as absent (minors campaign M-HUB-11): a ceremony
     * whose proof never arrived must not stay pending indefinitely, and the
     * expiry check lives here so the burn path can never re-adopt a dead one.
     *
     * @param string   $sessionId Session UUID carried by the leaf's `hub_hello_auth`.
     * @param int|null $now       Clock override for tests (epoch seconds); null = time().
     *
     * @return array{peer_id: string, nonce: string, begun_at: int}|null Pending state,
     *         or null when no handshake is pending or the pending one has aged out.
     */
    public function consumeHandshake(string $sessionId, ?int $now = null): ?array
    {
        $pending = $this->pendingHandshakes[$sessionId] ?? null;

        unset($this->pendingHandshakes[$sessionId]);

        if ($pending === null) {
            return null;
        }

        $age = ($now ?? time()) - $pending['begun_at'];
        if ($age > self::PENDING_HANDSHAKE_TIMEOUT_SECONDS) {
            return null; // Aged-out ceremony: indistinguishable from never-begin — proof refused loudly upstream.
        }

        return $pending;
    }

    /**
     * Is this peer's pending handshake aged past the ceremony timeout?
     *
     * Used by the master's heartbeat arm to close half-open links whose leaf
     * received the signed ACK but never completed `hub_hello_auth` (minors
     * campaign M-HUB-11). Peers with no pending handshake (verified channels,
     * or never-helloed sockets) are never stale by this rule.
     *
     * @param string   $peerId Local peer row UUID.
     * @param int|null $now    Clock override for tests (epoch seconds); null = time().
     *
     * @return bool True when a pending ceremony for this peer has aged out.
     */
    public function isPendingHandshakeStale(string $peerId, ?int $now = null): bool
    {
        $cutoff = ($now ?? time()) - self::PENDING_HANDSHAKE_TIMEOUT_SECONDS;

        foreach ($this->pendingHandshakes as $state) {
            if ($state['peer_id'] === $peerId && $state['begun_at'] < $cutoff) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does this peer have a pending handshake still inside the ceremony window?
     *
     * The mirror of {@see isPendingHandshakeStale()} (S-tunnel-05): the HELLO
     * leg no longer persists a session row — that write moved behind the
     * verified AUTH leg — so a heartbeat landing mid-ceremony has no row to
     * touch. The heartbeat arm uses this to tell "ceremony in flight" apart
     * from "session reaped" and let the fresh ceremony run to its timeout
     * instead of closing the socket with the dishonest session_expired reason.
     *
     * @param string   $peerId Local peer row UUID.
     * @param int|null $now    Clock override for tests (epoch seconds); null = time().
     *
     * @return bool True when a pending ceremony for this peer is unexpired.
     */
    public function hasFreshPendingHandshake(string $peerId, ?int $now = null): bool
    {
        $cutoff = ($now ?? time()) - self::PENDING_HANDSHAKE_TIMEOUT_SECONDS;

        foreach ($this->pendingHandshakes as $state) {
            if ($state['peer_id'] === $peerId && $state['begun_at'] >= $cutoff) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop every pending handshake belonging to a peer (teardown / supersede).
     *
     * @param string $peerId Local peer row UUID.
     *
     * @return void
     */
    public function abandonHandshakesForPeer(string $peerId): void
    {
        foreach ($this->pendingHandshakes as $sessionId => $state) {
            if ($state['peer_id'] === $peerId) {
                unset($this->pendingHandshakes[$sessionId]);
            }
        }
    }

    /**
     * Get the active session for a peer, if any.
     *
     * S-tunnel-27 label truth: `bytes_sent` / `bytes_received` are real wire
     * payload accumulators from registration onward (fed by the byte sinks —
     * recordBytesOut/In and the by-peer forms). Zero now honestly means
     * "nothing attributed to this session yet": frames that crossed the wire
     * before the row existed ride the in-memory accumulator (S-tunnel-009)
     * and land at the next flush, or drop unattributed when the peer has no
     * live row by then. The master-role gap hub-tunnel-022 charged — the
     * master's own send sites recording nothing — is closed FOR THE SITES
     * THIS STEP OWNS: the signed `hub_hello_ack` and the hello-time share
     * replay in FederationFrameHandler, plus the heartbeat-teardown
     * DISCONNECTED frame (closeZombieLink, r1 minor 2). The remaining known
     * gap is named rather than glossed: FederationMasterPusher::send() — the
     * steady-state offer/revocation pushes routed through the connection
     * manager after the ceremony — still records nothing, so master egress
     * under-reports by exactly those frames until a step wires the pusher to
     * this sink.
     *
     * @param string $peerId Peer UUID.
     *
     * @return array<string, mixed>|null Session record or null.
     */
    public function getActiveSession(string $peerId): ?array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, peer_id, established_at, last_heartbeat_at, bytes_sent, bytes_received, alive'
             . ' FROM federation_sessions'
             . "\n             WHERE peer_id = :peer_id AND alive = 1"
             . "\n             ORDER BY established_at DESC"
             . "\n             LIMIT 1",
            ['peer_id' => $peerId],
        );

        return $rows[0] ?? null;
    }

    /**
     * Reap sessions that have not received a heartbeat within the threshold.
     *
     * Marks dead (alive = 0); it does NOT delete. Retention of aged dead rows
     * is owned by {@see \Phlix\Hub\ServerReaper::sweepDeadFederationSessions()}
     * (M-HUB-26: two-phase keyed delete beyond the retention window, wired as
     * the `federation_session_sweep` cron leg with real-DB pins). Adding a
     * second DELETE here would race that owner for the same rows — one
     * sweep per table is the law.
     *
     * ⚠ hub-tunnel-017: the two-phase split above is what makes this query
     * cheap rather than expensive. It selects `alive = 1` rows only, but every
     * dead row it leaves behind still carries a `last_heartbeat_at` past this
     * cutoff — the marking reaper never rewrites it, and the retention sweep
     * only deletes beyond a DAY — so on a hub with a week of flapping peers the
     * backlog is real, and an index that ranges the timestamp without first
     * confining `alive` re-reads all of it on every 60-second tick. That is why
     * migration `069_federation_session_reap_index` adds the composite
     * `(alive, last_heartbeat_at)`: the equality opens the region, the cutoff
     * ranges inside it, and the dead backlog sits in the other region untouched.
     * The shape is pinned by
     * {@see \Phlix\Hub\Tests\Unit\Migrations\FederationSessionReapIndexMigrationTest}
     * and exercised against a real InnoDB by
     * {@see \Phlix\Hub\Tests\Integration\Hub\FederationSessionReapIndexRealDbTest};
     * keep the predicate's alive-equality form if this WHERE clause is ever
     * edited, or the index stops being usable.
     *
     * @param int $thresholdSeconds Sessions alive longer than this without heartbeat are reaped.
     *
     * @return int Number of sessions reaped.
     */
    public function reapDeadSessions(int $thresholdSeconds = 60): int
    {
        // hub-tunnel-009 (S-tunnel-009): the existing 60 s periodic sweep is a
        // named flush boundary — every peer's pending tail lands (alive-guarded
        // UPDATEs, one per pending peer) before the reap SELECT decides which
        // rows are dead. See the $pendingBytes docblock for why the heartbeat
        // arm, not this timer, is the flush that runs where the counters live.
        $this->flushPendingBytes();

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, peer_id FROM federation_sessions
             WHERE alive = 1
               AND last_heartbeat_at < DATE_SUB(NOW(), INTERVAL :threshold SECOND)',
            ['threshold' => $thresholdSeconds],
        );

        if ($rows === []) {
            return 0;
        }

        // Batched instead of 2 statements PER dead session: a mass eviction
        // (link flap, peer restart storm) used to serialise thousands of
        // single-row round-trips through one blocking tick of the reaper. The
        // work is now one bounded-IN UPDATE per table per chunk — constant
        // statement count per chunk regardless of row count. Peer ids are
        // de-duplicated: N dead sessions of one peer used to rewrite that
        // peer's status N times.
        /** @var list<string> $sessionIds */
        $sessionIds = [];
        /** @var array<string, true> $peerIdSet */
        $peerIdSet = [];
        foreach ($rows as $row) {
            /** @var mixed $rawSessionId */
            $rawSessionId = $row['id'] ?? null;
            /** @var mixed $rawPeerId */
            $rawPeerId = $row['peer_id'] ?? null;
            if (is_string($rawSessionId) && $rawSessionId !== '') {
                $sessionIds[] = $rawSessionId;
            }
            if (is_string($rawPeerId) && $rawPeerId !== '') {
                $peerIdSet[$rawPeerId] = true;
            }
        }

        foreach (array_chunk($sessionIds, self::REAP_BATCH_SIZE) as $batch) {
            [$placeholders, $params] = self::inListPlaceholders('sid', $batch);
            $this->db->query(
                "UPDATE federation_sessions SET alive = 0 WHERE id IN ({$placeholders})",
                $params,
            );
        }

        /** @var list<string> $peerIds */
        $peerIds = array_keys($peerIdSet);
        foreach (array_chunk($peerIds, self::REAP_BATCH_SIZE) as $batch) {
            [$placeholders, $params] = self::inListPlaceholders('peer', $batch);
            $this->db->query(
                "UPDATE federation_peers SET status = :status WHERE id IN ({$placeholders})",
                ['status' => 'disconnected'] + $params,
            );
        }

        $count = count($rows);
        $this->logger->info('Reaped dead federation sessions', [
            'count' => $count,
            'threshold_seconds' => $thresholdSeconds,
        ]);

        return $count;
    }

    /**
     * Build one `:prefixN`-keyed IN-list for a batched UPDATE: Workerman's
     * Connection binds named parameters only (positional `?` breaks bindMore —
     * house DB law), so every value gets its own name. Values are NEVER
     * interpolated into the SQL — they travel in the returned bind map.
     *
     * @param list<string> $values
     *
     * @return array{0: string, 1: array<string, string>} [":prefix0, :prefix1, …", name => value]
     */
    private static function inListPlaceholders(string $prefix, array $values): array
    {
        $names = [];
        $params = [];
        foreach ($values as $i => $value) {
            $name = $prefix . $i;
            $names[] = ':' . $name;
            $params[$name] = $value;
        }

        return [implode(', ', $names), $params];
    }
}
