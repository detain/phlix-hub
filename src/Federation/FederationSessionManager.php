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
     * @param string $peerId Peer UUID whose alive session should be refreshed.
     *
     * @return bool True when a live session row was refreshed.
     */
    public function touchHeartbeatByPeerId(string $peerId): bool
    {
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
     * Accumulate bytes received on the peer's LIVE session, addressed by peer.
     *
     * S-tunnel-27: the master-side funnel (FederationWorker::onMessage) knows
     * only the remote hub id — same H-2 addressing law as
     * {@see touchHeartbeatByPeerId()}. Returns false (fail-quiet) when the
     * link has no live row yet: pre-session frames (e.g. the very
     * `hub_hello` a ceremony starts with) are honestly UNATTRIBUTED — no row
     * exists to own them, and inventing counts onto a later row would be the
     * fabrication this step removed.
     *
     * Cost law: one extra SELECT + UPDATE per inbound frame, bounded by the
     * :8805 frame limiter (120/60 s per peer) — the same round-trip shape the
     * heartbeat touch already pays on this table.
     *
     * @param string $peerId Peer UUID.
     * @param int    $bytes  Wire payload bytes of one arrived frame.
     *
     * @return bool True when a live session row accumulated the bytes.
     */
    public function recordBytesInByPeerId(string $peerId, int $bytes): bool
    {
        $sessionId = $this->resolveLiveSessionId($peerId);
        if ($sessionId === null) {
            return false;
        }

        $this->recordBytesIn($sessionId, $bytes);

        return true;
    }

    /**
     * Accumulate bytes sent on the peer's LIVE session, addressed by peer.
     *
     * S-tunnel-27: the leaf's FederationPeerManager cannot key by session id
     * — the $sessionId it keeps is the MASTER's row id and matches nothing in
     * this database (the H-2 comment at handleHeartbeat documents exactly
     * that). By-peer addressing is the only honest local sink.
     *
     * @param string $peerId Peer UUID.
     * @param int    $bytes  Wire payload bytes of one taken frame.
     *
     * @return bool True when a live session row accumulated the bytes.
     */
    public function recordBytesOutByPeerId(string $peerId, int $bytes): bool
    {
        $sessionId = $this->resolveLiveSessionId($peerId);
        if ($sessionId === null) {
            return false;
        }

        $this->recordBytesOut($sessionId, $bytes);

        return true;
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
     * before the row existed are unattributed, and MASTER-role rows still
     * show bytes_sent = 0 because the master's outbound send sites live in
     * FederationFrameHandler, outside the sink wiring this step funded.
     * They were ALWAYS wrong before (one fabricated byte per heartbeat);
     * they are now partial and truthful.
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
