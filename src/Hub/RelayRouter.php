<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

/**
 * Routes inbound requests to the correct relay session based on subdomain.
 *
 * When a client requests `https://{subdomain}.phlix.media/*`, the hub
 * uses the Host header to look up the server and dispatch to its relay
 * session.
 *
 * ⚠ HALF-WIRED PLANE: FINISH-OR-REMOVE — DECISION OWED
 * (phlix-hub-tunnel-055, recorded by S-tunnel-36). The sentence above is
 * the intended shape, NOT the shipped one: this class is the dead half of
 * the wildcard-subdomain plane. The allocation half
 * ({@see \Phlix\Hub\Http\Controllers\SubdomainController},
 * POST/DELETE `/api/v1/servers/{id}/subdomain`) is LIVE and wired, but NO
 * request path calls {@see self::routeBySubdomain()} — nothing binds
 * `https://{subdomain}.phlix.media` hosts to relay sessions, TLS
 * provisioning is unimplemented (ACME), and the mount plane a routed
 * session would feed is itself declared-unavailable (M2 banner in
 * `docs/websockets.md`). Benign today. The risk is a future wiring that
 * activates this isolation plane WITHOUT the missing pieces (certs + Host
 * routing + origin-split headers) — the plane is the natural home for
 * proxy-origin isolation and must not be turned on half-finished.
 *
 * DECISION (S-tunnel-36 / phlix-hub-tunnel-055): finish (certs + Host
 * routing + origin-split headers) or remove the dead allocate path — an
 * owner-level choice batched into plan review. Do not leave the plane
 * half-live. Annotation only; behavior here is unchanged by that row.
 *
 * @package Phlix\Hub\Hub
 */
final class RelayRouter
{
    /**
     * @param DnsAliasManager    $dnsAliasManager DNS alias manager for subdomain resolution.
     * @param RelaySessionManager $sessionManager  Relay session manager for active connections.
     */
    public function __construct(
        private readonly DnsAliasManager $dnsAliasManager,
        private readonly RelaySessionManager $sessionManager,
    ) {
    }

    /**
     * Route an inbound request by Host header to a relay session.
     *
     * Extracts the subdomain from the Host header and resolves it to a
     * server ID, then checks for an active relay session.
     *
     * @param string $host Host header value (e.g. "abc12345.phlix.media").
     *
     * @return string|null Server ID with active relay session, or null if not found.
     *
     */
    public function routeBySubdomain(string $host): ?string
    {
        $subdomain = $this->extractSubdomain($host);
        if ($subdomain === null) {
            return null;
        }

        $serverId = $this->dnsAliasManager->resolve($subdomain);
        if ($serverId === null) {
            return null;
        }

        $session = $this->sessionManager->getActiveSession($serverId);
        if ($session === null) {
            return null;
        }

        return $serverId;
    }

    /**
     * Extract the subdomain label from a Host header value.
     *
     * @param string $host Host header value.
     *
     * @return string|null Subdomain label or null if not a subdomain of phlix.media.
     *
     */
    public function extractSubdomain(string $host): ?string
    {
        $host = strtolower(trim($host));

        $parts = explode('.', $host);

        if (count($parts) < 3) {
            return null;
        }

        $subdomain = array_shift($parts);
        $domain = implode('.', $parts);

        if ($domain !== DnsAliasManager::DOMAIN) {
            return null;
        }

        if ($subdomain === '' || strlen($subdomain) < 4 || strlen($subdomain) > 63) {
            return null;
        }

        if (!preg_match('/^[a-z0-9]+$/', $subdomain)) {
            return null;
        }

        return $subdomain;
    }

    /**
     * Get the relay session for a server.
     *
     * @param string $serverId Server UUID.
     *
     * @return array<string, mixed>|null Active relay session or null.
     *
     */
    public function getRelaySession(string $serverId): ?array
    {
        return $this->sessionManager->getActiveSession($serverId);
    }
}
