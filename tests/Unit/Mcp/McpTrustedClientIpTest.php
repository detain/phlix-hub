<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Mcp;

use Phlix\Hub\Common\Http\TrustedProxyResolver;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Http\Controllers\McpController;
use Phlix\Hub\Http\Controllers\ServerListController;
use Phlix\Hub\Http\Controllers\ServerProxyController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpSseConcurrencyGauge;
use Phlix\Hub\Mcp\McpSseStream;
use Phlix\Hub\Mcp\McpToken;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\Mcp\McpToolInterface;
use Phlix\Hub\Mcp\McpToolRegistry;
use Phlix\Hub\Mcp\Tools\ListLibrariesTool;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Hub\Tests\Support\RecordingStreamTimers;
use Phlix\Shared\Hub\ServerInfoDto;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

use function getenv;
use function hash;
use function implode;
use function is_array;
use function json_decode;
use function putenv;
use function str_contains;

/**
 * S-edge-014 (finding phlix-hub-edge-014): the client IP an MCP tool call
 * carries onward is the TRUSTED client IP, never the raw TCP peer.
 *
 * ## The defect
 *
 * `McpController` minted the {@see \Phlix\Hub\Mcp\McpToolContext} with
 * `$request->remoteIp` — the DIRECT socket peer. On the shipped topology that
 * peer is HAProxy over loopback, so every tool call reached the media server
 * wearing `127.0.0.1`. `McpToolContext::subRequest()` stamps its carried IP as
 * the sub-request's peer, and `ServerProxyController::buildForwardHeaders()`
 * resolves THAT into the forwarded `X-Forwarded-For` — so the loopback address
 * was what the server logged and rate-limited on. The proxy's own S-hub-edge-07
 * law (forwarded XFF = the resolved client, never the raw peer) was honoured on
 * the browser leg and silently violated on the MCP leg, because the violation
 * happened upstream of the resolver, at the point the context was minted.
 *
 * ## Why the assertions stand at the relay boundary
 *
 * The observable consequence is the header the proxy leg publishes, so this
 * file captures the relay frame at the bridge seam — the whole production chain
 * (`McpController` → `McpToolContext` → `ServerProxyController` →
 * `RelayProxyBridge`) runs; only the token store, the DB-backed handlers and
 * the tunnel itself are doubled, exactly as {@see McpControllerTest} does.
 *
 * The two tests are the pair the deployment contract demands: behind the
 * trusted front end the forwarded stamp is the resolved client (the failing
 * input — pre-fix this frame carried `127.0.0.1`), and on direct exposure the
 * forged chain is ignored and the stamp is the peer itself, which proves the
 * raw peer is still what decides trust — it just no longer travels on as the
 * client identity.
 *
 * @package Phlix\Hub\Tests\Unit\Mcp
 */
final class McpTrustedClientIpTest extends TestCase
{
    private const string USER_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const string SERVER_OF_A = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const string GOOD_TOKEN = 'phlix-mcp-0123456789abcdef';

    /**
     * THE FAILING INPUT: peer is the trusted loopback front end and the real
     * client is the right-most XFF entry HAProxy appended. The forwarded
     * `X-Forwarded-For` must be `203.0.113.9` — NOT `127.0.0.1` (the raw peer
     * the old arm carried) and NOT the forged left-most `198.51.100.7`.
     */
    public function testAToolCallBehindTheTrustedFrontEndForwardsTheResolvedClientIp(): void
    {
        $frame = $this->forwardedFrame('127.0.0.1', '198.51.100.7, 203.0.113.9');

        /** @var array<string, string> $headers */
        $headers = $frame['headers'];
        self::assertSame(
            '203.0.113.9',
            $headers['X-Forwarded-For'] ?? null,
            'the MCP proxy leg forwarded something other than the resolved client address. '
            . "'127.0.0.1' here means McpController is minting the context from the raw socket peer "
            . 'again; the forged left-most means the resolver is being bypassed.',
        );
        self::assertNotSame(
            '127.0.0.1',
            $headers['X-Forwarded-For'] ?? null,
            'the loopback front-end peer reached the media server wearing client identity — the '
            . 'exact poisoning S-hub-edge-07 closed on the browser leg.',
        );
    }

    /**
     * The control, and the other half of the acceptance law: with an UNTRUSTED
     * peer the forwarding headers are attacker-controlled and are ignored — the
     * stamp is the peer verbatim, so the raw peer is still the address trust is
     * resolved AGAINST, it is merely no longer the address forwarded as identity.
     */
    public function testADirectToolCallForwardsItsPeerAndIgnoresAForgedChain(): void
    {
        $frame = $this->forwardedFrame('203.0.113.7', '10.0.0.1');

        /** @var array<string, string> $headers */
        $headers = $frame['headers'];
        self::assertSame(
            '203.0.113.7',
            $headers['X-Forwarded-For'] ?? null,
            'a forged X-Forwarded-For from an untrusted peer was forwarded — trust resolution must '
            . 'ignore the chain entirely when the peer is not a declared proxy.',
        );
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * Drive one real `tools/call` (`list_libraries`) through the whole MCP→relay
     * chain with the given inbound peer / XFF, and return the frame the proxy
     * leg published to the tunnel.
     *
     * @return array<string, mixed> The published relay frame.
     */
    private function forwardedFrame(string $peerIp, string $forwardedFor): array
    {
        $saved = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES=127.0.0.1');

        try {
            /** @var array<string, mixed>|null $forwarded */
            $forwarded = null;
            /** @var RelayProxyBridge|null $bridge */
            $bridge = null;
            $publisher = function (string $event, array $data) use (&$bridge, &$forwarded): void {
                $forwarded = $data;
                /** @var RelayProxyBridge $bridge */
                $bridge->onReply([
                    'request_id' => $data['request_id'],
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => '[]',
                ]);
            };
            $bridge = new RelayProxyBridge($this->createMock(StructuredLogger::class), $publisher);

            $response = $this->controller($bridge)->handle($this->mcpRequest($peerIp, $forwardedFor));

            self::assertSame(200, $response->statusCode);
            /** @var mixed $decoded */
            $decoded = json_decode($response->body, true);
            self::assertTrue(is_array($decoded), 'the /mcp reply was not a JSON object: ' . $response->body);
            /** @var array<string, mixed> $envelope */
            $envelope = $decoded;
            /** @var array<string, mixed> $result */
            $result = $envelope['result'] ?? [];
            self::assertFalse(
                $result['isError'] ?? true,
                'the tool call did not complete, so any frame captured below is not a successful '
                . 'proxy leg. Raw body: ' . $response->body,
            );

            self::assertIsArray($forwarded, 'the call never reached the relay boundary, so nothing '
                . 'was forwarded to inspect. Raw body: ' . $response->body);
            /** @var array<string, mixed> $frame */
            $frame = $forwarded;
            self::assertSame(
                self::SERVER_OF_A,
                $frame['server_id'] ?? null,
                'the published frame is not the tool call under test.',
            );

            return $frame;
        } finally {
            if ($saved === false) {
                putenv('TRUSTED_PROXIES');
            } else {
                putenv('TRUSTED_PROXIES=' . $saved);
            }
            TrustedProxyResolver::resetShared();
        }
    }

    /**
     * The inbound `POST /mcp` request: peer and `X-Forwarded-For` as the
     * deployment presents them, with a valid PAT and one `tools/call` envelope.
     */
    private function mcpRequest(string $peerIp, string $forwardedFor): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/mcp';
        $request->remoteIp = $peerIp;
        $request->bearerToken = self::GOOD_TOKEN;
        $request->rawBody = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":'
            . '{"name":"list_libraries","arguments":{"server_id":"' . self::SERVER_OF_A . '"}}}';
        $request->headers = [
            'AUTHORIZATION' => 'Bearer ' . self::GOOD_TOKEN,
            'X-FORWARDED-FOR' => $forwardedFor,
        ];

        return $request;
    }

    /**
     * The real controller chain over a capturing bridge: the REAL
     * {@see McpTokenService} (doubled DB rows, as {@see McpControllerTest} does),
     * the REAL {@see McpToolRegistry} with the production `list_libraries` tool,
     * and the REAL {@see ServerProxyController} owning
     * {@see self::SERVER_OF_A} with an ACTIVE relay.
     */
    private function controller(RelayProxyBridge $bridge): McpController
    {
        $token = new McpToken('row-1', self::USER_A, McpScopes::all());

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use ($token): array {
                if (!str_contains($sql, 'FROM mcp_tokens')) {
                    return [];
                }
                if (($params['token_hash'] ?? null) !== hash('sha256', self::GOOD_TOKEN)) {
                    return [];
                }

                return [[
                    'id' => $token->id,
                    'user_id' => $token->userId,
                    'scopes' => implode(' ', $token->scopes),
                ]];
            },
        );

        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getOwnerAndStatus')->willReturnCallback(
            static function (string $serverId) use ($token): ?array {
                if ($serverId !== self::SERVER_OF_A) {
                    return null;
                }

                return [
                    'userId' => $token->userId,
                    'status' => ServerInfoDto::STATUS_ONLINE,
                    'relayActive' => true,
                ];
            },
        );

        $sessions = $this->createMock(RelaySessionManager::class);
        $sessions->method('checkUserQuota')->willReturn([
            'allowed' => true,
            'reason' => null,
            'maxConcurrentStreams' => 0,
        ]);

        $proxy = new ServerProxyController(
            $serverInfo,
            $bridge,
            $this->createMock(StructuredLogger::class),
            $sessions,
            new RateLimiter(60, 600, 1000),
        );

        /** @var list<McpToolInterface> $tools */
        $tools = [new ListLibrariesTool()];

        return new McpController(
            new McpTokenService($db),
            new McpToolRegistry($tools),
            $proxy,
            new ServerListController($serverInfo),
            new RateLimiter(900, 10, 1000),
            $this->createMock(StructuredLogger::class),
            new McpSseStream(new RecordingStreamTimers()),
            new McpSseConcurrencyGauge(),
        );
    }
}
