<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Health;

use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Health\HealthController;
use Phlix\Hub\Health\MaintenanceHeartbeat;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Version;
use Phlix\Shared\Version as SharedVersion;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for {@see HealthController}.
 *
 * The S312 block below is the part that matters: before S312 this controller
 * answered `{"status":"ok"}` while the maintenance worker — a DIFFERENT FORK —
 * was being killed and re-forked every 60 seconds, and both `docker inspect`
 * and `RestartCount` agreed the container was fine.
 *
 * The coverage metadata this file used to carry has been removed (S311): in
 * this repository it DISCARDS every other file's coverage from this test's
 * contribution, and the payload now spans two classes. Naming the tag in prose
 * here would be the same defect in a quieter form — PHPUnit parses it out of
 * the sentence as an invalid entry and throws the attribution away anyway.
 *
 * @package Phlix\Hub\Tests\Health
 */
final class HealthControllerTest extends TestCase
{
    private string $dir;
    private string $path;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-hub-s312-hc-' . uniqid('', true);
        mkdir($this->dir, 0700, true);
        $this->path = $this->dir . '/maintenance-heartbeat.json';
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * S-hub-edge-33 scaffolding: the split arm is decided by (Request, gate),
     * so controller-level tests need both. The gate here is a stub — the
     * production gate's decision table is pinned further down.
     */
    private static function adminRequest(): Request
    {
        // The controller-level gate stub ignores the credential; a plain
        // Request stands in for "a live HTTP request arrived".
        return new Request();
    }

    /**
     * @return \Closure(Request): bool
     */
    private static function gateAllow(): \Closure
    {
        return static fn (Request $request): bool => true;
    }

    /**
     * @return \Closure(Request): bool
     */
    private static function gateDeny(): \Closure
    {
        return static fn (Request $request): bool => false;
    }

    public function testChannelBrokerKeyOmittedWithoutProbe(): void
    {
        // No probe wired: even the detail arm omits the key. (The anonymous
        // arm not probing at all is pinned by
        // testChannelBrokerNeverProbedOnTheLivenessArm.)
        $controller = new HealthController(null, null, self::gateAllow());

        self::assertArrayNotHasKey('channel_broker', ($controller)(self::adminRequest()));
    }

    public function testChannelBrokerUpAndDownNeverFlipStatus(): void
    {
        $up = (new HealthController(null, static fn (): bool => true, self::gateAllow()))(self::adminRequest());
        $down = (new HealthController(null, static fn (): bool => false, self::gateAllow()))(self::adminRequest());
        $boom = (new HealthController(null, static function (): bool {
            throw new RuntimeException('x');
        }, self::gateAllow()))(self::adminRequest());

        self::assertSame('up', ($up['channel_broker'] ?? null));
        self::assertSame('down', ($down['channel_broker'] ?? null));
        self::assertSame('down', ($boom['channel_broker'] ?? null));
        self::assertSame($up['status'], $down['status']);
    }

    public function testTcpChannelProbeDetectsListenerAndRefusal(): void
    {
        $srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($srv);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($srv, false), ':'), 1);

        self::assertTrue(HealthController::tcpChannelProbe('127.0.0.1', $port)());
        fclose($srv);
        self::assertFalse(HealthController::tcpChannelProbe('127.0.0.1', $port)());
    }

    public function testInvokeReturnsOkStatus(): void
    {
        $payload = (new HealthController())();

        self::assertSame('ok', $payload['status']);
    }

    public function testInvokeIdentifiesAsPhlixHub(): void
    {
        $payload = (new HealthController())();

        self::assertSame('phlix-hub', $payload['service']);
    }

    public function testInvokeIncludesPackageVersion(): void
    {
        // S-hub-edge-33 two-sided: the version pair is detail-arm content.
        $detail = (new HealthController(null, null, self::gateAllow()))(self::adminRequest());
        self::assertSame(Version::VERSION, $detail['version'] ?? null);

        $anonymous = (new HealthController(null, null, self::gateDeny()))(self::adminRequest());
        self::assertArrayNotHasKey('version', $anonymous);
    }

    public function testInvokeIncludesSharedVersion(): void
    {
        $detail = (new HealthController(null, null, self::gateAllow()))(self::adminRequest());
        self::assertSame(SharedVersion::VERSION, $detail['phlixShared'] ?? null);

        $anonymous = (new HealthController(null, null, self::gateDeny()))(self::adminRequest());
        self::assertArrayNotHasKey('phlixShared', $anonymous);
    }

    public function testInvokeIncludesRecentTimestamp(): void
    {
        $before = time();
        $payload = (new HealthController())();
        $after = time();

        self::assertGreaterThanOrEqual($before, $payload['timestamp']);
        self::assertLessThanOrEqual($after, $payload['timestamp']);
    }

    // -----------------------------------------------------------------------
    // S312 — the probe reports the maintenance worker, and answers 503 for it
    // -----------------------------------------------------------------------

    public function testWithNoHeartbeatWiredThePayloadStillAnswers200(): void
    {
        $payload = (new HealthController())();

        self::assertSame('ok', $payload['status']);
        self::assertSame(MaintenanceHeartbeat::STATUS_DISABLED, $payload['maintenance']['status']);
        self::assertSame('no_heartbeat_configured', $payload['maintenance']['reason']);
        self::assertSame(200, HealthController::statusCodeFor($payload));
    }

    public function testALiveMaintenanceWorkerKeepsTheProbeGreen(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true);
        $heartbeat->arm(4242);
        $heartbeat->recordSweep('idle_reaper_db', null);

        $payload = (new HealthController($heartbeat))();

        self::assertSame('ok', $payload['status']);
        self::assertSame(MaintenanceHeartbeat::STATUS_OK, $payload['maintenance']['status']);
        self::assertSame(4242, $payload['maintenance']['pid']);
        self::assertSame(1, $payload['maintenance']['incarnations']);
        self::assertSame(200, HealthController::statusCodeFor($payload));
    }

    /**
     * The failing arm, and the assertion the whole step turns on: with the
     * maintenance worker not completing sweeps, `/health` must stop saying `ok`
     * and must answer 503, because `curl -fsS` — the image's HEALTHCHECK — only
     * fails on the status code.
     */
    public function testACrashLoopingMaintenanceWorkerMakesTheProbeFail(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true);

        // The measured master behaviour: arm, never sweep, re-fork every 60s.
        $now = time() - 400;
        $pid = 100;
        $heartbeat->arm($pid, $now);
        for ($i = 0; $i < 5; $i++) {
            $now += 60;
            $pid += 93;
            $heartbeat->arm($pid, $now);
        }

        $payload = (new HealthController($heartbeat))();

        self::assertSame('unhealthy', $payload['status']);
        self::assertSame(MaintenanceHeartbeat::STATUS_DOWN, $payload['maintenance']['status']);
        self::assertSame('no_sweep_completed', $payload['maintenance']['reason']);
        self::assertSame(6, $payload['maintenance']['incarnations']);
        self::assertSame(503, HealthController::statusCodeFor($payload));
    }

    public function testAMissingHeartbeatRecordMakesTheProbeFail(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true);

        $payload = (new HealthController($heartbeat))();

        self::assertSame('unhealthy', $payload['status']);
        self::assertSame('no_heartbeat_record', $payload['maintenance']['reason']);
        self::assertSame(503, HealthController::statusCodeFor($payload));
    }

    /**
     * The control that keeps the assertion above from being a blunt "any
     * problem is a 503": a worker whose sweeps RUN but fail is degraded, is
     * reported as such in the body, and stays 200.
     */
    public function testADegradedButAliveWorkerStaysGreen(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true);
        $heartbeat->arm(4242);
        $heartbeat->recordSweep('server_reaper', new RuntimeException('Connection refused'));

        $payload = (new HealthController($heartbeat))();

        self::assertSame('ok', $payload['status']);
        self::assertSame(MaintenanceHeartbeat::STATUS_DEGRADED, $payload['maintenance']['status']);
        // SH-061: the UNAUTHENTICATED /health payload carries class + redaction
        // token only — 'Connection refused' (and anything driver-shaped like it)
        // must never cross this boundary.
        self::assertSame(
            'RuntimeException: ' . MaintenanceHeartbeat::PUBLIC_ERROR_REDACTION,
            $payload['maintenance']['last_error'],
        );
        self::assertStringNotContainsString('Connection refused', $payload['maintenance']['last_error']);
        self::assertSame(200, HealthController::statusCodeFor($payload));
    }

    public function testADisabledMaintenanceWorkerStaysGreen(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, false);

        $payload = (new HealthController($heartbeat))();

        self::assertSame('ok', $payload['status']);
        self::assertSame(MaintenanceHeartbeat::STATUS_DISABLED, $payload['maintenance']['status']);
        self::assertSame(200, HealthController::statusCodeFor($payload));
    }

    // -----------------------------------------------------------------------
    // S-hub-edge-33 — /health detail fields behind admin; liveness stays
    // public (finding phlix-hub-edge-042)
    // -----------------------------------------------------------------------

    public function testAnonymousBodyIsExactlyTheLivenessArm(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true);
        $heartbeat->arm(4242);
        $heartbeat->recordSweep('idle_reaper_db', null);
        $request = new Request();

        $bare = (new HealthController($heartbeat))();
        $ungated = (new HealthController($heartbeat))($request);
        $denied = (new HealthController($heartbeat, null, self::gateDeny()))($request);

        foreach (['bare' => $bare, 'gateless request' => $ungated, 'refused request' => $denied] as $why => $payload) {
            self::assertSame(
                ['status', 'service', 'timestamp', 'maintenance'],
                array_keys($payload),
                "anonymous arm ($why) must carry exactly the liveness keys",
            );
            self::assertArrayNotHasKey(
                'consecutive_failures',
                $payload['maintenance'],
                "crash-loop forensics ($why) must be absent, not sentineled",
            );
        }
    }

    public function testWithheldDefaultsKeepPublicMaintenanceFields(): void
    {
        // The pre-S312 default (no heartbeat wired) anonymous arm: reason/pid/
        // last_error stay public — only consecutive_failures is withheld.
        $payload = (new HealthController())();

        self::assertArrayNotHasKey('consecutive_failures', $payload['maintenance']);
        self::assertSame('no_heartbeat_configured', $payload['maintenance']['reason']);
        self::assertNull($payload['maintenance']['last_error']);
    }

    public function testDetailArmCarriesTheFullPreSplitBody(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true);
        $heartbeat->arm(4242);
        $heartbeat->recordSweep('idle_reaper_db', new RuntimeException('boom'));

        $controller = new HealthController($heartbeat, static fn (): bool => true, self::gateAllow());
        $payload = ($controller)(new Request());

        self::assertSame(Version::VERSION, $payload['version'] ?? null);
        self::assertSame(SharedVersion::VERSION, $payload['phlixShared'] ?? null);
        self::assertSame('up', $payload['channel_broker'] ?? null);
        self::assertSame(1, $payload['maintenance']['consecutive_failures'] ?? null);
        self::assertSame(
            ['status', 'service', 'version', 'phlixShared', 'timestamp', 'maintenance', 'channel_broker'],
            array_keys($payload),
            'the detail arm must be the pre-split wire order byte-for-byte',
        );
    }

    public function testGateReceivesTheLiveRequestInstance(): void
    {
        $seen = null;
        $gate = static function (Request $request) use (&$seen): bool {
            $seen = $request;

            return false;
        };
        $request = new Request();
        $request->bearerToken = 'whoever';

        $payload = (new HealthController(null, null, $gate))($request);

        self::assertSame($request, $seen, 'the route must forward THE request, not a fresh one');
        self::assertArrayNotHasKey('version', $payload);
    }

    public function testChannelBrokerNeverProbedOnTheLivenessArm(): void
    {
        $calls = 0;
        $probe = static function () use (&$calls): bool {
            $calls++;

            return true;
        };

        (new HealthController(null, $probe, self::gateAllow()))();
        (new HealthController(null, $probe))(new Request());
        (new HealthController(null, $probe, self::gateDeny()))(new Request());
        self::assertSame(0, $calls, 'anonymous scrapes must never open the broker connect');

        $controller = new HealthController(null, $probe, self::gateAllow());
        ($controller)(new Request());
        self::assertSame(1, $calls, 'the detail arm probes exactly once');
    }

    public function testThrowingGateFailsClosedToLivenessArm(): void
    {
        $gate = static function (Request $request): bool {
            throw new RuntimeException('admin lookup hit a down database');
        };

        $payload = (new HealthController(null, static fn (): bool => true, $gate))(new Request());

        self::assertArrayNotHasKey('version', $payload);
        self::assertArrayNotHasKey('channel_broker', $payload);
        self::assertSame('ok', $payload['status']);
        self::assertSame(200, HealthController::statusCodeFor($payload));
    }

    public function testUnhealthyIs503OnBothArmsWithIdenticalVerdict(): void
    {
        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true);
        $now = time() - 400;
        $pid = 100;
        $heartbeat->arm($pid, $now);
        for ($i = 0; $i < 5; $i++) {
            $now += 60;
            $pid += 93;
            $heartbeat->arm($pid, $now);
        }

        $anonymous = (new HealthController($heartbeat, static fn (): bool => false, self::gateDeny()))(new Request());
        $admin = (new HealthController($heartbeat, static fn (): bool => false, self::gateAllow()))(new Request());

        self::assertSame('unhealthy', $anonymous['status']);
        self::assertSame($anonymous['status'], $admin['status'], 'the gate must not change the verdict');
        self::assertSame($anonymous['maintenance']['status'], $admin['maintenance']['status']);
        self::assertSame(503, HealthController::statusCodeFor($anonymous));
        self::assertSame(503, HealthController::statusCodeFor($admin));
        self::assertArrayHasKey('consecutive_failures', $admin['maintenance']);
        self::assertArrayNotHasKey('consecutive_failures', $anonymous['maintenance']);
    }

    // -- the production gate (bearerAdminGate) decision table ---------------

    /**
     * @param array<string, array<string, mixed>> $admins
     */
    private static function fakeUsers(array $admins): UserRepository
    {
        return new class ($admins) extends UserRepository {
            /**
             * @param array<string, array<string, mixed>> $admins
             */
            public function __construct(private readonly array $admins)
            {
            }

            #[\Override]
            public function findAdminById(string $id): ?array
            {
                return $this->admins[$id] ?? null;
            }
        };
    }

    /**
     * @param list<string> $liveFamilies
     */
    private static function fakeSessions(array $liveFamilies): TokenSessionRepository
    {
        return new class ($liveFamilies) extends TokenSessionRepository {
            /**
             * @param list<string> $liveFamilies
             */
            public function __construct(private readonly array $liveFamilies)
            {
            }

            #[\Override]
            public function isSessionActive(string $sessionId): bool
            {
                return in_array($sessionId, $this->liveFamilies, true);
            }
        };
    }

    private static function gateJwt(): JwtHandler
    {
        return new JwtHandler(str_repeat('s', 48));
    }

    private static function bearer(string $token): Request
    {
        $request = new Request();
        $request->bearerToken = $token;

        return $request;
    }

    public function testGateGrantsAnAdminBearerTokenWithoutFamilyClaim(): void
    {
        $jwt = self::gateJwt();
        $gate = HealthController::bearerAdminGate(
            $jwt,
            self::fakeUsers(['admin-1' => ['id' => 'admin-1']]),
            self::fakeSessions([]),
        );

        self::assertTrue($gate(self::bearer($jwt->createAccessToken('admin-1'))));
    }

    public function testGateGrantsAnAdminInsideALiveSessionFamily(): void
    {
        $jwt = self::gateJwt();
        $gate = HealthController::bearerAdminGate(
            $jwt,
            self::fakeUsers(['admin-1' => ['id' => 'admin-1']]),
            self::fakeSessions(['fam-live']),
        );

        self::assertTrue($gate(self::bearer($jwt->createAccessToken('admin-1', [], null, 'fam-live'))));
    }

    public function testGateRefusesAnAdminInsideARevokedSessionFamily(): void
    {
        $jwt = self::gateJwt();
        $gate = HealthController::bearerAdminGate(
            $jwt,
            self::fakeUsers(['admin-1' => ['id' => 'admin-1']]),
            self::fakeSessions([]),
        );

        self::assertFalse($gate(self::bearer($jwt->createAccessToken('admin-1', [], null, 'fam-dead'))));
    }

    public function testGateRefusesNonAdminSubjects(): void
    {
        $jwt = self::gateJwt();
        $gate = HealthController::bearerAdminGate($jwt, self::fakeUsers([]), self::fakeSessions([]));

        self::assertFalse($gate(self::bearer($jwt->createAccessToken('member-1'))));
    }

    public function testGateRefusesRefreshAndGarbageTokens(): void
    {
        $jwt = self::gateJwt();
        $gate = HealthController::bearerAdminGate(
            $jwt,
            self::fakeUsers(['admin-1' => ['id' => 'admin-1']]),
            self::fakeSessions([]),
        );

        self::assertFalse($gate(self::bearer($jwt->createRefreshToken('admin-1'))));
        self::assertFalse($gate(self::bearer('not.a.jwt')));
    }

    public function testGateRefusesExpiredAccessTokens(): void
    {
        $jwt = new JwtHandler(str_repeat('s', 48), accessTtl: -10);
        $gate = HealthController::bearerAdminGate(
            $jwt,
            self::fakeUsers(['admin-1' => ['id' => 'admin-1']]),
            self::fakeSessions([]),
        );

        self::assertFalse($gate(self::bearer($jwt->createAccessToken('admin-1'))));
    }

    public function testGateIsBearerOnlyAmbientCookieSessionsGetNothing(): void
    {
        $jwt = self::gateJwt();
        $gate = HealthController::bearerAdminGate(
            $jwt,
            self::fakeUsers(['admin-1' => ['id' => 'admin-1']]),
            self::fakeSessions([]),
        );

        // A signed-in browser: cookie header present, NO bearer token. The
        // gate reads only the bearer credential — no ambient upgrade.
        $cookieRider = new Request();
        $cookieRider->headers['Cookie'] = 'phlix_session=secret-cookie-value';

        self::assertFalse($gate($cookieRider));
        self::assertFalse($gate(new Request()));
    }

    // -- the deferred production gate (boot-order contract, S-hub-edge-33) ---

    public function testDeferredGateNeverResolvesRepositoriesForBearerlessRequests(): void
    {
        $usersCalls = 0;
        $sessionsCalls = 0;
        $gate = HealthController::deferredBearerAdminGate(
            self::gateJwt(),
            static function () use (&$usersCalls): UserRepository {
                $usersCalls++;
                return self::fakeUsers(['admin-1' => ['id' => 'admin-1']]);
            },
            static function () use (&$sessionsCalls): TokenSessionRepository {
                $sessionsCalls++;
                return self::fakeSessions([]);
            },
        );

        $cookieRider = new Request();
        $cookieRider->headers['Cookie'] = 'phlix_session=secret-cookie-value';

        self::assertFalse($gate(new Request()));
        self::assertFalse($gate($cookieRider));
        self::assertSame(0, $usersCalls, 'anonymous scrapes must not touch the DB-backed repos');
        self::assertSame(0, $sessionsCalls);
    }

    public function testDeferredGateResolvesRepositoriesOnceAndMemoizesTheGate(): void
    {
        $jwt = self::gateJwt();
        $usersCalls = 0;
        $sessionsCalls = 0;
        $gate = HealthController::deferredBearerAdminGate(
            $jwt,
            static function () use (&$usersCalls): UserRepository {
                $usersCalls++;
                return self::fakeUsers(['admin-1' => ['id' => 'admin-1']]);
            },
            static function () use (&$sessionsCalls): TokenSessionRepository {
                $sessionsCalls++;
                return self::fakeSessions([]);
            },
        );

        self::assertFalse($gate(self::bearer('not.a.jwt')));
        self::assertFalse($gate(self::bearer('still.not.a.jwt')));
        self::assertSame(1, $usersCalls, 'resolution is memoized behind the first bearer attempt');
        self::assertSame(1, $sessionsCalls);
    }

    public function testDeferredGateGrantsAnAdminBearerEndToEnd(): void
    {
        $jwt = self::gateJwt();
        $usersCalls = 0;
        $gate = HealthController::deferredBearerAdminGate(
            $jwt,
            static function () use (&$usersCalls): UserRepository {
                $usersCalls++;
                return self::fakeUsers(['admin-1' => ['id' => 'admin-1']]);
            },
            static fn (): TokenSessionRepository => self::fakeSessions([]),
        );

        self::assertTrue($gate(self::bearer($jwt->createAccessToken('admin-1'))));
        self::assertSame(1, $usersCalls);
    }
}
