<?php

/**
 * Phlix hub test: Relay metrics.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Closure;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Relay\ClientRelayWorker;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\Relay\Tunnel;
use Phlix\Hub\Relay\TunnelManager;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsFlushService;
use Phlix\Hub\Stats\Metrics\MetricsRegistry;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

use function abs;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function rmdir;
use function spl_object_id;
use function sprintf;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function uniqid;

/**
 * S-tunnel-040 (finding hub-tunnel-073) — the live-connection metrics TOUCH
 * timer on BOTH relay workers carries the guard idiom its flush sibling already
 * carried.
 *
 * ## The asymmetry this closes
 *
 * `RelayWorker::onWorkerStart()` (`:8802`) and `ClientRelayWorker::onWorkerStart()`
 * (`:8803`) each arm two timers on the same cadence family: a flush at
 * `$flushInterval` wrapped in a per-tick `try` (the S-hub-once-07 pure-log
 * barrier), and a touch at `intdiv($flushInterval, 2)` that iterates the live
 * connection registry and pushed its byte counters into the same collector —
 * with NO `try`. Both workers are count=1 residents and Workerman answers any
 * Throwable that reaches the loop with `Worker::stopAll(250)`, so the touch arm
 * was the one timer on the metrics path that could still trade a gauge update
 * for the whole worker.
 *
 * The finding is explicit that this is a LATENT class, not a live defect: the
 * bodies are verified throw-free today. So these pins are written to be
 * honest about what they prove — they do not claim a present crash. They prove
 * (a) a throw from inside the touch body is contained to one log line, (b) the
 * containment is LOG-ONLY and the loop survives to serve the next window, and
 * (c) the gauge is still fed by the healthy path, i.e. the guard did not
 * replace the work with a swallow.
 *
 * ## How the throw is injected
 *
 * Nothing in the touch body is a seam a test owns except the two registries it
 * reads, so the failure is seeded THERE — the same "a registry bug" vector the
 * {@see \Phlix\Hub\Tests\Unit\MaintenanceSweepGuardTest} pins exercise for the
 * idle reaper:
 *
 * - `:8802` — a `TunnelManager` entry whose `status` read explodes makes
 *   `allTunnels()` throw mid-iteration.
 * - `:8803` — a non-string metrics id in `ClientRelayWorker::$connMetricsIds`
 *   makes the strict-typed `MetricsCollector::touchConnection()` reject it.
 *
 * Both then heal and re-fire, which is the re-arm half of the acceptance.
 *
 * No coverage metadata: it discards other files' coverage in this repository
 * (S311). Do not spell the tag name here either — in a docblock it is parsed as
 * a real, invalid entry and throws this file's attribution away.
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class RelayMetricsTouchGuardTest extends TestCase
{
    use WorkermanTimerRuntimeControl;
    use LoggerFactoryIsolation;

    /** Flush interval both workers are configured with here. */
    private const FLUSH_INTERVAL = 6;

    /** The touch cadence both workers derive: max(1, intdiv(6, 2)). */
    private const TOUCH_INTERVAL = 3.0;

    private string $tmpDir = '';

    /** File sink so the containment line can be READ back (php://memory cannot). */
    private string $logFile = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-touch-guard-' . uniqid('', true);
        mkdir($this->tmpDir, 0700, true);
        $this->logFile = (string) tempnam($this->tmpDir, 'log-');
        file_put_contents(
            $this->tmpDir . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $this->logFile . "', 'level' => 'debug']]];",
        );

        LoggerFactory::reset();
        LoggerFactory::init($this->tmpDir . '/logger.php');

        ClientRelayWorker::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        ClientRelayWorker::reset();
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

    // ---------------------------------------------------------- :8802 relay

    /**
     * The relay worker's touch tick: a throwing tunnel view costs one warning
     * line and one window — the timer entry stays armed and the next fire
     * writes the gauge, so the guard contains without disabling.
     */
    public function testRelayTouchTickContainsAThrowingTunnelViewAndStillServesTheNextWindow(): void
    {
        $this->forceWorkermanRuntime();

        $registry = new MetricsRegistry();
        $collector = new MetricsCollector($registry, true);
        $tunnelManager = new TunnelManager(
            $this->createMock(RelaySessionManager::class),
            new FrameDecoder(),
            $this->createMock(StructuredLogger::class),
        );

        $worker = new RelayWorker($this->container([
            MetricsCollector::class => $collector,
            MetricsFlushService::class => new MetricsFlushService($collector, [
                'flush_interval_seconds' => self::FLUSH_INTERVAL,
            ]),
            TunnelManager::class => $tunnelManager,
        ]));
        $worker->onWorkerStart();

        // Poison: an entry whose `status` cannot be read, so allTunnels()
        // throws mid-iteration. `__get` fires for the undeclared property read
        // from the manager's scope — the registry-bug vector the guard exists
        // for, and the same shape MaintenanceSweepGuardTest injects.
        self::writeTunnels($tunnelManager, ['srv-poison' => new class () {
            public function __get(string $name): mixed
            {
                throw new RuntimeException("tunnel view exploded while reading {$name}");
            }
        }]);

        $touch = $this->armedTouchTimer();
        ($touch['callback'])();

        self::assertSame(
            [],
            $registry->snapshotConnections(),
            'the poisoned window wrote nothing — the throw happened before any touch landed',
        );
        self::assertSame(
            1,
            substr_count($this->log(), 'Metrics: relay touch tick failed'),
            'exactly one attributed containment line for the failed window',
        );
        self::assertStringContainsString(
            'tunnel view exploded',
            $this->log(),
            'the containment line carries the real cause, not a blanket swallow',
        );
        self::assertTimerStillArmed($touch);

        // Heal: a real ACTIVE tunnel, and the SAME armed entry must feed it.
        $serverWs = $this->createMock(TcpConnection::class);
        $serverWs->bytesRead = 11;
        $serverWs->bytesWritten = 22;
        $tunnel = new Tunnel(
            'srv-live',
            $serverWs,
            $this->createMock(RelaySessionManager::class),
            new FrameDecoder(),
            $this->createMock(StructuredLogger::class),
        );
        $tunnel->status = Tunnel::STATUS_ACTIVE;
        self::writeTunnels($tunnelManager, ['srv-live' => $tunnel]);

        ($touch['callback'])();

        /** @var array<string, array<string, mixed>> $rows Registry live-connection rows. */
        $rows = $registry->snapshotConnections();
        self::assertArrayHasKey(
            $tunnel->tunnelId,
            $rows,
            'the guard must not disable the work: the healed window touches the live tunnel',
        );
        self::assertSame(11, $rows[$tunnel->tunnelId]['bytes_in'] ?? null);
        self::assertSame(22, $rows[$tunnel->tunnelId]['bytes_out'] ?? null);
        self::assertSame(
            1,
            substr_count($this->log(), 'Metrics: relay touch tick failed'),
            'the healthy window logged no containment line',
        );
    }

    // ---------------------------------------------------------- :8803 client

    /**
     * The client relay worker's twin: a corrupt metrics id (the map this loop
     * reads is its only test-owned seam) is contained to one warning line, the
     * entry stays armed, and the repaired map still touches.
     */
    public function testClientRelayTouchTickContainsAThrowingMetricsIdAndStillServesTheNextWindow(): void
    {
        $this->forceWorkermanRuntime();

        $registry = new MetricsRegistry();
        $collector = new MetricsCollector($registry, true);

        $worker = new ClientRelayWorker($this->container([
            MetricsCollector::class => $collector,
            MetricsFlushService::class => new MetricsFlushService($collector, [
                'flush_interval_seconds' => self::FLUSH_INTERVAL,
            ]),
        ]));
        $worker->onWorkerStart();

        $connection = $this->createMock(TcpConnection::class);
        $connection->bytesRead = 7;
        $connection->bytesWritten = 9;
        $connId = spl_object_id($connection);

        self::writeClientStatics($connId, $connection, 42);

        $touch = $this->armedTouchTimer();
        ($touch['callback'])();

        self::assertSame(
            [],
            $registry->snapshotConnections(),
            'the poisoned window wrote nothing — the collector refused the bad id',
        );
        self::assertSame(
            1,
            substr_count($this->log(), 'Metrics: client-relay touch tick failed'),
            'exactly one attributed containment line for the failed window',
        );
        self::assertStringContainsString('touchConnection()', $this->log(), 'the line names the failing seam');
        self::assertTimerStillArmed($touch);

        // Heal the id; the same armed entry must now do its job.
        self::writeClientStatics($connId, $connection, 'metrics-live');

        ($touch['callback'])();

        /** @var array<string, array<string, mixed>> $rows Registry live-connection rows. */
        $rows = $registry->snapshotConnections();
        self::assertArrayHasKey('metrics-live', $rows, 'the healed window touches the live mount');
        self::assertSame(7, $rows['metrics-live']['bytes_in'] ?? null);
        self::assertSame(9, $rows['metrics-live']['bytes_out'] ?? null);
        self::assertSame(
            1,
            substr_count($this->log(), 'Metrics: client-relay touch tick failed'),
            'the healthy window logged no containment line',
        );
    }

    // ------------------------------------------------------------- helpers

    /**
     * The one touch timer `onWorkerStart()` armed, discriminated by cadence and
     * by binding: the touch closure is the ONLY `static` closure at this
     * interval (the flush twin is static too but sits at a different cadence,
     * and every revalidation arm is bound to the worker).
     *
     * @return array{timerId: int, interval: float, persistent: bool, callback: callable}
     */
    private function armedTouchTimer(): array
    {
        /** @var array<int, array<int, array{0: callable, 1: array<array-key, mixed>, 2: bool, 3: float}>> $tasks */
        $tasks = (new ReflectionProperty(Timer::class, 'tasks'))->getValue();

        $found = [];
        foreach ($tasks as $bucket) {
            foreach ($bucket as $timerId => $task) {
                if (abs((float) $task[3] - self::TOUCH_INTERVAL) >= 0.001) {
                    continue;
                }
                $callback = $task[0];
                if (
                    $callback instanceof Closure
                    && (new ReflectionFunction($callback))->getClosureThis() === null
                ) {
                    $found[] = [
                        'timerId' => (int) $timerId,
                        'interval' => (float) $task[3],
                        'persistent' => (bool) $task[2],
                        'callback' => $callback,
                    ];
                }
            }
        }

        self::assertCount(
            1,
            $found,
            sprintf('exactly one unbound timer callback must be armed at %.1fs', self::TOUCH_INTERVAL),
        );

        /** @var array{timerId: int, interval: float, persistent: bool, callback: Closure} $touch */
        $touch = $found[0];

        return $touch;
    }

    /**
     * The re-arm half: after a contained failure the entry must still be
     * persistent and its `Timer::$status` latch still set — that is precisely
     * the predicate `Timer::tick()` reads before it re-queues a task, so a lost
     * latch here means a lost timer in production.
     *
     * @param array{timerId: int, interval: float, persistent: bool, callback: callable} $touch
     */
    private static function assertTimerStillArmed(array $touch): void
    {
        self::assertTrue($touch['persistent'], 'the touch timer must stay persistent');

        /** @var array<int, mixed> $status */
        $status = (new ReflectionProperty(Timer::class, 'status'))->getValue();
        self::assertSame(
            true,
            $status[$touch['timerId']] ?? null,
            'a cleared Timer::$status latch is a deleted timer — containment must not clear it',
        );
    }

    /**
     * Seed {@see TunnelManager}'s private tunnel registry. The property is
     * `array<string, Tunnel>` by contract; this test deliberately violates the
     * value type to create the throw vector the guard is pinned against, which
     * is why the write goes through reflection rather than a public API.
     *
     * @param array<string, object> $tunnels
     */
    private static function writeTunnels(TunnelManager $manager, array $tunnels): void
    {
        (new ReflectionProperty(TunnelManager::class, 'tunnels'))->setValue($manager, $tunnels);
    }

    /**
     * Seed the two process-global maps the :8803 touch loop iterates.
     */
    private static function writeClientStatics(int $connId, TcpConnection $connection, mixed $metricsId): void
    {
        (new ReflectionProperty(ClientRelayWorker::class, 'liveConnections'))
            ->setValue(null, [$connId => $connection]);
        (new ReflectionProperty(ClientRelayWorker::class, 'connMetricsIds'))
            ->setValue(null, [$connId => $metricsId]);
    }

    /**
     * A PSR-11 stub resolving exactly what the metrics block asks for; anything
     * else throws, which every surrounding guard on these workers already
     * handles (the limiter and channel priming are `try`-wrapped).
     *
     * @param array<string, object> $entries
     */
    private function container(array $entries): ContainerInterface
    {
        $entries[RateLimitProfiles::CLIENT_MOUNT] ??= new stdClass();
        $entries[RateLimitProfiles::RELAY_CONNECT] ??= new stdClass();

        return new class ($entries) implements ContainerInterface {
            /** @param array<string, object> $entries */
            public function __construct(private readonly array $entries)
            {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return $this->entries[$id] ?? throw new RuntimeException("unresolved: {$id}");
            }

            #[\Override]
            public function has(string $id): bool
            {
                return isset($this->entries[$id]);
            }
        };
    }

    private function log(): string
    {
        $contents = file_get_contents($this->logFile);

        self::assertIsString($contents);

        return $contents;
    }
}
