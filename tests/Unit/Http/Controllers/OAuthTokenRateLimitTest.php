<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Http\Controllers\OAuthController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthTokenService;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

use function is_string;
use function json_decode;
use function str_contains;

/**
 * S-hub-identity-11 (finding phlix-hub-identity-009) — POST /oauth/token
 * carries a failure-counted credential-grind budget.
 *
 * The acceptance laws this suite pins, one test each:
 *  1. the (MAX+1)th attempt from one trusted IP is refused with the hub's
 *     standard 429 `rate_limited` envelope for the client_secret, the refresh
 *     and the code-exchange arms alike;
 *  2. a refused attempt does NO registry read and NO audit write (the limiter
 *     exists to stop the flood from amplifying into the DB it protects);
 *  3. counting is failure-only — unsupported-grant floods spend nothing, and a
 *     spent window is not laundered by a request that WOULD authenticate;
 *  4. keys collapse symmetrically: `getTrustedClientIp() ?: 'unknown'` for the
 *     IP leg, and the client leg is the fingerprint of the SUBMITTED id, so an
 *     id-rotating grind against one IP and an IP-rotating grind against one id
 *     are both bounded; an absent id mints no client-leg bucket at all.
 *
 * The limiter is a REAL RateLimiter on an injected frozen clock so the window
 * arithmetic (retry-after, count) is exercised for free, and the Connection
 * fake fails loud on any SQL it does not model — "the refused attempt reached
 * the database" cannot pass silently here.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class OAuthTokenRateLimitTest extends TestCase
{
    /** Mirrors RateLimitProfiles::defaults()[OAUTH_TOKEN]['max'] (pinned in test 1). */
    private const MAX = 10;

    /** Mirrors the same profile's window. */
    private const WINDOW = 60;

    private const IP = '203.0.113.9';

    private const CLIENT_ID = 'grind-client';

    private int $now = 0;

    private RateLimiter $limiter;

    #[\Override]
    protected function setUp(): void
    {
        // Frozen, but aligned with the wall clock: RateLimitException measures
        // retry-after against time(), so an arbitrary epoch would skew it.
        $this->now = time();
        $this->limiter = new RateLimiter(
            windowSeconds: self::WINDOW,
            maxAttempts: self::MAX,
            cap: 100,
            clock: fn (): int => $this->now,
        );
    }

    public function testOAuthTokenRateLimitBudgetMatchesTheProfile(): void
    {
        $profile = RateLimitProfiles::defaults()[RateLimitProfiles::OAUTH_TOKEN];

        self::assertSame('oauth_token', $profile['key']);
        self::assertSame(self::MAX, $profile['max']);
        self::assertSame(self::WINDOW, $profile['window']);
    }

    public function testOAuthTokenRateLimitRefusesClientSecretGrindAfterMaxFailures(): void
    {
        $controller = $this->makeController(['grind-client' => self::confidentialRow()], $this->limiter);

        for ($attempt = 1; $attempt <= self::MAX; $attempt++) {
            $response = $controller->token($this->tokenRequest([
                'grant_type'    => 'client_credentials',
                'client_id'     => self::CLIENT_ID,
                'client_secret' => 'wrong-secret-' . $attempt,
            ]));
            self::assertSame(401, $response->statusCode, 'attempt ' . $attempt . ' must be the plain 401');
            self::assertSame('invalid_client', self::body($response)['error']);
        }

        $state = $this->limiter->peek(self::ipKey());
        self::assertTrue($state->limited);
        self::assertSame(self::MAX, $state->count);

        $refused = $controller->token($this->tokenRequest([
            'grant_type'    => 'client_credentials',
            'client_id'     => self::CLIENT_ID,
            'client_secret' => 'wrong-secret-' . (self::MAX + 1),
        ]));
        self::assertSame(429, $refused->statusCode);
        self::assertRateLimitedEnvelope($refused);
    }

    public function testOAuthTokenRateLimitRefusalIsNotRfc6749Shaped(): void
    {
        // The spend happened BEFORE any client processing, so the answer is the
        // hub-wide rate_limited frame, not an OAuth error document.
        for ($attempt = 0; $attempt < self::MAX; $attempt++) {
            $this->limiter->hit(self::ipKey());
        }

        $controller = $this->makeController([], $this->limiter);
        $refused = $controller->token($this->tokenRequest([
            'grant_type'    => 'client_credentials',
            'client_id'     => self::CLIENT_ID,
            'client_secret' => 'whatever',
        ]));

        self::assertSame(429, $refused->statusCode);
        $body = self::body($refused);
        self::assertSame('rate_limited', $body['code']);
        self::assertArrayNotHasKey('error_description', $body);
        self::assertSame('Too Many Requests', $body['error']);
    }

    public function testOAuthTokenRateLimitAppliesToRefreshTokenGrinds(): void
    {
        $controller = $this->makeController(['grind-client' => self::publicRow()], $this->limiter);

        for ($attempt = 1; $attempt <= self::MAX; $attempt++) {
            // A valid PUBLIC client authenticates, then the empty refresh
            // token falls through every consume arm (each returns null on ''
            // before touching SQL) to the unusable refusal — a counted 400.
            $response = $controller->token($this->tokenRequest([
                'grant_type'    => 'refresh_token',
                'client_id'     => self::CLIENT_ID,
                'refresh_token' => '',
            ]));
            self::assertSame(400, $response->statusCode, 'attempt ' . $attempt);
            self::assertSame('invalid_grant', self::body($response)['error']);
        }

        $refused = $controller->token($this->tokenRequest([
            'grant_type'    => 'refresh_token',
            'client_id'     => self::CLIENT_ID,
            'refresh_token' => '',
        ]));
        self::assertSame(429, $refused->statusCode);
    }

    public function testOAuthTokenRateLimitAppliesToCodeExchangeGrinds(): void
    {
        $controller = $this->makeController(['grind-client' => self::publicRow()], $this->limiter);

        for ($attempt = 1; $attempt <= self::MAX; $attempt++) {
            // code_verifier='' trips the missing-verifier arm BEFORE the code
            // is consumed — a counted 400 on a fresh bucket each arm.
            $response = $controller->token($this->tokenRequest([
                'grant_type'    => 'authorization_code',
                'client_id'     => self::CLIENT_ID,
                'code'          => 'present-not-consumable',
                'code_verifier' => '',
            ]));
            self::assertSame(400, $response->statusCode, 'attempt ' . $attempt);
        }

        $refused = $controller->token($this->tokenRequest([
            'grant_type'    => 'authorization_code',
            'client_id'     => self::CLIENT_ID,
            'code'          => 'present-not-consumable',
            'code_verifier' => '',
        ]));
        self::assertSame(429, $refused->statusCode);
    }

    public function testOAuthTokenRateLimitDeniedAttemptTouchesNeitherDatabaseNorAudit(): void
    {
        for ($attempt = 0; $attempt < self::MAX; $attempt++) {
            $this->limiter->hit(self::ipKey());
            $this->limiter->hit(self::clientKey(self::CLIENT_ID));
        }

        // Any SQL at all trips the fake's fail-loud; the logger mocks refuse
        // the audit write the pre-cure path performed per failed attempt.
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logFailedAuth');
        $log = $this->createMock(StructuredLogger::class);
        $log->expects(self::never())->method('warning');

        $controller = new OAuthController(
            new OAuthClientRegistry($db),
            new ConsentTicketService($db),
            new AuthorizationCodeService($db),
            new OAuthTokenService($db),
            $audit,
            $log,
            $this->createMock(UserRepository::class),
            $this->limiter,
        );

        $refused = $controller->token($this->tokenRequest([
            'grant_type'    => 'client_credentials',
            'client_id'     => self::CLIENT_ID,
            'client_secret' => 'still-wrong',
        ]));
        self::assertSame(429, $refused->statusCode);
    }

    public function testOAuthTokenRateLimitUnsupportedGrantIsNotCounted(): void
    {
        $controller = $this->makeController(['grind-client' => self::publicRow()], $this->limiter);

        for ($attempt = 1; $attempt <= 3 * self::MAX; $attempt++) {
            $response = $controller->token($this->tokenRequest([
                'grant_type' => 'password',
                'client_id'  => self::CLIENT_ID,
            ]));
            // A valid client, a grant we do not serve: cheap 400 frame, zero
            // DB beyond the client lookup — and zero budget spent (the
            // credential-less-request law the MCP limiter follows).
            self::assertSame(400, $response->statusCode, 'attempt ' . $attempt);
            self::assertSame('unsupported_grant_type', self::body($response)['error']);
        }

        self::assertFalse($this->limiter->peek(self::ipKey())->limited);
        self::assertSame(0, $this->limiter->peek(self::ipKey())->count);
        self::assertSame(0, $this->limiter->peek(self::clientKey(self::CLIENT_ID))->count);
    }

    public function testOAuthTokenRateLimitSpentWindowIsNotLaunderedByAPassableClient(): void
    {
        // A client that authenticates fine must still be refused while the IP
        // window is spent — success neither clears nor bypasses the budget
        // (the laundering law S-hub-identity-01 established).
        for ($attempt = 0; $attempt < self::MAX; $attempt++) {
            $this->limiter->hit(self::ipKey());
        }

        $controller = $this->makeController(['grind-client' => self::publicRow()], $this->limiter);
        $refused = $controller->token($this->tokenRequest([
            'grant_type' => 'password',
            'client_id'  => self::CLIENT_ID,
        ]));

        self::assertSame(429, $refused->statusCode);
    }

    public function testOAuthTokenRateLimitAccountLegTripsAcrossRotatingIps(): void
    {
        $controller = $this->makeController(['grind-client' => self::publicRow()], $this->limiter);

        for ($attempt = 0; $attempt < self::MAX; $attempt++) {
            $request = $this->tokenRequest([
                'grant_type'    => 'refresh_token',
                'client_id'     => self::CLIENT_ID,
                'refresh_token' => '',
            ], '203.0.113.' . (100 + $attempt));
            self::assertSame(400, $controller->token($request)->statusCode);
        }

        self::assertTrue($this->limiter->peek(self::clientKey(self::CLIENT_ID))->limited);

        $probeIp = '203.0.113.254';
        $request = $this->tokenRequest([
            'grant_type'    => 'refresh_token',
            'client_id'     => self::CLIENT_ID,
            'refresh_token' => '',
        ], $probeIp);
        self::assertSame(429, $controller->token($request)->statusCode);
        // The refusal came from the CLIENT leg, not the fresh IP: its own
        // bucket is untouched (and the refusal spent nothing).
        self::assertSame(0, $this->limiter->peek(self::ipKey($probeIp))->count);
    }

    public function testOAuthTokenRateLimitEmptyClientIdChargesOnlyTheIpLeg(): void
    {
        $controller = $this->makeController([], $this->limiter);

        for ($attempt = 1; $attempt <= self::MAX; $attempt++) {
            // No client_id anywhere: the unknown-client arm still counts, but
            // only against the IP leg — an absent id mints no account bucket.
            $response = $controller->token($this->tokenRequest([
                'grant_type'    => 'client_credentials',
                'client_secret' => 'orphan-secret',
            ]));
            self::assertSame(401, $response->statusCode, 'attempt ' . $attempt);
        }

        $state = $this->limiter->peek(self::ipKey());
        self::assertTrue($state->limited);
        self::assertSame(self::MAX, $state->count);
    }

    public function testOAuthTokenRateLimitUnknownPeerCollapsesToSingleBucket(): void
    {
        $controller = $this->makeController([], $this->limiter);

        // remoteIp '0.0.0.0' with no proxy headers: every attempt lands in the
        // ONE bucket the resolver collapses it to — rotating the (absent)
        // client id changes nothing either.
        for ($attempt = 1; $attempt <= self::MAX; $attempt++) {
            $request = $this->tokenRequest([
                'grant_type'    => 'client_credentials',
                'client_id'     => 'ghost-' . $attempt,
                'client_secret' => 'ghostly',
            ], '0.0.0.0');
            self::assertSame(401, $controller->token($request)->statusCode, 'attempt ' . $attempt);
        }

        $probe = $this->tokenRequest([
            'grant_type'    => 'client_credentials',
            'client_id'     => 'ghost-probe',
            'client_secret' => 'ghostly',
        ], '0.0.0.0');
        self::assertSame(429, $controller->token($probe)->statusCode);

        $zero = $this->limiter->peek(self::ipKey('0.0.0.0'));
        $unknown = $this->limiter->peek(self::ipKey('unknown'));
        self::assertSame(
            self::MAX,
            $zero->limited ? $zero->count : $unknown->count,
            'the collapsing form must be a single shared bucket',
        );
        self::assertTrue($zero->limited !== $unknown->limited, 'exactly one IP bucket may be spent');
    }

    public function testOAuthTokenRateLimitUnwiredLimiterBehavesLikePreCure(): void
    {
        // The nullable seam (hand-built harnesses): no limiter, no budget —
        // every attempt answers with its plain 401. The container wiring is
        // pinned separately by OAuthTokenRateLimitWiringTest.
        $controller = $this->makeController(['grind-client' => self::confidentialRow()], null);

        for ($attempt = 1; $attempt <= 2 * self::MAX; $attempt++) {
            $response = $controller->token($this->tokenRequest([
                'grant_type'    => 'client_credentials',
                'client_id'     => self::CLIENT_ID,
                'client_secret' => 'wrong-secret-' . $attempt,
            ]));
            self::assertSame(401, $response->statusCode, 'attempt ' . $attempt);
        }
    }

    /** @param array<string, array<string, mixed>> $clientRows */
    private function makeController(array $clientRows, ?RateLimiterInterface $limiter): OAuthController
    {
        $db = $this->projectingConnection($clientRows);

        return new OAuthController(
            new OAuthClientRegistry($db),
            new ConsentTicketService($db),
            new AuthorizationCodeService($db),
            new OAuthTokenService($db),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            $this->createMock(UserRepository::class),
            $limiter,
        );
    }

    /**
     * Answers the ONE oauth_clients lookup the modelled arms issue; fails loud
     * on any other SQL so "the guard let the flood through to the DB" cannot
     * pass quietly.
     *
     * @param array<string, array<string, mixed>> $clientRows rows keyed by client_id
     */
    private function projectingConnection(array $clientRows): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null) use ($clientRows): array {
                $params = $params ?? [];
                if (!str_contains($sql, 'FROM oauth_clients')) {
                    self::fail('fixture saw a query it does not model: ' . $sql);
                }

                /** @var mixed $clientId */
                $clientId = $params['client_id'] ?? null;
                if (!is_string($clientId)) {
                    self::fail('the lookup query must bind a string client_id');
                }

                $row = $clientRows[$clientId] ?? null;
                if ($row === null || ($row['disabled_at'] ?? null) !== null) {
                    return [];
                }

                return [$row];
            },
        );

        return $db;
    }

    /**
     * @param array<string, string> $body
     */
    private function tokenRequest(array $body, string $remoteIp = self::IP): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/oauth/token';
        $request->remoteIp = $remoteIp;
        $request->body = $body;

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(Response $response): array
    {
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded, 'the endpoint must answer with a JSON document');

        return $decoded;
    }

    private function assertRateLimitedEnvelope(Response $response): void
    {
        $body = self::body($response);
        self::assertSame('Too Many Requests', $body['error']);
        self::assertSame('rate_limited', $body['code']);

        $retryAfter = (int) $response->headers['Retry-After'];
        self::assertGreaterThanOrEqual(1, $retryAfter);
        self::assertLessThanOrEqual(self::WINDOW, $retryAfter);
        self::assertSame(RateLimitException::retryAfterMessage($retryAfter), $body['message']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function confidentialRow(): array
    {
        return [
            'id'                 => 'aaaaaaaa-0000-4000-8000-000000000001',
            'client_id'          => 'grind-client',
            'name'               => 'Grind Confidential',
            'redirect_uris'      => 'https://example.test/cb',
            'allowed_scopes'     => 'phlix:profile:read',
            'is_confidential'    => '1',
            'client_secret_hash' => 'not-a-password-verifier-match',
            'disabled_at'        => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function publicRow(): array
    {
        return [
            'id'                 => 'aaaaaaaa-0000-4000-8000-000000000002',
            'client_id'          => 'grind-client',
            'name'               => 'Grind Public',
            'redirect_uris'      => 'https://example.test/cb',
            'allowed_scopes'     => 'phlix:profile:read',
            'is_confidential'    => '0',
            'client_secret_hash' => null,
            'disabled_at'        => null,
        ];
    }

    private static function ipKey(string $ip = self::IP): string
    {
        return 'oauth:token:' . $ip;
    }

    private static function clientKey(string $clientId): string
    {
        return RateLimitProfiles::OAUTH_ACCOUNT_KEY_PREFIX . AuditLogger::identifierFingerprint($clientId);
    }
}
