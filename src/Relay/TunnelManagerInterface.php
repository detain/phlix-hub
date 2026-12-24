<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use Generator;
use Workerman\Connection\TcpConnection;

/**
 * Interface for tunnel management operations.
 *
 * Defines the contract for managing relay tunnels between the hub and servers.
 *
 * @package Phlix\Hub\Relay
 */
interface TunnelManagerInterface
{
    /**
     * Accept a new server connection and create a tunnel.
     *
     * @param string      $serverId Server UUID from the HELLO handshake.
     * @param TcpConnection $serverWs Workerman connection to the server.
     *
     * @return Tunnel The newly created tunnel.
     */
    public function acceptServer(string $serverId, TcpConnection $serverWs): Tunnel;

    /**
     * Get the tunnel for a given server ID.
     *
     * @param string $serverId Server UUID.
     *
     * @return Tunnel|null The tunnel if found and not closed, null otherwise.
     */
    public function getTunnelForServer(string $serverId): ?Tunnel;

    /**
     * Accept a new client connection and attach it to the appropriate tunnel.
     *
     * @param string      $serverId Server UUID the client wants to connect to.
     * @param TcpConnection $clientWs Workerman connection to the client.
     * @param string      $clientId Client UUID assigned by the hub.
     * @param string      $sessionId Optional relay session ID for this client.
     * @param string|null $userId   Authenticated owning-user UUID (S42, phlix-docs docs/old/updates.md #50).
     *                              When provided, the user's per-user relay throttle
     *                              (`throttle_bps`) is resolved and attached to the
     *                              created connection so {@see Tunnel::sendToClient()}
     *                              enforces it. Null (or unresolvable) mounts the
     *                              connection Unlimited.
     *
     * @return ClientConnection|null The created ClientConnection, or null when
     *                              the tunnel is absent, not active, or its
     *                              client registry is at
     *                              {@see TunnelManager::MAX_TUNNEL_CLIENTS} (Minor 65).
     */
    public function acceptClient(
        string $serverId,
        TcpConnection $clientWs,
        string $clientId,
        string $sessionId = '',
        ?string $userId = null,
    ): ?ClientConnection;

    /**
     * Close a tunnel by server ID.
     *
     * When an expected tunnel instance is supplied the close is IDENTITY-GATED,
     * the same law {@see removeTunnel()} applies to eviction: NOTHING is touched
     * unless the routing entry still IS that exact tunnel. A caller that decided
     * from a snapshot (the idle reaper) must pass the instance it snapshotted,
     * otherwise a validated re-attach promoted into the same server ID between
     * the snapshot and this call has its FRESH tunnel closed in place of the
     * stale one (hub-tunnel-042). With no expected tunnel the call is
     * unqualified — sever the named server however it is currently represented
     * (the deregister path).
     *
     * @param string                 $serverId Server UUID.
     * @param string                 $reason   Human-readable close reason.
     * @param TunnelInterface|null   $expected When non-null, only close if the
     *                                         routing entry IS this exact tunnel
     *                                         (identity, not equality).
     *
     * @return void
     */
    public function closeTunnel(string $serverId, string $reason, ?TunnelInterface $expected = null): void;

    /**
     * Get all active tunnels as a generator.
     *
     * @return Generator<string, Tunnel>
     */
    public function allTunnels(): Generator;

    /**
     * Get the count of active tunnels.
     *
     * @return int Number of active tunnels.
     */
    public function getActiveTunnelCount(): int;

    /**
     * Check if an active tunnel exists for the given server ID.
     *
     * @param string $serverId Server UUID.
     *
     * @return bool True if an active tunnel exists.
     */
    public function hasTunnel(string $serverId): bool;

    /**
     * Remove a tunnel from the manager.
     *
     * When a tunnel instance is supplied, removal is identity-gated: the map
     * entries (routing + pending) are dropped only while they still hold THAT
     * tunnel, so a displaced tunnel's deferred close can never evict a
     * promoted replacement (H-1).
     *
     * @param string      $serverId Server UUID.
     * @param Tunnel|null $tunnel   Optional identity guard.
     *
     * @return void
     */
    public function removeTunnel(string $serverId, ?Tunnel $tunnel = null): void;

    /**
     * Sweep CLOSED tunnels from all internal maps, independent of the
     * ACTIVE-only {@see allTunnels()} view (H-1 safety net).
     *
     * @return int Number of dead tunnels removed.
     */
    public function pruneDeadTunnels(): int;

    /**
     * Promote a validated tunnel and displace any incumbent.
     *
     * Called after a tunnel's HELLO JWT is validated (transitioning to ACTIVE)
     * to swap the parked tunnel into the routing map and drain/displace the
     * incumbent that was serving this server. This implements the HB-2.2
     * security fix: incumbent displacement is deferred until the new connection
     * has proven itself via JWT validation.
     *
     * @param string $serverId Server UUID.
     *
     * @return void
     */
    public function finalizeServerConnection(string $serverId): void;

    /**
     * Discard a tunnel whose HELLO failed validation, leaving the incumbent live.
     *
     * Called when a tunnel's HELLO did NOT validate (invalid/absent enrollment
     * JWT, malformed HELLO). The rejected tunnel is removed; a live incumbent
     * stays routable and is never displaced by an unvalidated HELLO (HB-2.2).
     *
     * @param string $serverId Server UUID.
     * @param Tunnel $rejected The tunnel that failed HELLO validation.
     *
     * @return void
     */
    public function abortPendingConnection(string $serverId, Tunnel $rejected): void;
}
