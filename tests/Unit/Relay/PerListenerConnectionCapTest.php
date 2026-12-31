<?php

/**
 * Phlix hub test: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use ArrayObject;
use Closure;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Federation\FederationConnectionManager;
use Phlix\Hub\Federation\FederationFrameHandler;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Http\Controllers\FederationRelayController;
use Phlix\Hub\Relay\ClientRelayWorker;
use Phlix\Hub\Relay\FederationWorker;
use Phlix\Hub\Relay\InboundHandshakeGuard;
use Phlix\Hub\Relay\InFlightByteBudget;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\SyncPlay\SyncPlayRelayWorker;
use Phlix\Hub\Relay\WebSocketCloseFrame;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;

use function count;
use function spl_object_id;
use function str_contains;
use function strlen;
use function substr;
use function unpack;

/**
 * phlix-hub__tunnel::S-tunnel-043 (finding hub-tunnel-033): per-listener
 * max-connections caps on the four WebSocket surfaces (:8802 relay, :8803
 * client-relay, :8804 SyncPlay, :8805 federation) + the aggregate in-flight
 * byte budget's connect-admission leg.
 *
 * ## What this harness really exercises (the honesty statement)
 *
 * Workerman must accept-then-close: a refused peer is a socket the hub
 * already accepted at the TCP layer and is now closing with a REAL WS close
 * frame. These tests drive connections through each worker's actual
 * `onWebSocketConnect()` handler seam with a mocked {@see TcpConnection} (the
 * estate's worker-test idiom — no real sockets are opened), and assert the
 * OBSERVABLE outcome the seat demands:
 *
 *   - the refusal is a real close frame carrying RFC 6455 code 1013 — the
 *     bytes are asserted verbatim via {@see WebSocketCloseFrame::bytes()},
 *     and the pre-upgrade arm (`onWebSocketConnected`) is FIRED so the close
 *     is proven to actually be delivered, not merely armed;
 *   - the REFUSAL COUNT is asserted (N+1 and beyond all refused), not just
 *     "a refusal happened once";
 *   - refused sockets are NOT counted as active
 *     ({@see RelayWorker::getLiveConnectionCount()} etc. stay at the cap).
 *
 * The faked transport is honest because the refusal PATH is genuinely run: the
 * cap comparison, the loud warning, and the two-phase `reject()` all execute
 * against real code; only the OS socket underneath the mock is absent.
 */
final class PerListenerConnectionCapTest extends TestCase
{
    use LoggerFactoryIsolation;
    use WorkermanTimerRuntimeControl;

    /** Cap used for every listener here — small so N+1 is cheap to drive. */
    private const CAP = 2;

    /** How many sockets OVER the cap to drive (the refusal-count target). */
    private const OVERFLOW = 3;

    /** @var list<array{0: string, 1: array<string, mixed>}> captured warning calls */
    private array $warnings = [];

    /** @var array<int, ArrayObject<int, array<array-key, mixed>>> conn id → close() calls */
    private array $closeRecorders = [];

    private string $tmpDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        RelayWorker::reset();
        ClientRelayWorker::reset();
        FederationWorker::reset();
        SyncPlayRelayWorker::reset();
        InFlightByteBudget::reset();
        InboundHandshakeGuard::resetForTests();

        // The federation controller shares static maps process-wide; wipe them
        // so a fresh mock's recycled spl_object_id cannot alias a stale entry
        // (matters under executionOrder="random"; mirrors the sibling suite).
        (new ReflectionProperty(FederationRelayController::class, 'connHubIds'))->setValue(null, []);
        (new ReflectionProperty(FederationRelayController::class, 'connDecoders'))->setValue(null, []);

        // Ed25519 key dir for the federation controller's real frame handler.
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-cap-' . uniqid('', true);
        mkdir($this->tmpDir . '/keys', 0700, true);

        // Point the RELAY channel at a strict mock that records every warning
        // so the LOUD-log leg and its per-refusal COUNT are assertable.
        $logger = $this->createMock(StructuredLogger::class);
        LoggerFactory::reset();
        $logger->method('warning')->willReturnCallback(
            function (string $message, array $context = []): void {
                $this->warnings[] = [$message, $context];
            },
        );
        (new ReflectionProperty(LoggerFactory::class, 'loggers'))->setValue(null, [LogChannels::RELAY => $logger]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        RelayWorker::reset();
        ClientRelayWorker::reset();
        FederationWorker::reset();
        SyncPlayRelayWorker::reset();
        InFlightByteBudget::reset();
        InboundHandshakeGuard::resetForTests();
        LoggerFactory::reset();
        @unlink($this->tmpDir . '/keys/master-ed25519.pem');
        @rmdir($this->tmpDir . '/keys');
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ------------------------------------------------------------- :8802 relay

    public function testRelayListenerRefusesEveryConnectPastItsCap(): void
    {
        $worker = new RelayWorker($this->throwingContainer(), 0, maxConnections: self::CAP);
        $request = $this->upgradeRequest('/');

        // Fill: CAP connects admitted — each takes a live-socket slot and is
        // NOT refused at the cap (RelayWorker does no auth at connect time;
        // the HELLO arrives later in onMessage).
        $fill = [];
        for ($i = 0; $i < self::CAP; $i++) {
            $fill[$i] = $this->connection();
            $worker->onWebSocketConnect($fill[$i], $request);
        }

        // Overflow: OVERFLOW more connects, all refused at the cap.
        $overflow = [];
        for ($i = 0; $i < self::OVERFLOW; $i++) {
            $overflow[$i] = $this->connection();
            $worker->onWebSocketConnect($overflow[$i], $request);
        }

        $this->assertRefusalCount($fill, $overflow, RelayWorker::getLiveConnectionCount());
    }

    // ------------------------------------------------------- :8803 client-relay

    public function testClientRelayListenerRefusesEveryConnectPastItsCap(): void
    {
        $worker = new ClientRelayWorker($this->throwingContainer(), 0, maxConnections: self::CAP);
        $request = $this->upgradeRequest('/client/srv-1');

        $fill = [];
        for ($i = 0; $i < self::CAP; $i++) {
            $fill[$i] = $this->connection();
            $worker->onWebSocketConnect($fill[$i], $request);
        }

        $overflow = [];
        for ($i = 0; $i < self::OVERFLOW; $i++) {
            $overflow[$i] = $this->connection();
            $worker->onWebSocketConnect($overflow[$i], $request);
        }

        $this->assertRefusalCount($fill, $overflow, ClientRelayWorker::getLiveConnectionCount());
    }

    // ----------------------------------------------------------- :8804 syncplay

    public function testSyncPlayListenerRefusesEveryConnectPastItsCap(): void
    {
        $worker = new SyncPlayRelayWorker(0, 1, $this->throwingContainer(), maxConnections: self::CAP);
        $request = $this->upgradeRequest('/syncplay/srv-1');

        $fill = [];
        for ($i = 0; $i < self::CAP; $i++) {
            $fill[$i] = $this->connection();
            $worker->onWebSocketConnect($fill[$i], $request);
        }

        $overflow = [];
        for ($i = 0; $i < self::OVERFLOW; $i++) {
            $overflow[$i] = $this->connection();
            $worker->onWebSocketConnect($overflow[$i], $request);
        }

        $this->assertRefusalCount($fill, $overflow, SyncPlayRelayWorker::getLiveConnectionCount());
    }

    // -------------------------------------------------------- :8805 federation

    /**
     * Federation's admitted connect must clear the peer DB read + the
     * controller's onConnect to KEEP its cap slot (a socket refused
     * downstream releases it in the catch — correct behaviour, but it means a
     * throwing container would leave the cap empty and no connect would ever
     * be refused at it). So this listener gets the sibling suite's REAL
     * controller over a working peer, exactly as
     * {@see \Phlix\Hub\Tests\Unit\Relay\FederationWorkerRateLimitTest} builds
     * one — the honest harness, not a shortcut.
     */
    public function testFederationListenerRefusesEveryConnectPastItsCap(): void
    {
        $worker = new FederationWorker($this->federationContainer(), 0, 1, maxConnections: self::CAP);

        // DISTINCT hub ids per socket: the controller's same-hub displacement
        // law would otherwise close an incumbent fill socket, and the
        // "no fill socket is refused at the cap" pin must not depend on
        // which code displacement uses.
        $fill = [];
        for ($i = 0; $i < self::CAP; $i++) {
            $fill[$i] = $this->connection();
            $worker->onWebSocketConnect($fill[$i], $this->upgradeRequest('/relay/federation/hub-fill-' . $i));
        }

        $overflow = [];
        for ($i = 0; $i < self::OVERFLOW; $i++) {
            $overflow[$i] = $this->connection();
            $worker->onWebSocketConnect($overflow[$i], $this->upgradeRequest('/relay/federation/hub-over-' . $i));
        }

        $this->assertRefusalCount($fill, $overflow, FederationWorker::getLiveConnectionCount());
    }

    // -------------------------------------------------- aggregate budget gate

    /**
     * The aggregate in-flight byte budget's connect-admission leg: a new
     * connect arriving while the process-wide unflushed-send total is over
     * budget is refused with 1013 AND the worst offender is shed to relieve
     * the pressure. The shed mechanics themselves are pinned in
     * {@see InFlightByteBudgetTest}; this proves the listener wires the budget
     * into its own connect path (admission refuses + sheds, the refused peer
     * never registers).
     */
    public function testConnectOverInFlightByteBudgetIsRefusedAndWorstOffenderShed(): void
    {
        $worker = new RelayWorker(
            $this->throwingContainer(),
            0,
            maxConnections: 100,
            inFlightByteBudget: 1000,
        );

        // An already-live socket parked 5 KiB of unflushed sends: over the
        // 1 KiB budget on its own. Registered directly to model "established
        // and slow to drain" without driving the whole HELLO ceremony.
        $fat = $this->connection(5000);
        InFlightByteBudget::register($fat);

        $arriving = $this->connection(0);
        $worker->onWebSocketConnect($arriving, $this->upgradeRequest('/'));

        self::assertSame(
            1013,
            $this->observedCloseCode($arriving),
            'the arriving connect is refused at the in-flight byte budget with 1013',
        );
        self::assertSame(
            1013,
            $this->observedCloseCode($fat),
            'the worst offender (largest send queue) is shed with a real 1013 close frame',
        );
        self::assertSame(
            0,
            InFlightByteBudget::registeredCount(),
            'the shed socket is unregistered and the refused peer never registered',
        );

        $budgetWarnings = array_filter(
            $this->warnings,
            static fn (array $w): bool => str_contains($w[0], 'in-flight byte budget'),
        );
        self::assertNotEmpty(
            $budgetWarnings,
            'the budget refusal must be announced on a LOUD warning line',
        );
    }

    // ----------------------------------------------------------------- helpers

    /**
     * @param array<int, TcpConnection&MockObject> $fill
     * @param array<int, TcpConnection&MockObject> $overflow
     */
    private function assertRefusalCount(array $fill, array $overflow, int $liveCount): void
    {
        // Every overflow socket observes a real 1013 close frame — the refusal
        // COUNT, not merely "one refusal happened".
        $refused = 0;
        foreach ($overflow as $connection) {
            if ($this->observedCloseCode($connection) === 1013) {
                $refused++;
            }
        }
        self::assertSame(
            self::OVERFLOW,
            $refused,
            'every connect past the cap must be refused with a real 1013 close frame',
        );

        // The wire bytes carry RFC 6455 1013 (0x03F5), not a transport error.
        self::assertSame(
            "\x88\x02\x03\xf5",
            WebSocketCloseFrame::bytes(1013),
            'the refused peer must observe code 1013 on the wire',
        );

        // No fill socket was refused at the cap (RelayWorker/Federation admit
        // cleanly; Client/SyncPlay fail later at auth with a DIFFERENT code).
        foreach ($fill as $connection) {
            self::assertNotSame(
                1013,
                $this->observedCloseCode($connection),
                'a connect under the cap must not be refused at the cap',
            );
        }

        // Refused-by-cap sockets are NOT counted as active — the live count is
        // exactly the cap, not cap + overflow.
        self::assertSame(
            self::CAP,
            $liveCount,
            'refused sockets must not be counted as active',
        );

        // LOUD by seat law: one max-connections warning per refusal, each
        // naming the cap value.
        $capWarnings = array_values(array_filter(
            $this->warnings,
            static fn (array $w): bool => str_contains($w[0], 'max-connections cap'),
        ));
        self::assertCount(
            self::OVERFLOW,
            $capWarnings,
            'each cap refusal emits exactly one loud warning',
        );
        foreach ($capWarnings as $warning) {
            self::assertArrayHasKey('listener', $warning[1], 'the warning names the listener');
            self::assertSame(
                self::CAP,
                $warning[1]['max_connections'] ?? null,
                'the warning carries the cap value',
            );
        }
    }

    /**
     * Fire the armed pre-upgrade close arm (if any) and decode the WS close
     * code the peer actually received, or null when the socket was never
     * closed with a close frame.
     */
    private function observedCloseCode(TcpConnection $connection): ?int
    {
        $armed = $connection->onWebSocketConnected ?? null;
        if ($armed instanceof Closure) {
            $connection->onWebSocketConnected = null;
            $armed($connection);
        }

        $recorder = $this->closeRecorders[spl_object_id($connection)] ?? new ArrayObject();
        foreach ($recorder as $call) {
            $payload = $call[0] ?? null;
            if (is_string($payload) && strlen($payload) === 4 && substr($payload, 0, 2) === "\x88\x02") {
                /** @var array{1: int} $decoded */
                $decoded = unpack('n', substr($payload, 2, 2));

                return $decoded[1];
            }
        }

        return null;
    }

    /** Mock TCP connection with a close recorder + a stubbed send-queue size. */
    private function connection(int $queueBytes = 0): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn('192.0.2.50');
        $connection->method('getSendBufferQueueSize')->willReturn($queueBytes);

        /** @var ArrayObject<int, array<array-key, mixed>> $recorder */
        $recorder = new ArrayObject();
        $connection->method('close')->willReturnCallback(
            static function (mixed ...$args) use ($recorder): void {
                $recorder->append($args);
            }
        );
        $this->closeRecorders[spl_object_id($connection)] = $recorder;

        return $connection;
    }

    /**
     * Real Workerman WS-upgrade request (no `Origin` — a native client — so
     * the S-tunnel-044 origin gate passes and the connect reaches the cap).
     *
     * @param array<string, string> $headers
     */
    private function upgradeRequest(string $path, array $headers = []): WorkermanRequest
    {
        $lines = ['GET ' . $path . ' HTTP/1.1'];
        $allHeaders = array_merge([
            'Host' => 'hub.example.com',
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Version' => '13',
            'Sec-WebSocket-Key' => 'dGhlIHNhbXBsZSBub25jZQ==',
        ], $headers);
        foreach ($allHeaders as $name => $value) {
            $lines[] = "$name: $value";
        }

        return new WorkermanRequest(implode("\r\n", $lines) . "\r\n\r\n");
    }

    /**
     * A container that resolves NOTHING — every limiter/service lookup throws,
     * which the workers all catch and fail open on. That is exactly what the
     * cap test wants: the rate limiter stays unlimited so the ONLY reason a
     * connect is refused is the max-connections cap. (Client/SyncPlay admitted
     * sockets then fail at token auth with 4401; RelayWorker admits cleanly.)
     */
    private function throwingContainer(): ContainerInterface
    {
        return new class () implements ContainerInterface {
            #[\Override]
            public function get(string $id): object
            {
                throw new RuntimeException("unresolved: $id");
            }

            #[\Override]
            public function has(string $id): bool
            {
                return false;
            }
        };
    }

    /**
     * Federation's container: a peer resolves (so an admitted connect clears
     * the DB gate and keeps its cap slot) and a real controller is provided.
     * Mirrors {@see FederationWorkerRateLimitTest}'s worker()/controller().
     */
    private function federationContainer(): ContainerInterface
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn(['id' => 'peer-row-1']);
        $controller = $this->federationController();

        return new class ($hubRepo, $controller) implements ContainerInterface {
            public function __construct(
                private readonly FederationHubRepository $hubRepo,
                private readonly FederationRelayController $controller,
            ) {
            }

            #[\Override]
            public function get(string $id): object
            {
                return match ($id) {
                    FederationHubRepository::class => $this->hubRepo,
                    FederationRelayController::class => $this->controller,
                    default => throw new RuntimeException("unresolved: $id"),
                };
            }

            #[\Override]
            public function has(string $id): bool
            {
                return $id === FederationHubRepository::class || $id === FederationRelayController::class;
            }
        };
    }

    /** Real FederationRelayController over inert collaborators. */
    private function federationController(): FederationRelayController
    {
        $connMgr = new FederationConnectionManager();
        $keyDir = $this->tmpDir . '/keys';

        $handler = new FederationFrameHandler(
            $this->createMock(FederationHubRepository::class),
            $this->createMock(FederationSessionManager::class),
            $this->createMock(FederationLibraryShareRepository::class),
            $connMgr,
            $this->createMock(AuditLogger::class),
            new Ed25519KeyManager($keyDir . '/master-ed25519.pem'),
        );

        return new FederationRelayController($handler, $connMgr);
    }
}
