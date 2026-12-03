<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Workerman\MySQL\Connection;

/**
 * Manage a specific server owned by the authenticated user.
 *
 * `DELETE /api/v1/me/servers/{id}` — remove a claimed server.
 * `PATCH /api/v1/me/servers/{id}` — rename a claimed server.
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class ServerManageController
{
    /**
     * Upper bound on a server display name, in bytes. The claim flow enforces
     * the identical law (ClaimRequestHandler::validateClaimRequest); rename
     * must not be looser or the two paths drift.
     */
    private const int MAX_SERVER_NAME_BYTES = 255;

    /**
     * @param ServerInfoHandler $serverInfo Used to fetch server info and verify ownership.
     * @param Connection        $db         Used to delete or rename the server row.
     */
    public function __construct(
        private readonly ServerInfoHandler $serverInfo,
        private readonly Connection $db,
    ) {
    }

    /**
     * `DELETE /api/v1/me/servers/{id}` — remove a claimed server.
     *
     * Returns 204 No Content on success. Returns 403 when the server
     * is not owned by the authenticated user. Returns 404 when the
     * server does not exist.
     *
     * @param array<string, string> $params Route parameters including `id`.
     */
    public function deleteServer(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }

        $serverId = $params['id'] ?? '';

        $server = $this->serverInfo->getServerInfo($serverId);
        if ($server === null) {
            return (new Response())->error(404, 'server.not_found', 'Not Found');
        }

        if ($server->userId !== $userId) {
            return (new Response())->error(403, 'server.not_owned', 'Forbidden');
        }

        $this->db->query(
            'DELETE FROM servers WHERE id = :id AND user_id = :user_id',
            ['id' => $serverId, 'user_id' => $userId],
        );

        return (new Response())->status(204);
    }

    /**
     * `PATCH /api/v1/me/servers/{id}` — rename a claimed server.
     *
     * Updates the display name (servers.server_name) ONLY: the claim-flow
     * fields (version, jwks_json, hostname_candidates_json, status) are
     * owned by the claim/heartbeat protocol and must never be reachable
     * through a rename. The name law mirrors the claim flow byte-for-byte
     * (ClaimRequestHandler): non-empty, at most 255 bytes; violations get
     * the registered 400 invalid_payload envelope with a constant message
     * (no operator-detail echo, no new wire vocabulary).
     *
     * Returns 200 with the server payload (ServerInfoDto::toPayload()) on
     * success. 401 unauthenticated / 404 unknown id / 403 not owned, all
     * identical to the DELETE surface.
     *
     * @param array<string, string> $params Route parameters including `id`.
     */
    public function renameServer(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }

        $serverId = $params['id'] ?? '';

        $server = $this->serverInfo->getServerInfo($serverId);
        if ($server === null) {
            return (new Response())->error(404, 'server.not_found', 'Not Found');
        }

        if ($server->userId !== $userId) {
            return (new Response())->error(403, 'server.not_owned', 'Forbidden');
        }

        $serverName = ControllerRequests::stringField($request, 'serverName');
        if ($serverName === '' || strlen($serverName) > self::MAX_SERVER_NAME_BYTES) {
            // Canonical envelope builder (HttpEnvelopeAdoptionTest sweep law):
            // error(400, code, message) + extra assembles the byte-identical
            // {'error','code','message'} frame the heartbeat 400 arms carry.
            return (new Response())->error(
                400,
                'invalid_payload',
                'Bad Request',
                ['message' => 'serverName must be a non-empty string of at most 255 bytes.'],
            );
        }

        $this->db->query(
            'UPDATE servers SET server_name = :server_name WHERE id = :id AND user_id = :user_id',
            ['server_name' => $serverName, 'id' => $serverId, 'user_id' => $userId],
        );

        $fresh = $this->serverInfo->getServerInfo($serverId);

        return (new Response())->json($fresh !== null ? $fresh->toPayload() : $server->toPayload());
    }
}
