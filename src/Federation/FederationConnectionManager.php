<?php

/**
 * Phlix hub component: Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Federation;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Workerman\Connection\ConnectionInterface;

/**
 * Manages active master ↔ leaf WebSocket connections on the master hub.
 *
 * On the master hub this maps hubId → WS connection for each connected leaf.
 * On a leaf hub this stores the single master connection.
 *
 * H-4 verified stamp: a registration only means a socket exists — it says
 * nothing about WHO is at the other end. A connection is marked VERIFIED via
 * {@see markVerified()} exclusively after the mutual Ed25519 handshake
 * (see {@see FederationHandshake}) proves the peer holds the private key
 * belonging to the public key registered on its peer row. Share/offer/admin
 * traffic MUST consult {@see isVerified()} before acting. The stamp is bound
 * to the connection OBJECT, not just the hubId: when a hub reconnects the new
 * socket starts unverified, and any removal of the verified socket drops the
 * stamp with it. Since S-tunnel-06 the converse is law as well: while a stamp
 * is live, an unverified newcomer presenting the same hubId is REFUSED
 * registration outright ({@see addConnection()} returns false and the caller
 * closes the newcomer) — a route hub_id is public information, so the old
 * replace-close rule let anyone flap the legitimate verified link and strip
 * its proof as collateral.
 *
 * PROCESS-LOCAL: this manager lives in the DI container of ONE Workerman
 * process. The HTTP worker (:8800) and the FederationWorker (:8805) each
 * hold their OWN instance with separate maps, so a live sendTo()/isVerified()
 * call made from HTTP-side code cannot see (or use) the sockets the federation
 * worker accepted. That boundary is crossed by INTENT, not by shared state:
 * {@see FederationPushBridge} publishes the push command over the
 * workerman/channel broker and {@see FederationPushDispatcher} — running in
 * THIS map's process — re-passes the verified law here before any write
 * (see the local-first triage in {@see FederationMasterPusher}).
 *
 * @package Phlix\Hub\Federation
 */
final class FederationConnectionManager
{
    /**
     * hubId → WS connection.
     *
     * @var array<string, ConnectionInterface>
     */
    private array $connections = [];

    /**
     * WS connection id (spl_object_id) → hubId.
     *
     * @var array<int, string>
     */
    private array $reverseMap = [];

    /**
     * hubId → spl_object_id of the connection that completed the H-4
     * handshake. Entry exists only while that exact socket stays registered.
     *
     * @var array<string, int>
     */
    private array $verifiedConns = [];

    /**
     * M-HUB-01: outbound frames Workerman REFUSED to take (its `send()`
     * returned false: the socket is closing/closed or its send buffer hit
     * `sendBufferLimit` — the 1 MB default silently dropped federation
     * pushes while every caller believed them delivered). Process-local
     * like the connection map above; a warning log attributes each drop to
     * its hub, this counter makes the loss observable in aggregate.
     */
    private int $droppedOutboundFrames = 0;

    /**
     * M-HUB-01: total outbound frames this process refused-and-counted.
     */
    public function getDroppedOutboundFrames(): int
    {
        return $this->droppedOutboundFrames;
    }

    /**
     * M-HUB-01: record one refused frame — counter plus an attributed
     * warning. Workerman's verdict contract (vendor TcpConnection::send):
     * true = fully flushed, null = accepted into the send buffer (arrives or
     * the socket dies later), FALSE = dropped here and now. Only false is a
     * loss THIS call owns, so only false is counted.
     */
    private function noteOutboundDrop(string $hubId, string $context): void
    {
        ++$this->droppedOutboundFrames;
        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationConnectionManager: outbound frame dropped',
            [
                'hub_id' => $hubId,
                'context' => $context,
                'total_dropped' => $this->droppedOutboundFrames,
            ],
        );
    }

    /**
     * S-tunnel-06: total registrations REFUSED because a verified-live
     * incumbent held the hubId. Process-local like the maps above; the count
     * makes a flap-DoS attempt observable in aggregate the way M-HUB-01's
     * drop counter does.
     */
    private int $evictionRefusals = 0;

    /**
     * S-tunnel-06: total evictions of a verified connection that this process
     * refused.
     */
    public function getEvictionRefusals(): int
    {
        return $this->evictionRefusals;
    }

    /**
     * Count one refused eviction and attribute it in the log. Throttled to
     * first + every 20th like the other hot-path warnings (M-HUB-11
     * amplification law): an attacker driving this path at the connect-limit
     * must not amplify into a log flood. NO audit-DB write — the newcomer
     * here is unauthenticated (pre-proof), so the file log is the honest
     * venue; audit rows belong to identities, and this socket has none.
     */
    private function noteEvictionRefusal(string $hubId): void
    {
        ++$this->evictionRefusals;

        if ($this->evictionRefusals === 1 || $this->evictionRefusals % 20 === 0) {
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'FederationConnectionManager: unverified newcomer refused displacement of verified connection',
                [
                    'hub_id' => $hubId,
                    'total_refused' => $this->evictionRefusals,
                ],
            );
        }
    }

    /**
     * Register a new leaf hub connection.
     *
     * S-tunnel-06 eviction law: a newcomer presenting the same hubId as a
     * VERIFIED-live incumbent is refused — the incumbent socket and its
     * handshake proof survive untouched and the caller MUST close the
     * newcomer. Replacing a still-UNVERIFIED incumbent stays allowed: a
     * reconnect of a hub whose proof has not landed yet is normal traffic,
     * and the successor must complete the H-4 ceremony itself either way.
     *
     * @param string              $hubId Leaf hub UUID.
     * @param ConnectionInterface $conn  Workerman WS connection.
     *
     * @return bool True when the connection is now registered (including a
     *              re-add of the already-registered object); false when a
     *              verified incumbent refused displacement — in that case
     *              nothing in any map changed.
     */
    public function addConnection(string $hubId, ConnectionInterface $conn): bool
    {
        // Close and clean up any prior unverified connection for this hubId
        // before overwriting. Guard against re-adding the same connection
        // object (e.g. the same WS object that was just closed and hasn't
        // been garbage-collected yet).
        if (isset($this->connections[$hubId])) {
            $existing = $this->connections[$hubId];
            $existingId = spl_object_id($existing);
            if ($existingId !== spl_object_id($conn)) {
                if ($this->isVerified($hubId)) {
                    // The registered socket holds a live H-4 proof: an
                    // unverified newcomer cannot take this slot. Refuse
                    // without touching incumbent, stamp or maps.
                    $this->noteEvictionRefusal($hubId);
                    return false;
                }

                $existing->close();
                unset($this->reverseMap[$existingId]);
                // Defensive belt: a verified incumbent always refuses above,
                // so a stamp surviving to this line would be stale state —
                // clearing preserves the map invariant (a stamp exists only
                // for the currently-registered socket).
                unset($this->verifiedConns[$hubId]);
            }
        }

        $connId = spl_object_id($conn);
        $this->connections[$hubId] = $conn;
        $this->reverseMap[$connId] = $hubId;

        return true;
    }

    /**
     * Remove a leaf hub connection.
     *
     * Prefer {@see removeConnectionByConn()} whenever the closing connection
     * object is known: removing by hubId alone lets a SUPERSEDED connection's
     * late onClose unmap the NEW connection registered under the same hubId
     * (M-6 race). This variant stays for hub-keyed cleanup without an object
     * at hand (e.g. explicit admin disconnect).
     *
     * @param string $hubId Leaf hub UUID.
     *
     * @return void
     */
    public function removeConnection(string $hubId): void
    {
        if (!isset($this->connections[$hubId])) {
            return;
        }

        $conn = $this->connections[$hubId];
        $connId = spl_object_id($conn);
        unset($this->connections[$hubId], $this->reverseMap[$connId], $this->verifiedConns[$hubId]);
    }

    /**
     * Remove a connection by its Workerman connection instance (identity-safe).
     *
     * The mapping is dropped only when the reverse map STILL points at this
     * exact object, so a stale close event from a replaced connection is a
     * no-op instead of evicting the live registration.
     *
     * @param ConnectionInterface $conn Workerman WS connection.
     *
     * @return bool True when this connection was the registered one and was
     *              unmapped; false when it was already superseded or absent.
     */
    public function removeConnectionByConn(ConnectionInterface $conn): bool
    {
        $connId = spl_object_id($conn);
        $hubId = $this->reverseMap[$connId] ?? null;

        if ($hubId === null) {
            return false;
        }

        unset($this->connections[$hubId], $this->reverseMap[$connId], $this->verifiedConns[$hubId]);

        return true;
    }

    /**
     * Stamp a connection as VERIFIED after the mutual Ed25519 handshake
     * (H-4) proved this socket's peer holds the registered private key.
     *
     * Identity-guarded: the stamp is only laid when $conn is STILL the
     * registered socket for $hubId, so a proof completed on a connection that
     * was just replaced can never vouch for its successor.
     *
     * @param string              $hubId Leaf hub UUID.
     * @param ConnectionInterface $conn  The socket that completed the handshake.
     *
     * @return bool True when the stamp was laid; false when $conn is no longer
     *              the registered connection for $hubId.
     */
    public function markVerified(string $hubId, ConnectionInterface $conn): bool
    {
        if (($this->connections[$hubId] ?? null) !== $conn) {
            return false;
        }

        $this->verifiedConns[$hubId] = spl_object_id($conn);

        return true;
    }

    /**
     * Has the currently-registered socket for this hub completed the H-4
     * handshake proof?
     *
     * @param string $hubId Leaf hub UUID.
     *
     * @return bool
     */
    public function isVerified(string $hubId): bool
    {
        $conn = $this->connections[$hubId] ?? null;
        if ($conn === null) {
            return false;
        }

        return ($this->verifiedConns[$hubId] ?? null) === spl_object_id($conn);
    }

    /**
     * Get the WS connection for a given hub.
     *
     * @param string $hubId Leaf hub UUID.
     *
     * @return ConnectionInterface|null
     */
    public function getConnection(string $hubId): ?ConnectionInterface
    {
        return $this->connections[$hubId] ?? null;
    }

    /**
     * Check whether a hub is currently connected.
     *
     * @param string $hubId Leaf hub UUID.
     *
     * @return bool
     */
    public function isConnected(string $hubId): bool
    {
        return isset($this->connections[$hubId]);
    }

    /**
     * Broadcast a frame to all connected leaf hubs.
     *
     * The bytes are a fully-encoded relay/text payload; the WS frame class is
     * decided by Workerman from the payload type, so no frame-type parameter
     * is needed (L-7: the old `int $frameType` was never read).
     *
     * @param string $data Serialised frame bytes.
     *
     * @return void
     */
    public function broadcastToAll(string $data): void
    {
        foreach ($this->connections as $hubId => $conn) {
            // M-HUB-01: Workerman returns false when it REFUSED the frame
            // (closing socket or full send buffer) — count + attribute each
            // such loss instead of broadcasting into a silent void.
            if ($conn->send($data) === false) {
                $this->noteOutboundDrop($hubId, 'broadcast');
            }
        }
    }

    /**
     * Send a frame to a specific leaf hub.
     *
     * @param string $hubId Leaf hub UUID.
     * @param string $data  Serialised frame bytes.
     *
     * @return bool HONEST delivery verdict (M-HUB-01): false when the hub
     *              is not connected OR Workerman refused the frame outright
     *              (closed socket / send buffer at `sendBufferLimit` — such
     *              losses are counted and warning-logged); true when the
     *              socket flushed the bytes or took them into its send
     *              buffer (buffered frames arrive or the link dies — the
     *              link death itself is outside this call's knowledge).
     */
    public function sendTo(string $hubId, string $data): bool
    {
        $conn = $this->connections[$hubId] ?? null;
        if ($conn === null) {
            return false;
        }

        if ($conn->send($data) === false) {
            $this->noteOutboundDrop($hubId, 'direct');
            return false;
        }

        return true;
    }

    /**
     * Get all connected hub IDs.
     *
     * @return array<string>
     */
    public function getAllHubIds(): array
    {
        return array_keys($this->connections);
    }

    /**
     * Get the count of active connections.
     *
     * @return int
     */
    public function connectionCount(): int
    {
        return count($this->connections);
    }
}
