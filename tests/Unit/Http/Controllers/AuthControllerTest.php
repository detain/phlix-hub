<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\SignupsDisabledException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Http\Controllers\AuthController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Tests\Support\RecordingRateLimiter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see AuthController}.
 *
 * The legacy form-driven SSR routes (`POST /signup|/login|/logout`) have been
 * retired with the Smarty UI. CP-011 re-introduced the session-cookie surface
 * (read in refresh/logout, dual-emitted for browser-class clients): this
 * suite keeps the BEARER/NO-SIGNAL wire law — no Origin/Sec-Fetch headers
 * here, so every arm lands bearer-class and no leg ever carries a queued
 * cookie except the unconditional logout jar-clear. The browser-class
 * dual-emit and cookie-fallback positive law lives in
 * {@see CookieDualEmitTest} / {@see CookiePolicyWiringGuardTest}.
 *
 * Every failure path is asserted against its registered contract code
 * (`auth.invalid_credentials`, `auth.missing_credentials`,
 * `auth.signups_disabled`, `auth.invalid_token`, `validation_failed`,
 * `rate_limited`) plus the legacy top-level `message` key the SPA still reads.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class AuthControllerTest extends TestCase
{
    private const SECRET = 'this-secret-is-at-least-32-bytes-long!';

    /** The shaped success payload every token arm must echo, key order fixed. */
    private const TOKEN_RESULT = [
        'access_token' => 'AT-1',
        'refresh_token' => 'RT-1',
        'token_type' => 'Bearer',
        'expires_in' => 3600,
        'user' => ['id' => 'u-4'],
        'claims' => ['sub' => 'u-4'],
    ];

    /** A fresh hub JSON frame: content type first, no-store seed second. */
    private const TOKEN_HEADERS = [
        'Content-Type' => 'application/json',
        'Cache-Control' => 'no-store',
    ];

    /** Whole-body golden for the six-key token assembly (F-17 fold proof). */
    private const TOKEN_BODY =
        '{"access_token":"AT-1","refresh_token":"RT-1","token_type":"Bearer",' .
        '"expires_in":3600,"user":{"id":"u-4"},"claims":{"sub":"u-4"}}';

    private function controller(AuthManager $auth): AuthController
    {
        return new AuthController($auth);
    }

    private function authMgr(): AuthManager&MockObject
    {
        return $this->createMock(AuthManager::class);
    }

    /**
     * Build a REAL {@see AuthManager} whose {@see UserRepository} always fails
     * the lookup (so every login records a failed attempt) backed by the given
     * REAL {@see RateLimiter}. Driving the login limiter to an actual trip —
     * rather than mocking the exception — is the HB-4.6g/h coverage the plan
     * asked for.
     */
    private function trippableAuthManager(RateLimiter $rl): AuthManager
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        return new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            $rl,
        );
    }

    public function testLoginJsonRateLimitedReturns429WithRetryAfter(): void
    {
        $rl = new RateLimiter(windowSeconds: 900, maxAttempts: 2, cap: 1000);
        $controller = $this->controller($this->trippableAuthManager($rl));

        $makeRequest = static function (): Request {
            $request = new Request();
            $request->method = 'POST';
            $request->path = '/api/v1/auth/login';
            $request->remoteIp = '203.0.113.9';
            $request->body = ['username' => 'nobody', 'password' => 'wrong'];
            return $request;
        };

        // Two bad-credential attempts (each mapped to a 401 JSON, no throw out).
        self::assertSame(401, $controller($makeRequest())->statusCode);
        self::assertSame(401, $controller($makeRequest())->statusCode);

        $response = $controller($makeRequest());

        self::assertSame(429, $response->statusCode);
        self::assertArrayHasKey('Retry-After', $response->headers);
        self::assertGreaterThan(0, (int) $response->headers['Retry-After']);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('rate_limited', $decoded['code']);
        self::assertSame('Too Many Requests', $decoded['error']);
        // HUB-m13 [review hub__enduser]: the 429 is not exempt from this
        // class's house law — every code pairs with a human `message`, and
        // the sentence's seconds agree with the Retry-After header (the one
        // value the client is actually told, so the pair must not drift).
        // The agreement is now expressed through the same formatter the
        // controller composes with (plural-aware, zero-window arm included).
        self::assertSame(
            RateLimitException::retryAfterMessage((int) $response->headers['Retry-After']),
            $decoded['message'],
        );
    }

    /**
     * A recording {@see RateLimiterInterface} double: captures every key passed
     * to hit()/peek()/reset() so a test can assert which IP the login limiter
     * buckets on. Always reports not-limited so login proceeds to the (failing)
     * credential check that records the hit.
     */
    private function recordingLimiter(): RecordingRateLimiter
    {
        return new RecordingRateLimiter();
    }

    /**
     * Build a REAL {@see AuthManager} whose {@see UserRepository} always fails
     * the lookup, backed by the given limiter — so each login records one hit.
     */
    private function loginManagerWithLimiter(RateLimiterInterface $rl): AuthManager
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        return new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            $rl,
        );
    }

    /**
     * The hub trusted-proxy fix (mirrors SV-4.15): behind the shipped loopback
     * HAProxy front, the raw peer is `127.0.0.1` for EVERY login and the forged
     * leftmost X-Forwarded-For entry is client-controlled. The login limiter must
     * bucket on the REAL client (the rightmost appended hop) — NOT `0.0.0.0`, NOT
     * the loopback peer, and NOT the forged leftmost value.
     */
    public function testLoginKeysRateLimitOnTrustedClientIp(): void
    {
        $limiter = $this->recordingLimiter();
        $controller = $this->controller($this->loginManagerWithLimiter($limiter));

        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/login';
        // Loopback proxy peer + forged leftmost XFF, real client appended rightmost.
        $request->remoteIp = '127.0.0.1';
        $request->headers = ['X-FORWARDED-FOR' => '198.51.100.66, 203.0.113.50'];
        $request->body = ['username' => 'nobody', 'password' => 'wrong'];

        $controller($request);

        // S-hub-identity-01: a failed login charges BOTH the per-IP leg and
        // the per-account leg (IP first, then the account fingerprint).
        self::assertSame(
            ['auth:login:203.0.113.50', 'auth:login:acct:' . AuditLogger::identifierFingerprint('nobody')],
            $limiter->hits,
        );
        self::assertNotContains('auth:login:0.0.0.0', $limiter->hits);
        self::assertNotContains('auth:login:127.0.0.1', $limiter->hits);
        self::assertNotContains('auth:login:198.51.100.66', $limiter->hits);
    }

    public function testSignupJsonReturns201(): void
    {
        $jwt = new JwtHandler(self::SECRET);
        $mgr = $this->createMock(AuthManager::class);
        $mgr->method('register')->willReturn([
            'access_token' => $jwt->createAccessToken('u-4'),
            'refresh_token' => $jwt->createRefreshToken('u-4'),
            'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u-4'], 'claims' => ['sub' => 'u-4'],
        ]);

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/signup';
        $request->remoteIp = '203.0.113.7';
        $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];

        $response = $controller($request);
        self::assertSame(201, $response->statusCode);
        self::assertStringContainsString('access_token', $response->body);
        self::assertStringContainsString('claims', $response->body);
    }

    /**
     * F-17 wire pins: the three token arms are byte-identical six-key
     * assemblies differing only in status (signup 201, login/refresh 200).
     * The tests above settle for substrings; these pin the WHOLE frame —
     * exact body bytes, status, and the fresh-Response header pair. They
     * documented the pre-fold wire and must stay green across the fold.
     */
    public function testSignupTokenFrameIsPinnedByteForByte(): void
    {
        $mgr = $this->createMock(AuthManager::class);
        $mgr->method('register')->willReturn(self::TOKEN_RESULT);
        $controller = $this->controller($mgr);

        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/signup';
        $request->remoteIp = '203.0.113.7';
        $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];

        $response = $controller->signupJson($request);

        self::assertSame(201, $response->statusCode);
        self::assertSame(self::TOKEN_HEADERS, $response->headers);
        self::assertSame(self::TOKEN_BODY, $response->body);
    }

    public function testLoginTokenFrameIsPinnedByteForByte(): void
    {
        $mgr = $this->createMock(AuthManager::class);
        $mgr->method('login')->willReturn(self::TOKEN_RESULT);
        $controller = $this->controller($mgr);

        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/login';
        $request->remoteIp = '203.0.113.7';
        $request->body = ['username' => 'alice', 'password' => 'longenough'];

        $response = $controller->loginJson($request);

        self::assertSame(200, $response->statusCode);
        self::assertSame(self::TOKEN_HEADERS, $response->headers);
        self::assertSame(self::TOKEN_BODY, $response->body);
    }

    public function testRefreshTokenFrameIsPinnedByteForByte(): void
    {
        $mgr = $this->createMock(AuthManager::class);
        $mgr->method('refresh')->willReturn(self::TOKEN_RESULT);
        $controller = $this->controller($mgr);

        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/refresh';
        $request->remoteIp = '203.0.113.7';
        $request->body = ['refresh_token' => 'RT-1'];

        $response = $controller->refreshJson($request);

        self::assertSame(200, $response->statusCode);
        self::assertSame(self::TOKEN_HEADERS, $response->headers);
        self::assertSame(self::TOKEN_BODY, $response->body);
    }

    /**
     * Signup must forward the TRUSTED client IP to the limiter key — the raw
     * loopback peer behind HAProxy would collapse every signup into one
     * bucket (same vector the login limiter fix closed).
     */
    public function testSignupPassesTrustedClientIpToRegister(): void
    {
        $jwt = new JwtHandler(self::SECRET);
        $mgr = $this->createMock(AuthManager::class);
        $mgr->expects(self::once())
            ->method('register')
            ->with('bob', 'b@example.com', 'longenough', '203.0.113.50')
            ->willReturn([
                'access_token' => $jwt->createAccessToken('u-9'),
                'refresh_token' => $jwt->createRefreshToken('u-9'),
                'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u-9'], 'claims' => ['sub' => 'u-9'],
            ]);

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/register';
        $request->remoteIp = '127.0.0.1';
        $request->headers = ['X-FORWARDED-FOR' => '203.0.113.50'];
        $request->body = ['username' => 'bob', 'email' => 'b@example.com', 'password' => 'longenough'];

        self::assertSame(201, $controller($request)->statusCode);
    }

    public function testRegisterJsonAliasReturns201(): void
    {
        $jwt = new JwtHandler(self::SECRET);
        $mgr = $this->createMock(AuthManager::class);
        $mgr->method('register')->willReturn([
            'access_token' => $jwt->createAccessToken('u-9'),
            'refresh_token' => $jwt->createRefreshToken('u-9'),
            'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u-9'], 'claims' => ['sub' => 'u-9'],
        ]);

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        // The shared @phlix/ui SPA posts signup to /register (not /signup).
        $request->path = '/api/v1/auth/register';
        $request->body = ['username' => 'bob', 'email' => 'b@example.com', 'password' => 'longenough'];

        $response = $controller($request);
        self::assertSame(201, $response->statusCode, '/api/v1/auth/register must alias signupJson');
        self::assertStringContainsString('access_token', $response->body);
    }

    /**
     * S-hub-edge-21: a domain rejection answers with the CONSTANT wire
     * sentence — the internal reason (here a password-policy string) must
     * never reach the caller. Rotated from the old passthrough pin.
     */
    public function testSignupJsonReturns400ValidationFailedOnInvalidInput(): void
    {
        $mgr = $this->authMgr();
        $mgr->method('register')->willThrowException(
            new InvalidArgumentException('Password must be at least 8 characters')
        );

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/signup';
        $request->body = ['username' => 'a', 'email' => 'a@example.com', 'password' => 'x'];

        $response = $controller($request);
        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('validation_failed', $decoded['code']);
        self::assertSame(AuthController::SIGNUP_REJECTED_MESSAGE, $decoded['message']);
        self::assertStringNotContainsString('at least 8 characters', $response->body);
    }

    /**
     * S-hub-edge-21 (phlix-hub-edge-024) — the oracle differential closed:
     * a taken username and a taken email produce a BYTE-IDENTICAL 400 frame.
     * Probing signup can never reveal which identity already has an account.
     */
    public function testSignupTakenUsernameAndTakenEmailAreWireIdentical(): void
    {
        $usernameTaken = $this->authMgr();
        $usernameTaken->method('register')->willThrowException(
            new InvalidArgumentException('Username already taken')
        );
        $emailTaken = $this->authMgr();
        $emailTaken->method('register')->willThrowException(
            new InvalidArgumentException('Email already registered')
        );

        $request = static function (): Request {
            $request = new Request();
            $request->method = 'POST';
            $request->path = '/api/v1/auth/signup';
            $request->remoteIp = '203.0.113.7';
            $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];
            return $request;
        };

        $byUsername = $this->controller($usernameTaken)($request());
        $byEmail = $this->controller($emailTaken)($request());

        self::assertSame(400, $byUsername->statusCode);
        self::assertSame(400, $byEmail->statusCode);
        // Byte-compare: identical status, envelope headers, and body.
        self::assertSame($byUsername->headers, $byEmail->headers);
        self::assertSame($byUsername->body, $byEmail->body);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($byUsername->body, true);
        self::assertSame('validation_failed', $decoded['code']);
        self::assertSame(AuthController::SIGNUP_REJECTED_MESSAGE, $decoded['message']);
        self::assertSame(AuthController::SIGNUP_REJECTED_MESSAGE, $decoded['error']);
        // Neither internal collision sentence may leak on any wire key.
        self::assertStringNotContainsString('already taken', $byUsername->body);
        self::assertStringNotContainsString('already registered', $byEmail->body);
    }

    /**
     * S-hub-edge-21: the specific reason is NOT lost — it rides log-side on
     * the auth channel. Captured via a temp stream-handler logger config;
     * the frame on the wire stays the constant sentence.
     */
    public function testSignupRejectionReasonIsLoggedNotBroadcast(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-edge21-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $logFile = $dir . '/auth.log';
        $configFile = $dir . '/logger.php';
        file_put_contents(
            $configFile,
            '<?php return ' . var_export([
                'handlers' => [
                    'cap' => ['type' => 'stream', 'path' => $logFile, 'level' => 'debug'],
                ],
            ], true) . ';'
        );

        LoggerFactory::reset();
        LoggerFactory::init($configFile);

        try {
            $mgr = $this->authMgr();
            $mgr->method('register')->willThrowException(
                new InvalidArgumentException('Username already taken')
            );

            $request = new Request();
            $request->method = 'POST';
            $request->path = '/api/v1/auth/signup';
            $request->remoteIp = '203.0.113.7';
            $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];

            $response = $this->controller($mgr)($request);

            // Wire: constant frame, no reason.
            self::assertSame(400, $response->statusCode);
            self::assertStringNotContainsString('already taken', $response->body);

            // Log channel: the reason is there, with the attempt's username.
            self::assertFileExists($logFile);
            $log = (string) file_get_contents($logFile);
            self::assertStringContainsString('Signup rejected', $log);
            self::assertStringContainsString('Username already taken', $log);
            self::assertStringContainsString('alice', $log);
        } finally {
            LoggerFactory::reset();
            @unlink($logFile);
            @unlink($configFile);
            @rmdir($dir);
        }
    }

    public function testSignupJsonReturns400MissingCredentialsWhenFieldAbsent(): void
    {
        $mgr = $this->authMgr();
        $mgr->expects(self::never())->method('register');

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/signup';
        $request->body = ['username' => 'alice', 'email' => 'a@example.com'];

        $response = $controller($request);
        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('auth.missing_credentials', $decoded['code']);
    }

    public function testSignupJsonReturns403SignupsDisabled(): void
    {
        $mgr = $this->authMgr();
        $mgr->method('register')->willThrowException(
            new SignupsDisabledException('Registration is disabled on this hub')
        );

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/register';
        $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];

        $response = $controller($request);
        self::assertSame(403, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('auth.signups_disabled', $decoded['code']);
    }

    /**
     * Build a REAL AuthManager whose live-gate resolver answers `$disabled`
     * on top of the given boot flag, with a repo stubbed so an open gate
     * actually mints a session.
     */
    private function managerWithLiveGate(?bool $disabled, bool $bootEnabled = true): AuthManager
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(2);
        $repo->method('create')->willReturn('u-live');
        $repo->method('findById')->willReturn([
            'id'            => 'u-live',
            'username'      => 'live',
            'email'         => 'l@example.com',
            'password_hash' => 'secret',
        ]);

        return new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 9, cap: 100),
            null,
            null,
            null,
            $bootEnabled,
            null,
            static fn(): ?bool => $disabled,
        );
    }

    /**
     * End-to-end live toggle: the admin setting flipped ON (signups disabled)
     * answers the registered 403 frame through the real stack — boot flag
     * says open, the settings row wins.
     */
    public function testLiveSignupToggleClosedAnswers403ThroughRealManager(): void
    {
        $controller = $this->controller($this->managerWithLiveGate(true));
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/register';
        $request->remoteIp = '203.0.113.9';
        $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];

        $response = $controller($request);
        self::assertSame(403, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('auth.signups_disabled', $decoded['code']);
        self::assertSame('Registration is disabled on this hub', $decoded['error']);
        self::assertSame('Registration is disabled on this hub', $decoded['message']);
    }

    /**
     * …and flipped OFF the same request registers (201) even though the
     * HUB_SIGNUPS_ENABLED boot flag said closed — live re-open, no restart.
     */
    public function testLiveSignupToggleOpenRegistersThroughRealManager(): void
    {
        // Boot flag closed (HUB_SIGNUPS_ENABLED=false shape) + live setting
        // open → the admin's live re-open wins; signup mints 201.
        $controller = $this->controller($this->managerWithLiveGate(false, bootEnabled: false));
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/signup';
        $request->remoteIp = '203.0.113.9';
        $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];

        $response = $controller($request);
        self::assertSame(201, $response->statusCode);
        self::assertStringContainsString('access_token', $response->body);
    }

    public function testSignupJsonReturns429WhenSignupLimiterTrips(): void
    {
        $mgr = $this->authMgr();
        $mgr->method('register')->willThrowException(
            new RateLimitException(resetAt: time() + 600, remaining: 0)
        );

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/register';
        $request->body = ['username' => 'alice', 'email' => 'a@example.com', 'password' => 'longenough'];

        $response = $controller($request);
        self::assertSame(429, $response->statusCode);
        self::assertArrayHasKey('Retry-After', $response->headers);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('rate_limited', $decoded['code']);
        // HUB-m13: the register leg pairs the same way (law of errorFrame()).
        self::assertSame(
            RateLimitException::retryAfterMessage((int) $response->headers['Retry-After']),
            $decoded['message'],
        );
    }

    public function testLoginJsonReturns200(): void
    {
        $jwt = new JwtHandler(self::SECRET);
        $mgr = $this->createMock(AuthManager::class);
        $mgr->method('login')->willReturn([
            'access_token' => $jwt->createAccessToken('u-5'),
            'refresh_token' => $jwt->createRefreshToken('u-5'),
            'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u-5'], 'claims' => [],
        ]);

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/login';
        $request->body = ['username' => 'a', 'password' => 'pwd'];

        $response = $controller($request);
        self::assertSame(200, $response->statusCode);
    }

    public function testLoginJsonReturns401InvalidCredentials(): void
    {
        $mgr = $this->authMgr();
        $mgr->method('login')->willThrowException(new InvalidArgumentException('Invalid username or password'));

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/login';
        $request->body = ['username' => 'a', 'password' => 'b'];

        $response = $controller($request);
        self::assertSame(401, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('auth.invalid_credentials', $decoded['code']);
        // Legacy top-level message key stays for SPA compatibility.
        self::assertSame('Invalid username or password', $decoded['message']);
        self::assertSame('Invalid username or password', $decoded['error']);
    }

    public function testLoginJsonReturns400MissingCredentialsWhenPasswordAbsent(): void
    {
        $mgr = $this->authMgr();
        $mgr->expects(self::never())->method('login');

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/login';
        $request->body = ['username' => 'a'];

        $response = $controller($request);
        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('auth.missing_credentials', $decoded['code']);
    }

    public function testLogoutJsonReturns204AndAlwaysClearsTheJar(): void
    {
        $mgr = $this->authMgr();
        $mgr->expects(self::once())->method('logout');

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/logout';
        $request->userId = 'u-6';

        $response = $controller($request);
        self::assertSame(204, $response->statusCode);
        // CP-011: clearing is revocation HYGIENE, not issuance — even a
        // bearer-era caller gets the jar-death headers (CookieDualEmitTest
        // pins the shapes; here only the count rides the bearer arm).
        self::assertCount(2, $response->cookies);
    }

    /**
     * HUB-40: the logout audit line carries the TRUSTED client IP (rightmost
     * appended hop behind a loopback proxy), not the raw loopback peer.
     */
    public function testLogoutAuditLineUsesTrustedClientIp(): void
    {
        $mgr = $this->authMgr();
        $mgr->expects(self::once())
            ->method('logout')
            ->with('u-6', '203.0.113.50', self::anything(), self::anything());

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/logout';
        $request->userId = 'u-6';
        $request->remoteIp = '127.0.0.1';
        $request->headers = ['X-FORWARDED-FOR' => '198.51.100.66, 203.0.113.50'];

        self::assertSame(204, $controller($request)->statusCode);
    }

    /**
     * Finding 5: logout with a presented refresh token forwards it so the
     * manager can actually revoke the lineage (jti registry).
     */
    public function testLogoutJsonForwardsRefreshTokenFromBody(): void
    {
        $mgr = $this->authMgr();
        $mgr->expects(self::once())
            ->method('logout')
            ->with('u-6', self::anything(), self::anything(), 'logout-tok');

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/logout';
        $request->userId = 'u-6';
        $request->body = ['refresh_token' => 'logout-tok'];

        self::assertSame(204, $controller($request)->statusCode);
    }

    public function testLogoutJsonWithNothingToRevokeStillReturns204(): void
    {
        $mgr = $this->authMgr();
        $mgr->expects(self::never())->method('logout');

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/logout';

        self::assertSame(204, $controller($request)->statusCode);
    }

    public function testRefreshJsonRequiresTokenWithMissingCredentialsCode(): void
    {
        $mgr = $this->authMgr();

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/refresh';

        $response = $controller($request);
        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('auth.missing_credentials', $decoded['code']);
    }

    public function testRefreshJsonUsesBodyToken(): void
    {
        $jwt = new JwtHandler(self::SECRET);
        $mgr = $this->createMock(AuthManager::class);
        $mgr->expects(self::once())
            ->method('refresh')
            ->with('refresh-tok')
            ->willReturn([
                'access_token' => $jwt->createAccessToken('u-7'),
                'refresh_token' => $jwt->createRefreshToken('u-7'),
                'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => [], 'claims' => [],
            ]);

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/refresh';
        $request->body = ['refresh_token' => 'refresh-tok'];

        $response = $controller($request);
        self::assertSame(200, $response->statusCode);
    }

    /**
     * CP-011 FLIP of the "retired fallback" law: a cookie-only refresh now
     * authenticates — the `phlix_hub_refresh` cookie is the second lineage
     * source. The BEARER-vs-cookie PRECEDENCE itself is pinned behaviorally
     * in CookieDualEmitTest; here the point is the read seam re-opened.
     * CP-012 landed the Origin guard since (its cookie-sourced refusal arms
     * live in CookieOriginAuthRoutesTest), so this leg carries the
     * same-site Origin the guard requires of every cookie-lineage request.
     */
    public function testRefreshJsonAcceptsLegacyCookieFallback(): void
    {
        $mgr = $this->authMgr();
        $mgr->expects(self::once())
            ->method('refresh')
            ->with('cookie-tok')
            ->willReturn([
                'access_token' => 'a', 'refresh_token' => 'b', 'token_type' => 'Bearer',
                'expires_in' => 3600, 'user' => [], 'claims' => [],
            ]);

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/refresh';
        $request->headers = [
            'COOKIE' => 'phlix_hub_refresh=cookie-tok',
            'ORIGIN' => 'https://hub.example.test',
            'HOST' => 'hub.example.test',
        ];

        self::assertSame(200, $controller($request)->statusCode);
    }

    public function testRefreshJsonReturns401InvalidToken(): void
    {
        $mgr = $this->authMgr();
        $mgr->method('refresh')->willThrowException(new InvalidArgumentException('Invalid or expired refresh token'));

        $controller = $this->controller($mgr);
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/auth/refresh';
        $request->body = ['refresh_token' => 'whatever'];

        $response = $controller($request);
        self::assertSame(401, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('auth.invalid_token', $decoded['code']);
        self::assertSame('Invalid or expired refresh token', $decoded['message']);
    }

    /**
     * R-HUB-W2-C1 law-pin (companion of RouterTest's envelope pin): the auth
     * dispatcher's `default =>` arm is the hub's second prose-only 404 — the
     * second producer the contracts v0.5.5 mint registered `not_found` for.
     * It must speak the same unified envelope: registered machine word in
     * `code`, one human sentence co-mirrored in `error` and `message`, never
     * the banned HTTP phrase `Not Found`. `assertSame` on the decoded body
     * pins key ORDER (error, code, message) as well as values.
     */
    public function testInvokeUnknownPathReturns404(): void
    {
        $controller = $this->controller($this->authMgr());
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/some/other/path';

        $response = $controller($request);
        self::assertSame(404, $response->statusCode);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [
                'error' => 'The requested resource was not found',
                'code' => 'not_found',
                'message' => 'The requested resource was not found',
            ],
            $decoded,
            'auth dispatcher 404 must carry the unified error/code/message envelope (R-HUB-W2-C1)',
        );
    }
}
