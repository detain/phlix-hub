<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Relay\ClientConnection;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\TokenBucket;
use Phlix\Hub\Relay\Tunnel;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Relay\RelayHttpRequestCodec;
use Phlix\Shared\Relay\RelayHttpRequestHead;
use Phlix\Shared\Relay\RelayWireCodecInterface;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Workerman\Connection\TcpConnection;

class TunnelTest extends TestCase
{
    // Workerman's Timer statics and Worker registry are process-global; the trait
    // snapshots them before setUp() and restores them after tearDown().
    use WorkermanTimerRuntimeControl;

    private RelayWireCodecInterface $codec;
    private StructuredLogger&MockObject $logger;
    private StructuredLogger&MockObject $clientLogger;
    private RelaySessionManager&MockObject $sessionManager;
    private TcpConnection&MockObject $serverWs;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->codec = new FrameDecoder();
        $this->logger = $this->createMock(StructuredLogger::class);
        $this->clientLogger = $this->createMock(StructuredLogger::class);
        $this->sessionManager = $this->createMock(RelaySessionManager::class);
        $this->serverWs = $this->createMock(TcpConnection::class);
    }

    public function testTunnelInitializesWithPendingStatus(): void
    {
        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );

        $this->assertSame(Tunnel::STATUS_PENDING, $tunnel->status);
        $this->assertSame('server-123', $tunnel->serverId);
        $this->assertCount(0, $tunnel->clientConnections);
        // S-tunnel-038 (hub-tunnel-057) recorded choice: the dead per-tunnel
        // $seq property is DELETED, not stamped. It was never incremented and
        // no wire path read it — client-scoped frames carry the per-client
        // channel id in RelayFrame::$seq. The removed assertion pinned a
        // vestigial zero; this comment is the close-audit stamp.
        $this->assertNotEmpty($tunnel->tunnelId);
    }

    public function testTunnelTransitionsToActiveOnHello(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->expects($this->once())
            ->method('registerServer')
            ->with('server-123', $this->anything())
            ->willReturn($sessionId);

        $this->serverWs
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (string $data): bool {
                // Should be JSON hello_ack
                $decoded = json_decode($data, true);
                return is_array($decoded)
                    && ($decoded['type'] ?? null) === 'hello_ack'
                    && isset($decoded['relay_session_id'])
                    && isset($decoded['tunnel_id']);
            }));

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $this->permissiveJwtService('server-123'),
        );

        $helloPayload = json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->jwtWithKid('k1'),
            'server_id' => 'server-123',
        ]);

        self::assertIsString($helloPayload);
        $tunnel->onServerMessage($helloPayload);

        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
        $this->assertSame($sessionId, $tunnel->relaySessionId);
    }

    /**
     * S-tunnel-14 fail-closed pin: a tunnel constructed with NO enrollment-JWT
     * validator must refuse every HELLO — close('unauthorized'), never
     * registerServer, never send HELLO_ACK. The old "null skips validation"
     * affordance admitted tunnels whenever the validator was unwired.
     */
    public function testHelloWithNullJwtServiceFailsClosed(): void
    {
        $this->sessionManager->expects($this->never())->method('registerServer');
        $this->serverWs->expects($this->never())->method('send');

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );

        $tunnel->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->jwtWithKid('k1'),
            'server_id' => 'server-123',
        ]));

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    public function testTunnelClosesOnMalformedHello(): void
    {
        $this->sessionManager
            ->expects($this->never())
            ->method('registerServer');

        $this->serverWs
            ->expects($this->once())
            ->method('close');

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );

        // Send malformed HELLO (not JSON)
        $tunnel->onServerMessage('not valid json');

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    public function testSendToClientRoutesOnlyToTheOwningChannel(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        // Set up tunnel in ACTIVE state
        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );

        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        $this->serverWs->method('send');

        // Register two clients — they receive channel ids 1 and 2.
        $clientWs1 = $this->createMock(TcpConnection::class);
        $clientWs2 = $this->createMock(TcpConnection::class);

        $sentData1 = null;
        $sentData2 = null;

        // Only client 1 must receive the channel-1 DATA frame.
        $clientWs1
            ->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (string $data) use (&$sentData1): void {
                $sentData1 = $data;
            });
        $clientWs2
            ->expects($this->never())
            ->method('send');

        $client1 = new ClientConnection($clientWs1, 'server-123', 'client-1', $this->clientLogger, '');
        $client2 = new ClientConnection($clientWs2, 'server-123', 'client-2', $this->clientLogger, '');

        $tunnel->registerClient($client1);
        $tunnel->registerClient($client2);

        $this->assertSame(1, $client1->channelId);
        $this->assertSame(2, $client2->channelId);

        // DATA for channel 1 must reach only client 1.
        $frame = new RelayFrame(RelayFrameType::DATA, $client1->channelId, 'hello world');
        $tunnel->sendToClient($client1->channelId, $frame);

        $this->assertNotNull($sentData1);

        // Decode what client 1 received and confirm the payload survived.
        $decoded = $this->codec->decode($sentData1);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame('hello world', $decoded->payload);
        $this->assertSame(1, $decoded->channelId());
    }

    public function testSendToClientDropsDataForUnknownChannel(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        $this->serverWs->method('send');

        // One registered client on channel 1.
        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->expects($this->never())->method('send');
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        // DATA for a channel that was never assigned (99) must be dropped.
        $frame = new RelayFrame(RelayFrameType::DATA, 99, 'orphan');
        $tunnel->sendToClient(99, $frame);

        // bytesIn untouched — nothing delivered.
        $this->assertSame(0, $tunnel->getBytesIn());
    }

    public function testSendToServerEncodesAndRecordsBytes(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        // Set up tunnel in ACTIVE state
        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $sentData = null;
        $this->serverWs
            ->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (string $data) use (&$sentData): void {
                $sentData = $data;
            });

        $this->sessionManager
            ->expects($this->once())
            ->method('recordBytesOut')
            ->with($sessionId, $this->greaterThan(0));

        $frame = new RelayFrame(RelayFrameType::DATA, 1, 'hello server');

        $tunnel->sendToServer($frame);

        $this->assertNotNull($sentData);
    }

    public function testServerCloseClosesAllClientsAndSession(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        // Set up tunnel in ACTIVE state
        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        // Add a mock client connection
        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->expects($this->once())->method('send');
        $clientWs->expects($this->once())->method('close');

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->clientConnections->offsetSet($client, true);

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with($sessionId, 'server_disconnected');

        $tunnel->onServerClose();

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
        $this->assertCount(0, $tunnel->clientConnections);
    }

    public function testIsStaleReturnsTrueWhenIdle(): void
    {
        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );

        // Set lastFrameAt to 100 seconds ago
        $tunnel->lastFrameAt = time() - 100;

        $this->assertTrue($tunnel->isStale(90));
        $this->assertFalse($tunnel->isStale(120));
    }

    public function testRegisterClientSendsClientConnectToServer(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $sentData = null;
        $this->serverWs
            ->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (string $data) use (&$sentData): void {
                $sentData = $data;
            });

        $clientWs = $this->createMock(TcpConnection::class);
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, 'relay-session-1');

        $tunnel->registerClient($client);

        $this->assertCount(1, $tunnel->clientConnections);
        $this->assertNotNull($sentData);

        // Verify CLIENT_CONNECT frame was sent
        $decoded = $this->codec->decode($sentData);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::CLIENT_CONNECT, $decoded->type);
    }

    public function testRemoveClientSendsClientDisconnectToServer(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $clientWs = $this->createMock(TcpConnection::class);
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, 'relay-session-1');

        // Capture every frame sent to the server (CLIENT_CONNECT then DISCONNECT).
        /** @var list<string> $sent */
        $sent = [];
        $this->serverWs
            ->method('send')
            ->willReturnCallback(function (string $data) use (&$sent): void {
                $sent[] = $data;
            });

        $tunnel->registerClient($client); // assigns channel 1, sends CLIENT_CONNECT
        $channelId = $client->channelId;
        $this->assertSame(1, $channelId);

        $tunnel->removeClient($client);

        $this->assertCount(0, $tunnel->clientConnections);
        $this->assertNotEmpty($sent);

        // The LAST frame sent is the CLIENT_DISCONNECT, tagged with the channel id.
        $decoded = $this->codec->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::CLIENT_DISCONNECT, $decoded->type);
        $this->assertSame($channelId, $decoded->channelId());
    }

    public function testSendHeartbeatDoesNotTouchLastFrameAt(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $initialLastFrameAt = $tunnel->lastFrameAt;

        usleep(1000);
        $tunnel->sendHeartbeat();

        $this->assertSame($initialLastFrameAt, $tunnel->lastFrameAt);
    }

    public function testIsStaleReflectsLastInboundFrameNotOutboundHeartbeat(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $tunnel->lastFrameAt = time() - 100;
        $this->assertTrue($tunnel->isStale(90));

        usleep(1000);
        $tunnel->sendHeartbeat();

        $this->assertTrue(
            $tunnel->isStale(90),
            'Tunnel should still be stale after outbound heartbeat (lastFrameAt must not be refreshed by sendHeartbeat)'
        );

        $tunnel->onServerMessage($this->codec->encode(RelayFrameType::HEARTBEAT, 0, ''));

        $this->assertFalse(
            $tunnel->isStale(90),
            'Tunnel should not be stale after inbound heartbeat (lastFrameAt updated by onServerMessage)'
        );
    }

    public function testSendToClientRecordsBytesInForTheTargetOnly(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        $this->serverWs->method('send');

        // Three registered clients (channels 1, 2, 3).
        $clientWs1 = $this->createMock(TcpConnection::class);
        $clientWs2 = $this->createMock(TcpConnection::class);
        $clientWs3 = $this->createMock(TcpConnection::class);
        $clientWs1->method('send');
        $clientWs2->method('send');
        $clientWs3->method('send');

        $client1 = new ClientConnection($clientWs1, 'server-123', 'client-1', $this->clientLogger, '');
        $client2 = new ClientConnection($clientWs2, 'server-123', 'client-2', $this->clientLogger, '');
        $client3 = new ClientConnection($clientWs3, 'server-123', 'client-3', $this->clientLogger, '');

        $tunnel->registerClient($client1);
        $tunnel->registerClient($client2);
        $tunnel->registerClient($client3);

        // recordBytesIn is called exactly once — only for the routed client.
        $this->sessionManager
            ->expects($this->once())
            ->method('recordBytesIn')
            ->with($sessionId, $this->greaterThan(0));

        $frame = new RelayFrame(RelayFrameType::DATA, $client2->channelId, 'hello world');
        $tunnel->sendToClient($client2->channelId, $frame);

        $this->assertGreaterThan(0, $tunnel->getBytesIn());
    }

    public function testSendToServerIncrementsBytesOut(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $this->serverWs->method('send');

        $this->assertSame(0, $tunnel->getBytesOut());

        $frame = new RelayFrame(RelayFrameType::DATA, 1, 'hello');
        $tunnel->sendToServer($frame);

        $this->assertGreaterThan(0, $tunnel->getBytesOut());
    }

    public function testSendToClientIncrementsBytesIn(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        $this->serverWs->method('send');

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send');

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        $this->assertSame(0, $tunnel->getBytesIn());

        $frame = new RelayFrame(RelayFrameType::DATA, $client->channelId, 'hello world');
        $tunnel->sendToClient($client->channelId, $frame);

        $this->assertGreaterThan(0, $tunnel->getBytesIn());
    }

    public function testClientToServerDataIsTaggedWithChannelId(): void
    {
        $sessionId = 'session-456';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        /** @var list<string> $sent */
        $sent = [];
        $this->serverWs
            ->method('send')
            ->willReturnCallback(function (string $data) use (&$sent): bool {
                $sent[] = $data;
                return true;
            });

        $client = new ClientConnection(
            $this->createMock(TcpConnection::class),
            'server-123',
            'client-1',
            $this->clientLogger,
            '',
        );
        $tunnel->registerClient($client); // channel 1; CLIENT_CONNECT is sent

        // Client sends DATA with an arbitrary seq — the hub must overwrite it
        // with the client's channel id before forwarding to the server.
        $clientFrame = new RelayFrame(RelayFrameType::DATA, 999, 'client-bytes');
        $tunnel->sendClientData($client, $clientFrame);

        // Last frame sent to the server is the tagged DATA frame.
        $decoded = $this->codec->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::DATA, $decoded->type);
        $this->assertSame($client->channelId, $decoded->channelId());
        $this->assertSame('client-bytes', $decoded->payload);
    }

    /**
     * Build a syntactically valid JWT whose header carries the given kid.
     */
    private function jwtWithKid(string $kid): string
    {
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        return $b64((string) json_encode(['alg' => 'EdDSA', 'kid' => $kid]))
            . '.' . $b64('{}')
            . '.' . $b64('signature');
    }

    /**
     * S-tunnel-19 (phlix-hub-tunnel-053): a cryptographically valid HELLO must
     * still be refused when the `servers` row is gone — deregistered servers
     * may not re-admit on token validity alone. RelaySessionManager::registerServer
     * performs the row SELECT and throws SERVER_NOT_FOUND; the tunnel now
     * converts that into the existing structured close() path: no throw out of
     * onServerMessage, no HELLO_ACK on the wire, tunnel CLOSED, so
     * RelayWorker::handleHello runs abortPendingConnection as for any other
     * HELLO-stage rejection.
     */
    public function testHelloWithValidJwtButMissingServerRowIsRejected(): void
    {
        $this->sessionManager
            ->expects($this->once())
            ->method('registerServer')
            ->with('server-123', $this->anything())
            ->willThrowException(new \InvalidArgumentException(RelaySessionManager::ROW_GONE_SENTINEL));

        $this->serverWs
            ->expects($this->never())
            ->method('send');

        $this->serverWs
            ->expects($this->once())
            ->method('close');

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $this->permissiveJwtService('server-123'),
        );

        $helloPayload = json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->jwtWithKid('k1'),
            'server_id' => 'server-123',
        ]);

        self::assertIsString($helloPayload);
        $tunnel->onServerMessage($helloPayload);

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
        $this->assertNull($tunnel->relaySessionId);
    }

    /**
     * An unexpected InvalidArgumentException from registerServer (wiring/DB
     * fault, not the SERVER_NOT_FOUND row-gone contract) must NOT be laundered
     * into an 'unauthorized' rejection — it rethrows to the caller unchanged.
     */
    public function testHelloRethrowsNonServerNotFoundRegisterFailure(): void
    {
        $this->sessionManager
            ->expects($this->once())
            ->method('registerServer')
            ->willThrowException(new \InvalidArgumentException('DB_WENT_AWAY'));

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $this->permissiveJwtService('server-123'),
        );

        $helloPayload = json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->jwtWithKid('k1'),
            'server_id' => 'server-123',
        ]);

        self::assertIsString($helloPayload);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DB_WENT_AWAY');
        $tunnel->onServerMessage($helloPayload);
    }

    /**
     * A permissive EnrollmentJwtService double: any JWT whose header carries a
     * kid validates and binds to $serverId. Tests that activate a tunnel via
     * the HELLO wire path wire one explicitly — the null-validator arm now
     * fails closed (S-tunnel-14), so a null service can no longer admit.
     */
    private function permissiveJwtService(string $serverId): \Phlix\Hub\Hub\EnrollmentJwtService
    {
        $jwtService = $this->createMock(\Phlix\Hub\Hub\EnrollmentJwtService::class);
        $jwtService->method('validateEnrollmentJwt')
            ->willReturn(['server_id' => $serverId]);

        return $jwtService;
    }

    public function testHelloWithValidJwtActivatesTunnel(): void
    {
        $jwt = $this->jwtWithKid('k1');

        $jwtService = $this->createMock(\Phlix\Hub\Hub\EnrollmentJwtService::class);
        $jwtService->expects($this->once())
            ->method('validateEnrollmentJwt')
            ->with($jwt, 'k1')
            ->willReturn(['server_id' => 'server-123']);

        $this->sessionManager->method('registerServer')->willReturn('sess-1');

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $jwtService,
        );

        $tunnel->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $jwt,
            'server_id' => 'server-123',
        ]));

        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
    }

    public function testHelloWithInvalidJwtRejectsTunnel(): void
    {
        $jwt = $this->jwtWithKid('k1');

        $jwtService = $this->createMock(\Phlix\Hub\Hub\EnrollmentJwtService::class);
        $jwtService->method('validateEnrollmentJwt')->willReturn(null);

        $this->sessionManager->expects($this->never())->method('registerServer');
        $this->serverWs->expects($this->once())->method('close');

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $jwtService,
        );

        $tunnel->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $jwt,
            'server_id' => 'server-123',
        ]));

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    public function testHelloWithMismatchedServerIdInJwtRejectsTunnel(): void
    {
        $jwt = $this->jwtWithKid('k1');

        $jwtService = $this->createMock(\Phlix\Hub\Hub\EnrollmentJwtService::class);
        // Token is valid but minted for a different server.
        $jwtService->method('validateEnrollmentJwt')->willReturn(['server_id' => 'other-server']);

        $this->sessionManager->expects($this->never())->method('registerServer');

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $jwtService,
        );

        $tunnel->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $jwt,
            'server_id' => 'server-123',
        ]));

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    public function testHttpResponseFrameIsRoutedToProxyManager(): void
    {
        $managerLogger = $this->createMock(StructuredLogger::class);
        // An HTTP_RESPONSE for an unknown request id makes the manager log a
        // warning — proving the tunnel routed the frame to it.
        $managerLogger->expects($this->atLeastOnce())->method('warning');

        $proxyManager = new \Phlix\Hub\Relay\RelayProxyManager(
            $this->createMock(\Phlix\Hub\Relay\TunnelManagerInterface::class),
            $managerLogger,
            30,
            static function (string $e, array $d): void {
            },
        );

        $this->sessionManager->method('registerServer')->willReturn('sess-1');

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $this->permissiveJwtService('server-123'),
            $proxyManager,
        );

        // Activate.
        $tunnel->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->jwtWithKid('k1'),
            'server_id' => 'server-123',
        ]));

        // Feed an HTTP_RESPONSE frame (END chunk) for an unknown request id.
        $frame = $this->codec->encode(
            RelayFrameType::HTTP_RESPONSE,
            12345,
            \Phlix\Shared\Relay\RelayHttpResponseCodec::encodeEnd(),
        );
        $tunnel->onServerMessage($frame);

        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
    }

    /**
     * C-1 (hub__secnet) end-to-end: an HTTP_RESPONSE frame whose seq names a
     * request owned by ANOTHER server's tunnel must be refused at the tunnel
     * boundary — the arrival tunnel forwards its OWN authenticated server id and
     * the proxy manager rejects the mismatch — while the owning tunnel can
     * still complete the same request. Drives the real wire path
     * (onServerMessage → handleBinaryFrame → onHttpResponse → manager), not a
     * direct manager call, so the identity threading itself is pinned.
     */
    public function testHttpResponseOverForeignTunnelCannotTouchAnotherServersRequest(): void
    {
        $published = [];
        $managerLogger = $this->createMock(StructuredLogger::class);
        $managerLogger
            ->expects($this->once())
            ->method('warning')
            ->with(
                'Relay proxy: HTTP_RESPONSE arrived on foreign tunnel, dropping',
                $this->callback(static fn (array $ctx): bool => ($ctx['tunnel_server_id'] ?? null) === 'server-evil'
                    && ($ctx['owner_server_id'] ?? null) === 'server-123'),
            );

        $proxyManager = new \Phlix\Hub\Relay\RelayProxyManager(
            $this->createMock(\Phlix\Hub\Relay\TunnelManagerInterface::class),
            $managerLogger,
            30,
            static function (string $event, array $data) use (&$published): void {
                $published[] = ['event' => $event, 'data' => $data];
            },
        );

        $this->sessionManager->method('registerServer')->willReturn('sess-1');

        // Victim tunnel owns request id 42 (seeded below).
        $victim = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $this->permissiveJwtService('server-123'),
            $proxyManager,
        );
        $victim->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->jwtWithKid('k1'),
            'server_id' => 'server-123',
        ]));

        // Attacker tunnel: a legitimately-registered DIFFERENT server.
        $evilWs = $this->createMock(TcpConnection::class);
        $evilWs->method('send')->willReturn(true);
        $attacker = new Tunnel(
            'server-evil',
            $evilWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            $this->permissiveJwtService('server-evil'),
            $proxyManager,
        );
        $attacker->onServerMessage((string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->jwtWithKid('k1'),
            'server_id' => 'server-evil',
        ]));

        $this->seedPendingRequest($proxyManager, 'server-123');

        // Forge an END for the victim's request id on the ATTACKER's tunnel.
        $frame = $this->codec->encode(
            RelayFrameType::HTTP_RESPONSE,
            42,
            \Phlix\Shared\Relay\RelayHttpResponseCodec::encodeEnd(),
        );
        $attacker->onServerMessage($frame);

        $this->assertCount(0, $published, 'a forged response must not reach the victim reply channel');
        $this->assertArrayHasKey(42, $this->pendingRequests($proxyManager), 'the victim entry survives the forgery');

        // The owning tunnel completes the very same frame byte-for-byte.
        $victim->onServerMessage($frame);
        $this->assertCount(1, $published, 'the owner tunnel must still complete its request');
        $this->assertSame('reply-x', $published[0]['event']);
        $this->assertSame('client-req-1', $published[0]['data']['request_id']);
        $this->assertArrayNotHasKey(42, $this->pendingRequests($proxyManager));
    }

    public function testActiveTunnelClosesCleanlyOnUndecodableFrame(): void
    {
        // A JSON HELLO/HELLO_ACK ({"type":...) arriving on an already-ACTIVE
        // tunnel is read by the binary FrameDecoder as frame type 0x70 ('p', the
        // 5th byte of `{"type"`). This must NOT bubble the InvalidFrameTypeException
        // out of the Workerman message callback; the tunnel must close cleanly so
        // the server reconnects and re-handshakes.
        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $this->logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                'Relay: undecodable frame from server, closing tunnel to resync',
                $this->callback(static fn (array $ctx): bool => isset($ctx['error'])
                    && str_contains((string) $ctx['error'], '0x70')),
            );

        // Does not throw (the assertion below is only reached if it returned).
        $tunnel->onServerMessage('{"type":"hello","enrollment_jwt":"a.b.c","server_id":"server-123"}');

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    // ---------------------------------------------------------------------
    // HB-1.2 — data-plane backpressure: no silent drop of a DATA/body frame.
    // ---------------------------------------------------------------------

    /**
     * Build an already-ACTIVE tunnel wired to the shared mocks.
     */
    private function activeTunnel(string $sessionId = 'session-456'): Tunnel
    {
        $this->sessionManager->method('registerServer')->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        return $tunnel;
    }

    /**
     * CLIENT DATA path: when a client's send buffer is full, the server→client
     * DATA frame must NOT be dropped (Workerman discards the package on a full
     * buffer). It must be re-queued, the SERVER paused (upstream backpressure),
     * and the frame delivered byte-exact when the client's buffer drains.
     */
    public function testSendToClientRequeuesDroppedFrameAndDeliversItOnDrain(): void
    {
        $tunnel = $this->activeTunnel();

        // AC (b)/(c): server recv paused when the client fills, resumed on drain.
        $this->serverWs->expects($this->once())->method('pauseRecv');
        $this->serverWs->expects($this->once())->method('resumeRecv');
        $this->serverWs->method('send')->willReturn(true); // CLIENT_CONNECT

        // Client whose buffer is "full" for the first send, then drains.
        $clientWs = $this->createMock(TcpConnection::class);
        /** @var bool $full */
        $full = true;
        /** @var list<string> $delivered */
        $delivered = [];
        $clientWs->method('send')->willReturnCallback(
            function (string $data) use (&$full, &$delivered): bool {
                if ($full) {
                    return false; // buffer full — Workerman would DROP this frame
                }
                $delivered[] = $data;
                return true;
            }
        );

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client); // channel 1

        $frame = new RelayFrame(RelayFrameType::DATA, $client->channelId, 'STREAM-PAYLOAD');
        $tunnel->sendToClient($client->channelId, $frame);

        // Nothing delivered yet and no bytes counted — the frame is held, not lost.
        $this->assertSame([], $delivered, 'frame must not be delivered while the buffer is full');
        $this->assertSame(0, $tunnel->getBytesIn());

        // Buffer drains — invoke the onBufferDrain handler the tunnel armed.
        $this->assertIsCallable($clientWs->onBufferDrain);
        /** @var bool $full */
        $full = false;
        ($clientWs->onBufferDrain)();

        // AC (a): the previously-failing frame is delivered byte-exact — zero loss.
        /** @var list<string> $delivered — re-widened: the send() double fills it from the mock callback. */
        $this->assertCount(1, $delivered);
        $decoded = $this->codec->decode($delivered[0]);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame('STREAM-PAYLOAD', $decoded->payload);
        $this->assertSame($client->channelId, $decoded->channelId());
        $this->assertGreaterThan(0, $tunnel->getBytesIn());
    }

    /**
     * CLIENT DATA path: if the client's buffer never drains, the safety timeout
     * closes the tunnel with the backpressure-timeout reason (a hard, visible
     * failure) rather than leaving a silently corrupt stream.
     */
    public function testClientBackpressureTimeoutClosesTunnel(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');
        $this->serverWs->expects($this->once())->method('close');

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(false); // permanently full

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'backpressure_timeout');

        $frame = new RelayFrame(RelayFrameType::DATA, $client->channelId, 'x');
        $tunnel->sendToClient($client->channelId, $frame); // congested; drain never comes

        // Simulate the safety timer firing (armed via Timer::add, a no-op in tests).
        $method = new \ReflectionMethod($tunnel, 'handleClientBackpressureTimeout');
        $method->invoke($tunnel);

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    /**
     * H-R6 reconnect-drain: a VALIDATED reconnect moves the incumbent to CLOSING
     * and keeps its clients + server connection alive for the grace period, then
     * hard-closes when the grace timer fires — WITHOUT failing the server's
     * in-flight proxy requests (those now belong to the promoted tunnel, and
     * failServer() is keyed by server_id).
     */
    public function testBeginDrainKeepsClientsDuringGraceThenClosesWithoutFailserver(): void
    {
        // RelayProxyManager is final (cannot be mocked); use a real one and seed
        // one in-flight request for this server. The drain-end close must LEAVE it
        // pending — failServer() (keyed by server_id) would kill the newly
        // promoted tunnel's requests too, defeating the drain.
        $proxyManager = $this->newProxyManager();
        $this->seedPendingRequest($proxyManager, 'server-123');

        $this->sessionManager->method('registerServer')->willReturn('session-456');
        $this->serverWs->method('send')->willReturn(true);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            null,
            $proxyManager,
        );
        $tunnel->relaySessionId = 'session-456';
        $tunnel->status = Tunnel::STATUS_ACTIVE;

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(true);
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        // Begin draining: CLOSING, but clients stay connected during the grace and
        // the in-flight request is untouched.
        $tunnel->beginDrain(5.0, 'server_replaced');
        $this->assertSame(Tunnel::STATUS_CLOSING, $tunnel->status);
        $this->assertCount(1, $tunnel->clientConnections, 'client must stay connected during drain');
        $this->assertCount(1, $this->pendingRequests($proxyManager), 'in-flight request survives during drain');

        // Grace expires → hard close: client disconnected, session closed.
        $clientWs->expects($this->once())->method('close');
        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'server_replaced');

        $method = new \ReflectionMethod($tunnel, 'handleDrainTimeout');
        $method->invoke($tunnel);

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
        $this->assertCount(0, $tunnel->clientConnections);
        // The in-flight request is NOT failed at drain end (belongs to the
        // promoted tunnel now).
        $this->assertCount(
            1,
            $this->pendingRequests($proxyManager),
            'drain-end close must NOT failServer() the promoted tunnel\'s requests',
        );
    }

    /**
     * M-4 regression: while a tunnel DRAINS (H-R6 grace after a validated
     * reconnect), server→client DATA must keep reaching mounted clients. The
     * old `status !== ACTIVE` early-return silently dropped every drained
     * frame — clients stalled mid-response until the grace-expiry DISCONNECTED.
     */
    public function testDrainingTunnelStillDeliversServerDataToMountedClients(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);

        $clientWs = $this->createMock(TcpConnection::class);
        /** @var list<string> $delivered */
        $delivered = [];
        $clientWs->method('send')->willReturnCallback(
            function (mixed $data) use (&$delivered): bool {
                $this->assertIsString($data);
                $delivered[] = $data;
                return true;
            }
        );

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client); // channel assigned while ACTIVE

        // Enter the drain window.
        $tunnel->beginDrain(5.0, 'server_replaced');
        $this->assertSame(Tunnel::STATUS_CLOSING, $tunnel->status);

        // Server→client DATA arriving mid-drain must be DELIVERED, not dropped.
        $tunnel->onServerMessage($this->codec->encode(RelayFrameType::DATA, $client->channelId, 'DRAIN-DELIVERED'));

        $this->assertCount(1, $delivered, 'mid-drain DATA must reach the mounted client');
        $decoded = $this->codec->decode($delivered[0]);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame('DRAIN-DELIVERED', $decoded->payload);
        $this->assertSame($client->channelId, $decoded->channelId());
    }

    /**
     * M-4 regression: client→server request bytes must keep flowing while the
     * incumbent drains — its server connection is deliberately still open, so
     * refusing the forward (the old sendToServer/sendClientData guards) would
     * stall in-flight uploads the drain exists to finish.
     */
    public function testDrainingTunnelStillForwardsClientDataToServer(): void
    {
        $tunnel = $this->activeTunnel();
        /** @var list<string> $toServer */
        $toServer = [];
        $this->serverWs->method('send')->willReturnCallback(
            function (mixed $data) use (&$toServer): bool {
                $this->assertIsString($data);
                $toServer[] = $data;
                return true;
            }
        );

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(true);

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        $tunnel->beginDrain(5.0, 'server_replaced');
        $this->assertSame(Tunnel::STATUS_CLOSING, $tunnel->status);

        $before = count($toServer); // CLIENT_CONNECT already sent while ACTIVE
        $tunnel->sendClientData($client, new RelayFrame(RelayFrameType::DATA, 0, 'UPLOAD-CHUNK'));

        $this->assertCount($before + 1, $toServer, 'mid-drain client bytes must reach the server');
        $decoded = $this->codec->decode($toServer[$before]);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame('UPLOAD-CHUNK', $decoded->payload);
    }

    /**
     * M-4 boundary: draining tunnels DELIVER but never ACCEPT new mounts —
     * a new client belongs on the promoted tunnel, not one about to die.
     */
    public function testDrainingTunnelRefusesNewClientRegistration(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);

        $tunnel->beginDrain(5.0, 'server_replaced');

        $clientWs = $this->createMock(TcpConnection::class);
        $client = new ClientConnection($clientWs, 'server-123', 'client-late', $this->clientLogger, '');
        $tunnel->registerClient($client);

        $this->assertCount(0, $tunnel->clientConnections, 'no mounts accepted while draining');
        $this->assertSame(0, $client->channelId, 'channel never assigned');
    }

    /**
     * A rejected tunnel that never activated (no relay session) must NOT fail the
     * server's in-flight requests when it closes — otherwise a bad HELLO would
     * 503 the legitimate incumbent's requests (HB-2.2 residual DoS via
     * failServer(), which is keyed by server_id).
     */
    public function testCloseOfNeverActivatedTunnelDoesNotFailserver(): void
    {
        $proxyManager = $this->newProxyManager();
        $this->seedPendingRequest($proxyManager, 'server-123');

        $this->serverWs->method('send')->willReturn(true);

        // PENDING tunnel: no relaySessionId assigned (never validated/activated).
        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
            null,
            null,
            $proxyManager,
        );
        $this->assertSame(Tunnel::STATUS_PENDING, $tunnel->status);
        $this->assertNull($tunnel->relaySessionId);

        $tunnel->close('unauthorized');

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
        // The incumbent's in-flight request must survive the rejected tunnel's close.
        $this->assertCount(
            1,
            $this->pendingRequests($proxyManager),
            'a never-activated tunnel must NOT failServer() the incumbent\'s requests',
        );
    }

    /**
     * Build a real {@see \Phlix\Hub\Relay\RelayProxyManager} (it is final and
     * cannot be doubled) with a stub tunnel manager and a no-op error emitter.
     */
    private function newProxyManager(): \Phlix\Hub\Relay\RelayProxyManager
    {
        return new \Phlix\Hub\Relay\RelayProxyManager(
            $this->createMock(\Phlix\Hub\Relay\TunnelManagerInterface::class),
            $this->createMock(StructuredLogger::class),
            30,
            static function (string $e, array $d): void {
            },
        );
    }

    /**
     * Seed one in-flight pending request for $serverId into the proxy manager's
     * private map (the request-registration path needs a live tunnel + channel).
     */
    private function seedPendingRequest(\Phlix\Hub\Relay\RelayProxyManager $pm, string $serverId): void
    {
        $prop = new \ReflectionProperty(\Phlix\Hub\Relay\RelayProxyManager::class, 'pending');
        $prop->setValue($pm, [
            42 => [
                'reply_event' => 'reply-x',
                'request_id' => 'client-req-1',
                'server_id' => $serverId,
                'head' => null,
                'body' => '',
                'stream' => false,
                'stream_started' => false,
                'first_byte_recorded' => false,
                'timeout' => 30.0,
                'stream_opened_at' => microtime(true),
                'sent_at' => microtime(true),
                'lastActivityAt' => microtime(true),
            ],
        ]);
    }

    /**
     * Read the proxy manager's private pending-request map for assertions.
     *
     * @return array<int, mixed>
     */
    private function pendingRequests(\Phlix\Hub\Relay\RelayProxyManager $pm): array
    {
        $prop = new \ReflectionProperty(\Phlix\Hub\Relay\RelayProxyManager::class, 'pending');
        /** @var array<int, mixed> $pending */
        $pending = $prop->getValue($pm);
        return $pending;
    }

    /**
     * SERVER low-priority BODY path: when the server's send buffer is full, an
     * HTTP_REQUEST body chunk must NOT be dropped. It must be re-queued, all
     * clients paused (upstream backpressure), and the frame delivered byte-exact
     * when the server's buffer drains.
     */
    public function testSendToServerBodyRequeuesDroppedFrameAndDeliversItOnDrain(): void
    {
        $tunnel = $this->activeTunnel();

        // AC (b)/(c): the OPPOSITE side (all clients) is paused/resumed.
        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(true);
        $clientWs->expects($this->once())->method('pauseRecv');
        $clientWs->expects($this->once())->method('resumeRecv');
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');

        /** @var bool $full */
        $full = false;
        /** @var list<string> $sent */
        $sent = [];
        $this->serverWs->method('send')->willReturnCallback(
            function (string $data) use (&$full, &$sent): bool {
                if ($full) {
                    return false; // buffer full — Workerman would DROP this frame
                }
                $sent[] = $data;
                return true;
            }
        );

        $tunnel->registerClient($client); // CLIENT_CONNECT sent while not full
        $sentBeforeBody = count($sent);

        // Now the server's send buffer is full.
        /** @var bool $full */
        $full = true;

        // REAL wire codec: a chunked HTTP_REQUEST BODY sub-frame is a tag-byte
        // payload (chr(0x02) . bytes), NOT {"kind":"body"} JSON. This is the
        // production classification path — the old json-shaped payload masked
        // the fault where json_decode threw on the tag byte.
        $bodyPayload = RelayHttpRequestCodec::encodeBody('BODY-BYTES');
        $bodyFrame = new RelayFrame(RelayFrameType::HTTP_REQUEST, 7, $bodyPayload);
        $tunnel->sendToServer($bodyFrame);

        // Held, not sent — the frame is queued rather than dropped.
        $this->assertCount($sentBeforeBody, $sent, 'body frame must not be sent while the buffer is full');

        // Buffer drains — invoke the server onBufferDrain handler the tunnel armed.
        $this->assertIsCallable($this->serverWs->onBufferDrain);
        /** @var bool $full */
        $full = false;
        ($this->serverWs->onBufferDrain)();

        // AC (a): the previously-failing body frame is delivered byte-exact.
        $this->assertCount($sentBeforeBody + 1, $sent);
        $decoded = $this->codec->decode($sent[count($sent) === 0 ? 0 : count($sent) - 1]);
        $this->assertInstanceOf(RelayFrame::class, $decoded);
        $this->assertSame(RelayFrameType::HTTP_REQUEST, $decoded->type);
        $this->assertSame($bodyPayload, $decoded->payload);
    }

    /**
     * SERVER low-priority BODY path: if the server's buffer never drains, the
     * safety timeout closes the tunnel with the backpressure-timeout reason.
     */
    public function testServerBackpressureTimeoutClosesTunnel(): void
    {
        $tunnel = $this->activeTunnel();

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(true);
        $clientWs->method('pauseRecv');
        $clientWs->method('resumeRecv');
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');

        /** @var bool $full */
        $full = false;
        $this->serverWs->method('send')->willReturnCallback(
            function () use (&$full): bool {
                return $full ? false : true;
            }
        );
        $this->serverWs->expects($this->once())->method('close');

        $tunnel->registerClient($client);
        /** @var bool $full */
        $full = true;

        $bodyFrame = new RelayFrame(
            RelayFrameType::HTTP_REQUEST,
            7,
            RelayHttpRequestCodec::encodeBody('x'),
        );
        $tunnel->sendToServer($bodyFrame); // congested; drain never comes

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'backpressure_timeout');

        $method = new \ReflectionMethod($tunnel, 'handleServerBackpressureTimeout');
        $method->invoke($tunnel);

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    // ---------------------------------------------------------------------
    // HB-1.2 fix-2 — FIFO ordering, overflow-close, multi-client, release.
    // ---------------------------------------------------------------------

    /**
     * Decode a single complete wire frame with a fresh decoder (so decoder
     * buffer state never leaks between assertions).
     */
    private function decodeFrame(string $wire): RelayFrame
    {
        $frame = (new FrameDecoder())->decode($wire);
        $this->assertInstanceOf(RelayFrame::class, $frame);
        return $frame;
    }

    /**
     * HIGH-PRIORITY server path (finding #1 regression guard): a control frame
     * generated while a control backlog exists must NOT be sent directly ahead
     * of the still-queued frames — even in the window where send() succeeds
     * again (buffer below the high-watermark) but onBufferDrain has not yet
     * fired. Frames must be delivered in strict enqueue order, and any body
     * frame queued behind them must stay after the control frames.
     */
    public function testHighPriorityFramesPreserveFifoAndNeverOvertakeBacklog(): void
    {
        $tunnel = $this->activeTunnel();

        /** @var bool $full */
        $full = true;
        /** @var list<string> $sent */
        $sent = [];
        $this->serverWs->method('send')->willReturnCallback(
            function (string $data) use (&$full, &$sent): bool {
                if ($full) {
                    return false; // buffer full — Workerman would DROP this frame
                }
                $sent[] = $data;
                return true;
            }
        );
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        // Buffer full: first control frame fails send and is queued.
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_CANCEL, 0, 'CTRL-1'));
        $this->assertSame([], $sent, 'first control frame must be queued, not sent');

        // Buffer drops below the high-watermark so send() would succeed again —
        // but onBufferDrain has NOT fired. A newly generated control frame must
        // queue BEHIND the backlog, never overtake it (the #1 reordering bug).
        /** @var bool $full */
        $full = false;
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_CANCEL, 0, 'CTRL-2'));
        $this->assertSame([], $sent, 'second control frame must queue behind the backlog, not overtake it');

        // A body frame while a control backlog exists must queue behind the
        // control frames (control-first-then-body preserved).
        /** @var bool $full */
        $full = true;
        $bodyPayload = RelayHttpRequestCodec::encodeBody('BODY-1');
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 0, $bodyPayload));
        $this->assertSame([], $sent);

        // Drain: control queue FIFO first, then the body frame.
        $this->assertIsCallable($this->serverWs->onBufferDrain);
        /** @var bool $full */
        $full = false;
        ($this->serverWs->onBufferDrain)();

        /** @var list<string> $sent — re-widened: the send() double fills it from the mock callback. */
        $this->assertCount(3, $sent);
        $this->assertSame('CTRL-1', $this->decodeFrame($sent[0])->payload);
        $this->assertSame('CTRL-2', $this->decodeFrame($sent[1])->payload);
        $this->assertSame($bodyPayload, $this->decodeFrame($sent[2])->payload);
        $this->assertSame(RelayFrameType::HTTP_REQUEST, $this->decodeFrame($sent[2])->type);
    }

    /**
     * CLIENT DATA path FIFO: two frames re-queued for one congested client must
     * be delivered in enqueue order once its buffer drains (a reordering
     * regression on the client path would flip them).
     */
    public function testClientQueueDeliversMultipleFramesInFifoOrder(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        $clientWs = $this->createMock(TcpConnection::class);
        /** @var bool $full */
        $full = true;
        /** @var list<string> $delivered */
        $delivered = [];
        $clientWs->method('send')->willReturnCallback(
            function (string $data) use (&$full, &$delivered): bool {
                if ($full) {
                    return false;
                }
                $delivered[] = $data;
                return true;
            }
        );
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        // Two frames while congested — first fails send, second sees the backlog.
        $tunnel->sendToClient($client->channelId, new RelayFrame(RelayFrameType::DATA, $client->channelId, 'FIRST'));
        $tunnel->sendToClient($client->channelId, new RelayFrame(RelayFrameType::DATA, $client->channelId, 'SECOND'));
        $this->assertSame([], $delivered);

        /** @var bool $full */
        $full = false;
        $this->assertIsCallable($clientWs->onBufferDrain);
        ($clientWs->onBufferDrain)();

        /** @var list<string> $delivered — re-widened: the send() double fills it from the mock callback. */
        $this->assertCount(2, $delivered);
        $this->assertSame('FIRST', $this->decodeFrame($delivered[0])->payload);
        $this->assertSame('SECOND', $this->decodeFrame($delivered[1])->payload);
    }

    /**
     * removeClient must release a congested client's backpressure slot and
     * resume the server (the anti-stranding path): a congested client that
     * disconnects will never fire its drain handler, so if its slot is not
     * released the server stays paused forever.
     */
    public function testRemoveClientReleasesBackpressureSlotAndResumesServer(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true); // CLIENT_CONNECT / DISCONNECT
        $this->serverWs->expects($this->once())->method('pauseRecv');
        $this->serverWs->expects($this->once())->method('resumeRecv');

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(false); // permanently full
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        $tunnel->sendToClient($client->channelId, new RelayFrame(RelayFrameType::DATA, $client->channelId, 'x'));

        $count = new \ReflectionProperty($tunnel, 'serverBackpressureCount');
        $this->assertSame(1, $count->getValue($tunnel), 'server paused while the client is congested');

        $tunnel->removeClient($client);

        $this->assertSame(0, $count->getValue($tunnel), 'removing the client released its slot');
    }

    /**
     * Two congested clients: the server must resume only after BOTH drain (the
     * count semantics). Draining one leaves the server paused (count 2→1);
     * draining the second resumes it (count 1→0).
     */
    public function testTwoCongestedClientsResumeServerOnlyAfterBothDrain(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);
        $this->serverWs->expects($this->once())->method('pauseRecv');
        $this->serverWs->expects($this->once())->method('resumeRecv');

        /** @var bool $full1 */
        $full1 = true;
        $ws1 = $this->createMock(TcpConnection::class);
        $ws1->method('send')->willReturnCallback(function () use (&$full1): bool {
            return !$full1;
        });
        $c1 = new ClientConnection($ws1, 'server-123', 'client-1', $this->clientLogger, '');

        /** @var bool $full2 */
        $full2 = true;
        $ws2 = $this->createMock(TcpConnection::class);
        $ws2->method('send')->willReturnCallback(function () use (&$full2): bool {
            return !$full2;
        });
        $c2 = new ClientConnection($ws2, 'server-123', 'client-2', $this->clientLogger, '');

        $tunnel->registerClient($c1);
        $tunnel->registerClient($c2);

        $tunnel->sendToClient($c1->channelId, new RelayFrame(RelayFrameType::DATA, $c1->channelId, 'a'));
        $tunnel->sendToClient($c2->channelId, new RelayFrame(RelayFrameType::DATA, $c2->channelId, 'b'));

        $count = new \ReflectionProperty($tunnel, 'serverBackpressureCount');
        $this->assertSame(2, $count->getValue($tunnel));

        // First client drains — server must STAY paused.
        /** @var bool $full1 */
        $full1 = false;
        $this->assertIsCallable($ws1->onBufferDrain);
        ($ws1->onBufferDrain)();
        $this->assertSame(1, $count->getValue($tunnel), 'server stays paused while a second client is congested');

        // Second client drains — server resumes.
        /** @var bool $full2 */
        $full2 = false;
        $this->assertIsCallable($ws2->onBufferDrain);
        ($ws2->onBufferDrain)();
        $this->assertSame(0, $count->getValue($tunnel));
    }

    /**
     * CLIENT queue overflow: exceeding MAX_CLIENT_QUEUE closes the tunnel with
     * backpressure_overflow (a hard, visible failure) rather than dropping a
     * DATA frame (silent corruption).
     */
    public function testClientQueueOverflowClosesTunnel(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(false); // always full — every frame re-queues
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'backpressure_overflow');

        // hub-tunnel-063: the overflow close-log carries the queue discriminator
        // so operators can tell WHICH backpressure leg fired. Recorded rather
        // than strict-once because under PHPUnit the client-backpressure safety
        // timer arm also fails and (hub-tunnel-062) logs its own error line.
        /** @var list<array{0: string, 1: array<string, mixed>}> $errorCalls */
        $errorCalls = [];
        $this->logger->method('error')->willReturnCallback(
            static function (string $message, array $context) use (&$errorCalls): void {
                $errorCalls[] = [$message, $context];
            }
        );

        $max = (new \ReflectionClassConstant(Tunnel::class, 'MAX_CLIENT_QUEUE'))->getValue();
        self::assertIsInt($max, 'MAX_CLIENT_QUEUE is an integer constant');
        for ($i = 0; $i <= $max; $i++) {
            $tunnel->sendToClient($client->channelId, new RelayFrame(RelayFrameType::DATA, $client->channelId, 'x'));
        }

        $overflow = array_values(array_filter(
            $errorCalls,
            static fn (array $call): bool => str_contains($call[0], 'client queue full under backpressure'),
        ));
        $this->assertCount(1, $overflow, 'exactly one client-queue overflow error');
        $this->assertSame('client', $overflow[0][1]['queue'] ?? null, 'overflow leg discriminator present');

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    /**
     * BODY queue overflow: exceeding MAX_BODY_QUEUE closes the tunnel with
     * backpressure_overflow rather than dropping a body frame.
     */
    public function testBodyQueueOverflowClosesTunnel(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(false); // server always full
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'backpressure_overflow');

        $max = (new \ReflectionClassConstant(Tunnel::class, 'MAX_BODY_QUEUE'))->getValue();
        self::assertIsInt($max, 'MAX_BODY_QUEUE is an integer constant');
        $bodyPayload = RelayHttpRequestCodec::encodeBody('x');
        for ($i = 0; $i <= $max; $i++) {
            $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 0, $bodyPayload));
        }

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    /**
     * HIGH-PRIORITY queue overflow (finding #2): exceeding MAX_HIGH_PRIORITY_QUEUE
     * closes the tunnel with backpressure_overflow rather than silently dropping
     * a control frame (a dropped CANCEL/CLIENT_DISCONNECT would strand server
     * state / leak an in-flight request).
     */
    public function testHighPriorityQueueOverflowClosesTunnel(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(false); // always full
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'backpressure_overflow');

        $max = (new \ReflectionClassConstant(Tunnel::class, 'MAX_HIGH_PRIORITY_QUEUE'))->getValue();
        self::assertIsInt($max, 'MAX_HIGH_PRIORITY_QUEUE is an integer constant');
        for ($i = 0; $i <= $max; $i++) {
            $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_CANCEL, 0, 'c'));
        }

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    /**
     * Register $n always-full clients on $tunnel and return them.
     *
     * @return list<ClientConnection>
     */
    private function congestedClients(Tunnel $tunnel, int $n): array
    {
        $clients = [];
        for ($i = 0; $i < $n; $i++) {
            $ws = $this->createMock(TcpConnection::class);
            $ws->method('send')->willReturn(false);
            $client = new ClientConnection($ws, 'server-123', 'client-' . $i, $this->clientLogger, '');
            $tunnel->registerClient($client);
            $clients[] = $client;
        }
        return $clients;
    }

    /**
     * Byte-aggregate cap (HUB-31), client arm: wire frames cap at 64 KiB so the
     * per-channel COUNT cap (256) never trips across several channels, yet the
     * aggregate exceeds MAX_PENDING_BYTES and closes the tunnel.
     */
    public function testClientQueueByteCapClosesTunnel(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');
        $clients = $this->congestedClients($tunnel, 3);

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'backpressure_overflow');

        $chunk = str_repeat('x', 65000);
        foreach ($clients as $client) {
            for ($i = 0; $i < 200 && $tunnel->status !== Tunnel::STATUS_CLOSED; $i++) {
                $frame = new RelayFrame(RelayFrameType::DATA, $client->channelId, $chunk);
                $tunnel->sendToClient($client->channelId, $frame);
            }
        }

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    /**
     * Byte cap, body arm: a client backlog near the cap plus one more body frame
     * (count 1 << MAX_BODY_QUEUE) overflows by bytes and closes the tunnel.
     */
    public function testBodyQueueByteCapClosesTunnel(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(false);
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');
        $clients = $this->congestedClients($tunnel, 2);

        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('session-456', 'backpressure_overflow');

        $chunk = str_repeat('x', 65000);
        foreach ($clients as $client) {
            for ($i = 0; $i < 250; $i++) { // ~16 MB each, ~32.5 MB total < cap
                $frame = new RelayFrame(RelayFrameType::DATA, $client->channelId, $chunk);
                $tunnel->sendToClient($client->channelId, $frame);
            }
        }
        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status, 'backlog still under the cap');

        $body = RelayHttpRequestCodec::encodeBody(str_repeat('y', 60000));
        for ($i = 0; $i < 40 && $tunnel->status !== Tunnel::STATUS_CLOSED; $i++) {
            $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 0, $body));
        }

        $this->assertSame(Tunnel::STATUS_CLOSED, $tunnel->status);
    }

    /**
     * HUB-S24: the O(1) running byte counter must equal a from-scratch recount
     * of the three queues after every kind of mutation (client enqueue, body
     * enqueue, whole-queue drop on client removal, teardown).
     */
    public function testRunningPendingBytesCounterMatchesRecount(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(false);
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');
        $clients = $this->congestedClients($tunnel, 2);

        $counter = new \ReflectionProperty($tunnel, 'pendingBytesTotal');
        $recount = new \ReflectionMethod($tunnel, 'recountPendingBytes');
        $check = function (string $when) use ($tunnel, $counter, $recount): int {
            $running = $counter->getValue($tunnel);
            $this->assertIsInt($running);
            $this->assertSame($recount->invoke($tunnel), $running, "counter drifted {$when}");
            return $running;
        };

        // Registering congested clients already queues CLIENT_CONNECT control frames.
        $check('at start');

        foreach ($clients as $client) {
            for ($i = 0; $i < 5; $i++) {
                $frame = new RelayFrame(RelayFrameType::DATA, $client->channelId, str_repeat('c', 1000));
                $tunnel->sendToClient($client->channelId, $frame);
            }
        }
        $afterClient = $check('after client enqueues');
        $this->assertGreaterThan(10000, $afterClient);

        for ($i = 0; $i < 3; $i++) {
            $body = RelayHttpRequestCodec::encodeBody(str_repeat('b', 500));
            $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 0, $body));
        }
        $afterBody = $check('after body enqueues');
        $this->assertGreaterThan($afterClient, $afterBody);

        $tunnel->removeClient($clients[0]);
        $afterRemove = $check('after removing a client with a queued backlog');
        $this->assertLessThan($afterBody, $afterRemove);

        $tunnel->close('test_teardown');
        // Teardown may itself queue control frames (disconnect notices) on the
        // congested server socket, so the figure need not be 0 — it must still
        // equal the recount, and the bulky client/body backlog must be gone.
        $this->assertLessThan($afterRemove, $check('after teardown'));
    }

    /**
     * Byte cap, non-overflow arm: a modest backlog under the cap does not close.
     */
    public function testBodyQueueUnderByteCapStaysOpen(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(false);
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        $this->sessionManager->expects($this->never())->method('closeSession');

        $body = RelayHttpRequestCodec::encodeBody(str_repeat('x', 60000));
        for ($i = 0; $i < 100; $i++) {
            $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 0, $body));
        }

        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
    }

    // ---------------------------------------------------------------------
    // FIX-3 — type-based classification (no json_decode) + within-request order.
    // ---------------------------------------------------------------------

    /**
     * Frame classification is a pure type switch: the REAL tag-byte
     * HEAD/BODY/END payloads produced by {@see RelayHttpRequestCodec} must never
     * be json_decoded (they are not valid JSON — a leading 0x01/0x02/0x03 tag
     * byte). isHighPriorityFrame must NOT throw on any of them and must classify
     * every HTTP_REQUEST / DATA stream frame as LOW priority, while the genuine
     * out-of-band control frames (HEARTBEAT/CANCEL/CLIENT_CONNECT/DISCONNECT)
     * are HIGH. This is the regression guard for the fault where json_decode
     * threw JsonException on the tag byte and faulted every chunked bodied relay.
     *
     * NOTE (HB-3.3): this test documents ONLY frame-type classification — it does
     * NOT prove any cross-channel fairness guarantee. Control-priority is safe
     * only as INTER-request fairness, never for within-request ordering. The
     * actual per-channel fairness / anti-starvation guarantee (one bulk channel
     * must not starve another channel's browse request) is proved by
     * {@see testBodyQueueRoundRobinPreventsOneChannelStarvingAnother}.
     */
    public function testIsHighPriorityFrameClassifiesByTypeWithoutDecodingPayload(): void
    {
        $tunnel = $this->activeTunnel();
        $method = new \ReflectionMethod($tunnel, 'isHighPriorityFrame');

        $head = new RelayHttpRequestHead('POST', '/api/v1/x', '', ['content-type' => 'application/json']);

        // Real wire-codec stream sub-frames: must classify LOW and NOT throw.
        $streamLow = [
            'HEAD' => new RelayFrame(RelayFrameType::HTTP_REQUEST, 1, RelayHttpRequestCodec::encodeHead($head)),
            'BODY' => new RelayFrame(
                RelayFrameType::HTTP_REQUEST,
                1,
                RelayHttpRequestCodec::encodeBody("\x00\xFF binary\x01")
            ),
            'END'  => new RelayFrame(RelayFrameType::HTTP_REQUEST, 1, RelayHttpRequestCodec::encodeEnd()),
            'DATA' => new RelayFrame(RelayFrameType::DATA, 1, "\x00\x01\x02 raw bytes"),
        ];
        foreach ($streamLow as $label => $frame) {
            $this->assertFalse(
                $method->invoke($tunnel, $frame),
                "$label stream frame must classify LOW (not high priority)",
            );
        }

        // Genuine out-of-band control frames: HIGH priority.
        $controlHigh = [
            RelayFrameType::HEARTBEAT,
            RelayFrameType::HTTP_CANCEL,
            RelayFrameType::CLIENT_CONNECT,
            RelayFrameType::CLIENT_DISCONNECT,
        ];
        foreach ($controlHigh as $type) {
            $this->assertTrue(
                $method->invoke($tunnel, new RelayFrame($type, 0, '')),
                $type->label() . ' control frame must classify HIGH priority',
            );
        }
    }

    /**
     * Within-request ordering (finding #2): for a single chunked request the
     * sub-frame sequence HEAD → BODY → BODY → END must be delivered to the
     * server in exactly that order under backpressure — END must NEVER overtake
     * a still-queued BODY chunk. Because #1 makes every HTTP_REQUEST sub-frame
     * the SAME (LOW) priority class, they share one FIFO body queue and order is
     * preserved; a residual END-jumps-BODY reorder would fail this.
     */
    public function testChunkedRequestHeadBodyEndDeliverInOrderUnderBackpressure(): void
    {
        $tunnel = $this->activeTunnel();

        /** @var bool $full */
        $full = true; // buffer full from the start: every sub-frame queues
        /** @var list<string> $sent */
        $sent = [];
        $this->serverWs->method('send')->willReturnCallback(
            function (string $data) use (&$full, &$sent): bool {
                if ($full) {
                    return false;
                }
                $sent[] = $data;
                return true;
            }
        );
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        $head = new RelayHttpRequestHead('POST', '/api/v1/watched', '', ['content-type' => 'application/json']);
        $headPayload = RelayHttpRequestCodec::encodeHead($head->withBodySize(20));
        $body1 = RelayHttpRequestCodec::encodeBody('AAAAAAAAAA');
        $body2 = RelayHttpRequestCodec::encodeBody('BBBBBBBBBB');
        $endPayload = RelayHttpRequestCodec::encodeEnd();

        // Producer order (mirrors RelayProxyManager chunked path): HEAD, BODY×2, END.
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 42, $headPayload));
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 42, $body1));
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 42, $body2));
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, 42, $endPayload));

        // Nothing on the wire yet — all four queued behind the full buffer.
        $this->assertSame([], $sent, 'all sub-frames must queue, none dropped, while congested');

        // Buffer drains — the tunnel flushes the body FIFO.
        $this->assertIsCallable($this->serverWs->onBufferDrain);
        /** @var bool $full */
        $full = false;
        ($this->serverWs->onBufferDrain)();

        /** @var list<string> $sent — re-widened: the send() double fills it from the mock callback. */
        $this->assertCount(4, $sent);
        $this->assertSame($headPayload, $this->decodeFrame($sent[0])->payload, 'HEAD first');
        $this->assertSame($body1, $this->decodeFrame($sent[1])->payload, 'BODY-1 second');
        $this->assertSame($body2, $this->decodeFrame($sent[2])->payload, 'BODY-2 third');
        $this->assertSame($endPayload, $this->decodeFrame($sent[3])->payload, 'END last — never overtakes BODY');
    }

    // ---------------------------------------------------------------------
    // HB-3.3 — per-channel fair scheduling (anti head-of-line-blocking).
    // ---------------------------------------------------------------------

    /**
     * HB-3.3 two-stream fairness / anti-starvation (the acceptance-criteria
     * proof). Under server backpressure, a channel streaming a large BODY burst
     * (channel A) must NOT starve another channel's single browse request
     * (channel B). The scheduler drains the per-channel body queues ROUND-ROBIN
     * (one frame per channel per pass), so B's request is delivered with BOUNDED
     * delay — interleaved on the FIRST pass, right after A's first chunk — rather
     * than dead-last behind A's entire backlog (which is what a single flat FIFO
     * body queue did, the H-R4 head-of-line-blocking bug). Simultaneously,
     * channel A's own HEAD/BODY/END chunks stay in strict intra-channel FIFO
     * order, so per-request framing is never corrupted.
     */
    public function testBodyQueueRoundRobinPreventsOneChannelStarvingAnother(): void
    {
        $tunnel = $this->activeTunnel();

        /** @var bool $full */
        $full = true; // buffer full from the start: every frame queues per-channel
        /** @var list<string> $sent */
        $sent = [];
        $this->serverWs->method('send')->willReturnCallback(
            function (string $data) use (&$full, &$sent): bool {
                if ($full) {
                    return false;
                }
                $sent[] = $data;
                return true;
            }
        );
        $this->serverWs->method('pauseRecv');
        $this->serverWs->method('resumeRecv');

        $channelA = 100; // bulk media transfer (many BODY chunks)
        $channelB = 200; // a single browse request

        // Channel A enqueues a large BODY burst while the buffer is full.
        $burst = 8;
        $aPayloads = [];
        for ($i = 0; $i < $burst; $i++) {
            $payload = RelayHttpRequestCodec::encodeBody('A-CHUNK-' . $i);
            $aPayloads[] = $payload;
            $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, $channelA, $payload));
        }

        // Channel B enqueues ONE browse request (single-frame HTTP_REQUEST
        // envelope) AFTER A's whole backlog. With a flat FIFO body queue this
        // would land dead-last (index 8), stalled behind the bulk transfer.
        $bPayload = json_encode(['method' => 'GET', 'path' => '/api/v1/media']);
        $this->assertIsString($bPayload);
        $tunnel->sendToServer(new RelayFrame(RelayFrameType::HTTP_REQUEST, $channelB, $bPayload));

        // Nothing on the wire yet — all queued behind the full buffer, none dropped.
        $this->assertCount(0, $sent, 'all frames queued while congested, none dropped');

        // Buffer drains — the tunnel flushes the per-channel body queues round-robin.
        $this->assertIsCallable($this->serverWs->onBufferDrain);
        /** @var bool $full */
        $full = false;
        ($this->serverWs->onBufferDrain)();

        // Everything is delivered; nothing lost.
        $this->assertCount($burst + 1, $sent);

        $order = array_map(fn (string $w): string => $this->decodeFrame($w)->payload, $sent);
        $bIndex = array_search($bPayload, $order, true);

        // FAIRNESS: B's request interleaves on the FIRST round-robin pass (index
        // 1, right after A's first chunk) — bounded delay, NOT after A's entire
        // 8-frame backlog. A flat-FIFO regression would put it at index 8.
        $this->assertSame(
            1,
            $bIndex,
            'browse request must interleave on the first pass, not wait for the whole bulk backlog'
        );
        $this->assertLessThan(
            $burst,
            $bIndex,
            'browse request delay must be bounded by the channel count, not the backlog size'
        );

        // INTRA-CHANNEL FIFO: channel A's chunks stay in strict producer order.
        $aOrder = array_values(array_filter($order, fn (string $p): bool => $p !== $bPayload));
        $this->assertSame($aPayloads, $aOrder, 'channel A body chunks must stay in FIFO order');
    }

    /**
     * AC guard (H-R7 / HB-2.3): a server that grows the decode buffer past the
     * 128 KB cap without ever completing a frame must NOT leak an uncaught
     * exception out of the Workerman message callback. Instead the tunnel closes
     * cleanly on the SAME path an invalid frame uses — clients are notified and
     * closed, the DB session is closed, and the server WS is torn down.
     *
     * This drives a REAL Tunnel via onServerMessage (as RelayWorker::onMessage
     * does) and asserts the tunnel state, not merely that decode() throws.
     */
    public function testTunnelClosesOnFrameBufferOverflow(): void
    {
        $sessionId = 'session-overflow';
        $this->sessionManager
            ->method('registerServer')
            ->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        $this->serverWs->method('send');

        // A client is attached: on overflow it must be notified (DISCONNECTED)
        // and closed, proving the clean close path ran (not an escaping fatal).
        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->expects($this->once())->method('send');
        $clientWs->expects($this->once())->method('close');
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        // The DB session must be closed with the overflow reason.
        $this->sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with($sessionId, 'frame_buffer_overflow');

        // The server WS must be torn down.
        $this->serverWs->expects($this->once())->method('close');

        // Feed a single binary WS message larger than MAX_BUFFER_SIZE (131072).
        // The accumulation guard trips on the very first append (before any frame
        // parsing), which is exactly the oversized-length attack from H-R7.
        $oversized = str_repeat("\x00", 140000);

        // Must NOT throw out of onServerMessage — the overflow is caught inside.
        $tunnel->onServerMessage($oversized);

        $this->assertSame(
            Tunnel::STATUS_CLOSED,
            $tunnel->status,
            'tunnel must close on frame-buffer overflow instead of leaking the exception',
        );
        $this->assertCount(0, $tunnel->clientConnections, 'all clients detached on overflow close');
    }

    // ---------------------------------------------------------------------
    // S42 — per-user WS bandwidth throttle (token bucket in sendToClient).
    // ---------------------------------------------------------------------

    /**
     * Build an ACTIVE tunnel wired for the throttle tests (server send stubbed
     * so registerClient's CLIENT_CONNECT frame is accepted).
     */
    private function activeThrottleTunnel(string $sessionId = 'session-throttle'): Tunnel
    {
        $this->sessionManager->method('registerServer')->willReturn($sessionId);

        $tunnel = new Tunnel(
            'server-123',
            $this->serverWs,
            $this->sessionManager,
            $this->codec,
            $this->logger,
        );
        $tunnel->relaySessionId = $sessionId;
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        $this->serverWs->method('send')->willReturn(true);

        return $tunnel;
    }

    /**
     * A throttled client whose bucket is empty (deep debt) at ~real time, so any
     * server→client frame is queued rather than sent immediately — the throttle
     * gate, driven by the real-time send path.
     *
     * Throttle enforcement must NOT pauseRecv() the shared server tunnel, and an
     * Unlimited (throttle_bps=0) channel multiplexed on the same tunnel must keep
     * sending immediately.
     */
    public function testThrottledFrameIsQueuedNotSentAndNeverPausesServer(): void
    {
        $tunnel = $this->activeThrottleTunnel();

        // The shared server tunnel must NEVER be paused for a per-user throttle.
        $this->serverWs->expects($this->never())->method('pauseRecv');

        // Channel 1: throttled, bucket in deep debt at ~now → frame must queue.
        $clientWs1 = $this->createMock(TcpConnection::class);
        $clientWs1->expects($this->never())->method('send');
        $client1 = new ClientConnection($clientWs1, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
        $now = microtime(true);
        $emptyBucket = new TokenBucket(1000.0, 1000.0, $now);
        $emptyBucket->spend(1_000_000.0); // far below zero — absorbs µs-scale real-time drift
        $client1->throttleBucket = $emptyBucket;
        $tunnel->registerClient($client1);

        // Channel 2: Unlimited (0) — must bypass the bucket and send immediately.
        $clientWs2 = $this->createMock(TcpConnection::class);
        $clientWs2->expects($this->once())->method('send')->willReturn(true);
        $client2 = new ClientConnection($clientWs2, 'server-123', 'client-2', $this->clientLogger, '', 0);
        $this->assertFalse($client2->isThrottled());
        $tunnel->registerClient($client2);

        // Throttled DATA for channel 1 is queued (not delivered).
        $tunnel->sendToClient(
            $client1->channelId,
            new RelayFrame(RelayFrameType::DATA, $client1->channelId, 'blocked')
        );

        // Unlimited DATA for channel 2 is delivered immediately (unaffected).
        $tunnel->sendToClient(
            $client2->channelId,
            new RelayFrame(RelayFrameType::DATA, $client2->channelId, 'through')
        );

        $queues = $this->readPendingClientFrames($tunnel);
        $this->assertArrayHasKey($client1->channelId, $queues);
        $this->assertCount(1, $queues[$client1->channelId]);
        // Channel 2 (Unlimited) never queues.
        $this->assertArrayNotHasKey($client2->channelId, $queues);
    }

    /**
     * A throttled backlog drains in strict FIFO order, paced by the token bucket
     * as simulated time advances, while a second (Unlimited) channel on the SAME
     * server tunnel keeps delivering immediately.
     */
    public function testThrottledQueueDrainsInFifoAtTokenRateOtherChannelUnaffected(): void
    {
        $tunnel = $this->activeThrottleTunnel();
        $this->serverWs->expects($this->never())->method('pauseRecv');

        // Channel 1: throttled. Deterministic bucket: 100 B/s, 100 B burst, base t=1000.
        $sent1 = [];
        $clientWs1 = $this->createMock(TcpConnection::class);
        $clientWs1->method('send')->willReturnCallback(function (string $d) use (&$sent1): bool {
            $sent1[] = $d;
            return true;
        });
        $client1 = new ClientConnection($clientWs1, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
        $client1->throttleBucket = new TokenBucket(100.0, 100.0, 1000.0); // starts full (100 B)
        $tunnel->registerClient($client1);

        // Channel 2: Unlimited — a direct send must go through untouched while
        // channel 1 is throttled/queued (proves per-channel isolation).
        $clientWs2 = $this->createMock(TcpConnection::class);
        $clientWs2->expects($this->once())->method('send')->willReturn(true);
        $client2 = new ClientConnection($clientWs2, 'server-123', 'client-2', $this->clientLogger, '', 0);
        $tunnel->registerClient($client2);
        $tunnel->sendToClient($client2->channelId, new RelayFrame(RelayFrameType::DATA, $client2->channelId, 'direct'));

        // Inject a 3-frame backlog for channel 1 (each 100 bytes → 1 per second).
        $this->writePendingClientFrames($tunnel, [
            $client1->channelId => [str_repeat('A', 100), str_repeat('B', 100), str_repeat('C', 100)],
        ]);

        $drain = new \ReflectionMethod($tunnel, 'drainThrottled');

        // t=1000: bucket full (100 B) → exactly ONE 100-byte frame released, then
        // the balance is spent (0) so no further frame goes out this instant.
        $drain->invoke($tunnel, $client1, 1000.0);
        $this->assertSame([str_repeat('A', 100)], $sent1);
        $this->assertCount(2, $this->readPendingClientFrames($tunnel)[$client1->channelId]);

        // Draining AGAIN at the same instant releases nothing — the bucket is
        // empty, so a throttled stream cannot flush its backlog ahead of its cap.
        $drain->invoke($tunnel, $client1, 1000.0);
        $this->assertCount(2, $this->readPendingClientFrames($tunnel)[$client1->channelId]);

        // t=1001: +100 B refilled (one frame's worth) → the SECOND frame releases.
        $drain->invoke($tunnel, $client1, 1001.0);
        $this->assertSame([str_repeat('A', 100), str_repeat('B', 100)], $sent1);
        $this->assertCount(1, $this->readPendingClientFrames($tunnel)[$client1->channelId]);

        // t=1002: +100 B → the THIRD frame releases and the queue empties.
        $drain->invoke($tunnel, $client1, 1002.0);
        $this->assertSame(
            [str_repeat('A', 100), str_repeat('B', 100), str_repeat('C', 100)],
            $sent1,
        );
        $this->assertArrayNotHasKey($client1->channelId, $this->readPendingClientFrames($tunnel));
        $this->assertNull($client1->throttleDrainTimerId, 'drain timer cleared once the backlog is empty');
    }

    /**
     * A sustained over-rate throttled backlog is BOUNDED: once it reaches
     * MAX_CLIENT_QUEUE, the next frame closes only THAT channel (a visible
     * per-channel failure), never the whole tunnel and never the shared server —
     * so memory cannot grow without limit.
     */
    public function testThrottledQueueIsBoundedAndOverflowClosesOnlyTheChannel(): void
    {
        $tunnel = $this->activeThrottleTunnel();
        $this->serverWs->expects($this->never())->method('pauseRecv');
        // Overflow must close the CHANNEL, not the tunnel/server.
        $this->serverWs->expects($this->never())->method('close');

        $max = (new \ReflectionClassConstant(Tunnel::class, 'MAX_CLIENT_QUEUE'))->getValue();
        self::assertIsInt($max, 'MAX_CLIENT_QUEUE is an integer constant');

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->expects($this->once())->method('close'); // the channel is closed
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
        $tunnel->registerClient($client);

        // The overflow warning is logged (channel_id present) and carries the
        // evict-leg discriminator (hub-tunnel-063).
        $this->logger->expects($this->atLeastOnce())
            ->method('warning')
            ->with(
                $this->stringContains('throttled client queue full'),
                $this->callback(static fn (array $ctx): bool => ($ctx['queue'] ?? null) === 'throttled_client'
                    && isset($ctx['channel_id'])),
            );

        // Pre-fill the channel's queue right up to the cap, then one more frame.
        $this->writePendingClientFrames($tunnel, [
            $client->channelId => array_fill(0, $max, 'x'),
        ]);

        $tunnel->sendToClient($client->channelId, new RelayFrame(RelayFrameType::DATA, $client->channelId, 'overflow'));

        // The over-cap queue was dropped and the tunnel stays ACTIVE (only the
        // one channel was torn down — the shared tunnel keeps serving others).
        $this->assertArrayNotHasKey($client->channelId, $this->readPendingClientFrames($tunnel));
        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
    }

    /**
     * Removing a throttled client must NOT decrement the server-backpressure
     * count: a throttled client's backlog is a rate-limit queue, never a
     * send-buffer backpressure slot, so mis-releasing one would corrupt the
     * count (and could false-resume/false-close the tunnel).
     */
    public function testRemoveThrottledClientDoesNotTouchBackpressureCount(): void
    {
        $tunnel = $this->activeThrottleTunnel();
        $this->serverWs->expects($this->never())->method('resumeRecv');

        $clientWs = $this->createMock(TcpConnection::class);
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
        $tunnel->registerClient($client);

        // Give the throttled client a backlog (looks like a queue, but is NOT a
        // backpressure slot).
        $this->writePendingClientFrames($tunnel, [$client->channelId => ['a', 'b']]);

        $countProp = new \ReflectionProperty($tunnel, 'serverBackpressureCount');
        $this->assertSame(0, $countProp->getValue($tunnel));

        $tunnel->removeClient($client);

        // Count untouched (no spurious decrement), queue reclaimed.
        $this->assertSame(0, $countProp->getValue($tunnel));
        $this->assertArrayNotHasKey($client->channelId, $this->readPendingClientFrames($tunnel));
    }

    /**
     * If a throttled client's socket fills mid-drain (sendRaw returns false even
     * though tokens are available), the frame stays queued for the next tick and
     * the shared server is NOT paused — tokens are not charged for a frame that
     * did not go out.
     */
    public function testThrottledDrainStopsWhenClientBufferFullWithoutPausingServer(): void
    {
        $tunnel = $this->activeThrottleTunnel();
        $this->serverWs->expects($this->never())->method('pauseRecv');

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(false); // send buffer full
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
        $client->throttleBucket = new TokenBucket(1000.0, 1000.0, 1000.0); // ample budget
        $tunnel->registerClient($client);

        $this->writePendingClientFrames($tunnel, [$client->channelId => ['x', 'y']]);

        $drain = new \ReflectionMethod($tunnel, 'drainThrottled');
        $drain->invoke($tunnel, $client, 1000.0);

        // Budget was available but the socket was full → nothing delivered, both
        // frames remain queued, and the shared server tunnel was never paused.
        $this->assertCount(2, $this->readPendingClientFrames($tunnel)[$client->channelId]);
        // Tokens were not charged for the undelivered frame.
        $bucket = $client->throttleBucket;
        self::assertInstanceOf(TokenBucket::class, $bucket, 'an 8 Mbps channel has a throttle bucket');
        $this->assertSame(1000.0, $bucket->tokens(1000.0));
    }

    /**
     * The drain timer is armed at most once (an already-armed id is left intact)
     * and is cancelled when the client is removed.
     */
    public function testThrottleDrainTimerGuardAndCancelPaths(): void
    {
        $tunnel = $this->activeThrottleTunnel();

        $clientWs = $this->createMock(TcpConnection::class);
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
        $bucket = new TokenBucket(100.0, 100.0, 1000.0);
        $bucket->spend(100.0); // empty at t=1000 → drain leaves the backlog
        $client->throttleBucket = $bucket;
        $tunnel->registerClient($client);

        $this->writePendingClientFrames($tunnel, [$client->channelId => ['x']]);

        // Simulate a drain timer already armed: draining with a leftover backlog
        // must NOT overwrite the existing id (arm is idempotent).
        $client->throttleDrainTimerId = 4242;
        $drain = new \ReflectionMethod($tunnel, 'drainThrottled');
        $drain->invoke($tunnel, $client, 1000.0);
        $this->assertSame(4242, $client->throttleDrainTimerId, 'existing drain timer left intact');

        // Removing the client cancels the timer and clears the id.
        $tunnel->removeClient($client);
        $this->assertNull($client->throttleDrainTimerId, 'drain timer cancelled on removal');
    }

    /**
     * The S42 drain timer must be REPEATING, and must be cancelled through the
     * event driver when the client goes away.
     *
     * `Workerman\Timer::add()` is persistent by DEFAULT, and here that default is
     * load-bearing: the drain timer is the only thing that releases a throttled
     * client's backlog as tokens refill, so a one-shot timer stalls the stream
     * permanently after a single 50 ms tick. Adding `null, false` to that
     * `Timer::add()` call — a one-character-class change that freezes every
     * throttled user's playback — previously left the ENTIRE suite green
     * (2503 tests, 19750 assertions), because `Timer::add()` throws outside a
     * Workerman runtime and `armThrottleDrain()` swallows that by design.
     *
     * Installing a recording event driver into `Timer::$event` makes
     * `Timer::add()` take its real dispatch branch — `repeat()` when persistent,
     * `delay()` when one-shot — so the flag becomes observable. The negative
     * control (`delay()` never called) is asserted alongside the positive one, so
     * the test fails in BOTH directions.
     */
    public function testThrottleDrainTimerIsRepeatingAndIsCancelledViaTheEventDriver(): void
    {
        $recorder = new class implements \Workerman\Events\EventInterface {
            /** @var list<float> */
            public array $repeats = [];
            /** @var list<float> */
            public array $delays = [];
            /** @var list<int> */
            public array $cancelled = [];
            private int $nextId = 900;

            /** @param array<array-key, mixed> $args */
            #[\Override]
            public function delay(float $delay, callable $func, array $args = []): int
            {
                $this->delays[] = $delay;
                return ++$this->nextId;
            }

            /** @param array<array-key, mixed> $args */
            #[\Override]
            public function repeat(float $interval, callable $func, array $args = []): int
            {
                $this->repeats[] = $interval;
                return ++$this->nextId;
            }

            #[\Override]
            public function offDelay(int $timerId): bool
            {
                $this->cancelled[] = $timerId;
                return true;
            }

            #[\Override]
            public function offRepeat(int $timerId): bool
            {
                return $this->offDelay($timerId);
            }

            #[\Override]
            public function onReadable($stream, callable $func): void
            {
            }

            #[\Override]
            public function offReadable($stream): bool
            {
                return true;
            }

            #[\Override]
            public function onWritable($stream, callable $func): void
            {
            }

            #[\Override]
            public function offWritable($stream): bool
            {
                return true;
            }

            #[\Override]
            public function onSignal(int $signal, callable $func): void
            {
            }

            #[\Override]
            public function offSignal(int $signal): bool
            {
                return true;
            }

            #[\Override]
            public function deleteAllTimer(): void
            {
            }

            #[\Override]
            public function run(): void
            {
            }

            #[\Override]
            public function stop(): void
            {
            }

            #[\Override]
            public function getTimerCount(): int
            {
                return 0;
            }

            #[\Override]
            public function setErrorHandler(callable $errorHandler): void
            {
            }
        };

        $eventProp = new \ReflectionProperty(\Workerman\Timer::class, 'event');
        /** @var \Workerman\Events\EventInterface|null $previousEvent */
        $previousEvent = $eventProp->getValue();
        $eventProp->setValue(null, $recorder);

        try {
            $tunnel = $this->activeThrottleTunnel();

            $clientWs = $this->createMock(TcpConnection::class);
            $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
            $bucket = new TokenBucket(100.0, 100.0, 1000.0);
            $bucket->spend(100.0); // empty at t=1000 → the drain leaves a backlog
            $client->throttleBucket = $bucket;
            $tunnel->registerClient($client);

            $this->writePendingClientFrames($tunnel, [$client->channelId => ['x']]);

            $drain = new \ReflectionMethod($tunnel, 'drainThrottled');
            $drain->invoke($tunnel, $client, 1000.0);

            $interval = (new \ReflectionClassConstant(
                Tunnel::class,
                'THROTTLE_DRAIN_INTERVAL_SECONDS',
            ))->getValue();
            self::assertIsFloat($interval, 'the drain interval constant is a float');

            $this->assertSame(
                [$interval],
                $recorder->repeats,
                'the throttle drain timer must be armed as a REPEATING timer at the drain interval',
            );
            $this->assertSame(
                [],
                $recorder->delays,
                'the throttle drain timer must NOT be one-shot — a one-shot timer stalls the backlog forever',
            );
            $this->assertNotNull($client->throttleDrainTimerId, 'the armed timer id must be retained for cancellation');

            $armedId = $client->throttleDrainTimerId;
            $tunnel->removeClient($client);

            $this->assertSame(
                [$armedId],
                $recorder->cancelled,
                'the repeating drain timer must be cancelled through the event driver on client removal',
            );
            $this->assertNull($client->throttleDrainTimerId);
        } finally {
            $eventProp->setValue(null, $previousEvent);
        }
    }

    /**
     * Read the private per-channel client re-queue.
     *
     * @return array<int, list<string>>
     */
    private function readPendingClientFrames(Tunnel $tunnel): array
    {
        $prop = new \ReflectionProperty($tunnel, 'pendingClientFrames');
        /** @var array<int, list<string>> $value */
        $value = $prop->getValue($tunnel);
        return $value;
    }

    /**
     * Seed the private per-channel client re-queue.
     *
     * @param array<int, list<string>> $queues
     */
    private function writePendingClientFrames(Tunnel $tunnel, array $queues): void
    {
        $prop = new \ReflectionProperty($tunnel, 'pendingClientFrames');
        $prop->setValue($tunnel, $queues);
        // Keep the running byte counter honest for a directly seeded backlog.
        $recount = new \ReflectionMethod($tunnel, 'recountPendingBytes');
        (new \ReflectionProperty($tunnel, 'pendingBytesTotal'))->setValue($tunnel, $recount->invoke($tunnel));
    }

    // ---------------------------------------------------------------
    // S-tunnel-15 (phlix-hub-tunnel-014): server→client DATA is forwarded
    // VERBATIM — the exact wire slice the decoder consumed reaches the
    // client socket untouched, and the tunnel's own codec is never asked
    // to re-encode it on that path.
    // ---------------------------------------------------------------

    public function testServerDataFrameIsForwardedByteIdentically(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true); // CLIENT_CONNECT leg

        $clientWs = $this->createMock(TcpConnection::class);
        /** @var list<string> $delivered */
        $delivered = [];
        $clientWs->method('send')->willReturnCallback(
            function (mixed $data) use (&$delivered): bool {
                $this->assertIsString($data);
                $delivered[] = $data;
                return true;
            }
        );

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        // Deliberately non-trivial bytes (NUL/high-bit ramp in the payload) —
        // pass-through must preserve every byte, not merely well-formed ASCII.
        $wire = $this->codec->encode(RelayFrameType::DATA, $client->channelId, "\x00\xFF segment \x7F bytes");

        $tunnel->onServerMessage($wire);

        $this->assertCount(1, $delivered, 'server DATA must reach its channel client');
        $this->assertSame($wire, $delivered[0], 'forwarded bytes must equal the received wire bytes exactly');
    }

    public function testServerDataPassThroughNeverCallsTheTunnelCodecEncode(): void
    {
        // Byte-identity alone could coincide with encoder parity. This pin
        // proves the DATA path never ENCODES at all: a recording codec spy
        // sees the registration-era CLIENT_CONNECT but must see NOTHING for
        // the forwarded DATA frame.
        $inner = new FrameDecoder();
        /** @var \ArrayObject<int, RelayFrameType> $encodeCalls */
        $encodeCalls = new \ArrayObject();
        $spy = new class ($inner, $encodeCalls) implements RelayWireCodecInterface {
            /** @param \ArrayObject<int, RelayFrameType> $calls */
            public function __construct(
                private readonly RelayWireCodecInterface $inner,
                private readonly \ArrayObject $calls
            ) {
            }

            #[\Override]
            public function encode(RelayFrameType $type, int $seq, string $payload): string
            {
                $this->calls->append($type);

                return $this->inner->encode($type, $seq, $payload);
            }

            #[\Override]
            public function encodeHello(string $enrollmentJwt, string $serverId): string
            {
                return $this->inner->encodeHello($enrollmentJwt, $serverId);
            }

            #[\Override]
            public function encodeHelloAck(string $relaySessionId, string $tunnelId): string
            {
                return $this->inner->encodeHelloAck($relaySessionId, $tunnelId);
            }

            #[\Override]
            public function decode(string $bytes): ?RelayFrame
            {
                return $this->inner->decode($bytes);
            }
        };

        $this->sessionManager->method('registerServer')->willReturn('session-456');
        $tunnel = new Tunnel('server-123', $this->serverWs, $this->sessionManager, $spy, $this->logger);
        $tunnel->relaySessionId = 'session-456';
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        $this->serverWs->method('send')->willReturn(true);

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(true);

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client); // CLIENT_CONNECT is legitimately encoded

        $encodeCalls->exchangeArray([]); // clear registration-era calls only

        // Build the wire with the plain codec — routing it through the spy
        // would itself record an encode and poison the very assertion below.
        $wire = $this->codec->encode(RelayFrameType::DATA, $client->channelId, 'PASS-THROUGH');
        $tunnel->onServerMessage($wire);

        $this->assertSame(
            [],
            $encodeCalls->getArrayCopy(),
            'DATA pass-through must not re-encode through the tunnel codec (tunnel-014)',
        );
    }

    public function testBackloggedPassThroughFrameIsDeliveredByteIdenticallyOnDrain(): void
    {
        // The backlog stores the WIRE bytes the tunnel received — a congested
        // client must see the original frame verbatim on flush, never a
        // re-encoded reconstruction.
        $tunnel = $this->activeTunnel();

        $this->serverWs->expects($this->once())->method('pauseRecv');
        $this->serverWs->expects($this->once())->method('resumeRecv');
        $this->serverWs->method('send')->willReturn(true);

        $clientWs = $this->createMock(TcpConnection::class);
        /** @var bool $full */
        $full = true;
        /** @var list<string> $delivered */
        $delivered = [];
        $clientWs->method('send')->willReturnCallback(
            function (string $data) use (&$full, &$delivered): bool {
                if ($full) {
                    return false; // buffer full — Workerman would DROP this frame
                }
                $delivered[] = $data;
                return true;
            }
        );

        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);

        $wire = $this->codec->encode(RelayFrameType::DATA, $client->channelId, 'CONGESTED-SEGMENT');

        $tunnel->onServerMessage($wire); // send fails, frame queues, server pauses

        $this->assertSame([], $delivered, 'a frame dropped by a full client buffer must not count as delivered');

        $full = false;
        $this->assertIsCallable($clientWs->onBufferDrain);
        ($clientWs->onBufferDrain)();

        // backlog flush re-widened: the drain callback appends through the captured reference
        /** @var list<string> $delivered */
        $this->assertCount(1, $delivered, 'the backlog flush must deliver the queued frame');
        $this->assertSame($wire, $delivered[0], 'backlog flush must preserve the received wire bytes verbatim');
    }

    // ---------------------------------------------------------------------
    // S-tunnel-038 — hub-tunnel-075 (channel-id uint32 wrap) and
    // hub-tunnel-062 (Timer::add swallow arms log-and-continue).
    // ---------------------------------------------------------------------

    /**
     * Boundary pin (hub-tunnel-075): the allocation cursor must reach the
     * uint32 wire ceiling exactly and WRAP to 1 past it — never emit
     * 2^32, which the codec refuses (FrameDecoder::encodeFrame throws on
     * seq > 0xFFFFFFFF, taking the registration down mid-handshake).
     */
    public function testChannelIdWrapsAtUint32BoundInsteadOfOverflowing(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);

        $max = (new \ReflectionClassConstant(Tunnel::class, 'MAX_CHANNEL_ID'))->getValue();
        self::assertIsInt($max, 'the ceiling constant is an integer');
        self::assertSame(0xFFFFFFFF, $max, 'the ceiling is the uint32 wire bound');
        (new \ReflectionProperty($tunnel, 'nextChannelId'))->setValue($tunnel, $max - 1);

        $client1 = $this->newClient('c1');
        $client2 = $this->newClient('c2');
        $tunnel->registerClient($client1);
        $tunnel->registerClient($client2);

        $this->assertSame($max, $client1->channelId, 'allocation must reach the uint32 ceiling exactly');
        $this->assertSame(1, $client2->channelId, 'the allocation past the ceiling must wrap to 1, never 2^32');
    }

    /**
     * Wrap hygiene: id 0 is the "no channel" sentinel and an id still held by
     * a live channel must be skipped on wrap — a re-used id would cross-route
     * two clients' DATA.
     */
    public function testChannelIdWrapSkipsIdsStillHeldByLiveChannels(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);

        $max = (new \ReflectionClassConstant(Tunnel::class, 'MAX_CHANNEL_ID'))->getValue();
        self::assertIsInt($max, 'the ceiling constant is an integer');
        (new \ReflectionProperty($tunnel, 'nextChannelId'))->setValue($tunnel, $max - 1);

        // The ceiling id itself is still live: the wrap must skip it.
        $occupant = $this->newClient('occupant');
        (new \ReflectionProperty($tunnel, 'channelClients'))->setValue($tunnel, [$max => $occupant]);

        $client = $this->newClient('c1');
        $tunnel->registerClient($client);

        $this->assertSame(1, $client->channelId, 'wrap must skip the in-use ceiling id and land on the first free id');
        $this->assertSame($occupant, $this->readChannelClients($tunnel)[$max], 'the live occupant keeps its channel');
    }

    /**
     * Saturation: when the bounded scan finds no free id, the registration is
     * REFUSED cleanly (error log, client left unregistered) instead of handing
     * out an id the wire layer rejects.
     */
    public function testSaturatedChannelIdSpaceRefusesRegistration(): void
    {
        $tunnel = $this->activeTunnel();
        $this->serverWs->expects($this->never())->method('send');

        $limit = (new \ReflectionClassConstant(Tunnel::class, 'CHANNEL_ID_SCAN_LIMIT'))->getValue();
        self::assertIsInt($limit, 'the scan bound is an integer constant');
        (new \ReflectionProperty($tunnel, 'nextChannelId'))->setValue($tunnel, 0);

        $occupant = $this->newClient('occupant');
        (new \ReflectionProperty($tunnel, 'channelClients'))
            ->setValue($tunnel, array_fill_keys(range(1, $limit), $occupant));

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('channel id space exhausted'),
                $this->callback(static fn (array $ctx): bool => ($ctx['client_id'] ?? null) === 'c1'),
            );

        $client = $this->newClient('c1');
        $tunnel->registerClient($client);

        $this->assertSame(0, $client->channelId, 'a refused registration must leave the sentinel id untouched');
        $this->assertCount(0, $tunnel->clientConnections, 'the refused client must not be attached');
        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status, 'refusal is per-registration, never a tunnel close');
    }

    /**
     * hub-tunnel-062: a Timer::add failure on the CLIENT backpressure safety
     * arm is logged and the backpressure path continues (log-and-continue like
     * InboundHandshakeGuard::arm) — it must never be a silent swallow, and it
     * must never take the tunnel down.
     */
    public function testClientBackpressureTimerArmFailureIsLoggedNotSwallowed(): void
    {
        $this->forceNoWorkermanRuntime();
        self::assertStringStartsWith(
            'throw:',
            $this->timerAddOutcome(),
            'premise: Timer::add must take its throwing arm',
        );

        $tunnel = $this->activeTunnel();
        $this->serverWs->method('send')->willReturn(true);

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('safety timer arm failed'),
                $this->callback(static fn (array $ctx): bool => ($ctx['timer'] ?? null) === 'client_backpressure'
                    && isset($ctx['error'])),
            );

        $clientWs = $this->createMock(TcpConnection::class);
        $clientWs->method('send')->willReturn(false); // congested client
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '');
        $tunnel->registerClient($client);
        $tunnel->sendToClient($client->channelId, new RelayFrame(RelayFrameType::DATA, $client->channelId, 'x'));

        // Log-and-continue: the frame was still re-queued and the tunnel lives.
        $this->assertArrayHasKey($client->channelId, $this->readPendingClientFrames($tunnel));
        $this->assertNull((new \ReflectionProperty($tunnel, 'clientBackpressureTimerId'))->getValue($tunnel));
        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
    }

    /**
     * hub-tunnel-062: the throttle drain arm failure is likewise logged, and
     * the timer id stays null (no stale id recorded for a timer that never
     * armed). The backlog remains bounded either way.
     */
    public function testThrottleDrainTimerArmFailureIsLoggedNotSwallowed(): void
    {
        $this->forceNoWorkermanRuntime();
        self::assertStringStartsWith(
            'throw:',
            $this->timerAddOutcome(),
            'premise: Timer::add must take its throwing arm',
        );

        $tunnel = $this->activeThrottleTunnel();

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('safety timer arm failed'),
                $this->callback(static fn (array $ctx): bool => ($ctx['timer'] ?? null) === 'throttle_drain'),
            );

        $clientWs = $this->createMock(TcpConnection::class);
        $client = new ClientConnection($clientWs, 'server-123', 'client-1', $this->clientLogger, '', 8_000_000);
        $bucket = new TokenBucket(100.0, 100.0, 1000.0);
        $bucket->spend(100.0); // empty at t=1000 → the drain leaves a backlog
        $client->throttleBucket = $bucket;
        $tunnel->registerClient($client);
        $this->writePendingClientFrames($tunnel, [$client->channelId => ['x']]);

        $drain = new \ReflectionMethod($tunnel, 'drainThrottled');
        $drain->invoke($tunnel, $client, 1000.0);

        $this->assertNull($client->throttleDrainTimerId, 'a failed arm must not record a timer id');
        $this->assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);
    }

    /**
     * A client with a fresh socket mock (unthrottled unless $throttleBps given).
     */
    private function newClient(string $clientId, int $throttleBps = 0): ClientConnection
    {
        return new ClientConnection(
            $this->createMock(TcpConnection::class),
            'server-123',
            $clientId,
            $this->clientLogger,
            '',
            $throttleBps,
        );
    }

    /**
     * Read the private channel-id → client routing map.
     *
     * @return array<int, ClientConnection>
     */
    private function readChannelClients(Tunnel $tunnel): array
    {
        $prop = new \ReflectionProperty($tunnel, 'channelClients');
        /** @var array<int, ClientConnection> $value */
        $value = $prop->getValue($tunnel);
        return $value;
    }
}
