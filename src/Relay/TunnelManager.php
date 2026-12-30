<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Shared\Relay\RelayWireCodecInterface;
use Generator;
use Throwable;
use Workerman\Connection\TcpConnection;

use function count;
use function gethostname;
use function is_array;
use function is_string;

/**
 * Manages all active relay tunnels between the hub and servers.
 *
 * Provides:
 *   - Registration of new server tunnels via acceptServer()
 *   - Lookup of tunnels by server ID
 *   - Client connection routing via acceptClient()
 *   - Tunnel lifecycle (close, reaper)
 *
 * ⚠ PROCESS-LOCAL by design: this registry is a per-process PHP-DI factory
 * product, and tunnels register ONLY inside the :8802 relay worker
 * ({@see RelayWorker::handleHello()} → acceptServer). M2 (review
 * hub__asphp): {@see acceptClient()} consequently has NO production caller —
 * the :8803 client-mount path resolves a different instance whose registry is
 * forever empty and now refuses loudly
 * ({@see \Phlix\Hub\Http\Controllers\ClientMountController}). The method stays
 * as the tested data-plane building block for the owner's rebuild decision.
 *
 * @package Phlix\Hub\Relay
 */
final class TunnelManager implements TunnelManagerInterface
{
    /**
     * Bound for one tunnel's client registry (review Minor 65). Each mount
     * pins a ClientConnection plus its channel entries inside the resident
     * worker; the upstream IP-keyed limiters (client_mount 30/60s,
     * relay_connect 10/60s) slow arrivals but never bound the SET, so
     * sustained authenticated demand grew it without ceiling. 50 mirrors the
     * SyncPlay relay's MAX_ROOM_MEMBERS sizing idiom the review itself
     * contrasted. On overflow a NEW mount is refused loudly (null) — never is
     * an established member evicted. This is the data-plane building block's
     * own hygiene: today {@see self::acceptClient()} has no production caller
     * (see the class-header M2 note), the cap simply ensures the rebuild
     * cannot reintroduce the unbounded growth.
     */
    public const MAX_TUNNEL_CLIENTS = 50;

    /**
     * The `$drainGraceResolver` seam in its stored form (hub-tunnel-065).
     *
     * It used to be a nullable-`mixed` slot that every read re-tested
     * with `is_callable()` — a type the checker could not see, so a wiring bug
     * (a resolver that is not callable at all) was indistinguishable from "no
     * resolver configured" and silently kept the boot grace forever.
     * Callability is now proven ONCE, at the constructor boundary, and
     * normalised into a Closure; the reader below only ever asks whether the
     * seam is wired.
     *
     * @var (\Closure(): float)|null
     */
    private readonly ?\Closure $drainGraceResolver;

    /**
     * @param RelaySessionManager       $sessionManager Session manager for byte accounting.
     * @param RelayWireCodecInterface   $codec         Wire codec for frame encoding/decoding.
     * @param StructuredLogger          $logger        Structured logger for relay events.
     * @param EnrollmentJwtService|null $jwtService    Enrollment-JWT validator passed to each tunnel
     *                                                 so HELLO frames are cryptographically verified.
     *                                                 Null fails closed: every tunnel built without a
     *                                                 validator refuses every HELLO and closes (the
     *                                                 production DI container always injects the real
     *                                                 service — see HubServicesProvider).
     * @param float                     $reconnectDrainGraceSeconds Grace window (seconds) an incumbent
     *                                                 tunnel keeps draining in-flight requests after a
     *                                                 VALIDATED reconnect displaces it (H-R6). `<= 0`
     *                                                 disables the drain (immediate hard displacement).
     * @param (callable(): float)|null    $drainGraceResolver LIVE reader of
     *                                                 `server.relay.reconnect_drain_grace_seconds`
     *                                                 (HubSettingsResolvers::float, clamped 0..300,
     *                                                 fail-safe to the boot value above). Consulted at
     *                                                 each displacement — a rare event, never a hot
     *                                                 path. Null (tests) keeps the boot value.
     *                                                 Typed `?callable` rather than
     *                                                 `mixed`: the engine validates
     *                                                 callability once here and the seam
     *                                                 is stored as a `?\Closure`
     *                                                 (hub-tunnel-065).
     */
    public function __construct(
        private readonly RelaySessionManager $sessionManager,
        private readonly RelayWireCodecInterface $codec,
        private readonly StructuredLogger $logger,
        private readonly ?EnrollmentJwtService $jwtService = null,
        private readonly float $reconnectDrainGraceSeconds = self::DEFAULT_RECONNECT_DRAIN_GRACE_SECONDS,
        ?callable $drainGraceResolver = null,
    ) {
        $this->tunnels            = [];
        $this->drainGraceResolver = $drainGraceResolver === null
            ? null
            : \Closure::fromCallable($drainGraceResolver);
    }

    /**
     * Effective drain grace for the next displacement: live setting when a
     * resolver is wired, else the boot value.
     */
    private function effectiveDrainGraceSeconds(): float
    {
        $resolver = $this->drainGraceResolver;

        return $resolver !== null ? $resolver() : $this->reconnectDrainGraceSeconds;
    }

    /**
     * Default reconnect-drain grace period (seconds). A validated server
     * reconnect lets the incumbent tunnel finish delivering in-flight responses
     * for this long before the hard close, so a deploy/network blip does not
     * instantly kill active playback (H-R6).
     */
    public const float DEFAULT_RECONNECT_DRAIN_GRACE_SECONDS = 5.0;

    /**
     * @var array<string, Tunnel> Active tunnels keyed by server ID. This is the
     *      routing map: {@see getTunnelForServer()} reads it, and a live
     *      incumbent stays here (reachable) until a reconnecting tunnel's HELLO
     *      JWT validates.
     */
    private array $tunnels;

    /**
     * New, UNVALIDATED tunnels awaiting HELLO-JWT validation, keyed by server ID.
     *
     * When a HELLO arrives for a server_id that already has a live tunnel, the
     * new tunnel is parked here — NOT placed in {@see $tunnels} and NOT allowed
     * to displace the incumbent — until its enrollment JWT is validated in
     * {@see finalizeServerConnection()}. If validation fails,
     * {@see abortPendingConnection()} discards it and the incumbent is never
     * touched. This closes the unauthenticated tunnel-displacement DoS
     * (HB-2.2 / H-H1): displacement is gated on validation, not on the mere
     * arrival of a HELLO.
     *
     * @var array<string, Tunnel>
     */
    private array $pendingTunnels = [];

    /**
     * @var RelayProxyManager|null Proxy manager passed to each tunnel for HTTP-over-relay.
     */
    private ?RelayProxyManager $proxyManager = null;

    /**
     * Set the relay proxy manager that tunnels route HTTP_RESPONSE frames to.
     *
     * Wired once at relay-worker startup (it depends on this manager, so it is
     * injected after construction to avoid a circular dependency).
     *
     * @param RelayProxyManager $proxyManager The proxy manager.
     *
     * @return void
     *
     * @since 0.10.0
     */
    public function setProxyManager(RelayProxyManager $proxyManager): void
    {
        $this->proxyManager = $proxyManager;
    }

    /**
     * Accept a new server connection and create a tunnel (still in PENDING).
     *
     * The returned tunnel has NOT yet displaced any incumbent. If a live tunnel
     * already serves this server_id, the new tunnel is parked in
     * {@see $pendingTunnels} and the incumbent is LEFT in the routing map, fully
     * reachable, until the new tunnel's HELLO enrollment JWT validates (see
     * {@see finalizeServerConnection()} / {@see abortPendingConnection()}). This
     * closes the unauthenticated tunnel-displacement DoS (HB-2.2 / H-H1): an
     * invalid HELLO with a known server_id can no longer evict a healthy tunnel.
     *
     * When there is no live incumbent, the new tunnel becomes the routing entry
     * directly (there is nothing to protect); a failed HELLO then removes it via
     * {@see abortPendingConnection()}.
     *
     * @param string      $serverId Server UUID from the HELLO handshake.
     * @param TcpConnection $serverWs Workerman connection to the server.
     *
     * @return Tunnel The newly created tunnel (in PENDING state until HELLO is received).
     */
    #[\Override]
    public function acceptServer(string $serverId, TcpConnection $serverWs): Tunnel
    {
        $hostname = @gethostname();
        /** @var non-falsy-string $workerNode */
        $workerNode = is_string($hostname) && $hostname !== '' ? $hostname : 'unknown';

        $tunnel = new Tunnel(
            $serverId,
            $serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $this->jwtService,
            $this->proxyManager,
        );

        $incumbent = $this->tunnels[$serverId] ?? null;
        if ($incumbent !== null && $incumbent->status !== Tunnel::STATUS_CLOSED) {
            // A live tunnel already serves this server. Park the new (still
            // UNVALIDATED) tunnel and leave the incumbent routable. It is only
            // displaced once this tunnel's HELLO JWT validates.
            $priorPending = $this->pendingTunnels[$serverId] ?? null;
            if ($priorPending !== null && $priorPending->status !== Tunnel::STATUS_CLOSED) {
                // Rapid re-HELLO before the previous one resolved: discard the
                // older pending tunnel (never promoted, nothing routes to it).
                $priorPending->close('superseded_pending');
            }
            $this->pendingTunnels[$serverId] = $tunnel;

            $this->logger->info('Relay: HELLO for server with live tunnel; parked pending JWT validation', [
                'server_id' => $serverId,
                'tunnel_id' => $tunnel->tunnelId,
                'incumbent_tunnel_id' => $incumbent->tunnelId,
                'worker_node' => $workerNode,
            ]);

            return $tunnel;
        }

        // No live incumbent — the new tunnel owns the routing slot directly.
        $this->tunnels[$serverId] = $tunnel;

        $this->logger->info('Relay: server accepted, tunnel created', [
            'server_id' => $serverId,
            'tunnel_id' => $tunnel->tunnelId,
            'worker_node' => $workerNode,
        ]);

        return $tunnel;
    }

    /**
     * Get the tunnel for a given server ID.
     *
     * A CLOSED tunnel is never handed out: every caller of this method routes
     * live traffic (client mounts, proxy forwards, cancels), and a tunnel whose
     * server connection is gone can only stall or drop what it is given. The
     * close path ({@see RelayWorker::onClose()}) already evicts closed tunnels;
     * this guard makes the dead state unobservable even inside the tiny window
     * between `Tunnel::close()` and the Workerman close callback.
     *
     * @param string $serverId Server UUID.
     *
     * @return Tunnel|null The tunnel if found and not closed, null otherwise.
     */
    #[\Override]
    public function getTunnelForServer(string $serverId): ?Tunnel
    {
        $tunnel = $this->tunnels[$serverId] ?? null;

        if ($tunnel !== null && $tunnel->status === Tunnel::STATUS_CLOSED) {
            return null;
        }

        return $tunnel;
    }

    /**
     * Accept a new client connection and attach it to the appropriate tunnel.
     *
     * @param string      $serverId Server UUID the client wants to connect to.
     * @param TcpConnection $clientWs Workerman connection to the client.
     * @param string      $clientId Client UUID assigned by the hub.
     * @param string      $sessionId Optional relay session ID for this client.
     * @param string|null $userId   Authenticated owning-user UUID (S42, phlix-docs docs/old/updates.md #50).
     *                              When provided, the user's per-user relay throttle
     *                              is resolved and attached to the connection.
     *
     * @return ClientConnection|null The created ClientConnection, or null when
     *                              the tunnel is absent, not active, or its
     *                              client registry is at
     *                              {@see self::MAX_TUNNEL_CLIENTS} (Minor 65).
     */
    #[\Override]
    public function acceptClient(
        string $serverId,
        TcpConnection $clientWs,
        string $clientId,
        string $sessionId = '',
        ?string $userId = null,
    ): ?ClientConnection {
        $tunnel = $this->getTunnelForServer($serverId);

        if ($tunnel === null) {
            $this->logger->warning('Relay: client connection rejected, server not connected', [
                'server_id' => $serverId,
                'client_id' => $clientId,
            ]);
            return null;
        }

        if ($tunnel->status !== Tunnel::STATUS_ACTIVE) {
            $this->logger->warning('Relay: client connection rejected, tunnel not active', [
                'server_id' => $serverId,
                'tunnel_id' => $tunnel->tunnelId,
                'client_id' => $clientId,
                'tunnel_status' => $tunnel->status,
            ]);
            return null;
        }

        // Minor 65: bounded registry — refuse the NEW mount past the cap,
        // BEFORE spending a DB read on throttle resolution, and never at the
        // cost of an established member.
        if (count($tunnel->clientConnections) >= self::MAX_TUNNEL_CLIENTS) {
            $this->logger->warning('Relay: client connection rejected, tunnel client cap reached', [
                'server_id' => $serverId,
                'tunnel_id' => $tunnel->tunnelId,
                'client_id' => $clientId,
                'max_clients' => self::MAX_TUNNEL_CLIENTS,
            ]);
            return null;
        }

        // Resolve the owning user's per-user relay throttle (S42, phlix-docs docs/old/updates.md #50)
        // so the created connection enforces it. Best-effort + fail-OPEN: a DB
        // hiccup must never break a mount, so on error the connection is Unlimited
        // (0) rather than refused. An unconfigured user reads back the migration
        // default (3 Mbps) — the intended product default.
        $throttleBps = $this->resolveThrottleBps($userId, $serverId, $clientId);

        $client = new ClientConnection(
            $clientWs,
            $serverId,
            $clientId,
            $this->logger,
            $sessionId,
            $throttleBps,
        );
        $client->tunnel = $tunnel;
        $tunnel->registerClient($client);

        $this->logger->info('Relay: client connected to tunnel', [
            'server_id' => $serverId,
            'tunnel_id' => $tunnel->tunnelId,
            'client_id' => $clientId,
        ]);

        return $client;
    }

    /**
     * Resolve a mounting user's per-user relay throttle in bits/sec (S42,
     * phlix-docs docs/old/updates.md #50), reading the `throttle_bps` value persisted by S41 via
     * {@see RelaySessionManager::getUserThrottleBps()}.
     *
     * Fail-OPEN and non-blocking-friendly: no `$userId` (or an empty one) mounts
     * the connection Unlimited (`0`), and any lookup failure is logged and also
     * treated as Unlimited — a transient DB error must never refuse or delay a
     * relay mount. An unconfigured user resolves to the migration-042 column
     * default (3 Mbps) inside the session manager, the intended product default.
     *
     * On-record posture (phlix-hub-tunnel-056, recorded by S-tunnel-36): under
     * a DB blip this fail-open silently removes the bandwidth ceiling until
     * the next mount re-reads it. Intentional as shipped — the throttle is an
     * abuse governor, not a billing meter, and a mount must not die because a
     * settings read did. The revived-`:8803` containment law in
     * `docs/websockets.md` (mount-revival section) legislates the Unlimited
     * fallback out of that plane's default path.
     *
     * DECISION (S-tunnel-36 / phlix-hub-tunnel-056): whether tightening ever
     * matters is an owner call batched into plan review; the direction of
     * record, if it does, is to fail toward the LAST-KNOWN bps rather than
     * Unlimited. Annotation only — behavior is unchanged by this row.
     *
     * @param string|null $userId   The authenticated owning-user UUID, or null.
     * @param string      $serverId Server UUID (for the failure log only).
     * @param string      $clientId Client UUID (for the failure log only).
     *
     * @return int Throttle in bits/sec; `0` = Unlimited.
     */
    private function resolveThrottleBps(?string $userId, string $serverId, string $clientId): int
    {
        if ($userId === null || $userId === '') {
            return 0;
        }

        try {
            return $this->sessionManager->getUserThrottleBps($userId);
        } catch (Throwable $e) {
            $this->logger->warning('Relay: throttle lookup failed, mounting client unthrottled', [
                'server_id' => $serverId,
                'client_id' => $clientId,
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * Close a tunnel by server ID.
     *
     * Marks the tunnel as closed, sends TYPE_DISCONNECTED to all clients,
     * closes the server connection, and removes the tunnel from the map.
     * A tunnel caught mid-handshake (pending, not yet promoted by
     * finalizeServerConnection()) is evicted and closed too, so a sever
     * cannot leave a ghost HELLO in flight.
     *
     * hub-tunnel-042: when an expected tunnel instance is supplied the close
     * is IDENTITY-GATED exactly like {@see removeTunnel()} gates eviction —
     * nothing is touched unless the routing entry still IS that exact tunnel.
     * A caller that decided from a snapshot (the idle reaper) passes the
     * instance it snapshotted, so a validated re-attach promoted into the
     * same server ID between snapshot and close keeps its fresh tunnel: the
     * stale verdict belongs to the OLD tunnel only. The pending map is not
     * touched on the identity-gated path either — a HELLO parked for this
     * server belongs to a newer connection the caller never saw.
     *
     * @param string               $serverId Server UUID.
     * @param string               $reason   Human-readable close reason.
     * @param TunnelInterface|null $expected When non-null, only close if the
     *                                       routing entry IS this exact tunnel
     *                                       (identity, not equality).
     *
     * @return void
     */
    #[\Override]
    public function closeTunnel(string $serverId, string $reason, ?TunnelInterface $expected = null): void
    {
        if ($expected === null) {
            $pending = $this->pendingTunnels[$serverId] ?? null;
            if ($pending !== null) {
                unset($this->pendingTunnels[$serverId]);
                $pending->close($reason);
            }
        }

        $tunnel = $this->tunnels[$serverId] ?? null;

        if ($tunnel === null) {
            return;
        }

        if ($expected !== null && $tunnel !== $expected) {
            $this->logger->info('Relay: close refused; tunnel identity changed since snapshot', [
                'server_id' => $serverId,
                'expected_tunnel_id' => $expected->getTunnelId(),
                'current_tunnel_id' => $tunnel->tunnelId,
                'reason' => $reason,
            ]);

            return;
        }

        $tunnel->close($reason);

        unset($this->tunnels[$serverId]);

        $this->logger->info('Relay: tunnel closed and removed', [
            'server_id' => $serverId,
            'tunnel_id' => $tunnel->tunnelId,
            'reason' => $reason,
        ]);
    }

    /**
     * Handle a deregister tunnel-sever event from the channel broker.
     *
     * Published by {@see \Phlix\Hub\Hub\DeregisterHandler} on the HTTP worker
     * side; consumed here inside the :8802 relay worker, where the live
     * tunnels actually live. Severs both the routing and pending entries for
     * the named server via {@see closeTunnel()}. Malformed payloads (missing
     * or non-string server_id) are logged and ignored — a bad broker frame
     * must never fault the relay worker.
     *
     * @param mixed $data Decoded event payload from the channel broker.
     *
     * @return void
     */
    public function handleTunnelCloseEvent(mixed $data): void
    {
        if (!is_array($data)) {
            $this->logger->warning('Relay: ignoring malformed tunnel-close event (not an array)');
            return;
        }

        $serverId = $data['server_id'] ?? null;
        if (!is_string($serverId) || $serverId === '') {
            $this->logger->warning('Relay: ignoring malformed tunnel-close event (missing server_id)');
            return;
        }

        /** @var mixed $reason */
        $reason = $data['reason'] ?? null;
        if (!is_string($reason) || $reason === '') {
            $reason = 'server_deregistered';
        }

        $this->closeTunnel($serverId, $reason);
    }

    /**
     * Promote a validated tunnel and displace any incumbent.
     *
     * Called by {@see RelayWorker::handleHello()} ONLY after the tunnel's
     * `onServerMessage()` transitioned it to ACTIVE — i.e. its HELLO enrollment
     * JWT validated. The parked (pending) tunnel is swapped into the routing map
     * and the incumbent (if any) is displaced. Displacement uses a bounded
     * reconnect-drain (H-R6): the incumbent keeps delivering in-flight responses
     * for {@see $reconnectDrainGraceSeconds} before its hard close, so a
     * legitimate reconnect (deploy/network blip) does not instantly kill
     * playback.
     *
     * Safe to call when there is no pending tunnel (fresh connection): the new
     * tunnel is already the map entry and there is nothing to displace.
     *
     * @param string $serverId Server UUID.
     *
     * @return void
     */
    #[\Override]
    public function finalizeServerConnection(string $serverId): void
    {
        $pending = $this->pendingTunnels[$serverId] ?? null;
        if ($pending === null) {
            // Fresh connection: the validated tunnel is already the routing
            // entry (placed by acceptServer) and there is nothing to displace.
            return;
        }
        unset($this->pendingTunnels[$serverId]);

        $incumbent = $this->tunnels[$serverId] ?? null;

        // Promote the now-VALIDATED tunnel into the routing map. From here new
        // clients and proxy requests route to it.
        $this->tunnels[$serverId] = $pending;

        if ($incumbent !== null && $incumbent !== $pending && $incumbent->status !== Tunnel::STATUS_CLOSED) {
            $graceSeconds = $this->effectiveDrainGraceSeconds();
            $this->logger->info('Relay: JWT validated, draining + displacing incumbent tunnel', [
                'server_id' => $serverId,
                'incumbent_tunnel_id' => $incumbent->tunnelId,
                'new_tunnel_id' => $pending->tunnelId,
                'grace_seconds' => $graceSeconds,
            ]);
            // S-tunnel-26 lifecycle note: RelaySessionManager::registerServer()
            // already marked the incumbent's relay_sessions row 'superseding'
            // (honestly open, closed_at NULL) at HELLO validation. This drain is
            // the other half: whenever it ends — here, on server disconnect, or
            // on crash — Tunnel::close() reaches closeSession() with the
            // technical reason, which stamps the honest closed_at and finalizes
            // the row's provenance to 'superseded' via the shared CASE in
            // RelaySessionManager. reapStaleSessions()/closeOrphanedSessions()
            // backstop a drain whose process died before any close landed.
            $incumbent->beginDrain($graceSeconds, 'server_replaced');
        }
    }

    /**
     * Discard a tunnel whose HELLO failed validation, leaving the incumbent live.
     *
     * Called by {@see RelayWorker::handleHello()} when `onServerMessage()` did
     * NOT bring the tunnel to ACTIVE (invalid/absent enrollment JWT, malformed
     * HELLO). The rejected tunnel is removed from wherever it was parked; a live
     * incumbent stays in the routing map, untouched and reachable — it is NEVER
     * displaced by an unvalidated HELLO. This is the core of the HB-2.2 fix.
     *
     * @param string $serverId Server UUID.
     * @param Tunnel $rejected The tunnel that failed HELLO validation.
     *
     * @return void
     */
    #[\Override]
    public function abortPendingConnection(string $serverId, Tunnel $rejected): void
    {
        if (($this->pendingTunnels[$serverId] ?? null) === $rejected) {
            unset($this->pendingTunnels[$serverId]);
        }

        // Fresh-connection case: the rejected tunnel was placed directly in the
        // routing map (no incumbent). Drop it so getTunnelForServer() does not
        // return a dead tunnel. A live incumbent in the map is left in place.
        if (($this->tunnels[$serverId] ?? null) === $rejected) {
            unset($this->tunnels[$serverId]);
        }

        // Tunnel::handleHelloFrame already closed it (close('unauthorized')).
        // close() is idempotent on CLOSED; this is a defensive no-op if so.
        if ($rejected->status !== Tunnel::STATUS_CLOSED) {
            $rejected->close('unauthorized');
        }

        $this->logger->info('Relay: HELLO rejected; incumbent (if any) left intact', [
            'server_id' => $serverId,
            'tunnel_id' => $rejected->tunnelId,
        ]);
    }

    /**
     * Get all active tunnels as a generator.
     *
     * Yields [serverId => Tunnel] for all tunnels in ACTIVE status.
     * Used by heartbeat timer and idle reaper to iterate without modifying
     * the underlying array during iteration.
     *
     * ⚠ This view is ACTIVE-ONLY by design, so it deliberately does NOT show
     * CLOSED/dying tunnels — which is why dead-entry eviction must NOT depend
     * on it (H-1). Eviction lives in {@see removeTunnel()} (close path, via
     * {@see \Phlix\Hub\Relay\RelayWorker::onClose()}) and
     * {@see pruneDeadTunnels()} (raw-map safety net).
     *
     * @return Generator<string, Tunnel>
     */
    #[\Override]
    public function allTunnels(): Generator
    {
        foreach ($this->tunnels as $serverId => $tunnel) {
            if ($tunnel->status === Tunnel::STATUS_ACTIVE) {
                yield $serverId => $tunnel;
            }
        }
    }

    /**
     * Get the count of active tunnels.
     *
     * @return int Number of active tunnels.
     */
    #[\Override]
    public function getActiveTunnelCount(): int
    {
        $count = 0;
        foreach ($this->tunnels as $tunnel) {
            if ($tunnel->status === Tunnel::STATUS_ACTIVE) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Check if an active tunnel exists for the given server ID.
     *
     * @param string $serverId Server UUID.
     *
     * @return bool True if an active tunnel exists.
     */
    #[\Override]
    public function hasTunnel(string $serverId): bool
    {
        return isset($this->tunnels[$serverId])
            && $this->tunnels[$serverId]->status === Tunnel::STATUS_ACTIVE;
    }

    /**
     * Remove a tunnel from the manager (called after cleanup).
     *
     * When a {@see Tunnel} instance is passed, removal is IDENTITY-GATED: the
     * entry is dropped only while the map still holds THAT tunnel. This is what
     * makes close-path eviction safe for reconnects — the old connection's
     * deferred `onClose` (which Workerman fires after the promoted tunnel is
     * already routing) can never evict the replacement that took its slot.
     *
     * The identity check covers BOTH maps: the routing map and the parked
     * pre-validation pending map, so a dead tunnel can never linger in either
     * (H-1: dead tunnels used to grow the resident relay worker forever —
     * {@see allTunnels()} yields ACTIVE-only, so the reaper could not see the
     * CLOSED ones). Eviction here is deliberately INDEPENDENT of status: a
     * tunnel being removed by identity is already being torn down.
     *
     * @param string      $serverId Server UUID.
     * @param Tunnel|null $tunnel   When non-null, only remove if the map entry
     *                              IS this exact tunnel (identity, not equality).
     *
     * @return void
     */
    #[\Override]
    public function removeTunnel(string $serverId, ?Tunnel $tunnel = null): void
    {
        $removedRouting = false;
        if (
            isset($this->tunnels[$serverId])
            && ($tunnel === null || $this->tunnels[$serverId] === $tunnel)
        ) {
            unset($this->tunnels[$serverId]);
            $removedRouting = true;
        }

        if ($tunnel !== null && ($this->pendingTunnels[$serverId] ?? null) === $tunnel) {
            unset($this->pendingTunnels[$serverId]);
            $this->logger->debug('Relay: pending tunnel evicted on close', [
                'server_id' => $serverId,
                'tunnel_id' => $tunnel->tunnelId,
            ]);
        }

        if ($removedRouting) {
            $this->logger->debug('Relay: tunnel evicted from routing map', [
                'server_id' => $serverId,
                'tunnel_id' => $tunnel?->tunnelId,
            ]);
        }
    }

    /**
     * Sweep status-independent garbage from both tunnel maps (defence-in-depth
     * for H-1).
     *
     * The close path ({@see RelayWorker::onClose()} → {@see removeTunnel()}) is
     * the primary eviction; this periodic pass is the safety net that catches
     * any CLOSED tunnel left in the routing or pending map by a path that never
     * reached the WS close callback. Unlike {@see allTunnels()} (ACTIVE-only,
     * by design, for the heartbeat/reaper scan), this sweep reads the raw maps
     * so dead entries — which are exactly what the ACTIVE filter hides — become
     * visible and removable.
     *
     * @return int Number of CLOSED tunnels dropped from either map.
     */
    #[\Override]
    public function pruneDeadTunnels(): int
    {
        $pruned = 0;

        foreach ($this->tunnels as $serverId => $tunnel) {
            if ($tunnel->status === Tunnel::STATUS_CLOSED) {
                unset($this->tunnels[$serverId]);
                $pruned++;
            }
        }

        foreach ($this->pendingTunnels as $serverId => $tunnel) {
            if ($tunnel->status === Tunnel::STATUS_CLOSED) {
                unset($this->pendingTunnels[$serverId]);
                $pruned++;
            }
        }

        if ($pruned > 0) {
            $this->logger->info('Relay: pruned dead tunnels missed by the close path', [
                'pruned_count' => $pruned,
            ]);
        }

        return $pruned;
    }
}
