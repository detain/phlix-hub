<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Hub\ClientRelayTokenService;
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
     * @param ClientRelayTokenService|null $tokens Credential-sever leg for the
     *                                     DELETE (hub-tunnel-008, S-tunnel-008):
     *                                     the scope whose relay tokens die with
     *                                     the server. Null is the test/unwired
     *                                     posture and skips the leg; the
     *                                     container always passes the bound
     *                                     instance, which
     *                                     ServerManageTokenSeverWiringTest pins
     *                                     at the DEFINITION because PHP-DI skips
     *                                     a defaulted parameter.
     */
    public function __construct(
        private readonly ServerInfoHandler $serverInfo,
        private readonly Connection $db,
        private readonly ?ClientRelayTokenService $tokens = null,
    ) {
    }

    /**
     * `DELETE /api/v1/me/servers/{id}` — remove a claimed server.
     *
     * Returns 204 No Content on success. Returns 404 when the server
     * does not exist OR is not owned by the authenticated user — the two
     * answers are byte-identical by law (S-hub-edge-22, finding
     * phlix-hub-edge-025): a distinguishable 403 for foreign-owned ids
     * made every /me surface an existence oracle over server UUIDs. The
     * precedent is ServerProxyController's owner check (M-HUB-27), which
     * has always folded both answers into one frame. The
     * `server.not_owned` code stays registered in the contracts
     * vocabulary; it is simply no longer emitted here.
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
        if ($server === null || $server->userId !== $userId) {
            return (new Response())->error(404, 'server.not_found', 'Not Found');
        }

        // phlix-hub-tunnel-008 (S-tunnel-008): sever the credentials before the
        // anchor they name, so a completed delete can never sit on top of a
        // token that still validates. The ownership gate above already resolved
        // `server.userId === $userId`, so the scope is known without a second
        // read. This is not a best-effort leg: a revocation that cannot run
        // aborts the delete (the row survives, the member retries) rather than
        // succeeding and leaving the credential live. Migration 079 (FK ...
        // ON DELETE CASCADE on server_id) and the server join in
        // ClientRelayTokenService::validate() are the other two depths of the
        // same rule.
        $this->tokens?->revokeForUserServer($userId, $serverId);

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
     * fields (version, public_key_jwk, hostname_candidates_json, status) are
     * owned by the claim/heartbeat protocol and must never be reachable
     * through a rename. (hub-tunnel-049 / S-tunnel-032: the vestigial JWKS
     * blob column this list used to carry is gone — migration 072 drops it,
     * and this statement never wrote it.) The name law mirrors the claim flow
     * byte-for-byte
     * (ClaimRequestHandler): non-empty, at most 255 bytes; violations get
     * the registered 400 invalid_payload envelope with a constant message
     * (no operator-detail echo, no new wire vocabulary).
     *
     * Returns 200 with the server payload (ServerInfoDto::toPayload()) on
     * success. 401 unauthenticated / 404 unknown-or-not-owned (one
     * byte-identical frame, S-hub-edge-22), all identical to the DELETE
     * surface.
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

        // S-hub-edge-22: unknown and foreign-owned fold into one
        // byte-identical 404 (see deleteServer); no 403 existence oracle.
        $server = $this->serverInfo->getServerInfo($serverId);
        if ($server === null || $server->userId !== $userId) {
            return (new Response())->error(404, 'server.not_found', 'Not Found');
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
