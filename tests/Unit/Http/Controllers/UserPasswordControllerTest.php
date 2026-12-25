<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\CurrentPasswordInvalidException;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Http\TrustedProxyResolver;
use Phlix\Hub\Http\Controllers\UserPasswordController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see UserPasswordController} (M-HUB-07).
 *
 * The controller is the frame mapper: every failure path is asserted against
 * its registered contract code (`auth.required`, `auth.missing_credentials`,
 * `auth.invalid_credentials`, `validation_failed`, `rate_limited`), the legacy
 * top-level `message` twin the SPA still reads, and the M2 law that the human
 * sentence rides `error`. Success is the bare `{message}` shape of the admin
 * reset sibling (AdminUserController::resetPassword).
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class UserPasswordControllerTest extends TestCase
{
    use DecodedJsonAssertions;

    private function controller(AuthManager $auth): UserPasswordController
    {
        return new UserPasswordController($auth);
    }

    private function authMgr(): AuthManager&MockObject
    {
        return $this->createMock(AuthManager::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body, string $userId = 'u-1'): Request
    {
        $request = new Request();
        $request->userId = $userId;
        $request->body = $body;
        return $request;
    }

    public function testDefensiveUnauthorizedWhenUserIdMissing(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::never())->method('changePassword');

        $response = $this->controller($auth)->changePassword(
            $this->request(['current_password' => 'a', 'new_password' => 'b'], ''),
        );

        self::assertSame(401, $response->statusCode);
        $payload = self::arrayNode(json_decode($response->body, true));
        self::assertSame('auth.required', $payload['code']);
        self::assertSame('Unauthorized', $payload['error']);
    }

    public function testMissingFieldsReturn400AuthMissingCredentials(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::never())->method('changePassword');

        $response = $this->controller($auth)->changePassword(
            $this->request(['current_password' => 'only-this']),
        );

        self::assertSame(400, $response->statusCode);
        $payload = self::arrayNode(json_decode($response->body, true));
        self::assertSame('auth.missing_credentials', $payload['code']);
        // M2: the human sentence rides `error`; the legacy twin rides `message`.
        self::assertSame('current_password and new_password are required', $payload['error']);
        self::assertSame($payload['error'], $payload['message']);
    }

    public function testWrongCurrentPasswordReturns401InvalidCredentials(): void
    {
        $auth = $this->authMgr();
        $auth->method('changePassword')
            ->willThrowException(new CurrentPasswordInvalidException('Current password is incorrect'));

        $response = $this->controller($auth)->changePassword(
            $this->request(['current_password' => 'wrong', 'new_password' => 'brand-new-secret']),
        );

        self::assertSame(401, $response->statusCode);
        $payload = self::arrayNode(json_decode($response->body, true));
        self::assertSame('auth.invalid_credentials', $payload['code']);
        self::assertSame('Current password is incorrect', $payload['error']);
        self::assertSame($payload['error'], $payload['message']);
    }

    public function testPolicyViolationReturns400ValidationFailed(): void
    {
        $auth = $this->authMgr();
        $auth->method('changePassword')
            ->willThrowException(new InvalidArgumentException('Password must be at least 8 bytes'));

        $response = $this->controller($auth)->changePassword(
            $this->request(['current_password' => 'current-secret', 'new_password' => 'short']),
        );

        self::assertSame(400, $response->statusCode);
        $payload = self::arrayNode(json_decode($response->body, true));
        self::assertSame('validation_failed', $payload['code']);
        self::assertSame('Password must be at least 8 bytes', $payload['error']);
    }

    public function testExhaustedBudgetReturns429WithRetryAfter(): void
    {
        $auth = $this->authMgr();
        $auth->method('changePassword')
            ->willThrowException(new RateLimitException(resetAt: time() + 60, remaining: 0));

        $response = $this->controller($auth)->changePassword(
            $this->request(['current_password' => 'current-secret', 'new_password' => 'brand-new-secret']),
        );

        self::assertSame(429, $response->statusCode);
        $payload = self::arrayNode(json_decode($response->body, true));
        self::assertSame('rate_limited', $payload['code']);
        self::assertArrayHasKey('Retry-After', $response->headers);
        // HUB-19: the exact-wait sentence rides beside the header, composed
        // from the SAME number, so the Security page never has to guess.
        self::assertSame('Too Many Requests', $payload['error']);
        self::assertSame(
            RateLimitException::retryAfterMessage((int) $response->headers['Retry-After']),
            $payload['message'],
        );
    }

    public function testSuccessReturnsMessageEnvelopeForTheScopedUser(): void
    {
        // S-edge-020 (findings phlix-hub-edge-021/061): the fourth argument is
        // the limiter key AuthManager::changePassword() buckets the shared
        // login budget on — pinning it to `anything()` let any regression to
        // the raw socket peer slide through. Present the shipped deployment
        // shape instead (HAProxy over loopback, client-forged left-most XFF
        // hop, real client appended right-most): the key must be the TRUSTED
        // client IP. Raw remoteIp here lands on '127.0.0.1' (every proxied
        // client in one bucket) and left-most-XFF on '198.51.100.7' (buckets
        // the attacker rotates for free) — both redden this pin.
        $saved = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES=127.0.0.1');
        TrustedProxyResolver::resetShared();

        try {
            /** @var string|null $limiterKey recorded by the parameter constraint below */
            $limiterKey = null;
            $auth = $this->authMgr();
            // The proof/policy arguments are forwarded positionally; the id is
            // the caller's own — never a body-supplied id (no horizontal path).
            $auth->expects(self::once())->method('changePassword')
                ->with(
                    'u-1',
                    'current-secret',
                    'brand-new-secret',
                    self::callback(static function (mixed $key) use (&$limiterKey): bool {
                        if (!is_string($key)) {
                            return false;
                        }
                        $limiterKey = $key;

                        return true;
                    }),
                );

            $request = $this->request([
                'current_password' => 'current-secret',
                'new_password' => 'brand-new-secret',
                'user_id' => 'u-VICTIM',
            ]);
            $request->remoteIp = '127.0.0.1';
            $request->headers['X-FORWARDED-FOR'] = '198.51.100.7, 203.0.113.9';

            $response = $this->controller($auth)->changePassword($request);

            self::assertSame(200, $response->statusCode);
            $payload = self::arrayNode(json_decode($response->body, true));
            self::assertSame(['message' => 'Password updated successfully'], $payload);
            self::assertSame(
                '203.0.113.9',
                $limiterKey,
                'the change-password limiter key is not the trusted client IP the controller '
                . 'documents: the fourth argument is the bucket the shared login budget lives in.',
            );
        } finally {
            if ($saved === false) {
                putenv('TRUSTED_PROXIES');
            } else {
                putenv('TRUSTED_PROXIES=' . $saved);
            }
            TrustedProxyResolver::resetShared();
        }
    }
}
