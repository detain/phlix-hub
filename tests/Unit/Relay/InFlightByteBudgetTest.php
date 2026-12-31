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
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Relay\InFlightByteBudget;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\Relay\WebSocketCloseFrame;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\TcpConnection;

use function spl_object_id;
use function str_contains;
use function strlen;
use function substr;
use function unpack;

/**
 * phlix-hub__tunnel::S-tunnel-043 (finding hub-tunnel-033): the aggregate
 * in-flight byte budget SHEDS at its budget, with the shedding definition the
 * class docblock names — close the worst offender (largest send-buffer queue)
 * with a real WS close frame 1013 + one loud warning.
 *
 * ## What this harness really exercises (the honesty statement)
 *
 * The byte source is the vendor's own public measure,
 * `TcpConnection::getSendBufferQueueSize()`, stubbed per-connection on the
 * estate's standard mocked {@see TcpConnection} — no real sockets, no real
 * kernel send buffers. What is NOT faked: the summing, the budget
 * comparison, the worst-offender selection, the two-phase
 * {@see WebSocketCloseFrame::reject()} delivery (the armed pre-upgrade close
 * is FIRED and the exact 4-byte 1013 frame is decoded off the close
 * recorder), the registry release, and the warning. A mutant that breaks the
 * accounting so the budget never trips reddens these pins by name
 * (mutation proof M3 of the seat).
 */
final class InFlightByteBudgetTest extends TestCase
{
    use LoggerFactoryIsolation;

    /** @var list<array{0: string, 1: array<string, mixed>}> captured warning calls */
    private array $warnings = [];

    /** @var array<int, ArrayObject<int, array<array-key, mixed>>> conn id → close() calls */
    private array $closeRecorders = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        InFlightByteBudget::reset();
        RelayWorker::reset();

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
        InFlightByteBudget::reset();
        RelayWorker::reset();
        LoggerFactory::reset();
        parent::tearDown();
    }

    public function testInFlightBytesSumsEveryRegisteredSendQueue(): void
    {
        InFlightByteBudget::setBudgetBytes(10_000);

        $a = $this->connection(1200);
        $b = $this->connection(0);
        $c = $this->connection(3400);
        InFlightByteBudget::register($a);
        InFlightByteBudget::register($b);
        InFlightByteBudget::register($c);

        self::assertSame(4600, InFlightByteBudget::inFlightBytes());
        self::assertFalse(InFlightByteBudget::overBudget(), '4600 <= 10000: under budget');

        // Unregistering removes the socket's contribution entirely.
        InFlightByteBudget::unregister($c);
        self::assertSame(1200, InFlightByteBudget::inFlightBytes());

        // Idempotent: unregistering twice (and a never-registered socket) is safe.
        InFlightByteBudget::unregister($c);
        InFlightByteBudget::unregister($this->connection(9999));
        self::assertSame(1200, InFlightByteBudget::inFlightBytes());
        self::assertSame(2, InFlightByteBudget::registeredCount());
    }

    /**
     * The budget is EXACTLY at-limit, not over it: the comparison is strict
     * (`>`), so a hub sitting at its ceiling keeps serving; only crossing it
     * triggers refusal/shed. Pinned because an off-by-one (`>=`) mutant would
     * shed at the honest default under normal load.
     */
    public function testBudgetBoundaryIsStrictlyOverNotAt(): void
    {
        InFlightByteBudget::setBudgetBytes(1000);
        InFlightByteBudget::register($this->connection(1000));

        self::assertFalse(InFlightByteBudget::overBudget(), 'at the budget is not over the budget');
        self::assertNull(InFlightByteBudget::shedIfOverBudget('relay-ws :8802'), 'no shed at the boundary');
        self::assertSame([], $this->warnings, 'the boundary must stay silent');

        InFlightByteBudget::register($this->connection(1));
        self::assertTrue(InFlightByteBudget::overBudget(), 'one byte past the budget is over');
    }

    /**
     * The shed definition, pinned: over budget, the ONE connection with the
     * LARGEST send queue receives a real 1013 close frame, is unregistered,
     * and exactly one loud warning names the listener, the bytes and the
     * budget. The other sockets keep their registrations untouched.
     */
    public function testOverBudgetShedsTheWorstOffenderWithARealCloseFrame(): void
    {
        InFlightByteBudget::setBudgetBytes(1000);

        $small = $this->connection(200);
        $worst = $this->connection(5000);
        $middle = $this->connection(300);
        InFlightByteBudget::register($small);
        InFlightByteBudget::register($worst);
        InFlightByteBudget::register($middle);

        $shed = InFlightByteBudget::shedIfOverBudget('relay-ws :8802');

        self::assertSame($worst, $shed, 'the worst offender is the connection with the largest queue');
        self::assertSame(
            1013,
            $this->observedCloseCode($worst),
            'the shed peer observes a real WS close frame carrying 1013',
        );
        self::assertNull(
            $this->observedCloseCode($small),
            'the shed is surgical: the other sockets are not touched',
        );
        self::assertNull(
            $this->observedCloseCode($middle),
            'the shed is surgical: the other sockets are not touched',
        );

        self::assertSame(
            500,
            InFlightByteBudget::inFlightBytes(),
            'the shed socket freed its 5000 bytes AND unregistered (500 <= 1000 now under budget)',
        );
        self::assertSame(2, InFlightByteBudget::registeredCount());
        self::assertFalse(InFlightByteBudget::overBudget(), 'after the shed the pressure is relieved');

        self::assertCount(1, $this->warnings, 'exactly one loud warning per shed');
        [$message, $context] = $this->warnings[0];
        self::assertTrue(str_contains($message, 'shed worst offender'), $message);
        self::assertSame('relay-ws :8802', $context['listener'] ?? null);
        self::assertSame(5500, $context['in_flight_bytes'] ?? null, 'the warning names the bytes at sample time');
        self::assertSame(1000, $context['budget_bytes'] ?? null, 'the warning names the budget');
        self::assertSame(5000, $context['shed_bytes'] ?? null, 'the warning names the offender\'s queue');
    }

    /**
     * One shed per call — the pressure-valve law from the class docblock: a
     * still-over-budget aggregate sheds the NEXT offender only on the next
     * sampled event, never cascading dozens of closes inside one handler
     * invocation.
     */
    public function testOneShedPerCallEvenWhenStillOverBudget(): void
    {
        InFlightByteBudget::setBudgetBytes(100);

        $a = $this->connection(500);
        $b = $this->connection(400);
        InFlightByteBudget::register($a);
        InFlightByteBudget::register($b);

        self::assertSame($a, InFlightByteBudget::shedIfOverBudget('relay-ws :8802'));
        self::assertTrue(InFlightByteBudget::overBudget(), 'still over after the first shed');
        self::assertSame(
            1,
            InFlightByteBudget::registeredCount(),
            'the second offender is NOT shed in the same call',
        );

        // The next sampled event sheds the next offender.
        self::assertSame($b, InFlightByteBudget::shedIfOverBudget('relay-ws :8802'));
        self::assertSame(0, InFlightByteBudget::registeredCount());
    }

    /**
     * The off-switch law (same as the handshake deadline beside it): a budget
     * of 0 or less DISABLES the check — overBudget() is never true, nothing
     * sheds, the registry still tracks.
     */
    public function testNonPositiveBudgetDisablesTheCheck(): void
    {
        InFlightByteBudget::setBudgetBytes(0);
        InFlightByteBudget::register($this->connection(9_999_999));

        self::assertFalse(InFlightByteBudget::overBudget());
        self::assertNull(InFlightByteBudget::shedIfOverBudget('relay-ws :8802'));
        self::assertSame([], $this->warnings);

        InFlightByteBudget::setBudgetBytes(-1);
        self::assertFalse(InFlightByteBudget::overBudget());
        self::assertNull(InFlightByteBudget::shedIfOverBudget('relay-ws :8802'));
    }

    /**
     * A connection whose queue measure THROWS (dead-socket edge in the vendor
     * transport) counts as 0 and is never the shed victim — the budget must
     * not be held hostage to one socket's accounting glitch, and the throw
     * must not escape the sample into the worker's event loop.
     */
    public function testThrowingQueueCountsAsZeroAndIsNeverShed(): void
    {
        InFlightByteBudget::setBudgetBytes(1000);

        $broken = $this->createMock(TcpConnection::class);
        $broken->method('getSendBufferQueueSize')->willThrowException(new RuntimeException('dead socket'));
        $good = $this->connection(2000);

        InFlightByteBudget::register($broken);
        InFlightByteBudget::register($good);

        self::assertSame(2000, InFlightByteBudget::inFlightBytes(), 'the throwing socket contributes 0');
        self::assertTrue(InFlightByteBudget::overBudget());

        $shed = InFlightByteBudget::shedIfOverBudget('relay-ws :8802');
        self::assertSame($good, $shed, 'the measurable offender sheds, not the unmeasurable one');
        self::assertSame(1, InFlightByteBudget::registeredCount());
    }

    /**
     * The listener-side shed leg on a REAL worker path: an established
     * RelayWorker connection whose INBOUND frame triggers the sample sheds
     * the over-budget peer. The frame sender here is a live admitted socket
     * (connect hook → registration), so this is the full onMessage →
     * shedIfOverBudget → close-1013 flow through worker code, not just the
     * seam class in isolation.
     */
    public function testWorkerOnMessageSamplesTheBudgetAndShedsTheWorstOffender(): void
    {
        $worker = new RelayWorker(
            $this->throwingContainer(),
            0,
            maxConnections: 100,
            inFlightByteBudget: 1000,
        );

        // Two admitted connects: the first is quiet (queue 0), the second
        // parks 6 KiB unflushed — over the 1 KiB budget the ctor installed.
        $quiet = $this->connection(0);
        $fat = $this->connection(6000);
        $worker->onWebSocketConnect($quiet, $this->upgradeRequest());
        $worker->onWebSocketConnect($fat, $this->upgradeRequest());

        self::assertSame(2, InFlightByteBudget::registeredCount(), 'both admits registered');
        self::assertTrue(InFlightByteBudget::overBudget());

        // An inbound frame on the quiet socket runs the shed sample. The
        // payload is not a valid HELLO, so handleHello closes it with the
        // 'invalid_hello' marker — irrelevant here; what matters is that the
        // FAT peer got a real 1013 close frame from the shed, not the sender.
        $worker->onMessage($quiet, 'not-json');

        self::assertSame(
            1013,
            $this->observedCloseCode($fat),
            'the worst offender was shed with a real 1013 close frame by the inbound sample',
        );
        self::assertSame(
            1,
            InFlightByteBudget::registeredCount(),
            'the shed socket was unregistered by the worker path',
        );

        $budgetWarnings = array_filter(
            $this->warnings,
            static fn (array $w): bool => str_contains($w[0], 'shed worst offender'),
        );
        self::assertCount(1, $budgetWarnings, 'the shed is announced on exactly one loud line');
    }

    // ----------------------------------------------------------------- helpers

    /** Mock TCP connection with a close recorder + a stubbed send-queue size. */
    private function connection(int $queueBytes): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn('192.0.2.60');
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
     * Fire the armed pre-upgrade close arm (if any) and decode the WS close
     * code the peer actually received, or null when no close frame was
     * delivered.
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

    /** Real Workerman WS-upgrade request (no Origin — native client). */
    private function upgradeRequest(): \Workerman\Protocols\Http\Request
    {
        return new \Workerman\Protocols\Http\Request(
            "GET / HTTP/1.1\r\nHost: hub.example.com\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n"
        );
    }

    /**
     * A container resolving nothing: every limiter lookup throws and the
     * worker fails open, so the ONLY refusals in these tests come from the
     * budget machinery under test.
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
}
