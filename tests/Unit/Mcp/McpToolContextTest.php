<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Mcp;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Http\Controllers\ServerListController;
use Phlix\Hub\Http\Controllers\ServerProxyController;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpToken;
use Phlix\Hub\Mcp\McpToolContext;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Shared\Hub\ServerInfoDto;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use PHPUnit\Framework\Attributes\DataProvider;

use function sprintf;
use function str_repeat;

/**
 * Execution coverage for {@see McpToolContext}'s byte-streaming backstop (S62).
 *
 * ## Why this file exists
 *
 * {@see McpToolIsolationTest::testNoToolTargetsAByteStreamingPrefix()}
 * already pins the INVARIANT that no shipped tool names `/hls`, `/dash` or
 * `/media`. That is a static check over source text: it proves the guard in
 * {@see McpToolContext::proxyGet()} is not needed TODAY, and in doing so it
 * leaves the guard itself never executed by anything.
 *
 * That is precisely the shape this program has been burned by — a green test
 * pinning code that no longer runs. A mutation that deletes the
 * `$response->getStreamProducer() !== null` branch entirely survives the whole suite
 * unless something drives it. This file drives it, so the backstop is proven
 * REACHABLE and correct rather than assumed to be.
 *
 * The two tests are deliberately a pair: one asserts the streaming path yields
 * 501 `mcp.streaming_unsupported`, and the SUCCEEDING CONTROL beside it asserts
 * that a buffered path through the very same fixture does NOT — otherwise "501
 * on everything" would look identical to a working guard.
 *
 * @package Phlix\Hub\Tests\Unit\Mcp
 */
final class McpToolContextTest extends TestCase
{
    private const string USER_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const string SERVER_OF_A = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    /**
     * A path in a byte-streaming family comes back as 501, not as a 200 with an
     * empty body.
     *
     * `/media/{id}/stream` is inside the proxy's GET browse allowlist AND inside
     * its `STREAMING_BODY_PREFIXES`, so the proxy answers it with a `Response`
     * carrying a producer closure instead of a body. An MCP tool call has no
     * browser socket for that closure to write to, so decoding the (empty) body
     * would report a successful call that returned nothing.
     */
    public function testAByteStreamingPathIsRefusedRatherThanReturnedEmpty(): void
    {
        $outcome = $this->context()->proxyGet(self::SERVER_OF_A, '/media/media-1/stream');

        self::assertSame(
            501,
            $outcome['status'],
            'proxyGet() let a byte-streaming response through. Its body is written by a producer '
            . 'callback to a socket that does not exist here, so the caller would receive an EMPTY '
            . 'SUCCESS instead of an error.',
        );
        self::assertSame('mcp.streaming_unsupported', $outcome['payload']['code'] ?? null);
    }

    /**
     * The succeeding control: the same fixture, same owner, same relay state —
     * but a BUFFERED path — must not be refused with 501.
     *
     * Without this, a guard that returned 501 unconditionally would pass the
     * test above. `/api/v1/libraries` is buffered, so it gets as far as the
     * bridge and fails there (see {@see McpCrossUserIsolationTest} on why
     * reaching the bridge is a loud failure) — the one thing it must NOT be is
     * `mcp.streaming_unsupported`.
     */
    public function testABufferedPathIsNotCaughtByTheStreamingGuard(): void
    {
        $code = null;
        try {
            $outcome = $this->context()->proxyGet(self::SERVER_OF_A, '/api/v1/libraries');
            $code = $outcome['payload']['code'] ?? null;
        } catch (\Error $e) {
            // Reaching the uninitialised bridge is itself proof this path was
            // NOT diverted by the streaming guard: the guard returns, it never
            // throws. Which engine-level Error the half-built bridge raises is
            // an implementation detail of RelayProxyBridge's property shape
            // (today: "Value of type null is not callable"), so this asserts the
            // CLASS of failure and where it came from, not the wording.
            self::assertStringContainsString(
                'RelayProxyBridge',
                $e->getFile() . ' ' . $e->getMessage(),
                sprintf(
                    'the buffered path failed with "%s", which did not originate in RelayProxyBridge — so '
                    . 'it is not evidence that the request got past the streaming guard and reached the '
                    . 'tunnel boundary.',
                    $e->getMessage(),
                ),
            );

            return;
        }

        self::assertNotSame(
            'mcp.streaming_unsupported',
            $code,
            'a BUFFERED path was refused by the streaming guard, so that guard is refusing '
            . 'everything and the 501 asserted above proves nothing.',
        );
    }

    /**
     * The proxy's browse-scope gate applies to the MCP path — a path outside
     * `BROWSE_SCOPE_ALLOWLIST` is refused, on an OWNED server with a LIVE relay.
     *
     * This is the "no second route to the tunnel" assertion. If a tool ever
     * reached {@see RelayProxyBridge} by some path other than
     * {@see ServerProxyController::proxy()}, everything
     * `BROWSE_SCOPE_ALLOWLIST` / `SCOPE_DENY_PATTERNS` closes would silently
     * re-open. Every refusal condition in the sibling isolation suite (404
     * unknown, 403 not-owned, 503 relay-down) fires BEFORE the allowlist is
     * consulted, so none of them can see this gate. This one can: the server is
     * owned and the relay is up, so the allowlist is the only thing left to say
     * no.
     */
    public function testAPathOutsideTheBrowseAllowlistIsRefusedOnTheMcpPath(): void
    {
        $outcome = $this->context()->proxyGet(self::SERVER_OF_A, '/api/v1/admin/users');

        self::assertSame(403, $outcome['status']);
        self::assertSame(
            'proxy.scope_denied',
            $outcome['payload']['code'] ?? null,
            'an MCP tool reached a path the relay browse allowlist does not cover. Either the '
            . 'allowlist is not being consulted on this path, or it has been widened.',
        );
    }

    /**
     * The discriminating half: the paths the SHIPPED tools actually forward must
     * be INSIDE the allowlist.
     *
     * Without this, the refusal above would be satisfied by an allowlist that
     * refused everything — and the whole MCP tool set would be dead while its
     * tests stayed green. Each of these must get PAST the allowlist and reach
     * the uninitialised bridge, which throws.
     *
     */
    #[DataProvider('shippedToolPathProvider')]
    public function testThePathsTheShippedToolsForwardAreInsideTheBrowseAllowlist(
        string $path,
    ): void {
        try {
            $outcome = $this->context()->proxyGet(self::SERVER_OF_A, $path);
        } catch (\Error) {
            // Reached the tunnel boundary => the allowlist admitted it.
            $this->addToAssertionCount(1);

            return;
        }

        self::assertNotSame(
            'proxy.scope_denied',
            $outcome['payload']['code'] ?? null,
            sprintf(
                '"%s" is forwarded by a shipped MCP tool but the relay browse allowlist refuses it, so '
                . 'that tool can never succeed against any server.',
                $path,
            ),
        );
    }

    /**
     * The forward paths of the four proxying tools, restated here rather than
     * read back out of the tool classes — a check derived from its subject
     * self-adjusts with it and could never disagree.
     *
     * @return array<string, array{0: string}>
     */
    public static function shippedToolPathProvider(): array
    {
        return [
            'list_libraries' => ['/api/v1/libraries'],
            'search_media' => ['/api/v1/media/search'],
            'get_media' => ['/api/v1/media/media-1'],
            'get_playback_info' => ['/api/v1/media/media-1/playback-info'],
        ];
    }

    /**
     * Fixture guard: the path used above must really be classified as streaming
     * by the production controller, and the control path must really not be.
     * If both were buffered, the first test could only ever have been vacuous.
     */
    public function testTheFixturePathsAreClassifiedAsThisFileAssumes(): void
    {
        $isStreaming = (new ReflectionClass(ServerProxyController::class))->getMethod('isStreamingPath');

        $controller = $this->proxyController();
        self::assertTrue(
            $isStreaming->invoke($controller, 'GET', '/media/media-1/stream'),
            'the proxy does not treat /media/{id}/stream as a streaming path, so the 501 test above '
            . 'is not exercising the streaming branch at all.',
        );
        self::assertFalse(
            $isStreaming->invoke($controller, 'GET', '/api/v1/libraries'),
            'the control path is ALSO streaming, so it is not a control.',
        );
    }

    // ------------------------------------------------------------------
    // S63: proxyPost() — the write verb
    // ------------------------------------------------------------------

    /**
     * A POST to a path outside `BROWSE_SCOPE_PATTERNS['POST']` is refused, on an
     * OWNED server with a LIVE relay.
     *
     * Same reasoning as the GET test above, and it matters more here: there is
     * NO POST key in `BROWSE_SCOPE_ALLOWLIST` at all, so every writable path is
     * a fully-anchored per-action pattern. If a write could reach the tunnel by
     * any other route, that whole design would be decoration.
     *
     */
    #[DataProvider('deniedWritePathProvider')]
    public function testAPostOutsideTheWriteAllowlistIsRefused(string $path): void
    {
        $outcome = $this->context()->proxyPost(self::SERVER_OF_A, $path, ['position_ms' => 1]);

        self::assertSame(403, $outcome['status'], "POST {$path} reached the relay");
        self::assertSame('proxy.scope_denied', $outcome['payload']['code'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deniedWritePathProvider(): array
    {
        return [
            // A path that is a legitimate READ — proving the GET allowlist does
            // not leak into the write map.
            'a GET-allowlisted browse path' => ['/api/v1/libraries'],
            'a GET-allowlisted media path' => ['/api/v1/media/media-1'],
            // The two cast/DLNA session STARTs S63 deliberately does not open.
            'the chromecast session start' => ['/api/v1/cast/devices/dev-1/cast'],
            'the dlna playTo session start' => ['/api/v1/dlna/renderers/dev-1/play'],
            // Privileged surface.
            'an admin path' => ['/api/v1/admin/users'],
            'a library scan trigger' => ['/api/v1/libraries/lib-1/scan'],
        ];
    }

    /**
     * The discriminating half: the paths `playback_control` forwards DO get
     * past the write allowlist and reach the tunnel boundary.
     *
     * Without this, the refusals above would be satisfied by a write map that
     * refused everything, and the tool would be dead while its tests stayed
     * green.
     *
     */
    #[DataProvider('playbackControlWritePathProvider')]
    public function testThePathsPlaybackControlWritesAreInsideTheWriteAllowlist(string $path): void
    {
        try {
            $outcome = $this->context()->proxyPost(self::SERVER_OF_A, $path, []);
        } catch (\Error) {
            // Reached the uninitialised bridge => the allowlist admitted it.
            $this->addToAssertionCount(1);

            return;
        }

        self::assertNotSame(
            'proxy.scope_denied',
            $outcome['payload']['code'] ?? null,
            sprintf('"%s" is forwarded by playback_control but the write allowlist refuses it.', $path),
        );
    }

    /**
     * Restated here rather than read out of {@see \Phlix\Hub\Mcp\Tools\PlaybackControlTool},
     * because a check derived from its subject self-adjusts with it.
     *
     * @return array<string, array{0: string}>
     */
    public static function playbackControlWritePathProvider(): array
    {
        return [
            'chromecast play' => ['/api/v1/cast/devices/dev-1/play'],
            'chromecast pause' => ['/api/v1/cast/devices/dev-1/pause'],
            'chromecast stop' => ['/api/v1/cast/devices/dev-1/stop'],
            'chromecast seek' => ['/api/v1/cast/devices/dev-1/seek'],
            'dlna pause' => ['/api/v1/dlna/renderers/dev-1/pause'],
            'dlna stop' => ['/api/v1/dlna/renderers/dev-1/stop'],
            'dlna seek' => ['/api/v1/dlna/renderers/dev-1/seek'],
        ];
    }

    /**
     * `proxyPost()` runs as the TOKEN's user, exactly as `proxyGet()` does — a
     * write cannot be aimed at somebody else's server.
     *
     * The refusal asserted is the proxy's 404 `server.not_found`: in this
     * harness the id has no `servers` row, and since M-HUB-27 the ownership arm
     * answers that same byte-identical shape anyway, so the write path can
     * distinguish nothing more than the read path could.
     */
    public function testAPostToAnotherUsersServerIsRefusedByOwnership(): void
    {
        $outcome = $this->context()->proxyPost(
            'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            '/api/v1/cast/devices/dev-1/pause',
            [],
        );

        self::assertSame(404, $outcome['status'], 'an unknown server must not be reachable by a write.');
        self::assertSame('server.not_found', $outcome['payload']['code'] ?? null);
    }

    /**
     * The streaming backstop covers the write verb too.
     *
     * `proxyGet()` and `proxyPost()` share one private `relay()`, deliberately,
     * so the guard cannot apply to one verb and not the other. Asserted rather
     * than argued: `/media/{id}/stream` is GET-only in the scope maps, so a
     * POST to it is refused by the SCOPE gate first — which is itself the
     * stronger answer, and is what this pins.
     */
    public function testAPostToAStreamingFamilyNeverReachesTheProducerPath(): void
    {
        $outcome = $this->context()->proxyPost(self::SERVER_OF_A, '/media/media-1/stream', []);

        self::assertContains(
            $outcome['payload']['code'] ?? null,
            ['proxy.scope_denied', 'mcp.streaming_unsupported'],
            'a POST to a byte-streaming family produced neither a scope refusal nor the streaming '
            . 'backstop, which means it was answered with an empty success.',
        );
        self::assertGreaterThanOrEqual(400, $outcome['status']);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * S-identity-017 (finding hub-identity-020): the reply-decode helper rides
     * the shared depth-capped seam. Over-nesting (the rethrown structural
     * class) takes the SAME raw-passthrough arm as an unparseable body — these
     * are hub-side replies and losing the server's own bytes is the worse
     * failure — while a well-nested object still decodes normally. The seam
     * must never let a `JsonException` escape `decode()` into a tool call.
     */
    public function testTheReplyDecoderKeepsOverNestedAndMalformedBodiesAsRawBytes(): void
    {
        $decode = new ReflectionMethod(McpToolContext::class, 'decode');

        // 512 bracket levels need a depth argument of 513; the seam's ceiling
        // is Json::MAX_INBOUND_DEPTH (512), so this trips it.
        $deep = str_repeat('[', 512) . str_repeat(']', 512);
        $deepResponse = new Response();
        $deepResponse->statusCode = 502;
        $deepResponse->body = $deep;
        /** @var array{status: int, payload: array<array-key, mixed>} $deepOutcome */
        $deepOutcome = $decode->invoke(null, $deepResponse);
        self::assertSame(502, $deepOutcome['status']);
        self::assertSame(['raw' => $deep], $deepOutcome['payload']);

        // Control 1: an honest malformed body keeps the pre-seam raw arm.
        $garbage = new Response();
        $garbage->statusCode = 502;
        $garbage->body = '<html>gateway exploded</html>';
        self::assertSame(
            ['status' => 502, 'payload' => ['raw' => '<html>gateway exploded</html>']],
            $decode->invoke(null, $garbage),
        );

        // Control 2: a well-nested object still decodes — the refusal above
        // was the depth, not the seam swallowing everything.
        $good = new Response();
        $good->statusCode = 200;
        $good->body = '{"ok":true}';
        self::assertSame(['status' => 200, 'payload' => ['ok' => true]], $decode->invoke(null, $good));
    }

    private function context(): McpToolContext
    {
        return new McpToolContext(
            new McpToken('token-row-1', self::USER_A, McpScopes::all()),
            $this->proxyController(),
            new ServerListController($this->createMock(ServerInfoHandler::class)),
            '203.0.113.7',
        );
    }

    /**
     * The real proxy controller, owning the server, with an ACTIVE relay — so
     * the request gets past the 503 and reaches the streaming/buffered fork.
     */
    private function proxyController(): ServerProxyController
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getOwnerAndStatus')->willReturnCallback(
            static function (string $serverId): ?array {
                if ($serverId !== self::SERVER_OF_A) {
                    return null;
                }

                return [
                    'userId' => self::USER_A,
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
        $sessions->method('activeUserStreams')->willReturn(0);
        $sessions->method('getUserThrottleBps')->willReturn(0);

        return new ServerProxyController(
            $serverInfo,
            (new ReflectionClass(RelayProxyBridge::class))->newInstanceWithoutConstructor(),
            $this->createMock(StructuredLogger::class),
            $sessions,
            new RateLimiter(60, 600, 1000),
        );
    }
}
