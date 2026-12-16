<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\SyncPlay;

use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Relay\WebSocketCloseFrame;
use Phlix\Hub\SyncPlay\SyncPlayRelayWorker;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\Relay\RecordingMountLimiter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;
use Workerman\Connection\TcpConnection;
use Workerman\MySQL\Connection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Protocols\Websocket;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_first;
use function array_keys;
use function array_reverse;
use function count;
use function file_get_contents;
use function hash;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function round;
use function sprintf;
use function substr_count;
use function token_get_all;

use const T_COMMENT;
use const T_DOC_COMMENT;

/**
 * Unit tests for {@see SyncPlayRelayWorker} — the SyncPlay relay path (:8804).
 *
 * Covers the three HB-3.2 acceptance criteria:
 *   1. auth-required   — an unauthenticated/bad-token connect is CLOSED.
 *   2. ownership-scope  — two authenticated clients on DIFFERENT (server_id,
 *      owner) that pick the SAME friendly room name do NOT share a room; a
 *      playback broadcast from one is NEVER delivered to the other. (This is
 *      the security guard; it FAILS against the pre-fix raw-key code.)
 *   3. legitimate-flow — two authenticated clients on the SAME server/owner in
 *      the same room DO share it and receive each other's playback control.
 *
 * The worker authenticates in `onWebSocketConnect` from the relay token carried
 * on the upgrade request's `Authorization: Bearer` header or its
 * `Sec-WebSocket-Protocol: bearer, <token>` subprotocol — extracted by the
 * SHARED {@see ClientRelayWorker::extractClientToken()} — then validates it via
 * {@see ClientRelayTokenService} and re-confirms ownership via
 * {@see ServerInfoHandler}, mirroring {@see ClientRelayWorker}.
 *
 * ⚠ S237: these tests previously authenticated by writing `$_GET['token']` by
 * hand. That made them GREEN against production code that could never work —
 * Workerman 5 never populates `$_GET`, so the real `:8804` connect path read
 * `null` every time and rejected every client. The upgrade request is now built
 * from raw request text, so the carrier under test is the carrier in production.
 *
 * @package Phlix\Hub\Tests\Unit\SyncPlay
 */
final class SyncPlayRelayWorkerTest extends TestCase
{
    // LoggerFactory's static $configPath/$loggers are process-global; the trait
    // snapshots them before setUp() and restores them after tearDown().
    use LoggerFactoryIsolation;

    /**
     * S355 — lane token, code-resident, and deliberately used AS the relay token
     * in the negotiation proof below: it is the leak canary. If the hub ever puts
     * the credential in its own 101 response, this exact string shows up in the
     * raw response bytes that test captures, and the test says so out loud.
     */
    private const S355_NEGOTIATION_PROBE_TOKEN = 'S355SUBPROTOX7S6';

    private string $tmpDir;

    /**
     * Map of token_hash (sha256 of the plaintext token) => bound
     * {user_id, server_id} the fake token-lookup query treats as ACTIVE.
     *
     * @var array<string, array{user_id: string, server_id: string}>
     */
    private array $validTokens = [];

    /**
     * Map of server_id => owning user_id used by the fake ServerInfoHandler.
     *
     * @var array<string, string>
     */
    private array $serverOwners = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Process-global static room/client maps: reset so a prior test cannot
        // leak state into this one.
        SyncPlayRelayWorker::reset();

        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-syncplay-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);

        // Point the static LoggerFactory at a real temp file so tests can
        // read back what the workers logged (e.g. the limiter fail-open
        // announcement below); it never leaves this directory, which the
        // tearDown wipes.
        $loggerConfig = $this->tmpDir . '/logger.php';
        file_put_contents(
            $loggerConfig,
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $this->tmpDir . "/capture.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($loggerConfig);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        SyncPlayRelayWorker::reset();
        LoggerFactory::reset();

        $files = glob($this->tmpDir . '/*');
        if ($files !== false) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    // ---- AC1: auth-required ----------------------------------------------

    public function testConnectWithNoTokenIsRejected(): void
    {
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $request = $this->makeUpgradeRequest('/syncplay/server-a');

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect($connection, $request);
        $this->assertRejectedWithCloseFrame($connection, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);

        // No client should have been registered for an unauthenticated connect.
        self::assertSame(0, SyncPlayRelayWorker::getActiveConnectionCount());
    }

    public function testConnectWithInvalidTokenIsRejected(): void
    {
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $request = $this->makeUpgradeRequest('/syncplay/server-a', 'never-minted');

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect($connection, $request);
        $this->assertRejectedWithCloseFrame($connection, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);

        self::assertSame(0, SyncPlayRelayWorker::getActiveConnectionCount());
    }

    /**
     * S237 — a token presented in the QUERY STRING must NOT authenticate.
     *
     * This is the behavioural half of the S237 pin (the source-level half is
     * `RelayWorkerQueryStringCredentialTest`, which holds the whole worker set).
     * The token used here is genuinely VALID: it is minted, bound to this server
     * and this owner, and the very same string authenticates in
     * `testTheSanctionedCarriersAuthenticate()` below. The ONLY difference is
     * where it rides. So a green here means "the query carrier is refused",
     * not "this token was bad" — the two stories are separated by construction.
     */
    public function testATokenInTheQueryStringDoesNotAuthenticate(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $request = $this->makeUpgradeRequest('/syncplay/server-a', 'token-a', 'query');

        // Control: the query string really does carry the token — otherwise this
        // test would pass simply because nothing was presented at all.
        self::assertSame('token-a', $request->get('token'), 'control: token is in the query string');

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect($connection, $request);
        $this->assertRejectedWithCloseFrame($connection, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);

        self::assertSame(
            0,
            SyncPlayRelayWorker::getActiveConnectionCount(),
            'S237: a relay token in the query string authenticated a SyncPlay client',
        );
    }

    /**
     * M-HUB-17 — a malformed dial path (no `server_id` segment) answers with the
     * REAL WS close code 1011 (do-not-retry), not the silent 1006. 1013 would
     * invite a reconnect loop against a failure only fixed by correcting the
     * URL — the same doctrine `ClientMountController` records at its 1011 site.
     */
    public function testConnectWithMissingServerIdDeliversRealDoNotRetryCloseCode(): void
    {
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect($connection, $this->makeUpgradeRequest('/syncplay'));

        $this->assertRejectedWithCloseFrame($connection, SyncPlayRelayWorker::CLOSE_DO_NOT_RETRY);
        self::assertSame(0, SyncPlayRelayWorker::getActiveConnectionCount());
    }

    /**
     * M-HUB-17 — an auth refusal delivers 4401 to a subprotocol-carrier client
     * too, and — unlike the pre-port `close('', true)` — through the same
     * two-phase path the :8802/:8803 lanes ship: the 101 completes, the close
     * frame follows. The S355 no-echo law still holds (asserted by
     * {@see testRejectedConnectDoesNotEchoASubprotocol()}).
     */
    public function testAuthRefusalDeliversRealUnauthorizedCloseCode(): void
    {
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect(
            $connection,
            $this->makeUpgradeRequest('/syncplay/server-a', 'expired-or-foreign', 'header'),
        );

        $this->assertRejectedWithCloseFrame($connection, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);
    }

    // ---- M-HUB-37: pre-auth connect limiter (WS close 1013) ---------------

    /**
     * Minors campaign M-HUB-37: the :8804 connect path must throttle inbound
     * upgrades by REAL client IP *before* the auth path, because every attempt
     * there costs two SQL queries (the relay-token `SELECT` plus the ownership
     * probe). A max=2 limiter therefore lets one no-token connect through to
     * the 4401 auth refusal and answers the second with 1013 — the throttle
     * code, never the auth code — proving the gate short-circuits ahead of the
     * credential path. After the window elapses the same IP is admitted to the
     * auth gate again (the budget is a window, not a ban).
     */
    public function testConnectLimiterTripsAheadOfTheAuthPathThenResets(): void
    {
        $this->setServerOwner('server-a', 'user-a');

        $now = 1_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $worker = new SyncPlayRelayWorker(
            SyncPlayRelayWorker::DEFAULT_PORT,
            1,
            $this->buildContainer(new RateLimiter(60, 2, 10000, $clock)),
        );
        $request = $this->makeUpgradeRequest('/syncplay/server-a');

        // Attempt 1: inside the budget → reaches the auth gate → 4401.
        $first = $this->makeConnectionFrom('198.51.100.5');
        $worker->onWebSocketConnect($first, $request);
        $this->assertRejectedWithCloseFrame($first, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);

        // Attempt 2: budget spent → 1013 (throttled). The auth gate is never
        // reached, so the 4401 signal is absent by construction.
        $second = $this->makeConnectionFrom('198.51.100.5');
        $worker->onWebSocketConnect($second, $request);
        $this->assertRejectedWithCloseFrame($second, SyncPlayRelayWorker::CLOSE_TRY_AGAIN_LATER);

        self::assertSame(0, SyncPlayRelayWorker::getActiveConnectionCount());

        // Past the window the same IP is budgeted afresh → back to the auth
        // gate (4401, not 1013).
        $now += 61;
        $reconnected = $this->makeConnectionFrom('198.51.100.5');
        $worker->onWebSocketConnect($reconnected, $request);
        $this->assertRejectedWithCloseFrame($reconnected, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);
    }

    /**
     * The throttle is a per-IP budget, not a global one: a flood from one
     * address must not lock the household's other devices out of the surface.
     * With max=2, the second attempt from `198.51.100.5` trips while the first
     * from a different IP still reaches the auth gate.
     */
    public function testConnectLimiterBucketsPerIp(): void
    {
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(
            SyncPlayRelayWorker::DEFAULT_PORT,
            1,
            $this->buildContainer(new RateLimiter(60, 2)),
        );
        $request = $this->makeUpgradeRequest('/syncplay/server-a');

        $aggressor = $this->makeConnectionFrom('198.51.100.5');
        $worker->onWebSocketConnect($aggressor, $request);
        $this->assertRejectedWithCloseFrame($aggressor, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);

        $neighbour = $this->makeConnectionFrom('198.51.100.6');
        $worker->onWebSocketConnect($neighbour, $request);
        $this->assertRejectedWithCloseFrame($neighbour, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);

        $overBudget = $this->makeConnectionFrom('198.51.100.5');
        $worker->onWebSocketConnect($overBudget, $request);
        $this->assertRejectedWithCloseFrame($overBudget, SyncPlayRelayWorker::CLOSE_TRY_AGAIN_LATER);
    }

    /**
     * Behind the managed install's loopback HAProxy the raw peer IS the proxy,
     * so a peer-keyed budget would collapse every client into one bucket and
     * turn the guard into a self-DoS lever. The limiter must key on the REAL
     * client — the rightmost untrusted `X-Forwarded-For` hop — never on the
     * loopback peer and never on the client-controlled leftmost entry (the
     * HB-4.6f law, restated here for :8804).
     */
    public function testConnectLimiterKeysOnRealClientIpBehindLoopbackProxy(): void
    {
        $this->setServerOwner('server-a', 'user-a');

        $limiter = new RecordingMountLimiter();
        $worker = new SyncPlayRelayWorker(
            SyncPlayRelayWorker::DEFAULT_PORT,
            1,
            $this->buildContainer($limiter),
        );
        $request = $this->makeUpgradeRequest('/syncplay/server-a', null, 'header', null, [
            'X-Forwarded-For' => '198.51.100.66, 203.0.113.50',
        ]);

        $connection = $this->makeConnectionFrom('127.0.0.1');
        $worker->onWebSocketConnect($connection, $request);

        self::assertSame(
            ['syncplay_mount:203.0.113.50'],
            $limiter->hits,
            'the :8804 budget must key on the resolved real client',
        );
        self::assertNotContains('syncplay_mount:127.0.0.1', $limiter->hits);
        self::assertNotContains('syncplay_mount:198.51.100.66', $limiter->hits);
    }

    /**
     * An UNRESOLVABLE limiter fails OPEN (unlimited), exactly like the :8803
     * mount gate: the limiter is a cost cap, not an authorization gate, so a
     * container outage must degrade to "no throttle" — never to a closed
     * surface and never to an exception escaping the connect hook (which in a
     * resident worker would take the whole :8804 process down).
     */
    public function testConnectLimiterFailsOpenWhenTheProfileIsUnresolvable(): void
    {
        $this->setServerOwner('server-a', 'user-a');
        $this->grantToken('token-a', 'user-a', 'server-a');

        // No limiter registered at all → get(SYNCPLAY_MOUNT) throws inside
        // resolveMountLimiter() → null → the hook is unlimited.
        $worker = new SyncPlayRelayWorker(
            SyncPlayRelayWorker::DEFAULT_PORT,
            1,
            $this->buildContainer(),
        );

        /** @var list<string> $sink */
        $sink = [];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $connection = $this->makeRecordingConnection($sink);
            $this->connect($worker, $connection, '/syncplay/server-a', 'token-a');
        }

        self::assertSame(
            5,
            SyncPlayRelayWorker::getActiveConnectionCount(),
            'an unavailable limiter must not refuse any connect',
        );

        // hub-once-010: the fail-open is loud exactly once — five connects
        // through an unresolvable profile must produce ONE warning, never a
        // silent unlimited hook and never a line-per-connection stampede.
        $log = is_file($this->tmpDir . '/capture.log')
            ? (string) file_get_contents($this->tmpDir . '/capture.log')
            : '';
        self::assertSame(
            1,
            substr_count($log, 'SyncPlay connect rate limiter unresolvable'),
            'the fail-open warning must be announced exactly once across repeated connects',
        );
        self::assertStringContainsString('failing OPEN', $log);
        self::assertStringContainsString(
            sprintf('"profile":"%s"', RateLimitProfiles::SYNCPLAY_MOUNT),
            $log,
        );
    }

    /**
     * S237 — both sanctioned carriers authenticate, using the SAME token the
     * query-string case above is refused with.
     *
     */
    #[DataProvider('sanctionedCarriers')]
    public function testTheSanctionedCarriersAuthenticate(string $carrier): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sink = [];
        $connection = $this->makeRecordingConnection($sink);

        $this->connect($worker, $connection, '/syncplay/server-a', 'token-a', $carrier);

        self::assertSame(
            1,
            SyncPlayRelayWorker::getActiveConnectionCount(),
            "the {$carrier} carrier failed to authenticate a valid relay token",
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sanctionedCarriers(): iterable
    {
        yield 'Authorization: Bearer' => ['header'];
        yield 'Sec-WebSocket-Protocol: bearer' => ['subprotocol'];
    }

    // ---- S355: the 101 must echo the negotiated subprotocol ---------------

    /**
     * S355 — THE NEGOTIATION PROOF, against the REAL Workerman handshake path.
     *
     * The named blind spot this closes: S237 proved the hub could EXTRACT the
     * token from the `Sec-WebSocket-Protocol: bearer, <token>` carrier, and the
     * first S355 test proved the callback pokes a property — but nothing ever
     * proved what the CLIENT actually receives on the wire. RFC 6455 negotiation
     * is a wire behaviour, so it is pinned as one: this test feeds the raw
     * upgrade bytes through Workerman's own `Websocket::dealHandshake()` — the
     * exact function the live `websocket://` protocol calls — and asserts on the
     * raw 101 that dealHandshake composes and writes to the socket
     * (`send($handshakeMessage, true)`), after it has invoked the connect
     * callback and appended `$connection->headers` to the response
     * (vendor/workerman/workerman/src/Protocols/Websocket.php:437-456).
     *
     * Two wire facts must hold for the S298 ui carrier
     * `new WebSocket(url, ['bearer', token])` to open instead of aborting 1006:
     *
     *  1. the 101 carries `Sec-WebSocket-Protocol` naming ONE protocol-id the
     *     client offered (RFC 6455 §4.1/§4.2.2 — the WHATWG WebSocket API fails
     *     the connection outright when the client requested subprotocols and the
     *     server selected none); the hub's protocol is `bearer`, so the echo is
     *     verbatim `bearer`.
     *  2. the 101 NEVER carries the relay token. A credential is not a
     *     protocol-id: echoing it answers the negotiation with a secret, puts
     *     that secret into every response log / middlebox on the path, and is
     *     exactly what the S2b/S237 line of work removed from the QUERY string —
     *     it must not reappear in a RESPONSE header.
     *
     * This FAILS against the pre-fix code, which echoes the token itself
     * (`['Sec-WebSocket-Protocol: ' . $token]`): assertion 1 reddens because the
     * 101 names `S355SUBPROTOX7S6` and not `bearer`, and assertion 2 reddens
     * because the same string is the credential — the canary fires.
     */
    public function testRealHandshakeEchoesTheBearerProtocolIdAndNeverTheToken(): void
    {
        $this->grantToken(self::S355_NEGOTIATION_PROBE_TOKEN, 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $raw101 = $this->captureHandshakeBytes(
            $worker,
            "GET /syncplay/server-a HTTP/1.1\r\n"
            . "Host: hub.example.com\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . 'Sec-WebSocket-Protocol: bearer, ' . self::S355_NEGOTIATION_PROBE_TOKEN . "\r\n"
            . "\r\n",
        );

        // Control: the negotiation ran on a real handshake, i.e. this is the 101
        // a client would parse — not an empty capture passing by absence.
        self::assertStringStartsWith(
            "HTTP/1.1 101 Switching Protocol\r\n",
            $raw101,
            'S355: the Workerman handshake path did not write a 101 — the capture is not the wire.',
        );
        self::assertStringContainsString(
            'Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
            $raw101,
            'S355: control — the 101 must carry the standard accept for the fixed sample key.',
        );

        // (1) the selected protocol-id, exactly as offered, on its own header line.
        self::assertStringContainsString(
            "Sec-WebSocket-Protocol: bearer\r\n",
            $raw101,
            "S355: the 101 did not echo the `bearer` protocol-id the client offered; a strict"
            . " client aborts (1006). Raw 101 as sent to the socket:\n" . $raw101,
        );

        // (2) the credential never rides the response.
        self::assertStringNotContainsString(
            self::S355_NEGOTIATION_PROBE_TOKEN,
            $raw101,
            'S355: the 101 echoed the relay TOKEN as a protocol-id. A credential is not a'
            . ' subprotocol (RFC 6455 §4.2.2) and must never appear in a hub response.'
            . " Raw 101 as sent to the socket:\n" . $raw101,
        );

        // And the client still authenticated (the echo is not bought by rejecting).
        self::assertSame(1, SyncPlayRelayWorker::getActiveConnectionCount());
    }

    /**
     * S355 — a client that authenticated via `Authorization: Bearer` while also
     * offering the `bearer` protocol-id receives the echo: the client DID make
     * that negotiation (the offer is on the upgrade request), so selecting it is
     * legal and required — a WHATWG client that lists protocols and gets none
     * back fails the connection whatever carried the credential.
     */
    public function testRealHandshakeEchoesBearerWhenOfferedAlongsideHeaderAuth(): void
    {
        $this->grantToken(self::S355_NEGOTIATION_PROBE_TOKEN, 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $raw101 = $this->captureHandshakeBytes(
            $worker,
            "GET /syncplay/server-a HTTP/1.1\r\n"
            . "Host: hub.example.com\r\n"
            . "Authorization: Bearer " . self::S355_NEGOTIATION_PROBE_TOKEN . "\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . "Sec-WebSocket-Protocol: bearer\r\n"
            . "\r\n",
        );

        self::assertStringContainsString("HTTP/1.1 101 Switching Protocol\r\n", $raw101);
        self::assertStringContainsString(
            "Sec-WebSocket-Protocol: bearer\r\n",
            $raw101,
            "S355: `bearer` was offered, so the 101 must select it. Raw 101:\n" . $raw101,
        );
        self::assertStringNotContainsString(
            self::S355_NEGOTIATION_PROBE_TOKEN,
            $raw101,
            'S355: the credential must never ride the 101, whatever carrier authenticated it.'
            . " Raw 101:\n" . $raw101,
        );
    }

    /**
     * S355 — the hub supports exactly one subprotocol. A client offering only
     * protocols the hub does not speak must get NO echo: selecting a protocol-id
     * the client never offered is an RFC 6455 §4.1 violation, and the strict
     * client answers one with the very 1006 this step exists to remove. The
     * connection itself stays up for tolerant clients (relay semantics
     * unchanged); only the negotiation answer is withheld.
     */
    public function testRealHandshakeWithForeignSubprotocolOfferGetsNoEcho(): void
    {
        $this->grantToken(self::S355_NEGOTIATION_PROBE_TOKEN, 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $raw101 = $this->captureHandshakeBytes(
            $worker,
            "GET /syncplay/server-a HTTP/1.1\r\n"
            . "Host: hub.example.com\r\n"
            . "Authorization: Bearer " . self::S355_NEGOTIATION_PROBE_TOKEN . "\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . "Sec-WebSocket-Protocol: chat, superchat\r\n"
            . "\r\n",
        );

        self::assertStringContainsString("HTTP/1.1 101 Switching Protocol\r\n", $raw101);
        self::assertStringNotContainsString(
            'Sec-WebSocket-Protocol:',
            $raw101,
            'S355: the hub echoed a protocol the client never offered. Raw 101:\n' . $raw101,
        );
        self::assertStringNotContainsString(self::S355_NEGOTIATION_PROBE_TOKEN, $raw101);
    }

    /**
     * S355 — drive the RAW upgrade bytes through Workerman's own handshake
     * composer and return the exact bytes it writes to the socket.
     *
     * Nothing here re-implements the 101: `Websocket::dealHandshake()` is the
     * public static entry the live `websocket://` protocol uses, so the callback
     * fires with a real {@see WorkermanRequest} parsed from the same text, and
     * the returned string is the response a browser would parse. The mock exists
     * only to capture writes and to stand in for the socket the vendor path
     * already validated elsewhere.
     */
    private function captureHandshakeBytes(SyncPlayRelayWorker $worker, string $rawUpgrade): string
    {
        $connection = $this->createMock(TcpConnection::class);

        // What dealHandshake() requires of a live connection: the per-connection
        // frame state it initialises (context) and the callback slot it invokes
        // FIRST (the connection-level handler; the worker-level one is what
        // SyncPlayRelayWorker::start() wires in production, and Application code
        // paths here would only dereference $connection->worker, which the mock
        // has none of).
        $connection->context = new stdClass();
        $relayConnect = static function (TcpConnection $conn, WorkermanRequest $request) use ($worker): void {
            $worker->onWebSocketConnect($conn, $request);
        };
        $connection->onWebSocketConnect = $relayConnect;
        $connection->onWebSocketConnected = static function (): void {
        };

        $written = '';
        $connection->method('send')->willReturnCallback(
            static function (mixed $data, bool $raw = false) use (&$written): bool {
                if (is_string($data)) {
                    $written .= $data;
                }
                return true;
            },
        );

        Websocket::dealHandshake($rawUpgrade, $connection);

        return $written;
    }

    /**
     * S355 — the callback-level half of the negotiation: what the worker puts on
     * `$connection->headers` is exactly the single header line Workerman appends
     * to the 101. The wire-level proof is
     * {@see testRealHandshakeEchoesTheBearerProtocolIdAndNeverTheToken()}, which
     * drives `Websocket::dealHandshake()` itself; this one pins the value so a
     * regression names the property, not just the bytes.
     *
     * ⚠ CORRECTED FROM THE FIRST S355 FIX. The prior implementation echoed the
     * client's TOKEN (`Sec-WebSocket-Protocol: <token>`) and this test asserted
     * it. That is wrong on its own terms: a credential is not a protocol-id, the
     * hub implements no such protocol (§4.2.2 permits only one the server
     * supports), and echoing it republishes a live relay token on the response
     * wire — the exact exposure S2b/S237 removed from the query string. The AC's
     * "single `bearer` token form" is the single RFC 7230 protocol-id `bearer`,
     * not a bearer token. So the echo is `bearer`.
     */
    public function testAuthenticatedSubprotocolConnectEchoesTheNegotiatedSubprotocol(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect(
            $connection,
            $this->makeUpgradeRequest('/syncplay/server-a', 'token-a', 'subprotocol'),
        );

        // The client authenticated (control: the very same token/carrier
        // combination is asserted to authenticate by
        // testTheSanctionedCarriersAuthenticate).
        self::assertSame(1, SyncPlayRelayWorker::getActiveConnectionCount());

        // And the 101 must echo the ONE protocol-id the hub speaks and the
        // client offered — never the credential that rode the same header.
        self::assertSame(
            ['Sec-WebSocket-Protocol: bearer'],
            $connection->headers,
            'S355: the 101 must echo the offered `bearer` protocol-id, and only that.',
        );
        self::assertStringNotContainsString(
            'token-a',
            implode('|', $connection->headers),
            'S355: the relay token must never be echoed as a subprotocol.',
        );
    }

    /**
     * S355 — the echo is a NEGOTIATION answer: a client that authenticated via
     * `Authorization: Bearer` never offered a subprotocol, and echoing one
     * would answer a negotiation the client never made. Strict clients reject
     * a server-selected protocol they did not offer (RFC 6455 §4.1), so this
     * must stay empty or the header carrier (roku/mobile — the S298 wire-proof
     * carrier) would start failing the handshake.
     */
    public function testAuthorizationHeaderConnectDoesNotEchoASubprotocol(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect(
            $connection,
            $this->makeUpgradeRequest('/syncplay/server-a', 'token-a', 'header'),
        );

        self::assertSame(1, SyncPlayRelayWorker::getActiveConnectionCount());
        self::assertSame(
            [],
            $connection->headers,
            'S355: no subprotocol was offered, so none may be echoed',
        );
    }

    /**
     * S355 — a REJECTED connect must not echo anything. Since the M-HUB-17 port
     * of the L-4 discipline, a pre-upgrade rejection COMPLETES the `101` before
     * sending the close frame (a close code cannot ride a socket still in HTTP),
     * so this guarantee matters more than it used to: the 101 the client parses
     * must carry no `Sec-WebSocket-Protocol` line naming a protocol the hub
     * never agreed to speak.
     */
    public function testRejectedConnectDoesNotEchoASubprotocol(): void
    {
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect(
            $connection,
            $this->makeUpgradeRequest('/syncplay/server-a', 'never-minted', 'subprotocol'),
        );
        $this->assertRejectedWithCloseFrame($connection, SyncPlayRelayWorker::CLOSE_UNAUTHORIZED);

        self::assertSame(0, SyncPlayRelayWorker::getActiveConnectionCount());
        self::assertSame(
            [],
            $connection->headers,
            'S355: a rejected connect must not echo a subprotocol',
        );
    }

    /**
     * S355 — a client that authenticated via `Authorization: Bearer` while
     * offering only protocols the hub does not speak must receive NO echo:
     * RFC 6455 §4.1 forbids selecting a protocol-id the client did not offer,
     * and a strict client answers such an echo with the very 1006 this fix
     * removes.
     *
     * ⚠ CORRECTED FROM THE FIRST S355 FIX, which offered `bearer` here and
     * asserted silence because the authenticated TOKEN was not in the offer
     * list. The gate is not the token — it is whether the client offered the
     * hub's protocol. `bearer` offered alongside header auth DOES get the echo
     * (pinned at the wire level by
     * {@see testRealHandshakeEchoesBearerWhenOfferedAlongsideHeaderAuth()}); a
     * genuinely foreign list must not.
     */
    public function testAuthHeaderWithUnrelatedSubprotocolOfferGetsNoEcho(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $connection = $this->createMock(TcpConnection::class);
        $worker->onWebSocketConnect(
            $connection,
            $this->makeUpgradeRequest('/syncplay/server-a', 'token-a', 'header', 'chat, superchat'),
        );

        self::assertSame(1, SyncPlayRelayWorker::getActiveConnectionCount());
        self::assertSame(
            [],
            $connection->headers,
            'S355: the client offered no protocol the hub speaks, so none may be echoed',
        );
    }

    // ---- AC2: ownership scoping (the security guard) ---------------------

    /**
     * Two authenticated clients on DIFFERENT (server_id, owner) that pick the
     * SAME friendly room name must NOT share a room. A playback broadcast from
     * one must never reach the other.
     *
     * This FAILS against the pre-fix raw-key code (`self::$rooms['movie-night']`
     * shared across servers/owners), proving cross-user room join was real.
     */
    public function testDifferentServerOwnerSameRoomNameDoNotShareRoom(): void
    {
        // Client A: owns server-a.
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');
        // Client B: owns a DIFFERENT server-b (different owner too).
        $this->grantToken('token-b', 'user-b', 'server-b');
        $this->setServerOwner('server-b', 'user-b');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $sinkB = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connB = $this->makeRecordingConnection($sinkB);

        // Both authenticate + connect on their own server path.
        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $this->connect($worker, $connB, '/syncplay/server-b', 'token-b');

        // Both join the SAME friendly room name.
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        $worker->onMessage($connB, $this->joinFrame('movie-night', 'Bob'));

        // They resolve to two DIFFERENT scoped rooms.
        self::assertSame(2, SyncPlayRelayWorker::getActiveRoomCount());

        // A issues a playback control; it must NEVER reach B.
        $worker->onMessage($connA, $this->playFrame());

        self::assertFalse(
            $this->sinkHasType($sinkB, 'playback_play'),
            'cross-(server_id,owner) playback control leaked into another user\'s room',
        );
    }

    // ---- AC3: legitimate flow --------------------------------------------

    /**
     * Two authenticated clients on the SAME server/owner joining the same room
     * DO share it and receive each other's playback control end-to-end.
     */
    public function testSameServerOwnerSameRoomShareAndReceivePlayback(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a'); // same owner, same server
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $sinkC = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connC = $this->makeRecordingConnection($sinkC);

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');

        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));

        // Both share ONE scoped room.
        self::assertSame(1, SyncPlayRelayWorker::getActiveRoomCount());

        // C should have been notified of A already present via room_state.
        self::assertTrue($this->sinkHasType($sinkC, 'room_state'));

        // A issues a playback control; C (same room) must receive it.
        $worker->onMessage($connA, $this->playFrame());

        self::assertTrue(
            $this->sinkHasType($sinkC, 'playback_play'),
            'legitimate same-server/owner room did not deliver playback control',
        );
    }

    // ---- Audit L-1: includeSelf semantics are the documented ones ---------

    /**
     * Audit L-1 — `client_joined` describes "Another client joined the room"
     * (docs/websockets.md) and must therefore NEVER be echoed to the joiner.
     * The old call site passed an exclude-id together with includeSelf=true and
     * the flag won: the joiner received its own join back as news. Membership
     * for the joiner is `room_state`, nothing else.
     */
    public function testClientJoinedIsNeverEchoedToTheJoiner(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $sinkC = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connC = $this->makeRecordingConnection($sinkC);

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');

        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));

        // The joiner's ONLY room traffic is its own room_state — no client_joined
        // describing itself.
        self::assertSame(
            [],
            $this->sinkFramesOfType($sinkC, 'client_joined'),
            'L-1: the joiner received its own client_joined; the frame means "another client joined".',
        );

        // Control on the OTHER side: the already-present member must get exactly
        // one client_joined, naming the joiner — so C's empty sink above means
        // "exclusion works", not "notification is broken".
        $joined = $this->sinkFramesOfType($sinkA, 'client_joined');
        self::assertCount(1, $joined, 'the present member was not notified of the join');
        $joinerId = $joined[0]['client_id'] ?? null;
        self::assertIsString($joinerId);
        self::assertSame('Carol', $joined[0]['display_name'] ?? null);

        $stateC = $this->firstSinkFrameOfType($sinkC, 'room_state');
        self::assertIsArray($stateC);
        self::assertIsArray($stateC['clients'] ?? null);
        self::assertArrayHasKey(
            $joinerId,
            $stateC['clients'],
            'the joiner is not in its own room_state — the id in the control frame above is wrong',
        );
    }

    /**
     * Audit L-1 — `playback_*` DOES reach the sender, deliberately: the openapi
     * `:8804` direction contract is "broadcast to every client in the same
     * room", so the sender's own frame coming back is the hub's acceptance
     * echo. The pre-fix comment claimed "not the sender" while the flag made it
     * reach everyone; this pins the CHOSEN behaviour, not the old accident.
     */
    public function testPlaybackIsBroadcastToEveryMemberIncludingTheSender(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $sinkC = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connC = $this->makeRecordingConnection($sinkC);

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));

        $stateA = $this->firstSinkFrameOfType($sinkA, 'room_state');
        self::assertIsArray($stateA);
        $senderId = (string) array_key_first((array) $stateA['clients']);

        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));

        $worker->onMessage($connA, $this->playFrame());

        $echoA = $this->firstSinkFrameOfType($sinkA, 'playback_play');
        $echoC = $this->firstSinkFrameOfType($sinkC, 'playback_play');

        self::assertIsArray($echoA, 'L-1: the sender did not receive its own playback broadcast');
        self::assertIsArray($echoC, 'the other member did not receive the playback broadcast');
        self::assertSame($senderId, $echoC['from_client_id'] ?? null, 'server-authoritative sender id missing');
    }

    /**
     * Review Minor 64 — a congested member must be LOUD once, then quiet.
     *
     * C joins through a connection whose send buffer is already over the cap:
     * Workerman's send() answers false (the frame is discarded, not queued).
     * The worker keeps attempting every later frame (no disconnect, no silent
     * self-heal assumption) but the relay log must carry exactly ONE warning
     * for the connection — the inbound throttle's one-warning latch mirrored
     * on the send leg. (Self-healing stays honest: full-state frames restore
     * C's picture on the next broadcast; a window that never reopens is reaped
     * by the M-HUB-18 liveness path, not by this helper.)
     */
    public function testACongestedMemberIsLoggedOnceAndKeptReceivingAttempts(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        // Point the log at a readable file stream (Monolog StreamHandler is
        // unbuffered per record) so the warning COUNT — the actual law — is
        // observable, not just the latch property.
        $logPath = $this->tmpDir . '/congestion-relay.log';
        $fileConfig = $this->tmpDir . '/logger-congestion.php';
        file_put_contents(
            $fileConfig,
            "<?php return ['default' => 'congestion', 'handlers' => ['congestion' => "
            . "['type' => 'stream', 'path' => '" . $logPath . "', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($fileConfig);

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $connA = $this->makeRecordingConnection($sinkA);

        $congestedAttempts = 0;
        $connC = $this->createMock(TcpConnection::class);
        $connC->method('send')->willReturnCallback(
            function (mixed $data) use (&$congestedAttempts): bool {
                if (is_string($data)) {
                    $congestedAttempts++;
                }
                return false; // buffer over cap — vendor discards the frame
            },
        );

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));

        // C's join room_state is the FIRST congested delivery → warning #1.
        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));

        // A plays; the broadcast still ATTEMPTS C (delivery #2) but the latch
        // must keep the log silent about it.
        $worker->onMessage($connA, $this->playFrame());

        self::assertSame(
            2,
            $congestedAttempts,
            'congestion must never make the relay skip later frames for the member',
        );

        $logs = is_file($logPath) ? (string) file_get_contents($logPath) : '';
        self::assertSame(
            1,
            substr_count($logs, 'outbound buffer overflow'),
            'exactly one congestion warning per connection — the latch is the law',
        );

        // A's healthy fan-out is untouched by C's stall.
        self::assertIsArray($this->firstSinkFrameOfType($sinkA, 'playback_play'));
    }

    /**
     * Audit M-2 — `room_state` must carry the room's CURRENT PLAYBACK STATE, not
     * only the member list: the joining client gets the last anchor the room
     * relayed so it can synchronise immediately. A room that has never played
     * anything says so honestly with null.
     */
    public function testRoomStateCarriesNullPlaybackForAFreshRoomAndTheAnchorAfterPlayback(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $sinkC = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connC = $this->makeRecordingConnection($sinkC);

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));

        $fresh = $this->firstSinkFrameOfType($sinkA, 'room_state');
        self::assertIsArray($fresh);
        self::assertArrayHasKey('playback', $fresh, 'M-2: room_state omitted the playback field entirely');
        self::assertNull($fresh['playback'], 'a room that never played must report playback: null, not a fake');

        // A plays something with a position and a media id.
        $worker->onMessage($connA, (string) json_encode([
            'type' => 'playback_play',
            'position' => 42.5,
            'media_id' => 'm-7',
        ]));

        // C joins late — its room_state must carry the anchor A just set.
        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));

        $late = $this->firstSinkFrameOfType($sinkC, 'room_state');
        self::assertIsArray($late);
        $anchor = $late['playback'] ?? null;
        self::assertIsArray($anchor, 'M-2: late joiner received no playback anchor');
        self::assertSame('playback_play', $anchor['type'] ?? null);
        self::assertSame(42.5, $anchor['position'] ?? null);
        self::assertSame('m-7', $anchor['media_id'] ?? null);
        $anchorTime = $anchor['timestamp'] ?? null;
        self::assertIsInt($anchorTime, 'M-2/L-2: anchor timestamp must be an int ms count');
        self::assertGreaterThanOrEqual(1_000_000_000_000, $anchorTime, 'M-2/L-2: anchor timestamp is seconds-scaled');

        // The anchor's sender must be a member the joiner can see.
        $memberIds = array_keys((array) ($late['clients'] ?? []));
        self::assertContains($anchor['from_client_id'] ?? null, $memberIds);
    }

    /**
     * Audit M-2 — the anchor belongs to the ROOM: when the last member leaves,
     * the room (and its anchor) is gone; a re-formed room must not inherit a
     * dead session's position.
     */
    public function testPlaybackAnchorIsClearedWhenTheLastMemberLeaves(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');

        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        $worker->onMessage($connA, $this->playFrame());
        $worker->onMessage($connA, (string) json_encode(['type' => 'group_leave']));

        $sinkABeforeRejoin = count($sinkA);

        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));

        self::assertGreaterThan($sinkABeforeRejoin, count($sinkA), 'control: rejoin answered with a fresh room_state');
        $latest = null;
        foreach (array_reverse($sinkA) as $raw) {
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded) && ($decoded['type'] ?? null) === 'room_state') {
                $latest = $decoded;
                break;
            }
        }
        self::assertIsArray($latest);
        // NOTE: deliberately not `$latest['playback'] ?? 'fail'` — `??` cannot
        // tell a missing key from a present-and-null one, and present-and-null
        // IS the contract here.
        self::assertArrayHasKey('playback', $latest, 'M-2: rejoin room_state omitted the playback field');
        self::assertNull(
            $latest['playback'],
            'M-2: a re-formed room inherited the anchor of the session that ended',
        );
    }

    /**
     * Audit M-3 — a frame with a MISSING `type` key must be dropped, never
     * relayed. Pre-fix, the keyless lookup emitted an E_WARNING and the null
     * type fell through the switch default into a VERBATIM room relay — free
     * log noise and a frame fan-out amplifier driven by pure junk.
     */
    public function testKeylessAndNonStringTypeFramesAreDroppedNeverRelayed(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $sinkC = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connC = $this->makeRecordingConnection($sinkC);

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));

        $before = [count($sinkA), count($sinkC)];

        $worker->onMessage($connA, '{"junk":true}');
        $worker->onMessage($connA, '{"type":123}');
        $worker->onMessage($connA, '[1,2,3]');
        $worker->onMessage($connA, 'not json at all');

        self::assertSame(
            $before,
            [count($sinkA), count($sinkC)],
            'M-3: a malformed (keyless / non-string-type / non-object) frame was relayed to the room',
        );

        // Control in the SAME test: a genuinely unknown NAMED type still relays
        // (the catalog is a floor) — so the silence above is rejection of junk,
        // not a dead relay path.
        $worker->onMessage($connA, '{"type":"future_extension","x":1}');
        self::assertSame(1, count($sinkC) - $before[1], 'the extension-seam relay stopped working');
    }

    /**
     * Audit M-3 — per-client INBOUND byte budget: frames past the injected budget
     * are dropped before any parse or relay work. The tight injected budget
     * (burst 8 bytes against ~60-byte frames) makes exhaustion deterministic:
     * every legitimate frame is admitted from the FULL burst, then the balance
     * is deep negative and the 1 B/s refill cannot rescue a mid-test flood.
     */
    public function testInboundBudgetDropsFramesOnceTheClientExhaustsIt(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(
            SyncPlayRelayWorker::DEFAULT_PORT,
            1,
            $this->buildContainer(),
            inboundRateBytesPerSecond: 1.0,
            inboundBurstBytes: 8.0,
        );

        $sinkA = [];
        $sinkC = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connC = $this->makeRecordingConnection($sinkC);

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');

        // Each client's FIRST frame is admitted from the full burst (the
        // no-first-frame-starved property), proven by the room_state replies.
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        self::assertTrue($this->sinkHasType($sinkA, 'room_state'), 'first frame was throttled — burst must start full');

        // A's bucket is now deeply negative: every further inbound frame from A
        // is refused, and NONE of it fans out to C.
        $framesAtC = count($sinkC);
        for ($i = 0; $i < 25; $i++) {
            $worker->onMessage($connA, $this->playFrame());
        }

        self::assertSame(
            0,
            count($this->sinkFramesOfType($sinkC, 'playback_play')),
            'M-3: an over-budget client still forced frames into its room — the inbound limiter is not applied',
        );
        self::assertSame($framesAtC, count($sinkC), 'over-budget frames changed anything at C at all');

        // Control: the SAME frames from a client WITH budget (C's own first
        // frames were admitted above; C's join reached A as client_joined) — so
        // the drops above are about A's exhausted bucket, not a broken relay.
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));
        self::assertTrue($this->sinkHasType($sinkA, 'client_joined'), 'control: in-budget delivery still works');
    }

    /**
     * Audit L-2 — the hub-stamped `timestamp` on relayed playback is UNIX
     * MILLISECONDS, per the syncplay transport clock contract
     * (phlix-syncplay/SPEC.md §2). A seconds-scaled stamp silently corrupts any
     * client position math by 1000x; the unit must be pinned, not folklore.
     */
    public function testPlaybackTimestampIsUnixMilliseconds(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->grantToken('token-c', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $sinkC = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $connC = $this->makeRecordingConnection($sinkC);

        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $this->connect($worker, $connC, '/syncplay/server-a', 'token-c');
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        $worker->onMessage($connC, $this->joinFrame('movie-night', 'Carol'));

        $beforeMs = (int) round(microtime(true) * 1000);
        $worker->onMessage($connA, $this->playFrame());
        $afterMs = (int) round(microtime(true) * 1000);

        $frame = $this->firstSinkFrameOfType($sinkC, 'playback_play');
        self::assertIsArray($frame);
        $timestamp = $frame['timestamp'] ?? null;
        self::assertIsInt($timestamp, 'L-2: playback timestamp must be an integer millisecond count');
        self::assertGreaterThanOrEqual(1_000_000_000_000, $timestamp, 'L-2: timestamp is seconds-scaled (< 1e12)');
        self::assertGreaterThanOrEqual($beforeMs - 2000, $timestamp);
        self::assertLessThanOrEqual($afterMs + 2000, $timestamp);
    }

    /**
     * Audit L-2 — `time_sync_reply.server_time` is likewise UNIX MILLISECONDS
     * (SPEC.md §5 feeds these quads into NTP offset math; a seconds-scale
     * `server_time` produces offsets 1000x off) while `client_time` is echoed
     * back byte-for-byte so a client can probe with any clock it owns.
     */
    public function testTimeSyncReplyServerTimeIsUnixMillisecondsAndEchoesClientTime(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');

        $probe = 1_700_000_000_123; // a client's own ms stamp — echoed untouched
        $worker->onMessage($connA, (string) json_encode(['type' => 'time_sync', 'client_time' => $probe]));

        $reply = $this->firstSinkFrameOfType($sinkA, 'time_sync_reply');
        self::assertIsArray($reply);

        $serverTime = $reply['server_time'] ?? null;
        self::assertIsInt($serverTime);
        self::assertGreaterThanOrEqual(1_000_000_000_000, $serverTime, 'L-2: server_time is seconds-scaled (< 1e12)');
        $nowMs = (int) round(microtime(true) * 1000);
        self::assertGreaterThanOrEqual($nowMs - 5000, $serverTime);
        self::assertLessThanOrEqual($nowMs + 5000, $serverTime);

        self::assertSame($probe, $reply['client_time'] ?? null, 'the probe echo must come back untouched');
    }

    public function testGroupLeaveEmptiesTheScopedRoomAndCleansUp(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');

        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));
        self::assertSame(1, SyncPlayRelayWorker::getActiveRoomCount());

        // Disconnect removes the client from its room (room becomes empty) and
        // drops the client from the live set (no unbounded static growth).
        $worker->onClose($connA);
        self::assertSame(0, SyncPlayRelayWorker::getActiveConnectionCount());
    }

    /**
     * HUB-57 — group_leave for a client whose room bucket is already gone
     * (swept) must not raise an undefined-key warning.
     */
    public function testGroupLeaveWithSweptRoomBucketRaisesNoWarning(): void
    {
        $this->grantToken('token-a', 'user-a', 'server-a');
        $this->setServerOwner('server-a', 'user-a');

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());

        $sinkA = [];
        $connA = $this->makeRecordingConnection($sinkA);
        $this->connect($worker, $connA, '/syncplay/server-a', 'token-a');
        $worker->onMessage($connA, $this->joinFrame('movie-night', 'Alice'));

        $roomsProp = new \ReflectionProperty(SyncPlayRelayWorker::class, 'rooms');
        $roomsProp->setAccessible(true);
        $roomsProp->setValue(null, []);

        $clientsProp = new \ReflectionProperty(SyncPlayRelayWorker::class, 'clients');
        $clientsProp->setAccessible(true);
        /** @var array<mixed, \Phlix\Hub\SyncPlay\SyncPlayClient> $clients */
        $clients = $clientsProp->getValue();
        $client = reset($clients);
        self::assertNotFalse($client);
        // Legacy dialect: handleGroupLeave is the unit under test.
        $client->canonical = false;

        $leave = new \ReflectionMethod(SyncPlayRelayWorker::class, 'handleGroupLeave');
        $leave->setAccessible(true);

        set_error_handler(static function (int $no, string $str): bool {
            throw new \ErrorException($str, 0, $no);
        });
        try {
            $leave->invoke($worker, $client);
        } finally {
            restore_error_handler();
        }
        self::assertNull($client->room);
    }

    // ---- Live-mount revalidation sweep (S-tunnel-16 / phlix-hub-tunnel-009) ----

    public function testRevalidationSweepClosesRevokedMountWithinOneTick(): void
    {
        $this->grantToken('tok-sweep-revoked', 'user-sweep', 'server-sweep');
        $this->setServerOwner('server-sweep', 'user-sweep');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());
        $connection = $this->makeSweepConnection();
        $connection->expects($this->never())->method('send');
        $this->connect($worker, $connection, '/syncplay/server-sweep', 'tok-sweep-revoked');

        // Revocation lands: the row vanishes from the active set.
        unset($this->validTokens[hash('sha256', 'tok-sweep-revoked')]);

        // One sweep closes it with the bundled auth code — the SAME reason-free
        // 4401 the connect-time refusal uses (no-discriminating-oracle law) —
        // as a REAL close frame post-upgrade: close(bytes(4401), true).
        $connection->expects($this->once())
            ->method('close')
            ->with(WebSocketCloseFrame::bytes(4401), true);

        self::assertSame(1, $worker->revalidationTick());

        // Idempotent: the hash entry is gone, a second tick closes nothing.
        self::assertSame(0, $worker->revalidationTick());
    }

    public function testRevalidationSweepKeepsMountWithValidTokenAndOwner(): void
    {
        $this->grantToken('tok-sweep-valid', 'user-sweep', 'server-sweep');
        $this->setServerOwner('server-sweep', 'user-sweep');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());
        $connection = $this->makeSweepConnection();
        $connection->expects($this->never())->method('close');
        $this->connect($worker, $connection, '/syncplay/server-sweep', 'tok-sweep-valid');

        self::assertSame(0, $worker->revalidationTick());
    }

    public function testRevalidationSweepClosesMountAfterOwnershipTransfer(): void
    {
        $this->grantToken('tok-sweep-sale', 'user-sweep', 'server-sweep');
        $this->setServerOwner('server-sweep', 'user-sweep');
        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $this->buildContainer());
        $connection = $this->makeSweepConnection();
        $connection->expects($this->never())->method('send');
        $this->connect($worker, $connection, '/syncplay/server-sweep', 'tok-sweep-sale');

        // The server changes hands; the token row itself never moved.
        $this->setServerOwner('server-sweep', 'a-different-owner');

        $connection->expects($this->once())
            ->method('close')
            ->with(WebSocketCloseFrame::bytes(4401), true);

        self::assertSame(1, $worker->revalidationTick());
    }

    public function testRevalidationSweepFailsOpenWhenDatabaseUnavailable(): void
    {
        $this->grantToken('tok-sweep-db', 'user-sweep', 'server-sweep');
        $this->setServerOwner('server-sweep', 'user-sweep');

        // The batched read throws; the connect-path single lookup still passes.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []): array {
                if (str_contains($sql, 'IN (')) {
                    throw new \RuntimeException('db down');
                }
                $hash = $params['token_hash'] ?? null;
                if (is_string($hash) && isset($this->validTokens[$hash])) {
                    return [$this->validTokens[$hash]];
                }
                return [];
            },
        );
        $tokenService = new ClientRelayTokenService($db);
        $container = $this->buildContainerWithTokenService($tokenService);

        $worker = new SyncPlayRelayWorker(SyncPlayRelayWorker::DEFAULT_PORT, 1, $container);
        $connection = $this->makeSweepConnection();
        $connection->expects($this->never())->method('close');
        $this->connect($worker, $connection, '/syncplay/server-sweep', 'tok-sweep-db');

        // An UNREACHABLE token service is not evidence of revocation: the
        // sweep skips the tick (fail-open); the mount rides on.
        self::assertSame(0, $worker->revalidationTick());
        self::assertSame(1, SyncPlayRelayWorker::getActiveConnectionCount());
    }

    public function testRevalidationSweepIsArmedAtSixtySecondCadence(): void
    {
        // The Workerman runtime timer registry is process-global; this class
        // deliberately does not install it. The arm + cadence are pinned at
        // the source where they live.
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/SyncPlay/SyncPlayRelayWorker.php',
        );

        self::assertMatchesRegularExpression('/REVALIDATION_INTERVAL_SECONDS = 60\b/', $source);
        self::assertSame(1, substr_count($source, 'Timer::add(self::REVALIDATION_INTERVAL_SECONDS'));
        // The silent-client liveness law stays a separate timer, untouched.
        self::assertStringContainsString('LIVENESS_PING_INTERVAL_SECONDS = 30', $source);
    }

    public function testRevalidationSweepStateIsDroppedOnCloseAndReset(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/SyncPlay/SyncPlayRelayWorker.php',
        );

        self::assertSame(1, substr_count(
            $source,
            'unset(self::$clients[$connId], self::$connTokenHashes[$connId]);',
        ));
        self::assertSame(1, substr_count($source, 'self::$connTokenHashes = [];'));
    }


    // ---- Helpers ---------------------------------------------------------

    private function connect(
        SyncPlayRelayWorker $worker,
        TcpConnection $connection,
        string $path,
        string $token,
        string $carrier = 'header',
    ): void {
        $worker->onWebSocketConnect($connection, $this->makeUpgradeRequest($path, $token, $carrier));
    }

    private function joinFrame(string $room, string $displayName): string
    {
        return (string) json_encode([
            'type' => 'group_join',
            'room' => $room,
            'display_name' => $displayName,
        ]);
    }

    private function playFrame(): string
    {
        return (string) json_encode([
            'type' => 'playback_play',
            'position' => 12.5,
        ]);
    }

    /**
     * @param list<string> $sink
     */
    private function sinkHasType(array $sink, string $type): bool
    {
        foreach ($sink as $raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && ($decoded['type'] ?? null) === $type) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every decoded frame of $type that landed in $sink, in arrival order.
     *
     * @param list<string> $sink
     * @return list<array<string, mixed>>
     */
    private function sinkFramesOfType(array $sink, string $type): array
    {
        $frames = [];
        foreach ($sink as $raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && ($decoded['type'] ?? null) === $type) {
                $frames[] = $decoded;
            }
        }
        return $frames;
    }

    /**
     * The first decoded frame of $type in $sink, or null when absent.
     *
     * @param list<string> $sink
     * @return array<string, mixed>|null
     */
    private function firstSinkFrameOfType(array $sink, string $type): ?array
    {
        return $this->sinkFramesOfType($sink, $type)[0] ?? null;
    }

    private function grantToken(string $token, string $userId, string $serverId): void
    {
        $this->validTokens[hash('sha256', $token)] = ['user_id' => $userId, 'server_id' => $serverId];
    }

    private function setServerOwner(string $serverId, string $userId): void
    {
        $this->serverOwners[$serverId] = $userId;
    }

    /**
     * buildContainer() with a swapped token service (everything else default):
     * for the fail-open sweep case whose batched read must throw.
     */
    private function buildContainerWithTokenService(ClientRelayTokenService $tokenService): ContainerInterface
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getOwnerAndStatus')->willReturnCallback(
            function (string $serverId): ?array {
                if (!isset($this->serverOwners[$serverId])) {
                    return null;
                }
                return [
                    'userId' => $this->serverOwners[$serverId],
                    'status' => 'online',
                    'relayActive' => true,
                ];
            },
        );

        return new class ($tokenService, $serverInfo) implements ContainerInterface {
            public function __construct(
                private readonly ClientRelayTokenService $tokenService,
                private readonly ServerInfoHandler $serverInfo,
            ) {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return match ($id) {
                    ClientRelayTokenService::class => $this->tokenService,
                    ServerInfoHandler::class => $this->serverInfo,
                    default => throw new \RuntimeException("Unknown service: {$id}"),
                };
            }

            #[\Override]
            public function has(string $id): bool
            {
                return $id === ClientRelayTokenService::class || $id === ServerInfoHandler::class;
            }
        };
    }

    /**
     * Mock TcpConnection typed as TcpConnection&MockObject (the recording
     * factory's TcpConnection return type hides the PHPUnit mock API from
     * static analysis); its handshake context is pre-flipped so
     * {@see WebSocketCloseFrame::reject()} takes its IMMEDIATE close arm —
     * the state a revoked mount is really in when the sweep reaches it.
     */
    private function makeSweepConnection(): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $context = new stdClass();
        $context->websocketHandshake = true;
        $connection->context = $context;
        return $connection;
    }

    /**
     * Build a mock TcpConnection whose send() appends every JSON frame it is
     * asked to write into $sink (by reference).
     *
     * @param list<string> $sink
     */
    private function makeRecordingConnection(array &$sink): TcpConnection
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(
            function (mixed $data) use (&$sink): bool {
                if (is_string($data)) {
                    $sink[] = $data;
                }
                return true;
            },
        );
        return $connection;
    }

    /**
     * A mock connection whose raw TCP peer is `$ip` — the M-HUB-37 limiter
     * cases need to control the peer (and only the peer): the real-client
     * resolution rides the upgrade request's headers, not this address.
     */
    private function makeConnectionFrom(string $ip): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn($ip);
        return $connection;
    }

    private function buildContainer(?RateLimiterInterface $mountLimiter = null): ContainerInterface
    {
        // ClientRelayTokenService is final and cannot be mocked; build a real
        // one over a mock Connection whose query() resolves the token lookup
        // against $validTokens (keyed by the sha256 token_hash param, exactly
        // as production filters).
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []): array {
                if (!str_contains($sql, 'SELECT')) {
                    return [];
                }
                // S-tunnel-16: the sweep reads the batched IN() shape — resolve
                // every token_hash_N param against the same active map.
                if (str_contains($sql, 'IN (')) {
                    $rows = [];
                    foreach ($params as $key => $hash) {
                        if (
                            is_string($key)
                            && str_starts_with($key, 'token_hash_')
                            && is_string($hash)
                            && isset($this->validTokens[$hash])
                        ) {
                            $rows[] = ['token_hash' => $hash] + $this->validTokens[$hash];
                        }
                    }
                    return $rows;
                }
                $hash = $params['token_hash'] ?? null;
                if (is_string($hash) && isset($this->validTokens[$hash])) {
                    return [$this->validTokens[$hash]];
                }
                return [];
            },
        );
        $tokenService = new ClientRelayTokenService($db);

        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getOwnerAndStatus')->willReturnCallback(
            function (string $serverId): ?array {
                if (!isset($this->serverOwners[$serverId])) {
                    return null;
                }
                return [
                    'userId' => $this->serverOwners[$serverId],
                    'status' => 'online',
                    'relayActive' => true,
                ];
            },
        );

        return new class ($tokenService, $serverInfo, $mountLimiter) implements ContainerInterface {
            public function __construct(
                private readonly ClientRelayTokenService $tokenService,
                private readonly ServerInfoHandler $serverInfo,
                private readonly ?RateLimiterInterface $mountLimiter,
            ) {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                // The M-HUB-37 limiter is registered ONLY when the case asked
                // for one: every pre-existing connect case must keep exercising
                // the fail-OPEN path (unresolvable profile → unlimited), which
                // is exactly what a container hiccup looks like in production.
                if ($id === RateLimitProfiles::SYNCPLAY_MOUNT) {
                    if ($this->mountLimiter === null) {
                        throw new \RuntimeException('syncplay_mount limiter not registered');
                    }
                    return $this->mountLimiter;
                }

                return match ($id) {
                    ClientRelayTokenService::class => $this->tokenService,
                    ServerInfoHandler::class => $this->serverInfo,
                    default => throw new \RuntimeException("Unknown service: {$id}"),
                };
            }

            #[\Override]
            public function has(string $id): bool
            {
                return in_array($id, [
                    ClientRelayTokenService::class,
                    ServerInfoHandler::class,
                ], true);
            }
        };
    }

    /**
     * Build a REAL {@see WorkermanRequest} by parsing a raw upgrade request, so
     * the token travels through the same header parsing production uses.
     *
     * @param string      $path              Request target, query string included.
     * @param string|null $token             Relay token to present, or null for none.
     * @param string      $carrier           `header` (`Authorization: Bearer`),
     *                                       `subprotocol` (`Sec-WebSocket-Protocol`), or
     *                                       `query` (S237 — must NOT authenticate).
     * @param string|null $extraSubprotocol  Extra `Sec-WebSocket-Protocol` value to
     *                                       present ALONGSIDE the chosen carrier (S355 —
     *                                       the both-carrier edge: auth via header while
     *                                       offering an unrelated subprotocol).
     * @param array<string,string> $extraHeaders  Additional raw headers (M-HUB-37 —
     *                                       the proxy-keying cases carry
     *                                       `X-Forwarded-For`; the request is built
     *                                       from text so the parse is production's).
     */
    private function makeUpgradeRequest(
        string $path,
        ?string $token = null,
        string $carrier = 'header',
        ?string $extraSubprotocol = null,
        array $extraHeaders = [],
    ): WorkermanRequest {
        $headers = [
            'Host' => 'hub.example.com',
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Version' => '13',
            'Sec-WebSocket-Key' => 'dGhlIHNhbXBsZSBub25jZQ==',
        ];
        foreach ($extraHeaders as $name => $value) {
            $headers[$name] = $value;
        }

        if ($token !== null) {
            if ($carrier === 'header') {
                $headers['Authorization'] = 'Bearer ' . $token;
            } elseif ($carrier === 'subprotocol') {
                $headers['Sec-WebSocket-Protocol'] = 'bearer, ' . $token;
            } else {
                // 'query' — the S237 defect shape. Deliberately NOT a header.
                $path .= (str_contains($path, '?') ? '&' : '?') . 'token=' . rawurlencode($token);
            }
        }

        if ($extraSubprotocol !== null) {
            $headers['Sec-WebSocket-Protocol'] = $extraSubprotocol;
        }

        $lines = ["GET {$path} HTTP/1.1"];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $raw = implode("\r\n", $lines) . "\r\n\r\n";

        return new WorkermanRequest($raw);
    }

    /**
     * L-4 / M-HUB-17: assert a pre-upgrade rejection delivered a REAL WS close
     * frame.
     *
     * The mocked TcpConnection has no completed handshake (`context` is null),
     * so {@see WebSocketCloseFrame::reject()} must have armed
     * `onWebSocketConnected` instead of closing early. Simulate Workerman
     * finishing the `101` by invoking that callback, and assert the connection
     * is then closed with the encoded close frame (raw). Mirrors the helper on
     * `ClientRelayWorkerTest` — one discipline, asserted the same way.
     */
    private function assertRejectedWithCloseFrame(TcpConnection&MockObject $connection, int $code): void
    {
        $armed = $connection->onWebSocketConnected ?? null;
        self::assertInstanceOf(
            \Closure::class,
            $armed,
            'pre-upgrade rejection must arm onWebSocketConnected for a real close frame',
        );

        $connection->expects($this->once())
            ->method('close')
            ->with(WebSocketCloseFrame::bytes($code), true);

        $armed($connection);
    }

    /**
     * M-HUB-17 — structural pin: no EXECUTABLE statement in the :8804 worker
     * rejects a client with the silent `close('', true)`/`close('')` shape.
     *
     * ## Why the guard reads tokens, and why it is file-scoped
     *
     * The L-4 defect class is defined by the SILENCE of the signal: a raw close
     * with no WS close frame leaves every consumer (and every future arm) with
     * nothing but the transport-level 1006. The S237 history shows defect
     * classes at this surface migrate file-to-file uninvited, so the pin scans
     * the WHOLE worker, not just the four arms M-HUB-17 converted — a future
     * fifth rejection written as a silent close reddens it. Comments and doc
     * blocks are stripped first: the file legitimately NAMES the old shape in
     * prose explaining why it is gone.
     *
     * The relay-side survivors (`ClientRelayWorker`'s malformed-path and
     * controller-unavailable arms) are pre-existing on their own surface and
     * reported as residuals; widening this pin estate-wide is that follow-up's
     * job, not a false green here.
     */
    public function testNoRejectionArmInSyncPlayWorkerClosesSilently(): void
    {
        $source = (new \ReflectionClass(SyncPlayRelayWorker::class))->getFileName();
        self::assertIsString($source);

        $codeOnly = '';
        foreach (token_get_all(file_get_contents($source) ?: '') as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $codeOnly .= $token[1];
                continue;
            }
            $codeOnly .= $token;
        }

        self::assertStringNotContainsString(
            "close('', true)",
            $codeOnly,
            'M-HUB-17: a :8804 rejection arm closes silently again — every auth '
            . 'refusal collapses back into the transport-level 1006 the device cannot act on',
        );
        self::assertStringNotContainsString(
            'close(""), true',
            $codeOnly,
            'M-HUB-17: same law, double-quoted spelling',
        );
        self::assertStringNotContainsString(
            "close('')",
            $codeOnly,
            'M-HUB-17: a close with no frame and no raw flag is equally silent',
        );
    }
}
