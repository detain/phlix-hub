<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\PasswordResetController;
use Phlix\Hub\Auth\PasswordResetInvalidException;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;

/**
 * Wire-frame tests for {@see PasswordResetController} (S-hub-once-16, Phase 1).
 *
 * The controller must never branch on whether the account exists: the ack
 * body is pinned byte-exact for both manager outcomes (a void mock IS the
 * unknown-address posture — the manager collapses it internally, and the
 * response must not differ). Failure frames reuse the registered vocabulary
 * only: 400 auth.missing_credentials / validation_failed, 401
 * auth.invalid_credentials carrying the single collapsed sentence, and 429
 * via the shared Response::rateLimited fold — all mirroring the
 * UserPasswordController sibling exactly (no new wire codes).
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class PasswordResetControllerTest extends TestCase
{
    use DecodedJsonAssertions;

    private const ACK = 'If that account exists, a password reset has been initiated.';

    private function controller(AuthManager $auth): PasswordResetController
    {
        return new PasswordResetController($auth);
    }

    private function authMgr(): AuthManager&MockObject
    {
        return $this->createMock(AuthManager::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        $request = new Request();
        $request->body = $body;

        return $request;
    }

    public function testForgotWithoutEmailIsRejectedBeforeTheManager(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::never())->method('requestPasswordReset');

        $response = $this->controller($auth)->forgot($this->request([]));

        self::assertSame(400, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('auth.missing_credentials', $payload['code']);
        self::assertSame('Email is required', $payload['error']);
        self::assertSame('Email is required', $payload['message']);
    }

    public function testForgotWithWhitespaceOnlyEmailIsRejected(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::never())->method('requestPasswordReset');

        $response = $this->controller($auth)->forgot($this->request(['email' => '   ']));

        self::assertSame(400, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('auth.missing_credentials', $payload['code']);
    }

    public function testForgotAckIsByteIdenticalAndTheAddressIsTrimmedForTheManager(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::once())->method('requestPasswordReset')
            ->with('a@b.c', self::anything());

        $response = $this->controller($auth)->forgot($this->request(['email' => '  a@b.c ']));

        self::assertSame(200, $response->statusCode);
        self::assertSame(
            ['message' => self::ACK],
            $this->arrayNode(json_decode($response->body, true)),
        );
    }

    public function testForgotBodyDoesNotBranchOnWhetherTheAccountExists(): void
    {
        // The manager mock's default void return IS the unknown-address
        // posture (it collapses internally). The HTTP face must answer the
        // identical bytes either way — no enumeration oracle at this layer.
        $known = $this->authMgr();
        $known->expects(self::once())->method('requestPasswordReset')->with('x@y.z', self::anything());
        $unknown = $this->authMgr();
        $unknown->expects(self::once())->method('requestPasswordReset')->with('x@y.z', self::anything());

        $knownResponse = $this->controller($known)->forgot($this->request(['email' => 'x@y.z']));
        $unknownResponse = $this->controller($unknown)->forgot($this->request(['email' => 'x@y.z']));

        self::assertSame(200, $knownResponse->statusCode);
        self::assertSame(200, $unknownResponse->statusCode);
        self::assertSame($knownResponse->body, $unknownResponse->body);
        self::assertSame(['message' => self::ACK], $this->arrayNode(json_decode($unknownResponse->body, true)));
    }

    public function testForgotRateLimitIsTheShared429Fold(): void
    {
        $auth = $this->authMgr();
        $auth->method('requestPasswordReset')
            ->willThrowException(new RateLimitException(resetAt: time() + 60, remaining: 0));

        $response = $this->controller($auth)->forgot($this->request(['email' => 'a@b.c']));

        self::assertSame(429, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('rate_limited', $payload['code']);
        self::assertArrayHasKey('Retry-After', $response->headers);
        self::assertSame('Too Many Requests', $payload['error']);
        self::assertSame(
            RateLimitException::retryAfterMessage((int) $response->headers['Retry-After']),
            $payload['message'],
        );
    }

    public function testResetWithoutTokenIsRejectedBeforeTheManager(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::never())->method('completePasswordReset');

        $response = $this->controller($auth)->reset($this->request(['password' => 'brand-new-secret']));

        self::assertSame(400, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('auth.missing_credentials', $payload['code']);
        self::assertSame('Token and password are required', $payload['error']);
        self::assertSame('Token and password are required', $payload['message']);
    }

    public function testResetWithoutPasswordIsRejected(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::never())->method('completePasswordReset');

        $response = $this->controller($auth)->reset($this->request(['token' => 't-1']));

        self::assertSame(400, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('auth.missing_credentials', $payload['code']);
        self::assertSame('Token and password are required', $payload['error']);
    }

    public function testInvalidTokenMapsToTheCollapsed401Frame(): void
    {
        $auth = $this->authMgr();
        $auth->method('completePasswordReset')
            ->willThrowException(new PasswordResetInvalidException('Invalid or expired reset token'));

        $response = $this->controller($auth)->reset($this->request([
            'token' => 'stale-token',
            'password' => 'brand-new-secret',
        ]));

        self::assertSame(401, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('auth.invalid_credentials', $payload['code']);
        // The ONE sentence covering unknown/expired/spent — nothing more.
        self::assertSame('Invalid or expired reset token', $payload['error']);
        self::assertSame('Invalid or expired reset token', $payload['message']);
    }

    public function testPolicyRejectionMapsToValidationFailed(): void
    {
        $auth = $this->authMgr();
        $auth->method('completePasswordReset')
            ->willThrowException(new InvalidArgumentException('Password must be at least 8 characters'));

        $response = $this->controller($auth)->reset($this->request([
            'token' => 't-1',
            'password' => 'short',
        ]));

        self::assertSame(400, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('validation_failed', $payload['code']);
        self::assertSame('Password must be at least 8 characters', $payload['error']);
    }

    public function testResetRateLimitIsTheShared429Fold(): void
    {
        $auth = $this->authMgr();
        $auth->method('completePasswordReset')
            ->willThrowException(new RateLimitException(resetAt: time() + 60, remaining: 0));

        $response = $this->controller($auth)->reset($this->request([
            'token' => 't-1',
            'password' => 'brand-new-secret',
        ]));

        self::assertSame(429, $response->statusCode);
        $payload = $this->arrayNode(json_decode($response->body, true));
        self::assertSame('rate_limited', $payload['code']);
        self::assertArrayHasKey('Retry-After', $response->headers);
        self::assertSame(
            RateLimitException::retryAfterMessage((int) $response->headers['Retry-After']),
            $payload['message'],
        );
    }

    public function testSuccessfulResetReusesThePasswordChangeSentence(): void
    {
        $auth = $this->authMgr();
        $auth->expects(self::once())->method('completePasswordReset')
            // Token arrives trimmed; the secret is handed through UNTOUCHED.
            ->with('t-1', ' p@ss word ', self::anything());

        $response = $this->controller($auth)->reset($this->request([
            'token' => '  t-1 ',
            'password' => ' p@ss word ',
        ]));

        self::assertSame(200, $response->statusCode);
        self::assertSame(
            ['message' => 'Password updated successfully'],
            $this->arrayNode(json_decode($response->body, true)),
        );
    }

    public function testResponseObjectsAreFreshPerCall(): void
    {
        // Sibling-shape sanity: two acks must not share a mutated instance.
        $auth = $this->authMgr();
        $controller = $this->controller($auth);

        $first = $controller->forgot($this->request(['email' => 'a@b.c']));
        $second = $controller->forgot($this->request(['email' => 'c@d.e']));

        self::assertNotSame($first, $second);
        self::assertInstanceOf(Response::class, $first);
        self::assertSame($first->body, $second->body);
    }
}
