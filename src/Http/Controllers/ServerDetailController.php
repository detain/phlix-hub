<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Hub\TlsCertificateManager;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;

/**
 * Server detail API controller.
 *
 * `GET /api/v1/me/servers/{id}` — returns server info, active relay session,
 * and recent heartbeat history for the authenticated user.
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class ServerDetailController
{
    /**
     * @param ServerInfoHandler   $serverInfo   Fetches server info and validates ownership.
     * @param RelaySessionManager $relayManager Fetches the active relay session.
     * @param HeartbeatHandler    $heartbeat    Fetches heartbeat history.
     * @param TlsCertificateManager $tlsManager Manages TLS certificate status.
     */
    public function __construct(
        private readonly ServerInfoHandler $serverInfo,
        private readonly RelaySessionManager $relayManager,
        private readonly HeartbeatHandler $heartbeat,
        private readonly TlsCertificateManager $tlsManager,
    ) {
    }

    /**
     * `GET /api/v1/me/servers/{id}` — return detailed server info.
     *
     * @param array<string, string> $params Route parameters including `id`.
     *
      * Response shape (M-HUB-19 law — every timestamp is unix seconds as a
      * JSON int, never a zone-implied MySQL DATETIME string):
      * {
      *   "server": { "id", "server_name", "version", "status", "last_seen_at" (unix int),
      *              "hostname_candidates": [], "relay_active", "subdomain", "fqdn" },
      *   "relay_session": { "id", "worker_node", "opened_at" (unix int|null), "bytes_in",
      *                      "bytes_out", "last_frame_at" (unix int|null) } | null,
      *   "heartbeat_history": [{ "id", "version", "uptime_seconds", "active_sessions",
      *                          "active_transcodes", "received_at" (unix int|null) }],
      *   "tls_status": { "provisioned", "cert_path", "key_path", "needs_renewal",
      *                   "expiry_days_remaining" } | null
      * }
     *
     * Status codes:
     * - 200: success
     * - 401: not authenticated
     * - 404: server not found — OR not owned by the caller. S-hub-edge-22
     *   (finding phlix-hub-edge-025) folds both answers into one
     *   byte-identical frame so the detail surface is not an existence
     *   oracle over server UUIDs (ServerProxyController's M-HUB-27 law).
     *
     * The tls_status legs (S-tunnel-015): needsRenewal() and
     * getExpiryDaysRemaining() parse the certificate in-process behind an
     * mtime-keyed memo, so the two expiry reads of one request cost at
     * most a single x509 parse — no subprocess is spawned on this path.
     */
    public function getServerDetail(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }

        $serverId = $params['id'] ?? '';

        $server = $this->serverInfo->getServerInfo($serverId);
        if ($server === null || $server->userId !== $userId) {
            return (new Response())->error(404, 'server.not_found', 'Not Found');
        }

        $relaySession = $this->relayManager->getActiveSession($serverId);
        $heartbeatHistory = $this->heartbeat->getHeartbeatHistory($serverId, 20);

        $subdomain = $server->subdomain;
        $envPublicDomain = getenv('HUB_PUBLIC_DOMAIN');
        $publicDomain = ($envPublicDomain !== false && $envPublicDomain !== '')
            ? $envPublicDomain
            : 'phlix.media';
        $fqdn = $subdomain !== null ? $subdomain . '.' . $publicDomain : null;

        $tlsStatus = null;
        if ($subdomain !== null) {
            $tlsStatus = [
                'provisioned' => $this->tlsManager->isProvisioned($subdomain),
                'cert_path' => $this->tlsManager->getCertificatePath($subdomain),
                'key_path' => $this->tlsManager->getPrivateKeyPath($subdomain),
                'needs_renewal' => $this->tlsManager->needsRenewal($subdomain),
                'expiry_days_remaining' => $this->tlsManager->getExpiryDaysRemaining($subdomain),
            ];
        }

        return (new Response())->json([
            'server' => [
                'id'                   => $server->serverId,
                'server_name'           => $server->serverName,
                'version'              => $server->version,
                'status'               => $server->status,
                'last_seen_at'         => $server->lastSeenAt,
                'hostname_candidates'  => $server->hostnameCandidates,
                'relay_active'         => $server->relayActive,
                'subdomain'            => $subdomain,
                'fqdn'                 => $fqdn,
            ],
            'relay_session' => $relaySession !== null ? [
                'id'          => $relaySession['id'],
                'worker_node' => $relaySession['worker_node'],
                'opened_at'  => self::unixSeconds($relaySession['opened_at'] ?? null),
                'bytes_in'   => $relaySession['bytes_in'],
                'bytes_out'  => $relaySession['bytes_out'],
                'last_frame_at' => self::unixSeconds($relaySession['last_frame_at'] ?? null),
            ] : null,
            'heartbeat_history' => $heartbeatHistory,
            'tls_status' => $tlsStatus,
        ]);
    }

    /**
     * M-HUB-19 wire-boundary narrowing (mirrors ServerInfoHandler::rowToDto):
     * a numeric value — unix seconds as emitted by MySQL's UNIX_TIMESTAMP()
     * or stored in an INT UNSIGNED column — ships as a JSON int; anything
     * non-numeric (a leaked zone-implied DATETIME string, an absent value)
     * ships as null, never as the string and never as a fake 0.
     */
    private static function unixSeconds(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
