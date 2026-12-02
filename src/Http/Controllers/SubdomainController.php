<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Hub\DnsAliasManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\TlsCertificateManager;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Jwt\JwtHeader;

/**
 * Handles subdomain allocation and revocation for enrolled servers.
 *
 * POST   /api/v1/servers/{id}/subdomain  — allocate or retrieve subdomain
 * DELETE /api/v1/servers/{id}/subdomain  — revoke subdomain
 *
 * ## Error wire codes (registry dual placement)
 *
 * Every frame below emits through {@see Response::error()}: the registered
 * dotted `code` (@phlix/contracts v0.5.1 — `missing_server_id`, `auth.required`,
 * `auth.enrollment_expired`, `auth.server_mismatch`, `server.not_found`) on the
 * code channel, with the legacy SCREAMING literal (`MISSING_SERVER_ID`,
 * `UNAUTHORIZED`, `SERVER_NOT_FOUND`) parked byte-identical in the `error` TEXT
 * field for clients that still string-match it — the same shape the enrollment
 * flip took in the #318 emit-wave
 * ({@see ServerClaimController::claim()}). The literals are written inline at
 * each site, never threaded through a helper, so the
 * {@see \Phlix\Hub\Tests\Unit\Contracts\ErrorCodesContractTest} wire-law scan can
 * see them. The 404 `SERVER_NOT_FOUND` allocation frame now carries its
 * sanctioned registered twin `server.not_found` on the `code` channel
 * (contracts reuse-target sanction, hub-side promotion of the named residual);
 * registry coverage for this controller is complete.
 *
 * ## Half-wired plane: finish-or-remove — decision owed
 *
 * phlix-hub-tunnel-055 (recorded by S-tunnel-36). The routes above are LIVE:
 * allocation and revocation work, enrollment-JWT auth, server-bound tokens,
 * and the DNS alias lands. What does NOT exist is the consuming half: no
 * request path routes `https://{subdomain}.phlix.media` hosts to a relay
 * session (zero production callers of
 * {@see \Phlix\Hub\Hub\RelayRouter::routeBySubdomain()}), automated ACME
 * provisioning is unimplemented (allocate returns empty cert paths
 * honestly), and the mount plane a routed session would feed is
 * declared-unavailable (M2 banner in `docs/websockets.md`). Benign today;
 * the hazard is a future wiring that activates the isolation plane without
 * the missing pieces landing together.
 *
 * DECISION (S-tunnel-36 / phlix-hub-tunnel-055): finish (certs + Host
 * routing + origin-split headers) or remove the dead allocate path — an
 * owner-level choice batched into plan review. Do not leave the plane
 * half-live. Annotation only; behavior here is unchanged by that row.
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class SubdomainController
{
    /**
     * @param DnsAliasManager      $dnsAliasManager DNS alias manager.
     * @param TlsCertificateManager $certManager     TLS certificate manager.
     * @param EnrollmentJwtService $jwtService      JWT validation service.
     */
    public function __construct(
        private readonly DnsAliasManager $dnsAliasManager,
        private readonly TlsCertificateManager $certManager,
        private readonly EnrollmentJwtService $jwtService,
    ) {
    }

    /**
     * POST /api/v1/servers/{id}/subdomain — allocate or retrieve a subdomain.
     *
     * If the server already has a subdomain, returns the existing one.
     * Otherwise, allocates a new subdomain and provisions a TLS certificate.
     *
     * @param Request          $request Workerman HTTP request.
     * @param array<string, string> $params Route params containing 'id' (server UUID).
     *
     * @return Response
     *
     */
    public function allocate(Request $request, array $params): Response
    {
        $serverIdFromPath = $params['id'] ?? '';

        if ($serverIdFromPath === '') {
            return (new Response())->error(400, 'missing_server_id', 'MISSING_SERVER_ID', [
                'message' => 'Server ID is required.',
            ]);
        }

        // Read through getHeader(): $request->headers is case-NORMALISED at the
        // Workerman boundary (Workerman lowercases, collectHeadersFromWorkerman()
        // then uppercases), so indexing the raw bag with a literal key is a
        // silent miss — and with `?? ''` it degrades to "no token" rather than
        // erroring, which made this gate reject unconditionally in production
        // while its unit tests, which hand-set the mixed-case key, stayed green.
        // getHeader() uppercases the query name and indexes that bag directly,
        // so it is correct whatever case the caller types. See
        // tests/Unit/Http/RawHeaderIndexGateTest.php.
        $authHeader = $request->getHeader('Authorization') ?? '';
        if (!str_starts_with($authHeader, 'Bearer ')) {
            return (new Response())->error(401, 'auth.required', 'UNAUTHORIZED', [
                'message' => 'Missing or invalid Authorization header.',
            ]);
        }

        $enrollmentJwt = substr($authHeader, 7);

        try {
            $kid = JwtHeader::kid($enrollmentJwt);
            if ($kid === null) {
                return (new Response())->error(401, 'auth.required', 'UNAUTHORIZED', [
                    'message' => 'Invalid token format.',
                ]);
            }

            $payload = $this->jwtService->validateEnrollmentJwt($enrollmentJwt, $kid);
            if ($payload === null) {
                return (new Response())->error(401, 'auth.enrollment_expired', 'UNAUTHORIZED', [
                    'message' => 'Invalid or expired enrollment token.',
                ]);
            }

            if (($payload['server_id'] ?? '') !== $serverIdFromPath) {
                return (new Response())->error(401, 'auth.server_mismatch', 'UNAUTHORIZED', [
                    'message' => 'Server ID mismatch.',
                ]);
            }
        } catch (\InvalidArgumentException $e) {
            // S-hub-edge-06 (edge-023): JWT-parser prose is operator detail —
            // logged, never echoed; the wire message is constant.
            LoggerFactory::get(LogChannels::HTTP)->warning(
                'Subdomain allocate: enrollment JWT rejected: ' . $e->getMessage(),
                ['server_id' => $serverIdFromPath],
            );
            return (new Response())->error(401, 'auth.required', 'UNAUTHORIZED', [
                'message' => 'Invalid or expired enrollment token.',
            ]);
        }

        try {
            $subdomain = $this->dnsAliasManager->allocateSubdomain($serverIdFromPath);
        } catch (\InvalidArgumentException $e) {
            LoggerFactory::get(LogChannels::HTTP)->warning(
                'Subdomain allocate: server lookup failed: ' . $e->getMessage(),
                ['server_id' => $serverIdFromPath],
            );
            return (new Response())->error(404, 'server.not_found', 'SERVER_NOT_FOUND', [
                'message' => 'Server not found.',
            ]);
        }

        $fqdn = $this->dnsAliasManager->getFqdn($subdomain);
        $certPath = $this->certManager->getCertificatePath($subdomain);
        $keyPath = $this->certManager->getPrivateKeyPath($subdomain);

        // tls_cert_path / tls_key_path are populated iff an operator
        // has installed cert material at the conventional location
        // (see phlix-docs/docs/hub-admin/tls.md). Automated ACME provisioning is
        // not implemented in this build, so a fresh subdomain returns
        // empty strings for these two fields — clients should treat
        // that as "DNS is wired up, TLS is pending operator action".
        return (new Response())->json([
            'subdomain' => $subdomain,
            'fqdn' => $fqdn,
            'tls_cert_path' => $certPath ?? '',
            'tls_key_path' => $keyPath ?? '',
        ]);
    }

    /**
     * POST /api/v1/servers/{id}/subdomain/refresh-cert — explicit
     * cert refresh.
     *
     * In this build ACME is not implemented, so this method exists
     * to give callers a documented 501 response with the
     * `tls.acme_not_implemented` code rather than a generic 500. It
     * is wired only via direct service-layer calls today; no public
     * route maps to it yet.
     *
     * @param Request               $request Workerman HTTP request.
     * @param array<string, string> $params  Route params containing 'id'.
     *
     * @return Response
     *
     */
    public function refreshCertificate(Request $request, array $params): Response
    {
        unset($request);
        $serverIdFromPath = $params['id'] ?? '';

        if ($serverIdFromPath === '') {
            return (new Response())->error(400, 'missing_server_id', 'MISSING_SERVER_ID', [
                'message' => 'Server ID is required.',
            ]);
        }

        try {
            $this->dnsAliasManager->refreshCertificate($serverIdFromPath);
        } catch (\RuntimeException $e) {
            // S-hub-edge-06 (edge-023): the only RuntimeException this leg can
            // raise is TlsCertificateManager::NOT_IMPLEMENTED_MESSAGE — the
            // constant below carries its first sentence (the frame's `docs`
            // key covers the out-of-band pointer); the full text is logged.
            LoggerFactory::get(LogChannels::HTTP)->warning(
                'Subdomain refresh-cert refused: ' . $e->getMessage(),
                ['server_id' => $serverIdFromPath],
            );
            return (new Response())
                ->header('Link', '<https://detain.github.io/phlix-docs/hub-admin/tls>; rel="help"')
                ->error(501, 'tls.acme_not_implemented', 'NOT_IMPLEMENTED', [
                    'message' => 'ACME certificate provisioning is not implemented in this build.',
                    'docs' => 'https://detain.github.io/phlix-docs/hub-admin/tls',
                ]);
        }

        return (new Response())->status(204);
    }

    /**
     * DELETE /api/v1/servers/{id}/subdomain — revoke the server's subdomain.
     *
     * @param Request          $request Workerman HTTP request.
     * @param array<string, string> $params Route params containing 'id' (server UUID).
     *
     * @return Response
     *
     */
    public function revoke(Request $request, array $params): Response
    {
        $serverIdFromPath = $params['id'] ?? '';

        if ($serverIdFromPath === '') {
            return (new Response())->error(400, 'missing_server_id', 'MISSING_SERVER_ID', [
                'message' => 'Server ID is required.',
            ]);
        }

        // Read through getHeader() — see the identical note in allocate(); the
        // raw bag only ever holds the uppercased 'AUTHORIZATION' key, so the
        // literal read here rejected every real revocation request.
        $authHeader = $request->getHeader('Authorization') ?? '';
        if (!str_starts_with($authHeader, 'Bearer ')) {
            return (new Response())->error(401, 'auth.required', 'UNAUTHORIZED', [
                'message' => 'Missing or invalid Authorization header.',
            ]);
        }

        $enrollmentJwt = substr($authHeader, 7);

        try {
            $kid = JwtHeader::kid($enrollmentJwt);
            if ($kid === null) {
                return (new Response())->error(401, 'auth.required', 'UNAUTHORIZED', [
                    'message' => 'Invalid token format.',
                ]);
            }

            $payload = $this->jwtService->validateEnrollmentJwt($enrollmentJwt, $kid);
            if ($payload === null) {
                return (new Response())->error(401, 'auth.enrollment_expired', 'UNAUTHORIZED', [
                    'message' => 'Invalid or expired enrollment token.',
                ]);
            }

            if (($payload['server_id'] ?? '') !== $serverIdFromPath) {
                return (new Response())->error(401, 'auth.server_mismatch', 'UNAUTHORIZED', [
                    'message' => 'Server ID mismatch.',
                ]);
            }
        } catch (\InvalidArgumentException $e) {
            // S-hub-edge-06 (edge-023): JWT-parser prose is operator detail —
            // logged, never echoed; the wire message is constant.
            LoggerFactory::get(LogChannels::HTTP)->warning(
                'Subdomain revoke: enrollment JWT rejected: ' . $e->getMessage(),
                ['server_id' => $serverIdFromPath],
            );
            return (new Response())->error(401, 'auth.required', 'UNAUTHORIZED', [
                'message' => 'Invalid or expired enrollment token.',
            ]);
        }

        $this->dnsAliasManager->revokeSubdomain($serverIdFromPath);

        return (new Response())->status(204);
    }
}
