<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Generator;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\IdleReaper;
use Phlix\Hub\Relay\Tunnel;
use Phlix\Hub\Relay\TunnelInterface;
use Phlix\Hub\Relay\TunnelManager;
use Phlix\Hub\Relay\TunnelManagerInterface;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\MySQL\Connection;

class IdleReaperTest extends TestCase
{
    // The hub-tunnel-042 acceptance test drives the REAL TunnelManager, whose
    // displacement path reaches Workerman\Timer; the trait snapshots and
    // restores those process-global statics (TunnelManagerTest idiom).
    use WorkermanTimerRuntimeControl;

    private StructuredLogger $logger;

    /**
     * Absolute paths of every file this test mints under the system temp dir
     * (key PEM, `.lock` flock sidecar, `.previous.json` rotation sidecar).
     *
     * Deterministic leak-proofing: Ed25519KeyManager's cold path creates
     * `<keyPath>.lock` with fopen('c') and NEVER unlinks it, so the previous
     * success-path `@unlink` pair left `.lock` strays in /tmp for every run —
     * and a mid-test assertion failure leaked ALL of the files. Registration
     * happens the moment the path is derived, so tearDown reclaims the files
     * even when an assertion fails, and it touches only files this very test
     * named (random 12-hex suffix, `phlix_hub_idlereaper_key_` prefix).
     *
     * @var list<string>
     */
    private array $mintedFiles = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = $this->createMock(StructuredLogger::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->mintedFiles as $file) {
            if (is_string($file) && $file !== '' && is_file($file)) {
                @unlink($file);
            }
        }
        $this->mintedFiles = [];

        parent::tearDown();
    }

    public function testTickReapsOnlyStaleTunnels(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        // Create two mock tunnels - one stale, one not
        $staleTunnel = $this->createMock(TunnelInterface::class);
        $staleTunnel->method('getTunnelId')->willReturn('tunnel-stale');
        $staleTunnel->method('getServerId')->willReturn('server-stale');
        $staleTunnel->method('getLastFrameAt')->willReturn(time() - 100);

        $activeTunnel = $this->createMock(TunnelInterface::class);
        $activeTunnel->method('getTunnelId')->willReturn('tunnel-active');
        $activeTunnel->method('getServerId')->willReturn('server-active');
        $activeTunnel->method('getLastFrameAt')->willReturn(time() - 30);

        // allTunnels yields [serverId => Tunnel] for ACTIVE tunnels only
        $tunnelManager
            ->method('allTunnels')
            ->willReturn($this->createTunnelGenerator([
                'server-stale' => $staleTunnel,
                'server-active' => $activeTunnel,
            ]));

        // closeTunnel should only be called for the stale tunnel
        $staleTunnel->expects($this->once())->method('isStale')->with(90)->willReturn(true);
        $activeTunnel->expects($this->once())->method('isStale')->with(90)->willReturn(false);

        // hub-tunnel-042: the reap carries the SNAPSHOTTED instance as the
        // manager's identity guard, not just the serverId.
        $tunnelManager
            ->expects($this->once())
            ->method('closeTunnel')
            ->with('server-stale', 'timeout', $staleTunnel);

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reapedCount = $reaper->tick();

        $this->assertSame(1, $reapedCount);
    }

    public function testTickReapsNothingWhenAllTunnelsActive(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $activeTunnel = $this->createMock(TunnelInterface::class);
        $activeTunnel->method('getTunnelId')->willReturn('tunnel-active');
        $activeTunnel->method('getServerId')->willReturn('server-active');
        $activeTunnel->method('getLastFrameAt')->willReturn(time() - 30);

        $tunnelManager
            ->method('allTunnels')
            ->willReturn($this->createTunnelGenerator([
                'server-active' => $activeTunnel,
            ]));

        $activeTunnel->expects($this->once())->method('isStale')->with(90)->willReturn(false);

        $tunnelManager
            ->expects($this->never())
            ->method('closeTunnel');

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reapedCount = $reaper->tick();

        $this->assertSame(0, $reapedCount);
    }

    public function testTickReapsMultipleStaleTunnels(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $staleTunnel1 = $this->createMock(TunnelInterface::class);
        $staleTunnel1->method('getTunnelId')->willReturn('tunnel-stale-1');
        $staleTunnel1->method('getServerId')->willReturn('server-stale-1');
        $staleTunnel1->method('getLastFrameAt')->willReturn(time() - 150);

        $staleTunnel2 = $this->createMock(TunnelInterface::class);
        $staleTunnel2->method('getTunnelId')->willReturn('tunnel-stale-2');
        $staleTunnel2->method('getServerId')->willReturn('server-stale-2');
        $staleTunnel2->method('getLastFrameAt')->willReturn(time() - 200);

        $tunnelManager
            ->method('allTunnels')
            ->willReturn($this->createTunnelGenerator([
                'server-stale-1' => $staleTunnel1,
                'server-stale-2' => $staleTunnel2,
            ]));

        $staleTunnel1->expects($this->once())->method('isStale')->with(90)->willReturn(true);
        $staleTunnel2->expects($this->once())->method('isStale')->with(90)->willReturn(true);

        $tunnelManager
            ->expects($this->exactly(2))
            ->method('closeTunnel');

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reapedCount = $reaper->tick();

        $this->assertSame(2, $reapedCount);
    }

    public function testTickHandlesEmptyTunnelList(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $tunnelManager
            ->method('allTunnels')
            ->willReturn($this->createTunnelGenerator([]));

        $tunnelManager
            ->expects($this->never())
            ->method('closeTunnel');

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reapedCount = $reaper->tick();

        $this->assertSame(0, $reapedCount);
    }

    public function testGetIntervalSecondsReturnsConfiguredValue(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            120,
            45,
        );

        $this->assertSame(120, $reaper->getIntervalSeconds());
        $this->assertSame(45, $reaper->getStaleThresholdSeconds());
    }

    public function testTickUsesConfiguredStaleThreshold(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $tunnel = $this->createMock(TunnelInterface::class);
        $tunnel->method('getTunnelId')->willReturn('tunnel-1');
        $tunnel->method('getServerId')->willReturn('server-1');
        $tunnel->method('getLastFrameAt')->willReturn(time() - 60);

        $tunnelManager
            ->method('allTunnels')
            ->willReturn($this->createTunnelGenerator([
                'server-1' => $tunnel,
            ]));

        // With 90s threshold, this tunnel is NOT stale
        $tunnel->expects($this->once())->method('isStale')->with(90)->willReturn(false);

        $tunnelManager
            ->expects($this->never())
            ->method('closeTunnel');

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reapedCount = $reaper->tick();

        $this->assertSame(0, $reapedCount);
    }

    public function testTickUsesCustomStaleThreshold(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $tunnel = $this->createMock(TunnelInterface::class);
        $tunnel->method('getTunnelId')->willReturn('tunnel-1');
        $tunnel->method('getServerId')->willReturn('server-1');
        $tunnel->method('getLastFrameAt')->willReturn(time() - 60);

        $tunnelManager
            ->method('allTunnels')
            ->willReturn($this->createTunnelGenerator([
                'server-1' => $tunnel,
            ]));

        // With 50s threshold, this tunnel IS stale
        $tunnel->expects($this->once())->method('isStale')->with(50)->willReturn(true);

        $tunnelManager
            ->expects($this->once())
            ->method('closeTunnel')
            ->with('server-1', 'timeout', $tunnel);

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            50, // Custom threshold lower than tunnel's idle time
        );

        $reapedCount = $reaper->tick();

        $this->assertSame(1, $reapedCount);
    }

    public function testReapDbMaintenanceReapsStaleDbSessionsWhenSessionManagerWired(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager
            ->expects($this->once())
            ->method('reapStaleSessions')
            ->willReturn(3);

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
            $sessionManager,
        );

        $reaper->reapDbMaintenance();
    }

    public function testReapDbMaintenanceIsNoopForDbSessionsWhenSessionManagerNull(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        // No session manager passed; reapDbMaintenance() must complete cleanly.
        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reaper->reapDbMaintenance();
        $this->addToAssertionCount(1);
    }

    public function testReapDbMaintenancePrunesExpiredTokensWhenClientRelayTokenServiceWired(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        // ClientRelayTokenService is final, so we use a real instance with a
        // mock DB to verify pruneExpiredTokens() is called with correct SQL.
        // [review hub Minor 42] the prune is TWO indexed arms, each a two-phase
        // KeySweeper pass (SELECT ids → DELETE by PK): the fake answers phase-1
        // SELECTs with one row so every arm reaches its DELETE, proving the
        // reaper drives the full sweep — not just reaches the pruner.
        $db = $this->createMock(Connection::class);
        /** @var list<string> $statements */
        $statements = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$statements): mixed {
                $statements[] = $sql;
                return str_starts_with($sql, 'SELECT id FROM') ? [['id' => 'crt-fake-1']] : 1;
            },
        );

        $clientRelayTokenService = new ClientRelayTokenService($db);

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
            null, // sessionManager
            null, // heartbeatHandler
            $clientRelayTokenService,
        );

        $reaper->reapDbMaintenance();

        $this->assertCount(
            4,
            $statements,
            'reapDbMaintenance() with only the client-relay token service wired must issue both '
            . 'prune arms, each a SELECT/DELETE pair. Fewer means an arm is not reached at all.',
        );
        $this->assertStringContainsString('expires_at < NOW() - INTERVAL 1 DAY', $statements[0]);
        $this->assertStringNotContainsString('revoked_at', $statements[0], 'arm purity: expiry arm stands alone');
        $this->assertStringStartsWith('DELETE FROM client_relay_tokens WHERE id IN', $statements[1]);
        $this->assertStringContainsString('revoked_at IS NOT NULL', $statements[2]);
        $this->assertStringNotContainsString('expires_at', $statements[2], 'arm purity: revoked arm stands alone');
        $this->assertStringStartsWith('DELETE FROM client_relay_tokens WHERE id IN', $statements[3]);
    }

    public function testReapDbMaintenanceIsNoopForClientRelayTokensWhenServiceNull(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        // No token service passed; reapDbMaintenance() must complete cleanly.
        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reaper->reapDbMaintenance();
        $this->addToAssertionCount(1);
    }

    /**
     * HB-4.7 (H-A1) wiring guard: the maintenance-worker DB-maintenance sweep
     * MUST invoke Ed25519KeyManager::purgeExpiredPreviousKey() on the injected
     * key manager, so the rotated-out previous-key sidecar is reclaimed on the
     * periodic timer instead of lingering until the next rotate(). Ed25519KeyManager
     * is final (unmockable), so this uses a real instance over a temp key path with
     * an injectable clock and asserts the expired sidecar file is unlinked by the
     * reap — removing the wiring leaves the file and fails the assertion.
     */
    public function testReapDbMaintenancePurgesExpiredPreviousKeyWhenKeyManagerWired(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $keyPath = sys_get_temp_dir() . '/phlix_hub_idlereaper_key_' . bin2hex(random_bytes(6)) . '.pem';
        // Register the key and BOTH sidecars the manager will mint under this
        // path before anything creates them, so tearDown reclaims them on every
        // exit path — including a failed assertion mid-test.
        $this->mintedFiles[] = $keyPath;
        $this->mintedFiles[] = $keyPath . '.lock';
        $this->mintedFiles[] = $keyPath . '.previous.json';
        $now = 1_000_000;
        $keyManager = new Ed25519KeyManager($keyPath, static function () use (&$now): int {
            return $now;
        });
        // Rotate to persist a previous-key sidecar, then advance past the 24h
        // overlap window so it is expired and eligible for purge.
        $keyManager->getOrCreateKeyPair();
        $keyManager->rotate();
        $sidecar = $keyPath . '.previous.json';
        self::assertFileExists($sidecar, 'rotate() must create the previous-key sidecar');
        $now += Ed25519KeyManager::OVERLAP_TTL_SECONDS + 1;

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
            null, // sessionManager
            null, // heartbeatHandler
            null, // clientRelayTokenService
            $keyManager,
        );

        $reaper->reapDbMaintenance();

        self::assertFileDoesNotExist(
            $sidecar,
            'reapDbMaintenance() must invoke purgeExpiredPreviousKey() on the injected key manager',
        );

        // No trailing @unlink here: every registered path (key, .lock,
        // .previous.json) is reclaimed by tearDown() on ALL exit paths.
    }

    public function testReapDbMaintenanceIsNoopForKeyManagerWhenNull(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        // No key manager passed; reapDbMaintenance() must complete cleanly.
        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
        );

        $reaper->reapDbMaintenance();
        $this->addToAssertionCount(1);
    }

    /**
     * HB-2.6 data-locality regression guard (relay-worker side).
     *
     * tick() is the IN-MEMORY path armed on the relay worker: it must scan the
     * live tunnel registry and flush the in-memory accumulators, but it must NOT
     * run the DB-only pruners (those belong to reapDbMaintenance() on the
     * maintenance worker). Before the HB-2.6 fix, tick() called reapStaleSessions
     * + pruneAllServerHeartbeats + pruneExpiredTokens itself — this test FAILS
     * against that wiring (the never() expectations trip).
     */
    public function testTickFlushesAccumulatorsAndScansTunnelsButRunsNoDbPruners(): void
    {
        $staleTunnel = $this->createMock(TunnelInterface::class);
        $staleTunnel->method('getTunnelId')->willReturn('tunnel-stale');
        $staleTunnel->method('getServerId')->willReturn('server-stale');
        $staleTunnel->method('getLastFrameAt')->willReturn(time() - 200);
        $staleTunnel->expects($this->once())->method('isStale')->with(90)->willReturn(true);

        // Populated registry — as it is on the relay worker (NOT the maintenance
        // fork, whose TunnelManager is empty).
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager
            ->method('allTunnels')
            ->willReturn($this->createTunnelGenerator(['server-stale' => $staleTunnel]));
        $tunnelManager
            ->expects($this->once())
            ->method('closeTunnel')
            ->with('server-stale', 'timeout', $staleTunnel);

        // In-memory accumulators must be flushed on the tick; DB pruners must NOT.
        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager->expects($this->once())->method('flushAll');
        $sessionManager->expects($this->never())->method('reapStaleSessions');

        $heartbeatHandler = $this->createMock(HeartbeatHandler::class);
        $heartbeatHandler->expects($this->never())->method('pruneAllServerHeartbeats');

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
            $sessionManager,
            $heartbeatHandler,
        );

        $this->assertSame(1, $reaper->tick());
    }

    /**
     * HB-2.6 data-locality regression guard (maintenance-worker side).
     *
     * reapDbMaintenance() is the DB-ONLY path armed on the maintenance worker,
     * whose tunnel registry + accumulators are EMPTY. It must run the DB pruners
     * but must NOT touch the live tunnel registry (allTunnels/closeTunnel) nor
     * flush the in-memory accumulators (flushAll) — those are relay-worker work.
     */
    public function testReapDbMaintenanceRunsDbPrunersButNeverTouchesTunnelRegistryOrFlush(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->expects($this->never())->method('allTunnels');
        $tunnelManager->expects($this->never())->method('closeTunnel');

        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager->expects($this->once())->method('reapStaleSessions')->willReturn(0);
        $sessionManager->expects($this->never())->method('flushAll');

        $heartbeatHandler = $this->createMock(HeartbeatHandler::class);
        $heartbeatHandler
            ->expects($this->once())
            ->method('pruneAllServerHeartbeats')
            ->with(100);

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
            $sessionManager,
            $heartbeatHandler,
        );

        $reaper->reapDbMaintenance();
    }

    /**
     * hub-tunnel-042 / S-tunnel-026 acceptance pin: a validated re-attach
     * promoted into the same serverId BETWEEN the reaper's stale snapshot and
     * its close must keep the FRESH tunnel alive.
     *
     * Driven end-to-end against the REAL {@see TunnelManager} — a mocked
     * manager cannot express "the routing entry changed identity since your
     * snapshot". The seam is the reaper's own 'reaping stale tunnel' log, which
     * fires after the snapshot loop and before the closeTunnel() call: the
     * reattach (HELLO parks pending → validates ACTIVE → finalize promotes)
     * lands exactly in that window. The reaper hands closeTunnel() the
     * snapshotted instance, the manager's identity gate refuses, and the fresh
     * tunnel survives untouched.
     */
    public function testReattachBetweenSnapshotAndReapKeepsTheFreshTunnelAlive(): void
    {
        $managerLogger = $this->createMock(StructuredLogger::class);
        /** @var list<string> $managerLogs */
        $managerLogs = [];
        $managerLogger
            ->method('info')
            ->willReturnCallback(
                static function (string $message) use (&$managerLogs): void {
                    $managerLogs[] = $message;
                },
            );

        $manager = new TunnelManager(
            $this->createMock(RelaySessionManager::class),
            new FrameDecoder(),
            $managerLogger,
        );

        $serverWs1 = $this->createMock(TcpConnection::class);
        $serverWs2 = $this->createMock(TcpConnection::class);

        // Incumbent: ACTIVE and far past the stale window.
        $stale = $manager->acceptServer('server-x', $serverWs1);
        $stale->status = Tunnel::STATUS_ACTIVE;
        $stale->lastFrameAt = time() - 200;

        /** @var Tunnel|null $fresh */
        $fresh = null;
        $reattached = false;

        $reaperLogger = $this->createMock(StructuredLogger::class);
        $reaperLogger
            ->method('info')
            ->willReturnCallback(
                function (string $message) use (&$reattached, &$fresh, $manager, $serverWs2): void {
                    if ($message === 'Relay: reaping stale tunnel' && !$reattached) {
                        $reattached = true;
                        // Validated re-attach for the SAME serverId, in the
                        // snapshot→close window: acceptServer parks the new
                        // tunnel pending, HELLO validation makes it ACTIVE,
                        // finalize promotes it into the routing slot.
                        $candidate = $manager->acceptServer('server-x', $serverWs2);
                        $candidate->status = Tunnel::STATUS_ACTIVE;
                        $manager->finalizeServerConnection('server-x');
                        $fresh = $candidate;
                    }
                },
            );

        $reaper = new IdleReaper($manager, $reaperLogger, 60, 90);
        $reaper->tick();

        self::assertNotNull($fresh, 'the reattach seam did not fire');
        // The fresh tunnel survives: still the routing entry, still ACTIVE.
        self::assertSame($fresh, $manager->getTunnelForServer('server-x'));
        self::assertSame(Tunnel::STATUS_ACTIVE, $fresh->status);
        // The displaced incumbent was NOT hard-closed by the reap either — it
        // sits in the H-R6 drain its displacement put it in; the stale verdict
        // belongs to it alone and its own close path owns it from here.
        self::assertSame(Tunnel::STATUS_CLOSING, $stale->status);
        // And the refusal is what the identity gate actually logged.
        self::assertContains(
            'Relay: close refused; tunnel identity changed since snapshot',
            $managerLogs,
            'closeTunnel() must refuse on identity mismatch (removeTunnel precedent).',
        );
    }

    /**
     * Helper to create a Generator as returned by TunnelManager::allTunnels().
     *
     * @param array<string, TunnelInterface> $tunnels
     *
     * @return Generator<string, TunnelInterface>
     */
    private function createTunnelGenerator(array $tunnels): Generator
    {
        foreach ($tunnels as $serverId => $tunnel) {
            yield $serverId => $tunnel;
        }
    }

    /**
     * S62: the MCP personal-access-token pruner runs on the DB-maintenance
     * sweep, alongside the HB-4.2 client-relay-token pruner it mirrors.
     *
     * {@see McpTokenService} is `final`, so — exactly as the sibling
     * `ClientRelayTokenService` test above does — a REAL instance is driven
     * against a mock {@see Connection} and the SQL it emits is captured. That
     * makes the assertion about the statement actually issued rather than about
     * a mock having been poked.
     *
     * Wiring this pruner into the existing 60-second maintenance timer rather
     * than giving it a `Timer::add(86400, …)` of its own is deliberate: a bare
     * daily timer never fires on a box that restarts more often than once a day.
     */
    public function testReapDbMaintenancePrunesExpiredMcpTokensWhenServiceWired(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $db = $this->createMock(Connection::class);
        /** @var list<string> $statements */
        $statements = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$statements): mixed {
                $statements[] = $sql;
                return str_starts_with($sql, 'SELECT id FROM') ? [['id' => 'mcp-fake-1']] : 1;
            },
        );

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
            null, // sessionManager
            null, // heartbeatHandler
            null, // clientRelayTokenService
            null, // keyManager
            new McpTokenService($db),
        );

        $reaper->reapDbMaintenance();

        $this->assertCount(
            4,
            $statements,
            'reapDbMaintenance() with only the MCP token service wired must issue both prune arms, '
            . 'each a SELECT/DELETE pair. Fewer means an arm is not reached at all.',
        );
        $this->assertStringContainsString('expires_at < NOW() - INTERVAL 30 DAY', $statements[0]);
        $this->assertStringNotContainsString('revoked_at', $statements[0], 'arm purity: expiry arm stands alone');
        $this->assertStringStartsWith('DELETE FROM mcp_tokens WHERE id IN', $statements[1]);
        $this->assertStringContainsString('revoked_at IS NOT NULL', $statements[2]);
        $this->assertStringNotContainsString('expires_at', $statements[2], 'arm purity: revoked arm stands alone');
        $this->assertStringStartsWith('DELETE FROM mcp_tokens WHERE id IN', $statements[3]);
    }

    /**
     * The MCP pruner is DB-only work and must NOT ride the relay worker's
     * in-memory {@see IdleReaper::tick()} — the same HB-2.6 data-locality rule
     * every other pruner here obeys.
     */
    public function testTickNeverPrunesMcpTokens(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('allTunnels')->willReturn($this->createTunnelGenerator([]));

        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $reaper = new IdleReaper(
            $tunnelManager,
            $this->logger,
            60,
            90,
            null,
            null,
            null,
            null,
            new McpTokenService($db),
        );

        $this->assertSame(0, $reaper->tick());
    }

    /**
     * An unwired MCP token service must leave the sweep working, exactly as the
     * other optional collaborators do.
     */
    public function testReapDbMaintenanceIsNoopForMcpTokensWhenServiceNull(): void
    {
        $reaper = new IdleReaper(
            $this->createMock(TunnelManagerInterface::class),
            $this->logger,
            60,
            90,
        );

        $reaper->reapDbMaintenance();
        $this->addToAssertionCount(1);
    }

    // =====================================================================
    //  S-hub-once-057 — per-job guards in the DB-maintenance cycle
    // =====================================================================

    public function testDbMaintenanceJobsListEverySectionInHistoricalOrder(): void
    {
        $reaper = new IdleReaper(
            $this->createMock(TunnelManagerInterface::class),
            $this->logger,
            60,
            90,
        );

        self::assertSame(
            [
                'reap_stale_sessions',
                'prune_server_heartbeats',
                'prune_client_relay_tokens',
                'purge_previous_key',
                'prune_mcp_tokens',
                'prune_oauth_tokens',
                'prune_oauth_codes',
                'prune_oauth_tickets',
                'prune_revoked_token_sessions',
            ],
            array_keys($reaper->dbMaintenanceJobs()),
            'The named job list is the scheduled contract; a section added to reapDbMaintenance() '
            . 'must exist here as its own guarded job, or a failing neighbour can starve it again.',
        );
    }

    /**
     * THE acceptance pin: the FIRST section throwing must not starve the
     * remaining seven. Under the old single-guard chain the reapStaleSessions
     * throw aborted the whole cycle — heartbeats kept growing, tokens stopped
     * being pruned, the previous-key sidecar stayed un-purged — all silently,
     * because the aggregate guard swallowed the throw and reported one failure.
     */
    public function testThrowingDbMaintenanceJobDoesNotStarveSiblings(): void
    {
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);

        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager
            ->expects($this->once())
            ->method('reapStaleSessions')
            ->willThrowException(new \RuntimeException('cycle-057 test failure'));

        // Sibling 2 (mock): must still run after the throw.
        $heartbeatHandler = $this->createMock(HeartbeatHandler::class);
        $heartbeatHandler
            ->expects($this->once())
            ->method('pruneAllServerHeartbeats')
            ->with(100);

        // Sibling 3 (real service over mock DB): its prune statements must
        // still be issued — two levels past the failure, not just the next one.
        $db = $this->createMock(Connection::class);
        /** @var list<string> $statements */
        $statements = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$statements): mixed {
                $statements[] = $sql;
                return str_starts_with($sql, 'SELECT id FROM') ? [['id' => 'crt-fake-1']] : 1;
            },
        );
        $clientRelayTokenService = new ClientRelayTokenService($db);

        // Exactly ONE error log, naming the failing job.
        $logger = $this->createMock(StructuredLogger::class);
        $logger
            ->expects(self::once())
            ->method('error')
            ->with(
                'Relay: idle reaper DB-maintenance sweep failed',
                self::callback(
                    static fn (array $ctx): bool => ($ctx['job'] ?? null) === 'reap_stale_sessions'
                        && ($ctx['error'] ?? null) === 'cycle-057 test failure'
                        && ($ctx['exception'] ?? null) === \RuntimeException::class,
                ),
            );

        $reaper = new IdleReaper(
            $tunnelManager,
            $logger,
            60,
            90,
            $sessionManager,
            $heartbeatHandler,
            $clientRelayTokenService,
        );

        /** @var list<\Throwable|null> $reports */
        $reports = [];
        $reaper->runDbMaintenanceJobsGuarded(static function (?\Throwable $f) use (&$reports): void {
            $reports[] = $f;
        });

        // Nothing escaped the dispatcher, and both wired siblings ran anyway.
        self::assertCount(1, $reports, 'the cycle must report exactly once');
        self::assertInstanceOf(\RuntimeException::class, $reports[0]);
        self::assertNotEmpty($statements, 'client-relay token prune never ran after a sibling threw');
    }

    /**
     * All services unwired: every job no-ops through its own guard and the
     * cycle reports clean — the `?->` semantics of the old sections carry over
     * unchanged (S62 no-op law).
     */
    public function testUnwiredServicesReportCleanThroughTheGuardedDispatcher(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::never())->method('error');

        $reaper = new IdleReaper(
            $this->createMock(TunnelManagerInterface::class),
            $logger,
            60,
            90,
        );

        $reported = 'unset';
        $reaper->runDbMaintenanceJobsGuarded(static function (?\Throwable $f) use (&$reported): void {
            $reported = $f;
        });

        self::assertNull($reported, 'an all-unwired cycle must report success, not stay unset or report a failure');
    }

    /**
     * Source-shape pin (MaintenanceSweepGuardTest:353 idiom): the SCHEDULED
     * path — the ONE slot startDbMaintenance() arms (the OAuthPruneTimer
     * integration pin forbids more) — must hold the guarded per-job
     * dispatcher, never the bare aggregate chain again.
     */
    public function testScheduledDbMaintenanceSlotRoutesThroughTheGuardedDispatcher(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/src/Relay/IdleReaper.php');
        self::assertIsString($src);
        self::assertMatchesRegularExpression(
            '/Timer::add\(\s*\$this->intervalSeconds,\s*function \(\) use \(\$onSweep\): void \{\s*'
            . '\$this->runDbMaintenanceJobsGuarded\(\$onSweep\);/',
            $src,
            'startDbMaintenance() must arm the guarded per-job dispatcher.',
        );
    }
}
