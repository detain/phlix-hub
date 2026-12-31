<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Container\Providers;

use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Health\MaintenanceHeartbeat;
use Phlix\Hub\Hub\Updates\CoreUpdateCheckWorker;
use Phlix\Hub\Hub\InviteLinkHandler;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Relay\IdleReaper;
use Phlix\Hub\Relay\TunnelInterface;
use Phlix\Hub\Relay\TunnelManager;
use Phlix\Hub\ServerReaper;
use Phlix\Hub\Tests\Support\Container\RecordingThrowingContainer;
use Phlix\Hub\Tests\Support\Container\RecordingWrongTypeContainer;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Covers the HB-2.6 DATA-LOCALITY split of the periodic reaper wiring:
 * {@see HubServicesProvider::startInMemoryReapers()} (armed on the RELAY worker,
 * for tasks that scan the live in-memory tunnel registry + accumulators) and
 * {@see HubServicesProvider::startDbMaintenanceTimers()} (armed on the dedicated
 * MAINTENANCE worker, for DB-only reapers/pruners).
 *
 * Both are armed from within a worker's event loop (cid>=0) instead of
 * {@see HubServicesProvider::boot()} (the master's pcntl signal scheduler,
 * cid<0, which bypassed {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection}'s
 * per-connection mutex and 500ed heartbeat/claim with "already active
 * transaction").
 *
 * The wiring's contract is that each timer is resolved and armed INDEPENDENTLY
 * under its own try/catch, so one unavailable — or mis-typed — service can never
 * block the others, AND that each set resolves ONLY the services whose data
 * lives in that worker: the relay set must NOT resolve the DB-only reapers and,
 * critically for the regression this class guards, the maintenance set must NOT
 * resolve the {@see TunnelManager} the idle reaper / keepalive heartbeat scan
 * (the maintenance fork's registry is empty, so arming them there is a no-op
 * that silently breaks HB-0.1 + the keepalive heartbeat). Tests stay hermetic
 * (no event loop) by never letting a real reaper resolve, so no
 * {@see \Workerman\Timer::add()} is ever reached.
 */
final class HubServicesProviderTest extends TestCase
{
    // LoggerFactory's static $configPath/$loggers are process-global; the trait
    // snapshots them before setUp() and restores them after tearDown().
    use LoggerFactoryIsolation;

    /** @var non-empty-string */
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The wiring resolves its logger through the static LoggerFactory; point
        // it at a memory stream so the guarded failures it logs go nowhere (no
        // real log files, no PHPUnit output).
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-hubservices-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
        file_put_contents(
            $this->tmpDir . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($this->tmpDir . '/logger.php');
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        LoggerFactory::reset();
        @unlink($this->tmpDir . '/logger.php');
        @rmdir($this->tmpDir);
    }

    /**
     * The RELAY-worker (in-memory) set, in the exact order it arms its timers:
     * the idle-tunnel reaper and the tunnel keepalive heartbeat (which scans the
     * {@see TunnelManager}).
     *
     * @return list<class-string>
     */
    private function expectedInMemoryServices(): array
    {
        return [
            IdleReaper::class,
            TunnelManager::class,
        ];
    }

    /**
     * The MAINTENANCE-worker (DB-only) set, in the exact order it arms its
     * timers. Crucially does NOT include {@see TunnelManager}: the maintenance
     * fork's tunnel registry is empty, so the in-memory reaper/heartbeat that
     * scan it belong on the relay worker only.
     *
     * @return list<string>
     */
    private function expectedDbServices(): array
    {
        return [
            // S312: resolved FIRST and armed before any sweep is due, so
            // /health has a record to read during the first interval instead of
            // reporting a maintenance worker that does not exist yet. It is
            // also the reason the two tests above matter: a heartbeat whose
            // resolution threw and aborted the rest of this method would leave
            // the hub with no reapers at all AND no signal saying so.
            MaintenanceHeartbeat::class,
            IdleReaper::class,
            ServerReaper::class,
            FederationSessionManager::class,
            // S-hub-edge-14: the login-rate-limit expired-row sweep resolved by
            // CONTAINER ID (the three DbRateLimiter profiles share one table, so
            // this one door-in reclaims every surface's rows). The guard's
            // instanceof check keeps a wrong-type resolution hermetic here, so
            // no real Timer::add is ever reached.
            RateLimitProfiles::LOGIN,
            // S-tunnel-029 (findings hub-tunnel-045/046): the nightly
            // invite/share retention sweep. Both handlers resolve on THIS
            // worker — the two prunes are DB-only (a batched SELECT plus
            // per-row PK DELETEs plus one audit INSERT per delete) and share
            // one grace dial, so they arm as ONE timer, not two. They are
            // resolved as a PAIR and armed only when BOTH land, because a
            // half-swept night is the worst of both: invites retired while
            // revoked grants still pile up.
            InviteLinkHandler::class,
            LibrarySharingHandler::class,
            // S75: the core update check polls a remote VERSION marker and
            // writes hub_settings rows — DB + outbound HTTP, no tunnel
            // registry — so it belongs on this count=1 worker.
            CoreUpdateCheckWorker::class,
        ];
    }

    /**
     * A container recording every get() id, then throwing — so if a set's arms
     * were not each independently guarded, the first throw would abort the rest.
     */
    private function recordingThrowingContainer(): RecordingThrowingContainer
    {
        return new RecordingThrowingContainer();
    }

    /**
     * A container recording every get() id, then returning the WRONG type — so
     * the instanceof guards are all false, no reaper starts, no Timer is armed,
     * and every service is still attempted.
     */
    private function recordingWrongTypeContainer(): RecordingWrongTypeContainer
    {
        return new RecordingWrongTypeContainer();
    }

    public function testInMemoryReapersResolveEveryServiceEvenWhenEachResolutionThrows(): void
    {
        $container = $this->recordingThrowingContainer();

        HubServicesProvider::startInMemoryReapers($container);

        self::assertSame($this->expectedInMemoryServices(), $container->seen);
    }

    public function testInMemoryReapersSkipWiringWhenServicesResolveToUnexpectedTypes(): void
    {
        $container = $this->recordingWrongTypeContainer();

        HubServicesProvider::startInMemoryReapers($container);

        self::assertSame($this->expectedInMemoryServices(), $container->seen);
    }

    public function testDbMaintenanceTimersResolveEveryServiceEvenWhenEachResolutionThrows(): void
    {
        $container = $this->recordingThrowingContainer();

        HubServicesProvider::startDbMaintenanceTimers($container);

        self::assertSame($this->expectedDbServices(), $container->seen);
    }

    public function testDbMaintenanceTimersSkipWiringWhenServicesResolveToUnexpectedTypes(): void
    {
        $container = $this->recordingWrongTypeContainer();

        HubServicesProvider::startDbMaintenanceTimers($container);

        self::assertSame($this->expectedDbServices(), $container->seen);
    }

    /**
     * HB-2.6 regression guard: the maintenance worker must NEVER arm the
     * in-memory tunnel reaper / keepalive heartbeat, i.e. it must never resolve
     * the {@see TunnelManager} (its registry is empty). Before the fix ALL
     * reapers — including the heartbeat pinger that iterates allTunnels() — were
     * armed on the maintenance worker, so TunnelManager WAS resolved there; this
     * test FAILS against that wiring.
     */
    public function testDbMaintenanceTimersNeverResolveTunnelManager(): void
    {
        $container = $this->recordingThrowingContainer();

        HubServicesProvider::startDbMaintenanceTimers($container);

        self::assertNotContains(
            TunnelManager::class,
            $container->seen,
            'The maintenance worker must not resolve TunnelManager: the in-memory '
            . 'tunnel reaper + keepalive heartbeat scan the live registry that '
            . 'lives only in the relay worker, so they belong on the relay worker.',
        );
    }

    /**
     * Complementary guard: the relay worker's in-memory set must NOT resolve the
     * DB-only reapers (ServerReaper, FederationSessionManager) — those run off
     * the relay loop on the maintenance worker (the HB-2.6 intent).
     */
    public function testInMemoryReapersNeverResolveDbOnlyReapers(): void
    {
        $container = $this->recordingThrowingContainer();

        HubServicesProvider::startInMemoryReapers($container);

        self::assertNotContains(ServerReaper::class, $container->seen);
        self::assertNotContains(FederationSessionManager::class, $container->seen);
    }

    /**
     * S62 regression gate: EVERY nullable service dependency of
     * {@see IdleReaper} must be named in the provider's `->parameter()` chain.
     *
     * This is the PHP-DI optional-parameter trap, and it fails SILENTLY. PHP-DI
     * skips a constructor parameter that has a default value, so a nullable
     * dependency added to {@see IdleReaper} without a matching `->parameter()`
     * line resolves to `null`, the `?->` call in
     * {@see IdleReaper::reapDbMaintenance()} short-circuits, and the pruner
     * simply never runs. Nothing goes red: the class still constructs, the timer
     * still arms, and every unit test that passes the dependency in by hand
     * still passes. Only a check at the DEFINITION is capable of seeing it.
     *
     * The assertion is on the constructor rather than on a hard-coded list, so a
     * dependency added in a future step is covered without anybody remembering
     * to extend this test.
     */
    public function testEveryNullableIdleReaperDependencyIsExplicitlyWiredInTheDefinition(): void
    {
        $wired = self::factoryParameterNamesFor(IdleReaper::class);

        // Non-vacuity: if the definition could not be located, or PHP-DI's
        // internals changed shape, `$wired` would be empty and every assertion
        // below would be trivially true. Assert the corpus first.
        self::assertNotEmpty(
            $wired,
            'No PHP-DI factory parameters were extracted for IdleReaper, so this test is measuring '
            . 'nothing. The definition lookup below has broken — fix it rather than deleting the test.',
        );

        $nullableServiceParameters = [];
        foreach ((new \ReflectionClass(IdleReaper::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || !$type->allowsNull()) {
                continue;
            }
            $nullableServiceParameters[] = $parameter->getName();
        }

        self::assertGreaterThanOrEqual(
            5,
            count($nullableServiceParameters),
            'IdleReaper was expected to carry at least the five optional collaborators it had when this '
            . 'gate was written (sessionManager, heartbeatHandler, clientRelayTokenService, keyManager, '
            . 'mcpTokenService). Finding fewer means the reflection is not seeing the constructor.',
        );

        foreach ($nullableServiceParameters as $name) {
            self::assertContains(
                $name,
                $wired,
                sprintf(
                    'IdleReaper::$%s is an optional service dependency that the container definition never '
                    . 'supplies. PHP-DI SKIPS optional parameters, so it resolves to null at runtime and the '
                    . '`?->` call in reapDbMaintenance() silently does nothing. Add '
                    . '`->parameter(\'%s\', get(...))` to the IdleReaper definition in HubServicesProvider.',
                    $name,
                    $name,
                ),
            );
        }
    }

    // ------------------------------------------------------------------
    // M-HUB-03: the tunnel keepalive sweep guards its BODY per tunnel.
    // Arming was always try/caught; the callback foreach was not — one send
    // throwing (dead socket, half-closed handle, framer fault) escaped into
    // the relay worker's event loop and starved the sibling tunnels that
    // share the tick. tickTunnelHeartbeats() is the extracted, testable body.
    // ------------------------------------------------------------------

    public function testHeartbeatTickPingsEveryLiveTunnel(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::never())->method('error');

        $first = $this->createMock(TunnelInterface::class);
        $first->expects(self::once())->method('sendHeartbeat');
        $second = $this->createMock(TunnelInterface::class);
        $second->expects(self::once())->method('sendHeartbeat');

        self::assertSame(2, HubServicesProvider::tickTunnelHeartbeats([$first, $second], $logger));
    }

    public function testHeartbeatTickContainsOneFailingTunnelAndStillPingsTheSiblings(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                self::stringContains('tunnel-heartbeat tick failed'),
                self::arrayHasKey('error'),
            );

        $broken = $this->createMock(TunnelInterface::class);
        $broken->method('sendHeartbeat')
            ->willThrowException(new RuntimeException('simulated dead socket'));

        $sibling = $this->createMock(TunnelInterface::class);
        $sibling->expects(self::once())->method('sendHeartbeat');

        // The RuntimeException must NOT escape the tick: if the per-tunnel
        // guard regressed, it propagates out of this call and the test fails
        // loudly (and the sibling's expectation goes unsatisfied).
        self::assertSame(1, HubServicesProvider::tickTunnelHeartbeats([$broken, $sibling], $logger));
    }

    public function testHeartbeatTickOnEmptyRegistryIsANoOp(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::never())->method('error');

        self::assertSame(0, HubServicesProvider::tickTunnelHeartbeats([], $logger));
    }

    // -----------------------------------------------------------------------
    // S-tunnel-029: the nightly invite/share retention sweep is DUE-GATED.
    //
    // The estate law these pins exist to hold is the one IdleReaper writes down
    // twice and OAuthPruneTimerTest proves: a `Timer::add(86400, …)` armed at
    // boot fires its first tick a DAY later, so on a hub restarted more often
    // than daily it fires NEVER — the sweep would read as "wired, tests green"
    // while the two tables grew exactly as if it had not been written. So the
    // arm rides the maintenance worker's 60-second cadence and the extracted
    // runRetentionSweepIfDue() decides when a pass is due.
    //
    // The method is named rather than inline for the same S312 reason as
    // runGuardedSweep(): a Timer::add() callback cannot be reached from a unit
    // test, so an inline gate would be pinned by the container run alone.
    // -----------------------------------------------------------------------

    public function testRetentionSweepRunsOnTheFirstTickAfterBoot(): void
    {
        // The boot catch-up, which is the whole point of the tick: a FRESH stamp
        // (null, i.e. "no pass attempted since this process started") must sweep
        // on the very first tick, not wait out a day.
        $invites = $this->createMock(InviteLinkHandler::class);
        $invites->expects(self::once())->method('pruneRetiredLinks')->willReturn(0);
        $shares = $this->createMock(LibrarySharingHandler::class);
        $shares->expects(self::once())->method('pruneRetiredShares')->willReturn(0);

        $lastSweepAt = null;
        $ran = HubServicesProvider::runRetentionSweepIfDue(
            $lastSweepAt,
            $invites,
            $shares,
            null,
            $this->createMock(StructuredLogger::class),
        );

        self::assertTrue($ran, 'The first tick after boot must prune.');
        self::assertNotNull($lastSweepAt);
        self::assertEqualsWithDelta(time(), $lastSweepAt, 5, 'The attempt is stamped with the PHP clock.');
    }

    public function testRetentionSweepIsNotRunTwiceInsideOneNight(): void
    {
        $invites = $this->createMock(InviteLinkHandler::class);
        $invites->expects(self::never())->method('pruneRetiredLinks');
        $shares = $this->createMock(LibrarySharingHandler::class);
        $shares->expects(self::never())->method('pruneRetiredShares');

        // 60 ticks a night means the gate is consulted every minute: without it,
        // the "nightly" batched prune becomes a per-minute full-table scan.
        $lastSweepAt = time();
        $before = $lastSweepAt;
        $ran = HubServicesProvider::runRetentionSweepIfDue(
            $lastSweepAt,
            $invites,
            $shares,
            null,
            $this->createMock(StructuredLogger::class),
        );

        self::assertFalse($ran, 'A tick inside the interval must not sweep.');
        self::assertSame($before, $lastSweepAt, 'A skipped tick must not move the stamp.');
    }

    public function testRetentionSweepRunsAgainOnceTheNightHasPassed(): void
    {
        $invites = $this->createMock(InviteLinkHandler::class);
        $invites->expects(self::once())->method('pruneRetiredLinks')->willReturn(0);
        $shares = $this->createMock(LibrarySharingHandler::class);
        $shares->expects(self::once())->method('pruneRetiredShares')->willReturn(0);

        $lastSweepAt = time() - HubServicesProvider::NIGHTLY_RETENTION_SWEEP_SECONDS - 1;
        $staleStamp = $lastSweepAt;
        $ran = HubServicesProvider::runRetentionSweepIfDue(
            $lastSweepAt,
            $invites,
            $shares,
            null,
            $this->createMock(StructuredLogger::class),
        );

        self::assertTrue($ran, 'The next night must sweep again — this is a recurring sweep, not a boot job.');
        self::assertGreaterThan(
            $staleStamp,
            $lastSweepAt,
            'A pass refreshes the stamp, or the gate opens on every later tick.',
        );
        self::assertEqualsWithDelta(time(), $lastSweepAt, 5, 'The refresh is to now, not to the stale stamp.');
    }

    public function testAFailedRetentionSweepIsLoggedReportedAndNotRetriedEveryTick(): void
    {
        // Two laws in one tick. (1) S312: the throw is swallowed by the guard and
        // reported — an escaping exception in a Timer callback is
        // Worker::stopAll(250, $e), i.e. the maintenance worker killed per
        // interval. (2) The stamp records the ATTEMPT, not the success, so a
        // database refusing writes is retried NIGHTLY, not every 60 seconds;
        // without this the sweep becomes a retry storm against a sick DB.
        $invites = $this->createMock(InviteLinkHandler::class);
        $invites->method('pruneRetiredLinks')
            ->willThrowException(new RuntimeException('simulated dead pool'));
        $shares = $this->createMock(LibrarySharingHandler::class);
        $shares->expects(self::never())->method('pruneRetiredShares');

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(self::stringContains('retention'), self::arrayHasKey('error'));

        $reported = [];
        $onSweep = static function (?\Throwable $failure) use (&$reported): void {
            $reported[] = $failure;
        };

        $lastSweepAt = null;
        self::assertTrue(HubServicesProvider::runRetentionSweepIfDue(
            $lastSweepAt,
            $invites,
            $shares,
            $onSweep,
            $logger,
        ));

        self::assertCount(1, $reported);
        self::assertInstanceOf(Throwable::class, $reported[0], 'Liveness sees the RED tick, not a silent pass.');

        $secondTickInvites = $this->createMock(InviteLinkHandler::class);
        $secondTickInvites->expects(self::never())->method('pruneRetiredLinks');

        self::assertFalse(HubServicesProvider::runRetentionSweepIfDue(
            $lastSweepAt,
            $secondTickInvites,
            $shares,
            null,
            $logger,
        ), 'A failed pass is retried on the next night, not on the next minute.');
    }

    /**
     * The regression that matters most here is someone "simplifying" the arm
     * back to a daily timer — it looks correct, passes every container run, and
     * never fires on a hub that is redeployed more often than it runs a day.
     * So the cadence is pinned at the SOURCE, the way MaintenanceSweepGuardTest
     * pins the guard's arming sites.
     */
    public function testRetentionSweepIsArmedOnTheTickCadenceAndNotOnTheDailyPeriod(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 5) . '/src/Common/Container/Providers/HubServicesProvider.php',
        );

        self::assertMatchesRegularExpression(
            '/Timer::add\(\s*self::NIGHTLY_RETENTION_SWEEP_TICK_SECONDS,/',
            $source,
            'The retention sweep must be armed at the 60-second maintenance cadence.',
        );

        self::assertDoesNotMatchRegularExpression(
            '/Timer::add\(\s*(self::)?NIGHTLY_RETENTION_SWEEP_SECONDS/',
            $source,
            'The sweep must NOT be armed at the 86400 s period: a daily timer '
            . 'armed at boot fires its first tick a day later and therefore NEVER '
            . 'on a hub restarted more often than daily (IdleReaper::reapDbMaintenance() '
            . 'S62/S286, OAuthPruneTimerTest). The daily value is the DUE INTERVAL, '
            . 'consulted from the already-armed tick.',
        );

        self::assertMatchesRegularExpression(
            '/runGuardedSweep\(\s*\'invite\/share retention\'/',
            $source,
            'The retention body must go THROUGH the guard, not sit bare in the tick.',
        );
    }

    /**
     * Pull the `->parameter()` names PHP-DI holds for a factory definition
     * registered by {@see HubServicesProvider}.
     *
     * Reads the builder's `definitionSources` because `ContainerBuilder` exposes
     * no getter. Deliberately does NOT build the container: resolving these
     * services would need a live database.
     *
     * @param class-string $id Entry to look up.
     *
     * @return list<string> Parameter names, or `[]` when not found.
     */
    private static function factoryParameterNamesFor(string $id): array
    {
        $builder = new \DI\ContainerBuilder();
        (new HubServicesProvider())->register($builder, []);

        $sources = new \ReflectionProperty(\DI\ContainerBuilder::class, 'definitionSources');
        /** @var mixed $rawSources */
        $rawSources = $sources->getValue($builder);
        if (!is_array($rawSources)) {
            return [];
        }

        /** @var mixed $source */
        foreach ($rawSources as $source) {
            if (!is_array($source) || !isset($source[$id])) {
                continue;
            }
            /** @var mixed $helper */
            $helper = $source[$id];
            if (!$helper instanceof \DI\Definition\Helper\FactoryDefinitionHelper) {
                continue;
            }
            $definition = $helper->getDefinition($id);

            return array_values(array_map(strval(...), array_keys($definition->getParameters())));
        }

        return [];
    }
}
