<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Hub\DeregisterHandler;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\RenewHandler;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Http\Middleware\HubProtocolMiddleware;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Shared\Hub\HeartbeatDto;

/**
 * Handles server lifecycle endpoints.
 *
 * POST   /api/v1/servers/{id}/heartbeat  — server health ping (enrollment JWT)
 * POST   /api/v1/servers/{id}/renew       — refresh enrollment JWT (enrollment JWT)
 * GET    /api/v1/servers/{id}/info         — hub operator info (enrollment JWT)
 * DELETE /api/v1/servers/{id}             — server deregisters (enrollment JWT)
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class ServerController
{
    /**
     * @param HeartbeatHandler  $heartbeatHandler Heartbeat processing.
     * @param ServerInfoHandler $serverInfoHandler Server info retrieval.
     * @param DeregisterHandler $deregisterHandler Server deregistration.
     * @param RenewHandler      $renewHandler     Enrollment JWT renewal.
     */
    public function __construct(
        private readonly HeartbeatHandler $heartbeatHandler,
        private readonly ServerInfoHandler $serverInfoHandler,
        private readonly DeregisterHandler $deregisterHandler,
        private readonly RenewHandler $renewHandler,
    ) {
    }

    /**
     * `POST /api/v1/servers/{id}/heartbeat` — server health ping.
     *
     * Requires enrollment JWT; $request->serverId is set by EnrollmentJwtMiddleware.
     */
    /**
     * @param array<string, string> $params Route parameters.
     */
    public function heartbeat(Request $request, array $params): Response
    {
        $protocolHeader = $request->getHeader(HubProtocolMiddleware::HEADER_NAME);
        if ($protocolHeader !== HubProtocolMiddleware::REQUIRED_VERSION) {
            return (new Response())->error(
                400,
                'hub.protocol_unsupported',
                'HUB_PROTOCOL_UNSUPPORTED',
                ['message' => 'Accept-Phlix-Protocol: v1 required.'],
            );
        }

        $serverIdFromPath = $params['id'] ?? '';
        $serverIdFromToken = $request->serverId ?? '';

        if ($serverIdFromPath !== $serverIdFromToken) {
            return (new Response())->error(
                403,
                'auth.server_mismatch',
                'AUTHORIZATION_FAILED',
                ['message' => 'Server ID mismatch.'],
            );
        }

        try {
            $heartbeat = HeartbeatDto::fromPayload($request->body, true);
        } catch (\InvalidArgumentException $e) {
            // S-hub-edge-06 (edge-023): the DTO's exception prose is operator
            // detail — logged, never echoed. The wire frame carries the
            // registered `invalid_payload` code and a constant message.
            LoggerFactory::get(LogChannels::HTTP)->warning(
                'Heartbeat payload rejected: ' . $e->getMessage(),
                ['server_id' => $serverIdFromPath],
            );
            return (new Response())->status(400)->json([
                'error' => 'Bad Request',
                'code' => 'invalid_payload',
                'message' => 'Heartbeat payload is invalid.',
            ]);
        }

        // M-HUB-15: the shared DTO guarantees types, not sizes. The hub owns
        // the size caps (they mirror server_libraries' column widths — see
        // HeartbeatHandler::libraryListViolation). Oversized lists are rejected
        // here with the SAME 400 envelope the parse-failure arm above uses: the
        // frame carries the registered `invalid_payload` code (no new wire
        // vocabulary — S-hub-edge-06), nothing oversized ever reaches the write
        // leg, and no rate-limit bucket or DB write is spent on a doomed beat.
        $libraryViolation = HeartbeatHandler::libraryListViolation($heartbeat->libraries);
        if ($libraryViolation !== null) {
            return (new Response())->status(400)->json([
                'error' => 'Bad Request',
                'code' => 'invalid_payload',
                'message' => $libraryViolation,
            ]);
        }

        // hub-tunnel-036 (S-tunnel-021): the scalar length caps the claim path
        // enforces (version 32, hostname candidate 253) were missing here, so
        // an over-long field reached MySQL and answered 1406 → 500 per beat.
        // Refuse the beat at this boundary with the SAME registered 400
        // invalid_payload frame — no new wire vocabulary, no DB write and no
        // rate-limit bucket spent on a doomed beat.
        $fieldViolation = HeartbeatHandler::heartbeatFieldViolation(
            $heartbeat->version,
            $heartbeat->hostnameCandidates,
        );
        if ($fieldViolation !== null) {
            return (new Response())->status(400)->json([
                'error' => 'Bad Request',
                'code' => 'invalid_payload',
                'message' => $fieldViolation,
            ]);
        }

        $token = $request->bearerToken ?? '';

        try {
            $this->heartbeatHandler->handle($serverIdFromPath, $token, $heartbeat);
            return (new Response())->json(['status' => 'ok']);
        } catch (RateLimitException $e) {
            // Precede the InvalidArgumentException mapping so a limiter trip
            // maps to 429 + Retry-After rather than being folded into a
            // generic error by mapError(). WS surfaces do NOT reach here.
            return Response::rateLimited($e->retryAfterSeconds());
        } catch (\InvalidArgumentException $e) {
            return $this->mapError($e->getMessage());
        }
    }

    /**
     * `POST /api/v1/servers/{id}/renew` — refresh the enrollment JWT.
     *
     * The server presents its CURRENT (still-valid) enrollment JWT and receives
     * a freshly minted JWT with a full 7-day TTL.
     *
     * Requires enrollment JWT; $request->serverId is set by EnrollmentJwtMiddleware.
     */
    /**
     * @param array<string, string> $params Route parameters.
     */
    public function renew(Request $request, array $params): Response
    {
        $protocolHeader = $request->getHeader(HubProtocolMiddleware::HEADER_NAME);
        if ($protocolHeader !== HubProtocolMiddleware::REQUIRED_VERSION) {
            return (new Response())->error(
                400,
                'hub.protocol_unsupported',
                'HUB_PROTOCOL_UNSUPPORTED',
                ['message' => 'Accept-Phlix-Protocol: v1 required.'],
            );
        }

        $serverIdFromPath = $params['id'] ?? '';
        $serverIdFromToken = $request->serverId ?? '';

        if ($serverIdFromPath !== $serverIdFromToken) {
            return (new Response())->error(
                403,
                'auth.server_mismatch',
                'AUTHORIZATION_FAILED',
                ['message' => 'Server ID mismatch.'],
            );
        }

        $token = $request->bearerToken ?? '';

        try {
            $newToken = $this->renewHandler->handle($serverIdFromPath, $token);
            return (new Response())->json([
                'enrollment_jwt' => $newToken,
                'expires_in' => 604800,
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->mapError($e->getMessage());
        }
    }

    /**
     * `GET /api/v1/servers/{id}/info` — hub operator info about a server.
     *
     * Requires enrollment JWT.
     */
    /**
     * @param array<string, string> $params Route parameters.
     */
    public function info(Request $request, array $params): Response
    {
        $serverId = $params['id'] ?? '';
        $serverIdFromToken = $request->serverId ?? '';

        if ($serverId !== $serverIdFromToken) {
            return (new Response())->error(
                403,
                'auth.server_mismatch',
                'AUTHORIZATION_FAILED',
                ['message' => 'Server ID mismatch.'],
            );
        }

        $info = $this->serverInfoHandler->getServerInfo($serverId);
        if ($info === null) {
            return (new Response())->error(
                404,
                'server.not_found',
                'SERVER_NOT_FOUND',
                ['message' => 'Server not found.'],
            );
        }

        return (new Response())->json($info->toPayload());
    }

    /**
     * `DELETE /api/v1/servers/{id}` — server deregisters.
     *
     * Requires enrollment JWT.
     */
    /**
     * @param array<string, string> $params Route parameters.
     */
    public function disconnect(Request $request, array $params): Response
    {
        $serverIdFromPath = $params['id'] ?? '';
        $serverIdFromToken = $request->serverId ?? '';

        if ($serverIdFromPath !== $serverIdFromToken) {
            return (new Response())->error(
                403,
                'auth.server_mismatch',
                'AUTHORIZATION_FAILED',
                ['message' => 'Server ID mismatch.'],
            );
        }

        $token = $request->bearerToken ?? '';

        try {
            $this->deregisterHandler->handle($serverIdFromPath, $token);
            return (new Response())->status(204);
        } catch (\InvalidArgumentException $e) {
            return $this->mapError($e->getMessage());
        }
    }

    /**
     * Map an error code string to an HTTP status + body.
     */
    private function mapError(string $code): Response
    {
        // W3 emit-wave: registered dotted `code` + legacy SCREAMING literal
        // preserved byte-identical in the `error` TEXT field.
        return match ($code) {
            'ENROLLMENT_TOKEN_EXPIRED' => (new Response())->error(
                401,
                'auth.enrollment_expired',
                'ENROLLMENT_TOKEN_EXPIRED',
                ['message' => 'Enrollment token has expired.'],
            ),
            // S-tunnel-023 (hub-tunnel-039): the handlers now throw this twin
            // for a non-expiry refusal (bad signature / unknown kid /
            // malformed). The frame is byte-identical to
            // EnrollmentJwtMiddleware::invalidToken() — same registered codes,
            // no new wire vocabulary.
            'ENROLLMENT_TOKEN_INVALID' => (new Response())->error(
                401,
                'auth.invalid_token',
                'ENROLLMENT_TOKEN_INVALID',
                ['message' => 'The enrollment token is invalid or expired'],
            ),
            'SERVER_NOT_FOUND' => (new Response())->error(
                404,
                'server.not_found',
                'SERVER_NOT_FOUND',
                ['message' => 'Server not found.'],
            ),
            default => ControllerErrorFrames::internalError(),
        };
    }
}
