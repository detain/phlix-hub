<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Relay\ClientConnection;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\InboundHandshakeGuard;
use Phlix\Hub\Relay\RelayOriginGate;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\Relay\Tunnel;
use Phlix\Hub\Relay\TunnelManager;
use Phlix\Hub\Relay\TunnelManagerInterface;
use Phlix\Hub\Relay\WebSocketCloseFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Relay\RelayWireCodecInterface;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\Relay\RecordingMountLimiter;
use Phlix\Hub\Tests\Support\ScriptedEventDriver;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Timer;
use Workerman\Worker;

use function chr;
use function in_array;
use function json_decode;
use function json_encode;
use function pack;
use function strlen;

/**
 * Unit tests for {@see RelayWorker} — the server-facing relay tunnel path.
 *
 * These tests pin two things that were previously unverified:
 *
 *   1. {@see RelayWorker::start()} keeps the Workerman `Websocket` application
 *      protocol bound to the worker. Nulling the protocol would disable the
 *      HTTP upgrade handshake and frame deframing (see vendor
 *      {@see \Workerman\Connection\TcpConnection::baseRead()} which only calls
 *      `protocol::input()`/`decode()` when `$this->protocol !== null`).
 *
 *   2. The worker consumes the EXACT wire bytes the media server emits: the
 *      JSON HELLO text, then binary relay frames in the shared layout
 *      `[4B seq][1B type][2B len][payload]`. This is a cross-codec conformance
 *      assertion — the server-side bytes are reconstructed independently here
 *      (not via the hub's own encoder) and fed through onMessage → Tunnel.
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class RelayWorkerTest extends TestCase
{
    // `start()` builds a real Workerman `Worker`, which latches itself into the
    // process-global `Worker::$workers` and is never cleared; `setUp()` points the
    // static LoggerFactory at a temp config it later deletes. Both traits snapshot
    // before setUp() and restore after tearDown(), so neither escapes this class.
    use WorkermanTimerRuntimeControl;
    use LoggerFactoryIsolation;

    private RelaySessionManager $sessionManager;
    private RelayWireCodecInterface $codec;
    private StructuredLogger $logger;
    private TunnelManager $tunnelManager;
    private string $tmpDir;
    // phlix-hub-tunnel-040: trusted-proxy tests bind TRUSTED_PROXIES; snapshot
    // it and put it back, so nothing escapes this class (same discipline as
    // the Alexa signature rate-limit tests). `TRUSTED_PROXIES` is process-global.
    private string|false $savedTrustedProxies = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->savedTrustedProxies = getenv('TRUSTED_PROXIES');

        // The relay-connect rate-limit path (HB-4.6e) logs a warning through the
        // static LoggerFactory when it closes an over-limit handshake (and since
        // hub-once-010, when the limiter profile itself is unresolvable). Point
        // it at a real temp file inside the temp dir the tearDown wipes, so
        // tests can read the announcements back. Reset in tearDown().
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-relay-worker-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
        $loggerConfig = $this->tmpDir . '/logger.php';
        file_put_contents(
            $loggerConfig,
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $this->tmpDir . "/capture.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($loggerConfig);

        // RelayWorker resolves nothing through LoggerFactory directly, but the
        // Tunnel it creates does not either (it takes an injected logger).
        $this->logger = $this->createMock(StructuredLogger::class);
        $this->sessionManager = $this->createMock(RelaySessionManager::class);
        $this->sessionManager->method('registerServer')->willReturn('session-123');

        $this->codec = new FrameDecoder();
        $this->tunnelManager = new TunnelManager(
            $this->sessionManager,
            $this->codec,
            $this->logger,
            $this->selfDecodingJwtService(),
        );

        RelayWorker::reset();
        // The guard map is process-global static state; bound it per test so
        // arms from the upgrade hook (tunnel-011 re-arm) cannot leak slots.
        InboundHandshakeGuard::resetForTests();
    }

    /**
     * Permissive enrollment-JWT validator (S-tunnel-14: a null validator now
     * fails closed, so HELLO-activating tests must wire one): echoes the
     * token's own payload, so any token built by enrollmentJwtFor() binds to
     * the server_id it carries.
     */
    private function selfDecodingJwtService(): \Phlix\Hub\Hub\EnrollmentJwtService
    {
        $jwtService = $this->createMock(\Phlix\Hub\Hub\EnrollmentJwtService::class);
        $jwtService->method('validateEnrollmentJwt')->willReturnCallback(
            static function (string $jwt, string $kid): ?array {
                $parts = explode('.', $jwt);
                $raw = base64_decode(strtr($parts[1] ?? '', '-_', '+/'), true);
                $decoded = $raw === false ? null : json_decode($raw, true);

                return is_array($decoded) ? $decoded : null;
            },
        );

        return $jwtService;
    }

    /**
     * A syntactically valid enrollment JWT (header kid + payload server_id)
     * for the self-decoding validator above.
     */
    private function enrollmentJwtFor(string $serverId): string
    {
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

        return $b64('{"alg":"EdDSA","kid":"k1"}')
            . '.' . $b64('{"server_id":"' . $serverId . '"}')
            . '.' . $b64('signature');
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Restore the trusted-proxy env before any later test in this process
        // can inherit a list these tests invented (phlix-hub-tunnel-040).
        if ($this->savedTrustedProxies === false) {
            putenv('TRUSTED_PROXIES');
        } else {
            putenv('TRUSTED_PROXIES=' . $this->savedTrustedProxies);
        }
        parent::tearDown();
        RelayWorker::reset();
        InboundHandshakeGuard::resetForTests();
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

    // ---- TASK 1: protocol must stay bound ---------------------------------

    public function testStartDoesNotNullWebsocketProtocol(): void
    {
        $worker = (new RelayWorker($this->buildContainer(), 0))->start();

        // Workerman resolves the application protocol class lazily in
        // parseSocketAddress() (called from listen() during runAll()), so
        // $worker->protocol is still null right after start(). The defect we
        // guard against is start() explicitly assigning `protocol = null` AND
        // (historically) relying on raw onConnect — both of which fight the WS
        // handshake/deframing. Resolve the protocol the same way Workerman does
        // at listen time and assert it lands on the Websocket class.
        $resolve = new \ReflectionMethod(Worker::class, 'parseSocketAddress');
        $resolve->invoke($worker);

        self::assertSame(
            'Workerman\\Protocols\\Websocket',
            $worker->protocol,
            'RelayWorker must resolve to the Websocket protocol so the WS handshake + deframing run',
        );
    }

    public function testStartWiresWebSocketConnectAndMessageHandlers(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);
        $worker = $relay->start();

        self::assertSame([$relay, 'onWebSocketConnect'], $worker->onWebSocketConnect);
        self::assertSame([$relay, 'onMessage'], $worker->onMessage);
        self::assertSame([$relay, 'onClose'], $worker->onClose);
        self::assertSame('phlix-hub-relay-ws', $worker->name);
    }

    // ---- HELLO handshake (server's exact text bytes) ----------------------

    public function testFirstMessageHelloCreatesTunnelAndAcksWithSharedLayout(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);

        // Exactly the bytes the server's RelayMessageFramer::encodeHello emits.
        $helloJson = (string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->enrollmentJwtFor('server-uuid-aaa'),
            'server_id' => 'server-uuid-aaa',
        ], JSON_THROW_ON_ERROR);

        $serverWs = $this->createMock(TcpConnection::class);

        $ackBytes = null;
        $serverWs->method('send')->willReturnCallback(
            function (string $data) use (&$ackBytes): bool {
                $ackBytes = $data;
                return true;
            },
        );

        $relay->onMessage($serverWs, $helloJson);

        // A tunnel now exists for the server and is active.
        $tunnel = $this->tunnelManager->getTunnelForServer('server-uuid-aaa');
        self::assertInstanceOf(Tunnel::class, $tunnel);
        self::assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
        self::assertSame(1, RelayWorker::getActiveConnectionCount());

        // The HELLO_ACK the server will parse is JSON text (not a binary frame).
        self::assertIsString($ackBytes);
        /** @var array<string, mixed> $ack */
        $ack = json_decode($ackBytes, true, 4, JSON_THROW_ON_ERROR);
        self::assertSame('hello_ack', $ack['type'] ?? null);
        self::assertArrayHasKey('relay_session_id', $ack);
        self::assertArrayHasKey('tunnel_id', $ack);
    }

    public function testMalformedHelloClosesConnection(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->expects($this->once())->method('close')->with('invalid_hello');

        $relay->onMessage($serverWs, "\x00\x01not-json");

        self::assertSame(0, RelayWorker::getActiveConnectionCount());
    }

    public function testHelloMissingServerIdClosesConnection(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->expects($this->once())->method('close')->with('missing_server_id');

        $relay->onMessage($serverWs, (string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => 'jwt',
        ], JSON_THROW_ON_ERROR));
    }

    // ---- HB-2.2: tunnel-displacement DoS regression guard -----------------

    /**
     * REGRESSION GUARD for the HB-2.2 tunnel-displacement DoS (finding H-H1).
     *
     * An unauthenticated/invalid HELLO carrying a KNOWN server_id must NOT evict
     * the live tunnel for that server. This drives the REAL orchestration
     * (RelayWorker::onMessage → handleHello → Tunnel::onServerMessage →
     * abortPendingConnection) through a TunnelManager wired with a jwtService
     * that REJECTS — mirroring production DI (HubServicesProvider). The
     * setUp() manager has NO jwtService (validateHelloJwt returns true blindly),
     * which is precisely the blind spot that hid this live DoS; here we plug it.
     *
     * Pre-fix this fails: handleHello called finalizeServerConnection()
     * unconditionally, closing the incumbent even on a rejected HELLO.
     */
    public function testInvalidHelloDoesNotDisplaceLiveIncumbent(): void
    {
        $jwtService = $this->createMock(EnrollmentJwtService::class);
        $jwtService->method('validateEnrollmentJwt')->willReturn(null); // reject all
        $tunnelManager = new TunnelManager($this->sessionManager, $this->codec, $this->logger, $jwtService);

        $relay = new RelayWorker($this->buildContainerFor($tunnelManager), 0);

        // A legitimate server holds a live, ACTIVE tunnel with a connected client.
        $incumbentWs = $this->createMock(TcpConnection::class);
        $incumbentWs->method('send')->willReturn(true);
        // The incumbent's connection must NEVER be closed by the attack.
        $incumbentWs->expects($this->never())->method('close');

        $incumbent = $tunnelManager->acceptServer('victim-server', $incumbentWs);
        $incumbent->relaySessionId = 'sess-incumbent';
        $incumbent->status = Tunnel::STATUS_ACTIVE;

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(true);
        // The incumbent's client must NEVER be disconnected by the attack.
        $clientWs->expects($this->never())->method('close');
        $client = new ClientConnection($clientWs, 'victim-server', 'client-1', $this->logger, 'cs1');
        $incumbent->registerClient($client);

        // Attacker connects to :8802 and HELLOs with the KNOWN server_id but an
        // invalid enrollment JWT.
        $attackerWs = $this->createMock(TcpConnection::class);
        $attackerWs->method('send')->willReturn(true);
        $attackerHello = (string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => 'in.valid.jwt',
            'server_id' => 'victim-server',
        ], JSON_THROW_ON_ERROR);

        $relay->onMessage($attackerWs, $attackerHello);

        // The incumbent survives: still ACTIVE, still routable, client attached.
        self::assertSame(
            Tunnel::STATUS_ACTIVE,
            $incumbent->status,
            'incumbent must survive an invalid HELLO (not displaced)',
        );
        self::assertSame(
            $incumbent,
            $tunnelManager->getTunnelForServer('victim-server'),
            'incumbent must remain the routable tunnel',
        );
        self::assertCount(
            1,
            $incumbent->clientConnections,
            'incumbent client must not be disconnected by the attack',
        );
    }

    // ---- Binary frames: server's EXACT wire bytes -------------------------

    public function testServerBinaryHeartbeatFrameTouchesTunnel(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);

        // HELLO first to bring the tunnel ACTIVE.
        $relay->onMessage($serverWs, $this->encodeServerHello('server-bin'));
        $tunnel = $this->tunnelManager->getTunnelForServer('server-bin');
        self::assertInstanceOf(Tunnel::class, $tunnel);
        $tunnel->lastFrameAt = 0;

        // The server emits a HEARTBEAT frame with the shared byte layout.
        $heartbeat = $this->encodeServerFrame(RelayFrameType::HEARTBEAT, 1, '');
        $relay->onMessage($serverWs, $heartbeat);

        // The tunnel consumed it (lastFrameAt was touched away from 0).
        self::assertGreaterThan(0, $tunnel->lastFrameAt);
    }

    public function testServerBinaryDataFrameRoutesToOwningChannel(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);

        $relay->onMessage($serverWs, $this->encodeServerHello('server-data'));
        $tunnel = $this->tunnelManager->getTunnelForServer('server-data');
        self::assertInstanceOf(Tunnel::class, $tunnel);

        // Register a real ClientConnection (gets channel id 1) whose underlying
        // WS captures the raw bytes the tunnel routes to it (sendToClient →
        // ClientConnection::sendRaw → clientWs->send).
        $received = '';
        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturnCallback(
            function (mixed $data) use (&$received): bool {
                if (!is_string($data)) {
                    self::fail('the relay socket must only be sent string frames');
                }
                $received .= $data;
                return true;
            },
        );
        $client = new ClientConnection(
            $clientWs,
            'server-data',
            'client-1',
            $this->logger,
            'session-1',
        );
        $tunnel->registerClient($client);
        self::assertSame(1, $client->channelId);

        // The server emits a DATA frame on channel 1 (the client's channel).
        $payload = "HTTP/1.1 200 OK\r\nContent-Type: application/vnd.apple.mpegurl\r\n\r\n#EXTM3U";
        $relay->onMessage($serverWs, $this->encodeServerFrame(RelayFrameType::DATA, $client->channelId, $payload));

        // The tunnel re-encoded and routed the DATA frame to channel 1. Decode
        // what the client received and confirm the payload + channel survived.
        $decoded = (new FrameDecoder())->decode($received);
        self::assertNotNull($decoded);
        self::assertSame(RelayFrameType::DATA, $decoded->type);
        self::assertSame($payload, $decoded->payload);
        self::assertSame(1, $decoded->channelId());
    }

    public function testServerBinaryDataFrameForUnknownChannelIsDropped(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);

        $relay->onMessage($serverWs, $this->encodeServerHello('server-drop'));
        $tunnel = $this->tunnelManager->getTunnelForServer('server-drop');
        self::assertInstanceOf(Tunnel::class, $tunnel);

        // Register a client on channel 1.
        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->expects($this->never())->method('send');
        $client = new ClientConnection($clientWs, 'server-drop', 'client-1', $this->logger, 'session-1');
        $tunnel->registerClient($client);

        // The server emits DATA on a channel that does not exist (42) — dropped.
        $relay->onMessage($serverWs, $this->encodeServerFrame(RelayFrameType::DATA, 42, 'orphan-bytes'));

        // No bytes were delivered to any client.
        self::assertSame(0, $tunnel->getBytesIn());
    }

    public function testTwoClientsOnDistinctChannelsDoNotCrossTalk(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);

        $relay->onMessage($serverWs, $this->encodeServerHello('server-mux'));
        $tunnel = $this->tunnelManager->getTunnelForServer('server-mux');
        self::assertInstanceOf(Tunnel::class, $tunnel);

        // Two clients register and get channels 1 and 2.
        $recv1 = '';
        $clientWs1 = $this->createMock(TcpConnection::class);
        $clientWs1->method('send')->willReturnCallback(function (mixed $d) use (&$recv1): bool {
            if (!is_string($d)) {
                self::fail('the relay socket must only be sent string frames');
            }
            $recv1 .= $d;
            return true;
        });
        $recv2 = '';
        $clientWs2 = $this->createMock(TcpConnection::class);
        $clientWs2->method('send')->willReturnCallback(function (mixed $d) use (&$recv2): bool {
            if (!is_string($d)) {
                self::fail('the relay socket must only be sent string frames');
            }
            $recv2 .= $d;
            return true;
        });

        $client1 = new ClientConnection($clientWs1, 'server-mux', 'client-1', $this->logger, 's1');
        $client2 = new ClientConnection($clientWs2, 'server-mux', 'client-2', $this->logger, 's2');
        $tunnel->registerClient($client1);
        $tunnel->registerClient($client2);
        self::assertSame(1, $client1->channelId);
        self::assertSame(2, $client2->channelId);

        // Server DATA for channel 1 reaches only client 1; channel 2 only client 2.
        $relay->onMessage($serverWs, $this->encodeServerFrame(RelayFrameType::DATA, 1, 'to-one'));
        $relay->onMessage($serverWs, $this->encodeServerFrame(RelayFrameType::DATA, 2, 'to-two'));

        $d1 = (new FrameDecoder())->decode($recv1);
        $d2 = (new FrameDecoder())->decode($recv2);
        self::assertNotNull($d1);
        self::assertNotNull($d2);
        self::assertSame('to-one', $d1->payload);
        self::assertSame(1, $d1->channelId());
        self::assertSame('to-two', $d2->payload);
        self::assertSame(2, $d2->channelId());
    }

    // ---- Close lifecycle --------------------------------------------------

    public function testOnCloseTearsDownTunnelMapping(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);

        $relay->onMessage($serverWs, $this->encodeServerHello('server-close'));
        self::assertSame(1, RelayWorker::getActiveConnectionCount());
        self::assertNotNull(
            $this->tunnelManager->getTunnelForServer('server-close'),
            'precondition: tunnel registered while the connection is live',
        );

        $relay->onClose($serverWs);
        self::assertSame(0, RelayWorker::getActiveConnectionCount());

        // H-1: the close path must ALSO evict the dead tunnel from the manager
        // registry — the ACTIVE-only reaper scan can never see it again.
        self::assertNull(
            $this->tunnelManager->getTunnelForServer('server-close'),
            'dead tunnel must be evicted from the routing map on server close (H-1)',
        );
    }

    public function testOnCloseOfDrainedIncumbentNeverEvictsPromotedReplacement(): void
    {
        // H-1 identity guard: reconnect promotes tunnel B into the routing map
        // and drains incumbent A. A's deferred WS close must NOT remove B.
        $relay = new RelayWorker($this->buildContainer(), 0);

        $wsA = $this->createMock(TcpConnection::class);
        $wsA->method('send')->willReturn(true);
        $relay->onMessage($wsA, $this->encodeServerHello('server-swap'));
        $tunnelA = $this->tunnelManager->getTunnelForServer('server-swap');
        self::assertInstanceOf(Tunnel::class, $tunnelA);

        // Second HELLO on a NEW connection: parked pending, validated (no JWT
        // service in tests = bypass), promoted by finalizeServerConnection;
        // incumbent A moves to CLOSING drain.
        $wsB = $this->createMock(TcpConnection::class);
        $wsB->method('send')->willReturn(true);
        $relay->onMessage($wsB, $this->encodeServerHello('server-swap'));
        $tunnelB = $this->tunnelManager->getTunnelForServer('server-swap');
        self::assertInstanceOf(Tunnel::class, $tunnelB);
        self::assertNotSame($tunnelA, $tunnelB, 'precondition: replacement promoted into routing map');
        self::assertSame(Tunnel::STATUS_CLOSING, $tunnelA->status, 'precondition: incumbent draining');

        // The old connection's close event lands AFTER the swap (deferred).
        $relay->onClose($wsA);

        self::assertSame(
            $tunnelB,
            $this->tunnelManager->getTunnelForServer('server-swap'),
            'identity-gated eviction must never drop the promoted replacement (H-1)',
        );
        self::assertSame(Tunnel::STATUS_ACTIVE, $tunnelB->getStatus());

        // And when B's own connection closes, B IS evicted.
        $relay->onClose($wsB);
        self::assertNull($this->tunnelManager->getTunnelForServer('server-swap'));
    }

    // ---- Startup reconciliation (Step B7) ---------------------------------

    public function testReconcileOrphanedSessionsClosesOrphansWhenNoTunnels(): void
    {
        // A real RelaySessionManager over a DB mock so we can assert the exact
        // reconciliation UPDATE it issues. The registry has no live tunnels, so
        // every open session is an orphan and must be closed.
        $capturedSql = '';
        $capturedParams = null;
        $db = $this->createMock(\Workerman\MySQL\Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedSql, &$capturedParams): int {
                $capturedSql = $sql;
                $capturedParams = $params;
                return 2;
            },
        );
        $sessionManager = new RelaySessionManager($db, $this->logger);

        // Empty tunnel registry (TunnelManager built in setUp has no tunnels).
        $relay = new RelayWorker($this->buildContainerWithSessions($sessionManager), 0);
        $relay->reconcileOrphanedSessions($this->tunnelManager, $this->logger);

        self::assertStringContainsString('UPDATE relay_sessions SET closed_at = NOW()', $capturedSql);
        self::assertStringContainsString('closed_at IS NULL', $capturedSql);
        self::assertStringNotContainsString('NOT IN', $capturedSql);
        self::assertSame(['reason' => 'reconciled_on_start'], $capturedParams);
    }

    public function testReconcileOrphanedSessionsPreservesLiveTunnelServers(): void
    {
        // Bring one tunnel ACTIVE in the registry, then reconcile: its server's
        // open session must be excluded from the close (preserved), while every
        // other open session is reconciled closed.
        $capturedParams = null;
        $db = $this->createMock(\Workerman\MySQL\Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$capturedParams): int {
                $capturedParams = $params;
                return 0;
            },
        );
        $sessionManager = new RelaySessionManager($db, $this->logger);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);
        $relay = new RelayWorker($this->buildContainerWithSessions($sessionManager), 0);
        // HELLO brings a live tunnel for 'server-live' into the registry.
        $relay->onMessage($serverWs, $this->encodeServerHello('server-live'));
        self::assertInstanceOf(Tunnel::class, $this->tunnelManager->getTunnelForServer('server-live'));

        $relay->reconcileOrphanedSessions($this->tunnelManager, $this->logger);

        self::assertSame(
            ['reason' => 'reconciled_on_start', 'live_0' => 'server-live'],
            $capturedParams,
        );
    }

    // ---- HB-4.6e: relay-connect rate limit (WS close 1013) ---------------

    /**
     * The :8802 relay-connect surface must throttle inbound server connects by
     * remote IP and REJECT the over-limit handshake with WS code 1013 (WS≠HTTP:
     * no 429 body here). A legit reconnect after the window resets must pass.
     * This closes the H-H1 tunnel-displacement DoS (a flood of connects).
     */
    public function testRelayConnectRateLimitedAfterBurstThenReconnectPasses(): void
    {
        $now = 2_000_000;
        $clock = function () use (&$now): int {
            return $now;
        };
        // 3 connects/window/IP; advanceable clock so the reconnect is post-window.
        $limiter = new RateLimiter(60, 3, 10000, $clock);
        $relay = new RelayWorker($this->buildContainerWithLimiter($limiter), 0);

        // The 2 under-limit connects from one IP are NOT closed.
        for ($i = 0; $i < 2; $i++) {
            $conn = $this->createMock(TcpConnection::class);
            $conn->method('getRemoteIp')->willReturn('192.0.2.10');
            $conn->expects($this->never())->method('close');
            $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest());
        }

        // The 3rd connect from the same IP trips the limiter (count >= max) → the
        // handshake is rejected with a real WS close frame carrying code 1013
        // (L-4) before any HELLO processing.
        $limited = $this->createMock(TcpConnection::class);
        $limited->method('getRemoteIp')->willReturn('192.0.2.10');
        $relay->onWebSocketConnect($limited, $this->makeUpgradeRequest());
        $this->assertRejectedWithCloseFrame($limited, RelayWorker::CLOSE_TRY_AGAIN_LATER);

        // After the window resets, a legit reconnect from the same IP passes.
        $now += 61;
        $reconnect = $this->createMock(TcpConnection::class);
        $reconnect->method('getRemoteIp')->willReturn('192.0.2.10');
        $reconnect->expects($this->never())->method('close');
        $relay->onWebSocketConnect($reconnect, $this->makeUpgradeRequest());
    }

    /**
     * Buckets are keyed per remote IP, not a shared global counter — one noisy
     * IP tripping its limit must not starve a different, quiet IP.
     */
    public function testRelayConnectLimiterIsKeyedPerIp(): void
    {
        $limiter = new RateLimiter(60, 2);
        $relay = new RelayWorker($this->buildContainerWithLimiter($limiter), 0);

        // IP A: first connect passes, second trips (count >= 2).
        $a1 = $this->createMock(TcpConnection::class);
        $a1->method('getRemoteIp')->willReturn('192.0.2.1');
        $a1->expects($this->never())->method('close');
        $relay->onWebSocketConnect($a1, $this->makeUpgradeRequest());

        $a2 = $this->createMock(TcpConnection::class);
        $a2->method('getRemoteIp')->willReturn('192.0.2.1');
        $relay->onWebSocketConnect($a2, $this->makeUpgradeRequest());
        $this->assertRejectedWithCloseFrame($a2, RelayWorker::CLOSE_TRY_AGAIN_LATER);

        // IP B has its OWN bucket: its first connect passes even though IP A is
        // already tripped (a shared global counter would have closed this too).
        $b1 = $this->createMock(TcpConnection::class);
        $b1->method('getRemoteIp')->willReturn('192.0.2.2');
        $b1->expects($this->never())->method('close');
        $relay->onWebSocketConnect($b1, $this->makeUpgradeRequest());
    }

    /**
     * phlix-hub-tunnel-040: when an operator fronts :8802 and names the front
     * in TRUSTED_PROXIES, the bucket keys on the RESOLVED client IP (same
     * rightmost-untrusted-hop semantics as :8803/:8804/:8805 through
     * TrustedProxyResolver) — not the shared fronting peer. The client-forged
     * leftmost XFF hop must never win.
     */
    public function testRelayConnectKeysOnResolvedClientBehindTrustedFront(): void
    {
        putenv('TRUSTED_PROXIES=198.51.100.9');
        $limiter = new RecordingMountLimiter();
        $relay = new RelayWorker($this->buildContainerWithLimiter($limiter), 0);

        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('198.51.100.9');
        $conn->expects($this->never())->method('close');
        // Trusted front at the socket; forged leftmost hop, real client
        // appended rightmost by the front itself.
        $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest([
            'X-Forwarded-For' => '203.0.113.66, 192.0.2.10',
        ]));

        self::assertSame(
            ['relay_connect:192.0.2.10'],
            $limiter->hits,
            'a named front must shift the bucket onto the resolved client, never the shared peer or the forged hop',
        );
    }

    /**
     * phlix-hub-tunnel-040: the collapse this fix closes — two distinct real
     * servers behind one trusted front get DISTINCT buckets, so one noisy
     * server throttling cannot silently DoS every other server behind the
     * same front (the 10/60s relay-connect budget is per RESOLVED client).
     */
    public function testDistinctClientsBehindTrustedFrontGetDistinctRelayConnectBuckets(): void
    {
        putenv('TRUSTED_PROXIES=198.51.100.9');
        $limiter = new RecordingMountLimiter();
        $relay = new RelayWorker($this->buildContainerWithLimiter($limiter), 0);

        foreach (['192.0.2.1', '192.0.2.2'] as $clientIp) {
            $conn = $this->createMock(TcpConnection::class);
            $conn->method('getRemoteIp')->willReturn('198.51.100.9');
            $conn->expects($this->never())->method('close');
            $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest([
                'X-Forwarded-For' => '10.9.9.9, ' . $clientIp,
            ]));
        }

        self::assertSame(
            ['relay_connect:192.0.2.1', 'relay_connect:192.0.2.2'],
            $limiter->hits,
        );
    }

    /**
     * phlix-hub-tunnel-040 safety pin: with NO trusted front configured (the
     * direct-listener default, loopback-only trust), an untrusted peer's
     * X-Forwarded-For / X-Real-IP must not move the bucket key AT ALL — the
     * pre-fix raw-peer behavior is unchanged and adversarial headers inert.
     */
    public function testRelayConnectUntrustedPeerIgnoresForgedForwardedHeaders(): void
    {
        putenv('TRUSTED_PROXIES');
        $limiter = new RecordingMountLimiter();
        $relay = new RelayWorker($this->buildContainerWithLimiter($limiter), 0);

        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('192.0.2.10');
        $conn->expects($this->never())->method('close');
        $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest([
            'X-Forwarded-For' => '203.0.113.99',
            'X-Real-IP' => '203.0.113.98',
        ]));

        self::assertSame(['relay_connect:192.0.2.10'], $limiter->hits);
    }

    /**
     * hub-once-010: an unresolvable relay-connect limiter profile still fails
     * OPEN (null → no throttle) but must announce itself EXACTLY ONCE per
     * worker — a silent fail-open is an invisibly disabled safety control.
     */
    public function testUnresolvableRelayConnectLimiterIsAnnouncedOnce(): void
    {
        // buildContainer() has no RELAY_CONNECT service → get() throws →
        // resolveRelayConnectLimiter() catches and returns null.
        $relay = new RelayWorker($this->buildContainer(), 0);
        $resolve = new \ReflectionMethod(RelayWorker::class, 'resolveRelayConnectLimiter');

        self::assertNull($resolve->invoke($relay));
        self::assertNull($resolve->invoke($relay));

        $log = is_file($this->tmpDir . '/capture.log')
            ? (string) file_get_contents($this->tmpDir . '/capture.log')
            : '';
        self::assertSame(
            1,
            substr_count($log, 'Relay connect rate limiter unresolvable'),
            'the fail-open warning must be announced exactly once across repeated resolutions',
        );
        self::assertStringContainsString('failing OPEN', $log);
        self::assertStringContainsString(
            sprintf('"profile":"%s"', RateLimitProfiles::RELAY_CONNECT),
            $log,
        );
        self::assertStringContainsString('Unknown service', $log);
    }

    // ---- S-tunnel-044: pre-auth Origin gate (raw 403, pre-101) -------------

    /**
     * The :8802 wiring: a PRESENT but unlisted Origin is refused with the raw
     * HTTP 403 written INSIDE the upgrade hook — deliberately NOT via
     * WebSocketCloseFrame::reject(), which must complete the `101` first.
     * Asserting `onWebSocketConnected` stays UNSET is the shape proof: if it
     * were armed, the upgrade would have finished and the "gate" would have
     * handed the peer a live WebSocket. The refusal must also arm NOTHING
     * further (no first-message deadline) and log the announcement.
     */
    public function testOriginGateRefusesUnlistedOriginWithRawHttpBeforeUpgrade(): void
    {
        $loop = new ScriptedEventDriver();
        (new \ReflectionProperty(Timer::class, 'event'))->setValue(null, $loop);

        $relay = new RelayWorker(
            $this->buildContainer(),
            0,
            originGate: new RelayOriginGate(['https://hub.example.com']),
        );

        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('192.0.2.7');
        $conn->expects($this->once())
            ->method('close')
            ->with(RelayOriginGate::REFUSAL_RESPONSE, true);

        $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest(['Origin' => 'https://evil.example']));

        self::assertNull(
            $conn->onWebSocketConnected ?? null,
            'an Origin refusal must terminate the upgrade pre-101, not arm a post-handshake close frame',
        );
        self::assertSame([], $loop->delays, 'a refused connection must not arm a first-message deadline');
        self::assertSame(0, InboundHandshakeGuard::armedCount());

        $log = is_file($this->tmpDir . '/capture.log')
            ? (string) file_get_contents($this->tmpDir . '/capture.log')
            : '';
        self::assertStringContainsString('Origin not allowlisted', $log);
        self::assertStringContainsString('https://evil.example', $log);
    }

    /**
     * PRE-AUTH ordering: the gate runs before the relay-connect rate limiter,
     * so a refused browser origin cannot even spend a limiter token (and the
     * refusal shape is the 403, never the 1013 close frame).
     */
    public function testOriginGateRunsBeforeRateLimiterAndTouchesNoState(): void
    {
        $limiter = new RecordingMountLimiter();
        $relay = new RelayWorker(
            $this->buildContainerWithLimiter($limiter),
            0,
            originGate: new RelayOriginGate(['https://hub.example.com']),
        );

        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('192.0.2.7');
        $conn->expects($this->once())
            ->method('close')
            ->with(RelayOriginGate::REFUSAL_RESPONSE, true);

        $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest(['Origin' => 'https://evil.example']));

        self::assertSame([], $limiter->hits, 'the Origin gate must run ahead of the connect limiter');
    }

    /**
     * THE release-breaking regression this seat exists to avoid: an ABSENT
     * Origin — phlix-server's RelayConsumer, CLI probes, native apps — passes
     * the gate UNTOUCHED, even when the allowlist refuses every present
     * origin (the worker's own no-argument default). No close, and the hook
     * continues to its normal first-message-deadline arm.
     */
    public function testOriginGatePassesAbsentOriginThroughDefaultRefuseEverythingGate(): void
    {
        $loop = new ScriptedEventDriver();
        (new \ReflectionProperty(Timer::class, 'event'))->setValue(null, $loop);

        // No originGate argument at all: the shipped fail-closed-for-browsers
        // default must still leave native clients completely unaffected.
        $relay = new RelayWorker($this->buildContainer(), 0);

        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('192.0.2.8');
        $conn->method('getStatus')->willReturn(TcpConnection::STATUS_ESTABLISHED);
        $conn->method('send')->willReturn(true);
        $conn->expects($this->never())->method('close');

        $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest());

        self::assertSame(
            [30.0],
            $loop->delays,
            'an absent-Origin (native) connect must proceed through the whole hook',
        );
    }

    /**
     * Matching + case-variant Origins pass through the real header path
     * (Workerman lower-cases header names at parse; the gate normalizes the
     * VALUE), and the mismatch shapes that must die are exercised by
     * {@see RelayOriginGateTest} at the semantics level — here we pin they
     * are refused through the hook, not just in the unit.
     */
    public function testOriginGateAllowsListedAndCaseVariantOrigins(): void
    {
        $relay = new RelayWorker(
            $this->buildContainer(),
            0,
            originGate: new RelayOriginGate(['https://hub.example.com']),
        );

        foreach (['https://hub.example.com', 'HTTPS://Hub.Example.COM'] as $origin) {
            $conn = $this->createMock(TcpConnection::class);
            $conn->method('getRemoteIp')->willReturn('192.0.2.9');
            $conn->expects($this->never())->method('close');
            $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest(['Origin' => $origin]));
        }
    }

    /**
     * The suffix-traversal and scheme-substitution bypasses, refused through
     * the hook (each gets the raw 403; none gets a WebSocket).
     */
    public function testOriginGateRefusesBypassShapesThroughTheHook(): void
    {
        $relay = new RelayWorker(
            $this->buildContainer(),
            0,
            originGate: new RelayOriginGate(['https://allowed.test']),
        );

        foreach (
            [
                'evilhttp://allowed.test',
                'https://allowed.test.attacker.example',
                'https://allowed.test:8443',
                'https://allowed.test/',
            ] as $origin
        ) {
            $conn = $this->createMock(TcpConnection::class);
            $conn->method('getRemoteIp')->willReturn('192.0.2.11');
            $conn->expects($this->once())
                ->method('close')
                ->with(RelayOriginGate::REFUSAL_RESPONSE, true);
            $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest(['Origin' => $origin]));
            self::assertNull($conn->onWebSocketConnected ?? null, $origin . ' must be refused pre-101');
        }
    }

    /**
     * A present-but-MALFORMED Origin fails CLOSED through the hook too: the
     * empty header (`Origin:` on the wire) and the opaque `null` origin are
     * refused, never treated as "absent".
     */
    public function testOriginGateRefusesMalformedPresentOrigins(): void
    {
        $relay = new RelayWorker(
            $this->buildContainer(),
            0,
            originGate: new RelayOriginGate(['https://allowed.test']),
        );

        // 'Origin' => '' puts a present-but-empty header on the wire; the
        // vendor parses it to '' (not null) — the gate must read it as
        // PRESENT and refuse.
        foreach (['', '   ', 'null'] as $origin) {
            $conn = $this->createMock(TcpConnection::class);
            $conn->method('getRemoteIp')->willReturn('192.0.2.12');
            $conn->expects($this->once())
                ->method('close')
                ->with(RelayOriginGate::REFUSAL_RESPONSE, true);
            $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest(['Origin' => $origin]));
        }
    }

    /**
     * r1 minor cure (S-tunnel-044 round 1): the refusal close obeys the
     * estate's R2/R3 containment law. The hook runs on a resident worker's
     * callback funnel — a close() that throws there (peer already gone
     * mid-handshake is the COMMON case for a refused origin) must not escape:
     * an escaping throw reaches ConnectionInterface::error →
     * Worker::stopAll(250) and takes the worker — and every connection it
     * serves — down. Same containment WebSocketCloseFrame::reject() applies
     * to both its arms. The pin: the throw is contained (this call RETURNS
     * without propagating) and the failure is attributed in the log.
     */
    public function testOriginGateRefusalCloseThrowIsContained(): void
    {
        $relay = new RelayWorker(
            $this->buildContainer(),
            0,
            originGate: new RelayOriginGate(['https://hub.example.com']),
        );

        $conn = $this->createMock(TcpConnection::class);
        $conn->method('getRemoteIp')->willReturn('192.0.2.13');
        $conn->expects($this->once())
            ->method('close')
            ->with(RelayOriginGate::REFUSAL_RESPONSE, true)
            ->willThrowException(new RuntimeException('dead socket mid-teardown'));

        // Pre-cure this propagated straight out of the hook — the exact
        // process-killer the containment law exists to prevent.
        $relay->onWebSocketConnect($conn, $this->makeUpgradeRequest(['Origin' => 'https://evil.example']));

        self::addToAssertionCount(1); // reached without a rethrow

        $log = is_file($this->tmpDir . '/capture.log')
            ? (string) file_get_contents($this->tmpDir . '/capture.log')
            : '';
        self::assertStringContainsString('Origin refusal close failed — contained', $log);
        self::assertStringContainsString('dead socket mid-teardown', $log);
    }

    // ---- phlix-hub-tunnel-011: post-upgrade first-message window -----------

    /**
     * The real :8802 hook wiring: an upgrade RE-ARMS the first-message
     * deadline at the worker's configured bound (default 30 s here), and the
     * first deframed payload — a valid HELLO promoting a tunnel — cancels it.
     * A late fire of the adversarially-retained callback is then inert: the
     * promoted tunnel is never closed by an expired guard (identity gate),
     * and cancel-first ordering means the arrival itself acts before any
     * handleHello branch.
     */
    public function testUpgradeArmsFirstMessageDeadlineAndHelloCancelsIt(): void
    {
        $loop = new ScriptedEventDriver();
        (new \ReflectionProperty(Timer::class, 'event'))->setValue(null, $loop);

        $relay = new RelayWorker($this->buildContainer(), 0);

        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn('192.0.2.5');
        $connection->method('getStatus')->willReturn(TcpConnection::STATUS_ESTABLISHED);
        $connection->method('send')->willReturn(true);
        $connection->expects($this->never())->method('close');

        $relay->onWebSocketConnect($connection, $this->makeUpgradeRequest());

        self::assertSame([30.0], $loop->delays, 'the upgraded socket must arm the first-message deadline');
        self::assertSame(1, InboundHandshakeGuard::armedCount());

        $relay->onMessage($connection, $this->encodeServerHello('server-fm'));

        self::assertSame([0], $loop->cancelled, 'the first frame releases the deadline whatever its fate');
        self::assertSame(0, InboundHandshakeGuard::armedCount());
        self::assertInstanceOf(Tunnel::class, $this->tunnelManager->getTunnelForServer('server-fm'));

        $loop->fire(0);
        self::assertSame(0, InboundHandshakeGuard::armedCount(), 'late fire must be inert');
    }

    /**
     * Arm ORDERING: the deadline is armed after every refuse branch, so a
     * rate-limited connection — already on its rejection-close path — never
     * gains a second deadline of its own.
     */
    public function testRateLimitedUpgradeDoesNotArmFirstMessageDeadline(): void
    {
        $loop = new ScriptedEventDriver();
        (new \ReflectionProperty(Timer::class, 'event'))->setValue(null, $loop);

        $limiter = new RateLimiter(60, 2, 10000);
        $relay = new RelayWorker($this->buildContainerWithLimiter($limiter), 0);

        // First connect from the IP passes the limiter and arms (count 1 < 2).
        $passed = $this->createMock(TcpConnection::class);
        $passed->method('getRemoteIp')->willReturn('192.0.2.9');
        $passed->expects($this->never())->method('close');
        $relay->onWebSocketConnect($passed, $this->makeUpgradeRequest());
        self::assertSame([30.0], $loop->delays);

        // Second trips the limiter (count >= 2) → rejected with close 1013 and
        // NOTHING further armed for it.
        $limited = $this->createMock(TcpConnection::class);
        $limited->method('getRemoteIp')->willReturn('192.0.2.9');
        $relay->onWebSocketConnect($limited, $this->makeUpgradeRequest());
        $this->assertRejectedWithCloseFrame($limited, RelayWorker::CLOSE_TRY_AGAIN_LATER);

        self::assertSame(
            [30.0],
            $loop->delays,
            'a refused connection must not arm a first-message deadline',
        );
        self::assertSame(1, InboundHandshakeGuard::armedCount(), 'only the passed connection holds a slot');
    }

    // ---- Helpers ----------------------------------------------------------

    /**
     * L-4: assert a pre-upgrade rejection armed a real WS close-frame delivery.
     *
     * The mocked TcpConnection has no completed handshake (`context` null), so
     * {@see WebSocketCloseFrame::reject()} arms `onWebSocketConnected`; invoke
     * it to simulate Workerman finishing the `101` and assert the raw close
     * frame carrying $code is then delivered via close().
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
     * Build a minimal Workerman WS-upgrade Request. RelayWorker does not read
     * the request for routing (the server_id arrives in the first HELLO
     * message); since phlix-hub-tunnel-040 it DOES read the forwarded-IP
     * headers for the relay-connect limiter bucket key, so extra headers may
     * be injected here — `['X-Forwarded-For' => '…, …']` style pairs are added
     * after the base set (Workerman lower-cases header names at parse).
     *
     * @param array<string, string> $extraHeaders header name => value pairs
     */
    private function makeUpgradeRequest(array $extraHeaders = []): WorkermanRequest
    {
        $raw = "GET / HTTP/1.1\r\nHost: hub.example.com\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n";
        foreach ($extraHeaders as $name => $value) {
            $raw .= $name . ': ' . $value . "\r\n";
        }
        $raw .= "\r\n";

        return new WorkermanRequest($raw);
    }

    /**
     * PSR-11 container exposing the TunnelManager, the shared session manager,
     * and a specific relay-connect rate limiter under its per-surface container
     * id ({@see RateLimitProfiles::RELAY_CONNECT}).
     */
    private function buildContainerWithLimiter(RateLimiterInterface $limiter): ContainerInterface
    {
        $tunnelManager = $this->tunnelManager;
        $sessionManager = $this->sessionManager;

        return new class ($tunnelManager, $sessionManager, $limiter) implements ContainerInterface {
            public function __construct(
                private readonly TunnelManager $tunnelManager,
                private readonly RelaySessionManager $sessionManager,
                private readonly RateLimiterInterface $limiter,
            ) {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return match ($id) {
                    TunnelManager::class, TunnelManagerInterface::class => $this->tunnelManager,
                    RelaySessionManager::class => $this->sessionManager,
                    RateLimitProfiles::RELAY_CONNECT => $this->limiter,
                    default => throw new \RuntimeException("Unknown service: {$id}"),
                };
            }

            #[\Override]
            public function has(string $id): bool
            {
                return in_array($id, [
                    TunnelManager::class,
                    TunnelManagerInterface::class,
                    RelaySessionManager::class,
                    RateLimitProfiles::RELAY_CONNECT,
                ], true);
            }
        };
    }

    /**
     * Build the JSON HELLO text exactly as the media server emits it.
     */
    private function encodeServerHello(string $serverId): string
    {
        return (string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->enrollmentJwtFor($serverId),
            'server_id' => $serverId,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Build a binary relay frame independently of the hub's own encoder, in the
     * shared `[4B seq big-endian][1B type][2B len big-endian][payload]` layout.
     * This is what the server's RelayMessageFramer::encode() puts on the wire.
     */
    private function encodeServerFrame(RelayFrameType $type, int $seq, string $payload): string
    {
        return pack('N', $seq)
            . chr($type->value)
            . pack('n', strlen($payload))
            . $payload;
    }

    /**
     * Minimal PSR-11 container exposing the TunnelManager the worker resolves.
     */
    private function buildContainer(): ContainerInterface
    {
        return $this->buildContainerWithSessions($this->sessionManager);
    }

    /**
     * PSR-11 container exposing a SPECIFIC TunnelManager (e.g. one wired with a
     * rejecting jwtService for the DoS regression guard) plus the shared session
     * manager.
     */
    private function buildContainerFor(TunnelManager $tunnelManager): ContainerInterface
    {
        $sessionManager = $this->sessionManager;

        return new class ($tunnelManager, $sessionManager) implements ContainerInterface {
            public function __construct(
                private readonly TunnelManager $tunnelManager,
                private readonly RelaySessionManager $sessionManager,
            ) {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return match ($id) {
                    TunnelManager::class, TunnelManagerInterface::class => $this->tunnelManager,
                    RelaySessionManager::class => $this->sessionManager,
                    default => throw new \RuntimeException("Unknown service: {$id}"),
                };
            }

            #[\Override]
            public function has(string $id): bool
            {
                return in_array($id, [
                    TunnelManager::class,
                    TunnelManagerInterface::class,
                    RelaySessionManager::class,
                ], true);
            }
        };
    }

    /**
     * PSR-11 container exposing the TunnelManager plus a specific
     * RelaySessionManager (so the startup-reconciliation path can be exercised
     * with a DB-backed session manager).
     */
    private function buildContainerWithSessions(RelaySessionManager $sessionManager): ContainerInterface
    {
        $tunnelManager = $this->tunnelManager;

        return new class ($tunnelManager, $sessionManager) implements ContainerInterface {
            public function __construct(
                private readonly TunnelManager $tunnelManager,
                private readonly RelaySessionManager $sessionManager,
            ) {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return match ($id) {
                    TunnelManager::class, TunnelManagerInterface::class => $this->tunnelManager,
                    RelaySessionManager::class => $this->sessionManager,
                    default => throw new \RuntimeException("Unknown service: {$id}"),
                };
            }

            #[\Override]
            public function has(string $id): bool
            {
                return in_array($id, [
                    TunnelManager::class,
                    TunnelManagerInterface::class,
                    RelaySessionManager::class,
                ], true);
            }
        };
    }

    public function testFlushTickCatchIsALogBarrierWithoutCallerLevelRestore(): void
    {
        // S-hub-once-07 review MAJOR-1: the failed-persist hand-back lives in
        // MetricsFlushService::flush() section-granularly. A caller-level
        // restoreUnsentRollups() in this timer catch would re-send whole
        // windows whose ODKU sections already persisted (permanent additive
        // double-count), so the fold is shape-pinned here; the warn arm must
        // stay present.
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Relay/RelayWorker.php');

        self::assertNotSame('', $src, 'source-shape pin must read the real file');
        self::assertSame(0, substr_count($src, 'restoreUnsentRollups'));
        self::assertSame(0, substr_count($src, '$flushRegistry'));
        self::assertSame(1, substr_count($src, "'Metrics: relay flush tick failed'"));
    }
}
