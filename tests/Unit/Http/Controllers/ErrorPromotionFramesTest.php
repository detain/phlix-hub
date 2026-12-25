<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use InvalidArgumentException;
use Phlix\Hub\Hub\ClaimRequestHandler;
use Phlix\Hub\Hub\DeregisterHandler;
use Phlix\Hub\Hub\DnsAliasManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\RenewHandler;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Hub\TlsCertificateManager;
use Phlix\Hub\Http\Controllers\ClientMountController;
use Phlix\Hub\Http\Controllers\RelayController;
use Phlix\Hub\Http\Controllers\ServerClaimController;
use Phlix\Hub\Http\Controllers\ServerController;
use Phlix\Hub\Http\Controllers\SubdomainController;
use Phlix\Hub\Http\Middleware\EnrollmentJwtMiddleware;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function base64_encode;
use function json_decode;
use function json_encode;
use function strtr;
use function time;

use const JSON_UNESCAPED_SLASHES;
use const JSON_THROW_ON_ERROR;

/**
 * Frame-contract pins for the W3 emit-wave: every promoted error frame must
 * carry the registered dotted code in `code`, keep its legacy SCREAMING
 * literal byte-identical in the `error` TEXT field, and preserve its status
 * and human message. These are exact WHOLE-FRAME assertions (decoded assoc
 * array + key order), not `assertStringContainsString` — the existing tests
 * keep their substring assertions, this file is the shape proof.
 *
 * Also pins every `EnrollmentJwtMiddleware` throw arm's flip frame (the
 * substring-only middleware test keeps its checks; this is the shape proof),
 * the shared helper contract: `Response::errorBody()` output must remain
 * byte-compatible with the deleted relay-private `errorBody()`, and — the
 * wave-2 addendum below — every promoted 401/400/426 gate frame in
 * {@see SubdomainController}, {@see RelayController}, {@see ClientMountController}
 * and the {@see ServerClaimController} bare-'Bad Request' trio.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class ErrorPromotionFramesTest extends TestCase
{
    /**
     * Shared wave-2 gate frames (SubdomainController and RelayController speak
     * the identical enrollment-gate vocabulary; each is pinned whole-frame by
     * both controller tests — one source of truth per frame shape here).
     */
    private const FRAME_MISSING = [
        'error' => 'MISSING_SERVER_ID',
        'code' => 'missing_server_id',
        'message' => 'Server ID is required.',
    ];

    private const FRAME_HEADER = [
        'error' => 'UNAUTHORIZED',
        'code' => 'auth.required',
        'message' => 'Missing or invalid Authorization header.',
    ];

    private const FRAME_FORMAT = [
        'error' => 'UNAUTHORIZED',
        'code' => 'auth.required',
        'message' => 'Invalid token format.',
    ];

    private const FRAME_EXPIRED = [
        'error' => 'UNAUTHORIZED',
        'code' => 'auth.enrollment_expired',
        'message' => 'Invalid or expired enrollment token.',
    ];

    private const FRAME_MISMATCH = [
        'error' => 'UNAUTHORIZED',
        'code' => 'auth.server_mismatch',
        'message' => 'Server ID mismatch.',
    ];

    // ------------------------------------------------------------------
    // ServerClaimController — claim family + hub.* + server.key_invalid
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0:int,1:string,2:string,3:string}>
     */
    public static function claimMapErrorProvider(): array
    {
        return [
            'code not found'   => [404, 'claim.code_not_found', 'CLAIM_CODE_NOT_FOUND', 'Claim code not found.'],
            'code expired'     => [410, 'claim.code_expired', 'CLAIM_CODE_EXPIRED', 'Claim code has expired.'],
            'already claimed'  => [
                409, 'claim.code_already_claimed', 'CLAIM_CODE_ALREADY_CLAIMED',
                'Claim code has already been used.',
            ],
            'protocol'         => [
                400, 'hub.protocol_unsupported', 'HUB_PROTOCOL_UNSUPPORTED',
                'Accept-Phlix-Protocol: v1 required.',
            ],
            'key invalid'      => [
                400, 'server.key_invalid', 'SERVER_KEY_INVALID',
                'Server key is malformed or not Ed25519.',
            ],
            'default 500'      => [500, 'hub.internal_error', 'HUB_INTERNAL_ERROR', 'An unexpected error occurred.'],
        ];
    }

    #[DataProvider('claimMapErrorProvider')]
    public function testClaimErrorFrameCarriesDottedCodeAndLegacyText(
        int $status,
        string $code,
        string $legacy,
        string $message,
    ): void {
        $handler = $this->createMock(ClaimRequestHandler::class);
        $throw = $legacy === 'HUB_INTERNAL_ERROR' ? 'anything-else' : $legacy;
        $handler->method('handleClaimCode')
            ->willThrowException(new InvalidArgumentException($throw));
        $controller = new ServerClaimController($handler);

        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/server-claims/claim';
        $request->userId = 'user-1';
        $request->body = ['claim_code' => 'XXXX'];

        $response = $controller->claim($request);

        self::assertSame($status, $response->statusCode);
        self::assertSame(
            ['error' => $legacy, 'code' => $code, 'message' => $message],
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
            'promoted claim frame drifted from the contracted shape',
        );
    }

    public function testClaimUnauthenticatedFrameFlipsLegacyLiteralToTextChannel(): void
    {
        $controller = new ServerClaimController($this->createMock(ClaimRequestHandler::class));

        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/server-claims/claim';

        $response = $controller->claim($request);

        self::assertSame(401, $response->statusCode);
        // The legacy literal MOVED from `code` to `error` text; `code` is the
        // dotted forward form. Whole-frame proof, not substring.
        self::assertSame(
            [
                'error' => 'UNAUTHENTICATED',
                'code' => 'auth.unauthenticated',
                'message' => 'Authentication is required to claim a server',
            ],
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    // ------------------------------------------------------------------
    // ServerController — server.not_found inline + mapError arms
    // ------------------------------------------------------------------

    public function testServerInfoNotFoundFrameCarriesRegisteredTwinCode(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn(null);
        $controller = new ServerController(
            $this->createMock(HeartbeatHandler::class),
            $serverInfo,
            $this->createMock(DeregisterHandler::class),
            $this->createMock(RenewHandler::class),
        );

        $request = new Request();
        $request->method = 'GET';
        $request->path = '/api/v1/servers/srv-1';
        $request->serverId = 'srv-1';

        $response = $controller->info($request, ['id' => 'srv-1']);

        self::assertSame(404, $response->statusCode);
        self::assertSame(
            ['error' => 'SERVER_NOT_FOUND', 'code' => 'server.not_found', 'message' => 'Server not found.'],
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, array{0:int,1:string,2:string,3:string}>
     */
    public static function serverMapErrorProvider(): array
    {
        return [
            'enrollment expired' => [
                401, 'auth.enrollment_expired', 'ENROLLMENT_TOKEN_EXPIRED',
                'Enrollment token has expired.',
            ],
            // S-tunnel-023 (hub-tunnel-039): the handlers now reach this arm
            // for a non-expiry refusal. The frame is byte-identical to
            // EnrollmentJwtMiddleware::invalidToken() — no new wire vocabulary.
            'enrollment invalid' => [
                401, 'auth.invalid_token', 'ENROLLMENT_TOKEN_INVALID',
                'The enrollment token is invalid or expired',
            ],
            'server not found'   => [404, 'server.not_found', 'SERVER_NOT_FOUND', 'Server not found.'],
            'default 500'        => [500, 'hub.internal_error', 'HUB_INTERNAL_ERROR', 'An unexpected error occurred.'],
        ];
    }

    #[DataProvider('serverMapErrorProvider')]
    public function testServerErrorFrameCarriesDottedCodeAndLegacyText(
        int $status,
        string $code,
        string $legacy,
        string $message,
    ): void {
        $deregister = $this->createMock(DeregisterHandler::class);
        $throw = $legacy === 'HUB_INTERNAL_ERROR' ? 'anything-else' : $legacy;
        $deregister->method('handle')
            ->willThrowException(new InvalidArgumentException($throw));
        $controller = new ServerController(
            $this->createMock(HeartbeatHandler::class),
            $this->createMock(ServerInfoHandler::class),
            $deregister,
            $this->createMock(RenewHandler::class),
        );

        $request = new Request();
        $request->method = 'DELETE';
        $request->path = '/api/v1/servers/srv-1';
        $request->serverId = 'srv-1';
        $request->bearerToken = 'jwt';

        $response = $controller->disconnect($request, ['id' => 'srv-1']);

        self::assertSame($status, $response->statusCode);
        self::assertSame(
            ['error' => $legacy, 'code' => $code, 'message' => $message],
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testServerMismatchFramesCarryAuthServerMismatchCode(): void
    {
        $controller = $this->makeServerController();

        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/servers/srv-1/heartbeat';
        $request->headers['ACCEPT-PHLIX-PROTOCOL'] = 'v1';
        $request->serverId = 'srv-2';
        $request->body = [];

        $response = $controller->heartbeat($request, ['id' => 'srv-1']);

        self::assertSame(403, $response->statusCode);
        self::assertSame(
            ['error' => 'AUTHORIZATION_FAILED', 'code' => 'auth.server_mismatch', 'message' => 'Server ID mismatch.'],
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * S-hub-edge-06 (edge-008 + edge-023): both heartbeat 400 arms must carry
     * the registered `invalid_payload` code beside {error, message}; the
     * parse-failure arm now speaks a CONSTANT message (the DTO's exception
     * prose is operator-side only — the frame below is what a client sees),
     * while the size-cap arm keeps the hub-authored violation prose (it names
     * the offending leg and is a deliberate client-facing message).
     */
    public function testHeartbeatBadRequestArmsCarryInvalidPayloadCode(): void
    {
        // Parse arm: body that cannot become a HeartbeatDto.
        $parseController = $this->makeServerController();
        $parseRequest = new Request();
        $parseRequest->method = 'POST';
        $parseRequest->path = '/api/v1/servers/srv-1/heartbeat';
        $parseRequest->headers['ACCEPT-PHLIX-PROTOCOL'] = 'v1';
        $parseRequest->serverId = 'srv-1';
        $parseRequest->bearerToken = 'enrollment-jwt';
        $parseRequest->body = [];

        $parseResponse = $parseController->heartbeat($parseRequest, ['id' => 'srv-1']);

        self::assertSame(400, $parseResponse->statusCode);
        self::assertSame(
            ['error' => 'Bad Request', 'code' => 'invalid_payload', 'message' => 'Heartbeat payload is invalid.'],
            json_decode((string) $parseResponse->body, true, 512, JSON_THROW_ON_ERROR),
        );

        // Size-cap arm: parses cleanly, trips libraryListViolation (501 > 500).
        $libraries = [];
        for ($i = 0; $i <= HeartbeatHandler::MAX_LIBRARY_COUNT; $i++) {
            $libraries[] = ['library_id' => 'lib-' . $i, 'library_name' => 'Lib ' . $i];
        }
        $capController = $this->makeServerController();
        $capRequest = new Request();
        $capRequest->method = 'POST';
        $capRequest->path = '/api/v1/servers/srv-1/heartbeat';
        $capRequest->headers['ACCEPT-PHLIX-PROTOCOL'] = 'v1';
        $capRequest->serverId = 'srv-1';
        $capRequest->bearerToken = 'enrollment-jwt';
        $capRequest->body = [
            'serverId' => 'srv-1',
            'version' => '1.0.0',
            'timestamp' => time(),
            'uptimeSeconds' => 100,
            'activeSessions' => 0,
            'activeTranscodes' => 0,
            'libraries' => $libraries,
        ];

        $capResponse = $capController->heartbeat($capRequest, ['id' => 'srv-1']);

        self::assertSame(400, $capResponse->statusCode);
        $capFrame = json_decode((string) $capResponse->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($capFrame);

        self::assertSame(['error', 'code', 'message'], array_keys($capFrame));
        self::assertSame('Bad Request', $capFrame['error']);
        self::assertSame('invalid_payload', $capFrame['code']);
        self::assertIsString($capFrame['message']);
        self::assertStringContainsString('500 entries', $capFrame['message']);
    }

    /**
     * hub-tunnel-036 (S-tunnel-021): the third heartbeat 400 arm — the scalar
     * length caps the claim path enforces but the heartbeat lacked, so an
     * over-long version used to reach MySQL and answer 1406 → 500 per beat.
     * Now refused at the boundary with the SAME registered invalid_payload
     * frame; the violation prose (which names the leg and its limit) is
     * client-facing per the size-cap-arm precedent. A 33-char version parses
     * cleanly in the shared DTO (it requires only a non-empty string), so the
     * frame below can only come from the new guard.
     */
    public function testHeartbeatOverLongVersionCarriesInvalidPayloadCode(): void
    {
        $controller = $this->makeServerController();
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/servers/srv-1/heartbeat';
        $request->headers['ACCEPT-PHLIX-PROTOCOL'] = 'v1';
        $request->serverId = 'srv-1';
        $request->bearerToken = 'enrollment-jwt';
        $request->body = [
            'serverId' => 'srv-1',
            'version' => str_repeat('v', HeartbeatHandler::MAX_VERSION_CHARS + 1),
            'timestamp' => time(),
            'uptimeSeconds' => 100,
            'activeSessions' => 0,
            'activeTranscodes' => 0,
        ];

        $response = $controller->heartbeat($request, ['id' => 'srv-1']);

        self::assertSame(400, $response->statusCode);
        $frame = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($frame);
        self::assertSame(['error', 'code', 'message'], array_keys($frame));
        self::assertSame('Bad Request', $frame['error']);
        self::assertSame('invalid_payload', $frame['code']);
        self::assertIsString($frame['message']);
        self::assertStringContainsString('32 characters', $frame['message']);
    }

    private function makeServerController(): ServerController
    {
        return new ServerController(
            $this->createMock(HeartbeatHandler::class),
            $this->createMock(ServerInfoHandler::class),
            $this->createMock(DeregisterHandler::class),
            $this->createMock(RenewHandler::class),
        );
    }

    // ------------------------------------------------------------------
    // EnrollmentJwtMiddleware — enrollment flip, every throw arm
    // ------------------------------------------------------------------

    public function testEnrollmentMiddlewareMissingTokenFrameIsWholeFramePinned(): void
    {
        $service = $this->createMock(EnrollmentJwtService::class);
        $service->expects(self::never())->method('validateEnrollmentJwt');
        $middleware = new EnrollmentJwtMiddleware($service);

        $request = new Request();

        $this->assertEnrollmentInvalidFrame($middleware($request));
    }

    public function testEnrollmentMiddlewareUnparseableKidFrameIsWholeFramePinned(): void
    {
        $service = $this->createMock(EnrollmentJwtService::class);
        $service->expects(self::never())->method('validateEnrollmentJwt');
        $middleware = new EnrollmentJwtMiddleware($service);

        $request = new Request();
        $request->bearerToken = 'not-a-valid-jwt';

        $this->assertEnrollmentInvalidFrame($middleware($request));
    }

    public function testEnrollmentMiddlewareFailedValidationFrameIsWholeFramePinned(): void
    {
        $service = $this->createMock(EnrollmentJwtService::class);
        $service->method('validateEnrollmentJwt')->willReturn(null);
        $service->method('classifyEnrollmentJwt')->willReturn('bad_signature');
        $middleware = new EnrollmentJwtMiddleware($service);

        $request = new Request();
        $request->bearerToken = $this->tokenWithKid('enrollment-pin-kid');

        $this->assertEnrollmentInvalidFrame($middleware($request));
    }

    public function testEnrollmentMiddlewareExpiredFrameIsWholeFramePinned(): void
    {
        $service = $this->createMock(EnrollmentJwtService::class);
        $service->method('validateEnrollmentJwt')->willReturn(null);
        $service->method('classifyEnrollmentJwt')->willReturn('expired');
        $middleware = new EnrollmentJwtMiddleware($service);

        $request = new Request();
        $request->bearerToken = $this->tokenWithKid('enrollment-pin-kid');

        $this->assertEnrollmentFlipFrame($middleware($request));
    }

    /**
     * Whole-frame pin for the true-expiry arm: only a token that actually
     * aged out keeps the historical EXPIRED frame (byte-identical to the
     * W3 emit-wave pin).
     */
    private function assertEnrollmentFlipFrame(?Response $response): void
    {
        self::assertNotNull($response);
        self::assertSame(401, $response->statusCode);
        self::assertSame(
            ['error' => 'ENROLLMENT_TOKEN_EXPIRED', 'code' => 'auth.enrollment_expired'],
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
            'enrollment flip frame drifted from the contracted shape',
        );
        self::assertSame(
            '{"error":"ENROLLMENT_TOKEN_EXPIRED","code":"auth.enrollment_expired"}',
            $response->body,
            'enrollment flip body drifted from compact JSON_UNESCAPED_SLASHES serialization (M-HUB-09)',
        );
    }

    /**
     * Whole-frame pin for the non-expiry rejection arms (missing token,
     * unparseable kid, unknown kid, bad signature, malformed): the audit
     * fix labels them truthfully as invalid, not expired.
     */
    private function assertEnrollmentInvalidFrame(?Response $response): void
    {
        self::assertNotNull($response);
        self::assertSame(401, $response->statusCode);
        self::assertSame(
            [
                'error' => 'ENROLLMENT_TOKEN_INVALID',
                'code' => 'auth.invalid_token',
                'message' => 'The enrollment token is invalid or expired',
            ],
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
            'enrollment invalid frame drifted from the contracted shape',
        );
        self::assertSame(
            '{"error":"ENROLLMENT_TOKEN_INVALID","code":"auth.invalid_token",'
            . '"message":"The enrollment token is invalid or expired"}',
            $response->body,
            'enrollment invalid body drifted from compact JSON_UNESCAPED_SLASHES serialization (M-HUB-09)',
        );
    }

    /**
     * JWT-shaped string whose header segment carries a `kid`, enough for
     * `Phlix\Hub\Jwt\JwtHeader::kid()` to return non-null so the middleware
     * reaches its validation arm. Signature/payload bytes are never parsed.
     */
    private function tokenWithKid(string $kid): string
    {
        $header = json_encode(['alg' => 'EdDSA', 'kid' => $kid], JSON_THROW_ON_ERROR);

        return strtr(base64_encode($header), '+/', '-_') . '.c2ln.cGF5bG9hZA';
    }

    // ------------------------------------------------------------------
    // Response — shared helper contract
    // ------------------------------------------------------------------

    public function testErrorBodyStaysByteCompatibleWithTheDeletedRelayHelper(): void
    {
        self::assertSame(
            '{"error":"No live relay tunnel for this server.","code":"server.no_tunnel"}',
            Response::errorBody('server.no_tunnel', 'No live relay tunnel for this server.'),
        );
    }

    public function testErrorBodyFallsBackWhenEncodingFails(): void
    {
        // Lone surrogate bytes make json_encode throw under JSON_THROW_ON_ERROR.
        self::assertSame('{"error":"relay error"}', Response::errorBody('x.invalid', "\xB1\x31\x32\x34"));
    }

    public function testErrorHelperEmitsErrorThenCodeThenExtraInOrder(): void
    {
        $response = (new Response())->error(418, 'auth.required', 'Unauthorized', ['message' => 'm']);

        self::assertSame(418, $response->statusCode);
        $decoded = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(['error', 'code', 'message'], array_keys($decoded));
        self::assertSame(
            ['error' => 'Unauthorized', 'code' => 'auth.required', 'message' => 'm'],
            $decoded,
        );
        self::assertSame(json_encode($decoded, JSON_UNESCAPED_SLASHES), $response->body);
    }

    // ------------------------------------------------------------------
    // Wave-2 gates — SubdomainController / RelayController / ClientMountController
    // ------------------------------------------------------------------

    public function testSubdomainGateFramesAreWholeFramePinned(): void
    {
        // S-hub-edge-06 (edge-023): the invalid-argument catch no longer
        // threads the JWT-parser prose into the wire — the frame carries the
        // constant message and the exception text goes to the operator log.
        $catch = [
            'error' => 'UNAUTHORIZED',
            'code' => 'auth.required',
            'message' => 'Invalid or expired enrollment token.',
        ];

        $bare = $this->makeSubdomainController($this->createMock(EnrollmentJwtService::class));
        foreach (['allocate', 'revoke'] as $action) {
            self::assertGateFrame(
                400,
                self::FRAME_MISSING,
                $bare->$action(new Request(), ['id' => '']),
                "SubdomainController::$action MISSING_SERVER_ID",
            );
        }
        foreach (['allocate', 'revoke'] as $action) {
            self::assertGateFrame(
                401,
                self::FRAME_HEADER,
                $bare->$action(new Request(), ['id' => 'srv-1']),
                "SubdomainController::$action header gate",
            );
        }

        $formatController = $this->makeSubdomainController($this->createMock(EnrollmentJwtService::class));
        $throwingService = $this->createMock(EnrollmentJwtService::class);
        $throwingService->method('validateEnrollmentJwt')
            ->willThrowException(new InvalidArgumentException('sub pin boom'));
        $expiredService = $this->createMock(EnrollmentJwtService::class);
        $expiredService->method('validateEnrollmentJwt')->willReturn(null);
        $mismatchService = $this->createMock(EnrollmentJwtService::class);
        $mismatchService->method('validateEnrollmentJwt')->willReturn(['server_id' => 'srv-other']);

        $authed = $this->bearer($this->tokenWithKid('gate-pin-kid'));
        $arms = [
            'token format' => [$formatController, $this->bearer('not-a-valid-jwt'), self::FRAME_FORMAT],
            'expired' => [$this->makeSubdomainController($expiredService), $authed, self::FRAME_EXPIRED],
            'mismatch' => [$this->makeSubdomainController($mismatchService), $authed, self::FRAME_MISMATCH],
            'invalid-argument catch' => [$this->makeSubdomainController($throwingService), $authed, $catch],
        ];
        foreach ($arms as $label => [$controller, $request, $frame]) {
            foreach (['allocate', 'revoke'] as $action) {
                self::assertGateFrame(
                    401,
                    $frame,
                    $controller->$action($request, ['id' => 'srv-1']),
                    "SubdomainController::$action — $label",
                );
            }
        }
    }

    /**
     * The sanctioned reuse target (contracts #80): the subdomain-allocation 404
     * rode the SCREAMING `SERVER_NOT_FOUND` as error TEXT only — the residual
     * named in the #321 CHANGELOG. This frame pin proves the promotion: dotted
     * `server.not_found` on the `code` channel, legacy text byte-identical in
     * `error`. S-hub-edge-06 (edge-023): the `message` is now the hub constant
     * 'Server not found.' — the exception's per-server prose ('Server {id} not
     * found') is threaded to the operator log instead of the wire.
     */
    public function testSubdomainNotFoundFrameCarriesRegisteredTwinCode(): void
    {
        $passingService = $this->createMock(EnrollmentJwtService::class);
        $passingService->method('validateEnrollmentJwt')->willReturn(['server_id' => 'srv-1']);
        $missingServer = $this->createMock(DnsAliasManager::class);
        $missingServer->method('allocateSubdomain')
            ->willThrowException(new InvalidArgumentException('Server srv-1 not found'));

        $controller = $this->makeSubdomainController($passingService, $missingServer);

        $response = $controller->allocate(
            $this->bearer($this->tokenWithKid('notfound-pin-kid')),
            ['id' => 'srv-1'],
        );

        self::assertGateFrame(
            404,
            [
                'error' => 'SERVER_NOT_FOUND',
                'code' => 'server.not_found',
                'message' => 'Server not found.',
            ],
            $response,
            'SubdomainController::allocate SERVER_NOT_FOUND',
        );
    }

    public function testRelayGateFramesAreWholeFramePinned(): void
    {
        $expiredService = $this->createMock(EnrollmentJwtService::class);
        $expiredService->method('validateEnrollmentJwt')->willReturn(null);
        $mismatchService = $this->createMock(EnrollmentJwtService::class);
        $mismatchService->method('validateEnrollmentJwt')->willReturn(['server_id' => 'srv-other']);
        $throwingService = $this->createMock(EnrollmentJwtService::class);
        $throwingService->method('validateEnrollmentJwt')
            ->willThrowException(new InvalidArgumentException('relay pin boom'));
        $passingService = $this->createMock(EnrollmentJwtService::class);
        $passingService->method('validateEnrollmentJwt')->willReturn(['server_id' => 'srv-1']);

        $catch = [
            'error' => 'UNAUTHORIZED',
            'code' => 'auth.required',
            // S-hub-edge-06 (edge-023): constant wire message — the parser
            // prose ('relay pin boom') stays in the operator log.
            'message' => 'Invalid or expired enrollment token.',
        ];

        $gate = new RelayController($this->createMock(EnrollmentJwtService::class));
        self::assertGateFrame(
            400,
            self::FRAME_MISSING,
            $gate->handle(new Request(), ['id' => '']),
            'RelayController MISSING_SERVER_ID',
        );
        self::assertGateFrame(
            401,
            self::FRAME_HEADER,
            $gate->handle(new Request(), ['id' => 'srv-1']),
            'RelayController header gate',
        );
        self::assertGateFrame(
            401,
            self::FRAME_FORMAT,
            $gate->handle($this->bearer('not-a-valid-jwt'), ['id' => 'srv-1']),
            'RelayController token format',
        );
        $authed = $this->bearer($this->tokenWithKid('gate-pin-kid'));
        self::assertGateFrame(
            401,
            self::FRAME_EXPIRED,
            (new RelayController($expiredService))->handle($authed, ['id' => 'srv-1']),
            'RelayController expired enrollment token',
        );
        self::assertGateFrame(
            401,
            self::FRAME_MISMATCH,
            (new RelayController($mismatchService))->handle($authed, ['id' => 'srv-1']),
            'RelayController server mismatch',
        );
        self::assertGateFrame(
            401,
            $catch,
            (new RelayController($throwingService))->handle($authed, ['id' => 'srv-1']),
            'RelayController invalid-argument catch',
        );

        // 426 steer: authenticated, but no WebSocket upgrade. Wave-2 promotion
        // attaches the registry twin of the ClientMount 426's client_ws_endpoint.
        // SH-081 era: the message steers through the scheme-honest seam (plain
        // bind in this process ⇒ ws://) and the frame gained the machine-readable
        // ws_endpoint leg — prose is no longer the only carrier of the address.
        self::assertGateFrame(
            426,
            [
                'error' => 'UPGRADE_REQUIRED',
                'code' => 'relay.ws_http_endpoint',
                'message' => 'This endpoint requires a WebSocket upgrade. Connect to ws://your-hub-host:8802.',
                'upgrade' => 'websocket',
                'ws_endpoint' => 'ws://your-hub-host:8802',
            ],
            (new RelayController($passingService))->handle($authed, ['id' => 'srv-1']),
            'RelayController 426 UPGRADE_REQUIRED',
        );
    }

    public function testClientMountMissingServerIdFrameIsWholeFramePinned(): void
    {
        $controller = new ClientMountController();

        self::assertGateFrame(
            400,
            ['error' => 'MISSING_SERVER_ID', 'code' => 'missing_server_id', 'message' => 'Server ID is required.'],
            $controller->handle(new Request(), ['server_id' => '']),
            'ClientMountController MISSING_SERVER_ID',
        );
    }

    public function testServerClaimBadRequestTrioFramesAreWholeFramePinned(): void
    {
        $controller = new ServerClaimController($this->createMock(ClaimRequestHandler::class));

        // newClaim: body present-but-malformed (ClaimRequest::fromPayload shape
        // rejection) → invalid_payload.
        $protocolRequest = new Request();
        $protocolRequest->method = 'POST';
        $protocolRequest->path = '/api/v1/server-claims/new';
        $protocolRequest->headers['ACCEPT-PHLIX-PROTOCOL'] = 'v1';
        $protocolRequest->body = [];

        self::assertGateFrame(
            400,
            [
                'error' => 'Bad Request',
                'code' => 'invalid_payload',
                'message' => 'ClaimRequest "serverName" is required.',
            ],
            $controller->newClaim($protocolRequest),
            'ServerClaimController newClaim payload-shape',
        );

        self::assertGateFrame(
            400,
            ['error' => 'Bad Request', 'code' => 'invalid_request', 'message' => 'Claim ID is required'],
            $controller->status(new Request(), ['claimId' => '']),
            'ServerClaimController status claim-id gate',
        );

        $claimRequest = new Request();
        $claimRequest->method = 'POST';
        $claimRequest->path = '/api/v1/server-claims/claim';
        $claimRequest->userId = 'user-1';
        $claimRequest->body = [];

        self::assertGateFrame(
            400,
            ['error' => 'Bad Request', 'code' => 'invalid_request', 'message' => 'Claim code is required'],
            $controller->claim($claimRequest),
            'ServerClaimController claim_code gate',
        );
    }

    // ------------------------------------------------------------------
    // Wave-2 helpers
    // ------------------------------------------------------------------

    /**
     * Exact WHOLE-FRAME gate assertion: status, exact decoded key set AND
     * order, and byte-exact serialized body. Legacy literal stays in `error`
     * TEXT; the registered dotted code rides `code`.
     *
     * @param array<string, string> $expected
     */
    private static function assertGateFrame(int $status, array $expected, Response $response, string $site): void
    {
        self::assertSame($status, $response->statusCode, $site . ': status drifted');
        self::assertSame(
            $expected,
            json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR),
            $site . ': frame drifted from the contracted shape',
        );
        self::assertSame(
            json_encode($expected, JSON_UNESCAPED_SLASHES),
            $response->body,
            $site . ': serialization drifted',
        );
    }

    private function makeSubdomainController(
        EnrollmentJwtService $jwtService,
        ?DnsAliasManager $dnsAliasManager = null,
    ): SubdomainController {
        return new SubdomainController(
            $dnsAliasManager ?? $this->createMock(DnsAliasManager::class),
            $this->createMock(TlsCertificateManager::class),
            $jwtService,
        );
    }

    private function bearer(string $token): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->headers['AUTHORIZATION'] = 'Bearer ' . $token;

        return $request;
    }
}
