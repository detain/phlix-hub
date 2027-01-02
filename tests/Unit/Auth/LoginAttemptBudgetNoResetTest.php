<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Http\Controllers\McpController;
use Phlix\Hub\Http\Controllers\ServerListController;
use Phlix\Hub\Http\Controllers\ServerProxyController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpSseConcurrencyGauge;
use Phlix\Hub\Mcp\McpSseStream;
use Phlix\Hub\Mcp\McpToken;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\Mcp\McpToolInterface;
use Phlix\Hub\Mcp\McpToolRegistry;
use Phlix\Hub\Mcp\Tools\GetMediaTool;
use Phlix\Hub\Mcp\Tools\GetPlaybackInfoTool;
use Phlix\Hub\Mcp\Tools\ListLibrariesTool;
use Phlix\Hub\Mcp\Tools\ListServersTool;
use Phlix\Hub\Mcp\Tools\SearchMediaTool;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Hub\Tests\Support\RecordingRateLimiter;
use Phlix\Hub\Tests\Support\RecordingStreamTimers;
use Phlix\Shared\Hub\ServerInfoDto;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Workerman\MySQL\Connection;

/**
 * S-hub-identity-01 — the login budget is no longer launderable.
 *
 * The old law let ANY successful auth event reset a shared bucket: a login
 * success from the same IP wiped every prior failure on that IP (so one
 * account holder's success erased another account's brute-force history), and
 * a successful MCP-PAT call reset the shared `mcp:auth:<ip>` bucket the same
 * way. It also counted failures only per-IP, so rotating IPs laundered the
 * budget entirely.
 *
 * The new law: the login limiter keeps TWO legs (per-IP and per-account, the
 * latter keyed on the 16-hex identifier fingerprint — the same opaque shape
 * the audit trail uses); a success clears ONLY the exercising account's own
 * leg and NEVER the IP bucket; MCP success neither consumes nor clears.
 * These pins hold each arm of that law; several are deliberately red at the
 * pre-fix parent (recorded in the commit body).
 */
final class LoginAttemptBudgetNoResetTest extends TestCase
{
    private const string SECRET = 'an-extra-long-test-secret-with-32-bytes-min';
    private const string IP = '198.51.100.20';
    private const string USER_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const string GOOD_TOKEN = 'phlix-mcp-0123456789abcdef';
    private const string MCP_IP_KEY = 'mcp:auth:198.51.100.4';
    private const string ACCT_PREFIX = 'auth:login:acct:';

    private static function accountKey(string $identifier): string
    {
        return self::ACCT_PREFIX . AuditLogger::identifierFingerprint($identifier);
    }

    /**
     * @return array{
     *     0: UserRepository&\PHPUnit\Framework\MockObject\MockObject,
     *     1: JwtHandler,
     *     2: AuditLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     3: StructuredLogger&\PHPUnit\Framework\MockObject\MockObject
     * }
     */
    private function deps(): array
    {
        return [
            $this->createMock(UserRepository::class),
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
        ];
    }

    /**
     * A repo that knows exactly one account, 'self', whose password is
     * 'correct-pw'. Everyone else falls into the unknown-user arm.
     */
    private function repoKnowingSelf(UserRepository&\PHPUnit\Framework\MockObject\MockObject $repo): void
    {
        $hash = password_hash('correct-pw', PASSWORD_ARGON2ID);
        $repo->method('findByUsername')->willReturnCallback(
            static fn (string $username): ?array => $username === 'self'
                ? ['id' => 'u-1', 'username' => 'self', 'password_hash' => $hash]
                : null,
        );
        $repo->method('findById')->willReturnCallback(
            static fn (string $id): ?array => $id === 'u-1'
                ? ['id' => 'u-1', 'username' => 'self', 'password_hash' => $hash]
                : null,
        );
        $repo->method('verifyPassword')->willReturnCallback(
            // verifyPassword receives the USER ID (AuthManager :596), not the
            // submitted identifier.
            static fn (string $userId, string $password): bool => $userId === 'u-1'
                && $password === 'correct-pw',
        );
    }

    /**
     * (a) A success from the same IP must NOT clear failures recorded
     * against ANOTHER account's attempts on that IP.
     *
     * Red at parent: there the success called reset('auth:login:<ip>'), so
     * the victim's next attempt sailed through the (re-emptied) IP bucket.
     */
    public function testSuccessFromSameIpDoesNotWashAwayAnotherAccountsFailures(): void
    {
        $limiter = new RateLimiter(windowSeconds: 900, maxAttempts: 3, cap: 100);
        [$repo, $jwt, $audit, $logger] = $this->deps();
        $this->repoKnowingSelf($repo);
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $limiter);

        // 'victim' is unknown — its failure burns onto the shared IP bucket.
        try {
            $mgr->login('self', 'bad-1', self::IP, 'dev-1');
            self::fail('expected wrong-password rejection');
        } catch (InvalidArgumentException) {
        }
        try {
            $mgr->login('victim', 'bad-2', self::IP, 'dev-2');
            self::fail('expected unknown-user rejection');
        } catch (InvalidArgumentException) {
        }

        // 'self' succeeds while the IP leg is charged but still below max.
        $result = $mgr->login('self', 'correct-pw', self::IP, 'dev-3');
        self::assertArrayHasKey('access_token', $result);

        // The success cleared ONLY self's leg; the IP bucket keeps BOTH prior
        // failures and 'victim' keeps its own.
        self::assertSame(2, $limiter->peek('auth:login:' . self::IP)->count);
        self::assertSame(1, $limiter->peek(self::accountKey('victim'))->count);
        self::assertSame(0, $limiter->peek(self::accountKey('self'))->count);

        // One more failure tops the shared bucket; the next attempt on this
        // IP is refused on the shared leg — even though self's success
        // happened moments ago from the very same address.
        try {
            $mgr->login('victim', 'bad-4', self::IP, 'dev-4');
            self::fail('expected unknown-user rejection');
        } catch (InvalidArgumentException) {
        }
        self::assertSame(3, $limiter->peek('auth:login:' . self::IP)->count);

        $this->expectException(RateLimitException::class);
        $mgr->login('victim', 'bad-5', self::IP, 'dev-5');
    }

    /**
     * (b) The per-account leg trips independently of IP: rotating to a fresh
     * address no longer launders an exhausted account budget.
     *
     * Red at parent: the account leg did not exist, so the fresh-IP attempt
     * sailed past the limiter (and the control produced an identical outcome
     * for the wrong reason).
     */
    public function testPerAccountLegTripsIndependentlyOfTheIp(): void
    {
        $limiter = new RateLimiter(windowSeconds: 900, maxAttempts: 2, cap: 100);
        [$repo, $jwt, $audit, $logger] = $this->deps();
        $this->repoKnowingSelf($repo);
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $limiter);

        // Two 'victim' failures from two DIFFERENT IPs exhaust the account leg.
        foreach (['198.51.100.31', '198.51.100.32'] as $offset => $ip) {
            try {
                $mgr->login('victim', 'bad-' . $offset, $ip, 'dev-x');
                self::fail('expected unknown-user rejection');
            } catch (InvalidArgumentException) {
            }
        }

        self::assertSame(2, $limiter->peek(self::accountKey('victim'))->count);
        self::assertSame(1, $limiter->peek('auth:login:198.51.100.31')->count);
        self::assertSame(1, $limiter->peek('auth:login:198.51.100.32')->count);

        // A BRAND-NEW IP is now refused on the per-account leg alone.
        try {
            $mgr->login('victim', 'bad-3', '198.51.100.33', 'dev-y');
            self::fail('expected per-account rate limit');
        } catch (RateLimitException $e) {
            self::assertFalse($limiter->peek('auth:login:198.51.100.33')->limited);
        }

        // Control: a different account from the SAME fresh IP is untouched.
        try {
            $mgr->login('someone-else', 'bad', '198.51.100.33', 'dev-z');
            self::fail('expected unknown-user rejection, not a rate limit');
        } catch (RateLimitException) {
            self::fail('the per-account leg must not leak onto other accounts');
        } catch (InvalidArgumentException) {
        }
    }

    /**
     * (d) The per-account key is the 16-hex identifier fingerprint — never
     * the raw submitted identifier (email/username must not leak into limiter
     * keys any more than into the audit trail).
     */
    public function testPerAccountBucketKeyIsTheOpaqueFingerprint(): void
    {
        $recorder = new RecordingRateLimiter();
        [$repo, $jwt, $audit, $logger] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $recorder);

        try {
            $mgr->login('victim@example.test', 'bad', self::IP, 'dev-k');
            self::fail('expected unknown-user rejection');
        } catch (InvalidArgumentException) {
        }

        self::assertSame(
            ['auth:login:' . self::IP, self::accountKey('victim@example.test')],
            $recorder->hits,
        );
        self::assertMatchesRegularExpression(
            '/^auth:login:acct:[0-9a-f]{16}$/',
            $recorder->hits[1],
        );
        self::assertStringNotContainsString('victim', $recorder->hits[1]);
    }

    /**
     * (e) With no account dimension to speak of (empty identifier), the
     * budget records on the IP leg only — there is no shared anonymous
     * account bucket that every empty-identifier attempt would pile into.
     */
    public function testEmptyIdentifierChargesOnlyTheIpLeg(): void
    {
        $recorder = new RecordingRateLimiter();
        [$repo, $jwt, $audit, $logger] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $recorder);

        // The symmetric-collapse arm: an empty submitted email still pays
        // the tax, but only on the leg that can name a peer.
        $mgr->requestPasswordReset('', self::IP);

        self::assertSame(['auth:login:' . self::IP], $recorder->hits);
    }

    /**
     * (c) A successful MCP call must NOT reset the shared IP bucket — the
     * failed-token history another client accumulated from the same address
     * stands until the window expires.
     *
     * Red under the old arm (`reset($key)` after validation): the prior
     * failure would be laundered to zero by this success.
     */
    public function testMcpSuccessDoesNotResetTheSharedIpBucket(): void
    {
        $limiter = new RateLimiter(windowSeconds: 900, maxAttempts: 10, cap: 1000);

        // One failed authentication from the shared IP.
        $denied = $this->mcpController($limiter, validToken: null)
            ->handle($this->mcpRequest('{"jsonrpc":"2.0","id":1,"method":"ping"}', 'phlix-mcp-wrong-token-00000'));
        self::assertSame(401, $denied->statusCode);
        self::assertSame(1, $limiter->peek(self::MCP_IP_KEY)->count);

        // A DIFFERENT (good) token then succeeds from the same IP...
        $allowed = $this->mcpController($limiter)
            ->handle($this->mcpRequest('{"jsonrpc":"2.0","id":2,"method":"ping"}', self::GOOD_TOKEN));
        self::assertSame(200, $allowed->statusCode);

        // ...and the failure it shares that bucket with is STILL charged:
        // count 1, nine budget left, window untouched by the success.
        self::assertSame(1, $limiter->peek(self::MCP_IP_KEY)->count);
        self::assertSame(9, $limiter->peek(self::MCP_IP_KEY)->remaining);
        self::assertFalse($limiter->peek(self::MCP_IP_KEY)->limited);
    }

    /**
     * Copy-shaped from McpControllerTest's builder (which is private to that
     * file): the REAL McpTokenService over a doubled Connection so the SHA-256
     * lookup and fail-closed row handling stay under test, the REAL
     * McpController wiring, and the limiter injected so one instance spans
     * both requests.
     *
     * @param McpToken|false|null $validToken `false` resolves GOOD_TOKEN to a
     *        full-scope token for USER_A; `null` means validation fails.
     */
    private function mcpController(
        RateLimiterInterface $limiter,
        McpToken|false|null $validToken = false,
    ): McpController {
        $resolved = $validToken === false
            ? new McpToken('row-1', self::USER_A, McpScopes::all())
            : $validToken;

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use ($resolved): array {
                if (!str_contains($sql, 'FROM mcp_tokens') || $resolved === null) {
                    return [];
                }
                if (($params['token_hash'] ?? null) !== hash('sha256', self::GOOD_TOKEN)) {
                    return [];
                }

                return [[
                    'id' => $resolved->id,
                    'user_id' => $resolved->userId,
                    'scopes' => implode(' ', $resolved->scopes),
                ]];
            },
        );
        $tokens = new McpTokenService($db);

        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getOwnerAndStatus')->willReturn(null);
        $serverInfo->method('getServersForUser')->willReturn([self::dto()]);

        $sessions = $this->createMock(RelaySessionManager::class);
        $sessions->method('checkUserQuota')->willReturn([
            'allowed' => true,
            'reason' => null,
            'maxConcurrentStreams' => 0,
        ]);

        $proxy = new ServerProxyController(
            $serverInfo,
            (new ReflectionClass(RelayProxyBridge::class))->newInstanceWithoutConstructor(),
            $this->createMock(StructuredLogger::class),
            $sessions,
            new RateLimiter(60, 600, 1000),
        );

        /** @var list<McpToolInterface> $tools */
        $tools = [
            new ListServersTool(),
            new ListLibrariesTool(),
            new SearchMediaTool(),
            new GetMediaTool(),
            new GetPlaybackInfoTool(),
        ];

        return new McpController(
            $tokens,
            new McpToolRegistry($tools),
            $proxy,
            new ServerListController($serverInfo),
            $limiter,
            $this->createMock(StructuredLogger::class),
            new McpSseStream(new RecordingStreamTimers()),
            new McpSseConcurrencyGauge(),
        );
    }

    private function mcpRequest(string $rawBody, ?string $bearer = null): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/mcp';
        $request->rawBody = $rawBody;
        $request->remoteIp = '198.51.100.4';
        if ($bearer !== null) {
            $request->headers['AUTHORIZATION'] = 'Bearer ' . $bearer;
            $request->bearerToken = $bearer;
        }

        return $request;
    }

    private static function dto(): ServerInfoDto
    {
        return new ServerInfoDto(
            serverId: 'srv-of-a',
            userId: self::USER_A,
            serverName: 'Test server',
            version: '1.0.0',
            lastSeenAt: null,
            status: ServerInfoDto::STATUS_ONLINE,
            hostnameCandidates: [],
            relayActive: true,
        );
    }
}
