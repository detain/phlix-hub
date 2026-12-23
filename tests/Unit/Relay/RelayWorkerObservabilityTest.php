<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\Relay\Tunnel;
use Phlix\Hub\Relay\TunnelManager;
use Phlix\Hub\Relay\TunnelManagerInterface;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Workerman\Connection\TcpConnection;

use function in_array;
use function json_encode;
use function substr_count;

/**
 * Observability pins for {@see RelayWorker} — F-3/F-4 of the live-host review
 * (.reviews/2026-11-05/HOST-2.md).
 *
 * Both findings were silence, not misbehavior:
 *
 *   - F-4: the three HELLO boundary rejects in `handleHello()` closed the
 *     connection without a single log line while the Tunnel-side HELLO rejects
 *     logged theirs. These tests pin the new warn line, its reason, its
 *     shape-failure class — and the REDACTION LAW: a planted fake enrollment
 *     JWT inside the rejected payload must never appear in the capture.
 *   - F-3: a peer that completes TCP (and possibly a ClientHello) but never
 *     finishes the TLS/WS handshake is destroyed by the vendor transport and
 *     lands in `onClose()` with no tunnel registered — previously invisible.
 *     This test pins the lifecycle line with the peer address and byte
 *     counts, and its negative: a tunnelled close never logs it.
 *
 * The close reasons on the wire are byte-identical to the pre-observability
 * behavior; the sibling pins in {@see RelayWorkerTest}
 * (testMalformedHelloClosesConnection / testHelloMissingServerIdClosesConnection)
 * stay green UNMODIFIED and together with these tests form the zero-behavior-
 * change proof.
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class RelayWorkerObservabilityTest extends TestCase
{
    use TempLoggerCapture;

    /**
     * Marker planted as a HELLO enrollment_jwt value. If it ever surfaces in
     * the relay log the redaction law is broken — this string is the tripwire.
     */
    private const FAKE_JWT = 'FAKE.ENROLLMENT.JWT.MUST.NEVER.BE.LOGGED';

    private RelaySessionManager $sessionManager;
    private FrameDecoder $codec;
    private StructuredLogger $managerLogger;
    private TunnelManager $tunnelManager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->startLoggerCapture();

        $this->managerLogger = $this->createMock(StructuredLogger::class);
        $this->sessionManager = $this->createMock(RelaySessionManager::class);
        $this->sessionManager->method('registerServer')->willReturn('session-123');

        $this->codec = new FrameDecoder();
        $this->tunnelManager = new TunnelManager(
            $this->sessionManager,
            $this->codec,
            $this->managerLogger,
            $this->selfDecodingJwtService(),
        );

        RelayWorker::reset();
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
        RelayWorker::reset();
        $this->stopLoggerCapture();

        parent::tearDown();
    }

    // ---- F-4: HELLO boundary rejects now warn -----------------------------

    public function testHelloJsonDecodeFailureWarnsWithShapeClassAndWireReason(): void
    {
        // DECODE-ADOPT disclosed flip: the malformed class no longer carries a
        // `parser_error` field — the shared seam's null arm has no parser
        // message (JSON_THROW_ON_ERROR leaves json_last_error NONE), and this
        // lane refuses to fabricate one. Wire bytes are UNCHANGED: same
        // 'invalid_hello' close reason and same 'json_decode_failed' shape
        // class. The depth class still carries the parser message (next test).
        $relay = new RelayWorker($this->buildContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->expects($this->once())->method('close')->with('invalid_hello');

        $relay->onMessage($serverWs, "\x00\x01not-json");

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('Relay: server HELLO rejected before tunnel creation', $log);
        self::assertStringContainsString('"reason":"invalid_hello"', $log);
        self::assertStringContainsString('"shape_failure":"json_decode_failed"', $log);
        self::assertStringNotContainsString('parser_error', $log);
        self::assertSame(0, RelayWorker::getActiveConnectionCount());
    }

    public function testHelloOverDeepJsonWarnsWithTheSeamParserError(): void
    {
        // The seam rethrows ONLY the depth class, so when `parser_error`
        // appears it now names a structural failure specifically — the
        // exact message stays 'Maximum stack depth exceeded', identical to
        // the pre-seam behavior for this class.
        $relay = new RelayWorker($this->buildContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->expects($this->once())->method('close')->with('invalid_hello');

        $relay->onMessage($serverWs, str_repeat('[', 600) . str_repeat(']', 600));

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('"shape_failure":"json_decode_failed"', $log);
        self::assertStringContainsString('"parser_error":"Maximum stack depth exceeded"', $log);
    }

    public function testHelloScalarJsonWarnsWithNotAnObjectShapeFailure(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->expects($this->once())->method('close')->with('invalid_hello');

        // Valid JSON that decodes to a scalar: no parser throw, still a
        // shape failure — the distinct class must be visible in the log.
        $relay->onMessage($serverWs, '42');

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('Relay: server HELLO rejected before tunnel creation', $log);
        self::assertStringContainsString('"reason":"invalid_hello"', $log);
        self::assertStringContainsString('"shape_failure":"hello_json_not_an_object"', $log);
    }

    public function testHelloMissingServerIdWarnsWithoutLeakingTheEnrollmentJwt(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->expects($this->once())->method('close')->with('missing_server_id');

        $payload = (string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => self::FAKE_JWT,
            // server_id deliberately absent -> the third boundary reject.
        ], JSON_THROW_ON_ERROR);

        $relay->onMessage($serverWs, $payload);

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('Relay: server HELLO rejected before tunnel creation', $log);
        self::assertStringContainsString('"reason":"missing_server_id"', $log);
        self::assertStringContainsString('"shape_failure":"server_id_absent_or_empty"', $log);
        // REDACTION LAW with teeth: the rejected payload carried a (fake)
        // durable bearer credential — it must never reach the log.
        self::assertStringNotContainsString(self::FAKE_JWT, $log);
    }

    // ---- HUB-OBS-002: the Throwable catch now logs before it closes -------

    public function testHelloHandlerThrowLogsOneRecordWithReasonAndPeerIdBeforeTheClose(): void
    {
        // HUB-OBS-002: the catch at the end of handleHello() used to close the
        // socket in total silence, so a container miss vanished from the relay
        // channel. This drives that catch through the container arm and pins
        // the acceptance: exactly ONE record, carrying the close reason and the
        // peer id, and the unchanged close on the wire.
        $relay = new RelayWorker($this->buildMissingTunnelManagerContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('getRemoteIp')->willReturn('203.0.113.44');
        // LOG-ONLY law: the wire close is byte-identical to the pre-observability
        // behavior — same reason, still exactly once.
        $serverWs->expects($this->once())->method('close')->with('internal_error');

        $relay->onMessage($serverWs, (string) json_encode([
            'type' => 'hello',
            'server_id' => 'unresolvable-server',
            'enrollment_jwt' => self::FAKE_JWT,
        ], JSON_THROW_ON_ERROR));

        $log = $this->capturedLoggerOutput();
        self::assertSame(1, substr_count($log, "\n"), 'the handler fault must emit exactly one record');
        self::assertStringContainsString('Relay: server HELLO handler threw; closing connection', $log);
        self::assertStringContainsString('"reason":"internal_error"', $log);
        self::assertStringContainsString('"remote_ip":"203.0.113.44"', $log);
        // REDACTION LAW with teeth: the payload carried a (fake) durable bearer
        // credential and a server_id — neither may reach the log.
        self::assertStringNotContainsString(self::FAKE_JWT, $log);
        self::assertStringNotContainsString('unresolvable-server', $log);
        self::assertSame(0, RelayWorker::getActiveConnectionCount());
    }

    public function testHelloHandlerRethrownWiringFaultLogsTheThrowableIdentityOnceAndStillCloses(): void
    {
        // The arm the finding names: Tunnel::handleHelloFrame() deliberately
        // rethrows any InvalidArgumentException that is NOT the row-gone
        // sentinel (src/Relay/Tunnel.php:557), so a wiring/DB fault lands in the
        // same catch. The throwable class and message ride along so the operator
        // can name the fault; the close stays unchanged.
        $fault = new \InvalidArgumentException('relay_session_pool_exhausted');

        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager->method('registerServer')->willThrowException($fault);

        $tunnelManager = new TunnelManager(
            $sessionManager,
            $this->codec,
            $this->managerLogger,
            $this->selfDecodingJwtService(),
        );

        $relay = new RelayWorker($this->buildContainerWith($tunnelManager, $sessionManager), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('getRemoteIp')->willReturn('203.0.113.45');
        $serverWs->method('send')->willReturn(true);
        $serverWs->expects($this->once())->method('close')->with('internal_error');

        $relay->onMessage($serverWs, (string) json_encode([
            'type' => 'hello',
            'server_id' => 'rethrow-server',
            'enrollment_jwt' => $this->enrollmentJwtFor('rethrow-server'),
        ], JSON_THROW_ON_ERROR));

        $log = $this->capturedLoggerOutput();
        self::assertSame(1, substr_count($log, "\n"), 'the rethrown fault must emit exactly one record');
        self::assertStringContainsString('"reason":"internal_error"', $log);
        self::assertStringContainsString('"remote_ip":"203.0.113.45"', $log);
        self::assertStringContainsString('"error":"relay_session_pool_exhausted"', $log);
        self::assertStringContainsString('"class":"InvalidArgumentException"', $log);
        self::assertStringNotContainsString('rethrow-server', $log);
    }

    // ---- F-3: stalled-handshake closes now log the lifecycle event --------

    public function testCloseWithoutTunnelLogsAcceptedConnectionLifecycleEvent(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);

        $stalled = $this->createMock(TcpConnection::class);
        $stalled->method('getRemoteAddress')->willReturn('tcp://203.0.113.9:54321');
        // ClientHello-only fingerprint (live HOST-2 signature: ~1.5k read, no
        // application bytes ever written back).
        $stalled->bytesRead = 1533;
        $stalled->bytesWritten = 0;
        // LOG-ONLY law: ignoring the unregistered connection stays the entire
        // behavior — onClose must not act on the connection at all.
        $stalled->expects($this->never())->method('close');

        $relay->onClose($stalled);

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('Relay: server connection closed without a tunnel', $log);
        self::assertStringContainsString('203.0.113.9:54321', $log);
        self::assertStringContainsString('1533', $log);
    }

    public function testCloseOfActiveTunnelDoesNotLogTheWithoutTunnelLine(): void
    {
        $relay = new RelayWorker($this->buildContainer(), 0);

        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->method('send')->willReturn(true);

        $hello = (string) json_encode([
            'type' => 'hello',
            'enrollment_jwt' => $this->enrollmentJwtFor('observed-server'),
            'server_id' => 'observed-server',
        ], JSON_THROW_ON_ERROR);
        $relay->onMessage($serverWs, $hello);

        $tunnel = $this->tunnelManager->getTunnelForServer('observed-server');
        self::assertInstanceOf(Tunnel::class, $tunnel);
        self::assertSame(Tunnel::STATUS_ACTIVE, $tunnel->status);

        $this->clearLoggerCapture();
        $relay->onClose($serverWs);

        self::assertSame(0, RelayWorker::getActiveConnectionCount());
        self::assertStringNotContainsString(
            'Relay: server connection closed without a tunnel',
            $this->capturedLoggerOutput(),
        );
    }

    /**
     * Minimal PSR-11 container exposing the real TunnelManager, mirroring
     * {@see RelayWorkerTest::buildContainer()} scaffolding.
     */
    private function buildContainer(): ContainerInterface
    {
        return $this->buildContainerWith($this->tunnelManager, $this->sessionManager);
    }

    /**
     * Same container shape as {@see buildContainer()}, wired with the given
     * collaborators so one case can drive a wiring fault (HUB-OBS-002).
     */
    private function buildContainerWith(
        TunnelManager $tunnelManager,
        RelaySessionManager $sessionManager,
    ): ContainerInterface {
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
     * A container that cannot resolve the TunnelManager at all — the fault the
     * HUB-OBS-002 catch is meant to make visible.
     */
    private function buildMissingTunnelManagerContainer(): ContainerInterface
    {
        return new class () implements ContainerInterface {
            #[\Override]
            public function get(string $id): mixed
            {
                throw new \RuntimeException("Unknown service: {$id}");
            }

            #[\Override]
            public function has(string $id): bool
            {
                return false;
            }
        };
    }
}
