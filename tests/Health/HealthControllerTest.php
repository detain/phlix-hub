<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Health;

use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\SignupWindow;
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
    /**
     * Fixed boot anchor for the S-hub-edge-35 window pins, so a rendered
     * deadline is exact instead of "somewhere near now + 72h".
     */
    private const WINDOW_BOOT = 1_700_000_000;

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

    // -----------------------------------------------------------------------
    // S-hub-edge-35 — the open-signup flag, detail arm
    // -----------------------------------------------------------------------

    /**
     * A window anchored to a fixed boot instant so the rendered deadline is
     * exact rather than "somewhere near now + 72h".
     */
    private static function window(?int $pinned, int $seconds = 3600, bool $timebox = true): SignupWindow
    {
        return new SignupWindow($pinned, $timebox, $seconds, self::WINDOW_BOOT);
    }

    /**
     * A window whose deadline is a fixed number of seconds AHEAD of the real
     * clock. The arm that must read OPEN cannot be pinned to WINDOW_BOOT + 600:
     * that instant is 2023-11-14, years in the past, and the field would be
     * withheld for the reason the next test is asserting.
     */
    private static function openWindow(int $secondsFromNow = 600): SignupWindow
    {
        return self::window(time() + $secondsFromNow);
    }

    public function testSignupWindowIsAbsentWithoutAWindowWired(): void
    {
        // The bare-controller default omits the key, exactly as `channel_broker`
        // does without a probe: a missing dependency must not read as a
        // measured posture.
        $detail = (new HealthController(null, null, self::gateAllow()))(self::adminRequest());

        self::assertArrayNotHasKey('signup_window', $detail);
    }

    public function testSignupWindowIsWithheldFromTheLivenessArm(): void
    {
        // The field answers "can a stranger still create an account here, and
        // until when" — a signup-posture oracle, and signup posture is precisely
        // what S-hub-edge-33 stopped handing to anonymous callers. A monitor
        // that wants it authenticates.
        $window = self::openWindow();

        $anonymous = (new HealthController(null, null, self::gateDeny(), $window))(self::adminRequest());
        self::assertArrayNotHasKey('signup_window', $anonymous);

        // No gate at all, and a throwing gate, both fail closed the same way.
        self::assertArrayNotHasKey(
            'signup_window',
            (new HealthController(null, null, null, $window))(self::adminRequest()),
        );
        $boom = (new HealthController(null, null, static function (): bool {
            throw new RuntimeException('admin lookup blew up');
        }, $window))(self::adminRequest());
        self::assertArrayNotHasKey('signup_window', $boom);
        self::assertSame('ok', $boom['status'], 'a disclosure decision must never break the endpoint');
    }

    public function testActiveWindowIsPublishedWithItsDeadlineAndTimeLeft(): void
    {
        $window = self::openWindow();
        $deadline = $window->deadline();
        self::assertNotNull($deadline, 'precondition: the arm under test must carry a deadline');

        $detail = (new HealthController(null, null, self::gateAllow(), $window))(self::adminRequest());

        self::assertIsArray($detail['signup_window'] ?? null, 'an active window must be published');
        $field = $detail['signup_window'] ?? [];
        self::assertSame('active', $field['timebox']);
        self::assertTrue($field['open']);
        self::assertSame(gmdate('c', $deadline), $field['until']);
        // A live figure, not a fixture: the value must be measured against the
        // real clock at render time, or the field would stop being useful the
        // moment the deadline passed.
        self::assertLessThanOrEqual(600, $field['seconds_remaining']);
        self::assertGreaterThanOrEqual(595, $field['seconds_remaining']);
    }

    public function testAnExpiredWindowDropsTheFieldRatherThanReportingFalse(): void
    {
        // Past the deadline the answer to "can a stranger join?" is no, and the
        // honest rendering of no is the absent key — the same law
        // `consecutive_failures` follows on this arm. A `false` would also mean
        // "there is a window and it is shut", which is a different sentence.
        $window = self::window(time() - 10);

        $detail = (new HealthController(null, null, self::gateAllow(), $window))(self::adminRequest());

        self::assertFalse($window->isOpen(), 'precondition: the window itself reads closed');
        self::assertArrayNotHasKey('signup_window', $detail);
    }

    public function testAnOptedOutWindowIsPublishedAsSuchBecauseThatIsTheAlarm(): void
    {
        // The asymmetry with the expired arm is deliberate. An expired box is
        // the safety net WORKING, which /health already says by refusing
        // signups; an opted-out box is the safety net REMOVED, and the field
        // existing to say so out loud is the whole point of the second half of
        // the acceptance ("loud persistent banner + health flag"). Absent-means-
        // fine would invert the one state an operator most needs to see.
        // Invoked through a named controller: `(new X)(...)` on one line is
        // over the 120-column cap, and splitting it as `)` newline `(` is the
        // SpaceBeforeOpenBracket phpcs error. A variable is the only shape
        // that clears both.
        $controller = new HealthController(null, null, self::gateAllow(), self::window(null, 3600, false));
        $detail = $controller(self::adminRequest());

        $field = $detail['signup_window'] ?? null;
        self::assertIsArray($field, 'an opted-out box must be PUBLISHED, not withheld');
        self::assertSame('opted_out', $field['timebox']);
        self::assertTrue($field['open']);
        self::assertNull($field['until']);
        self::assertNull($field['seconds_remaining']);
    }

    public function testTheSignupWindowFieldNeverMovesTheProbeVerdict(): void
    {
        // Informational, like `channel_broker` and `maintenance.status =
        // degraded`: HAProxy and the container HEALTHCHECK read `status`, and an
        // open signup door is a security posture, not an outage. Flipping 503
        // over it would pull a reachable hub out of the pool for a reason the
        // load balancer cannot act on.
        $openController = new HealthController(null, null, self::gateAllow(), self::openWindow());
        $outController = new HealthController(null, null, self::gateAllow(), self::window(null, 3600, false));
        $open = $openController(self::adminRequest());
        $out = $outController(self::adminRequest());

        self::assertSame('ok', $open['status']);
        self::assertSame('ok', $out['status']);
        self::assertSame(200, HealthController::statusCodeFor($open));
        self::assertSame(200, HealthController::statusCodeFor($out));
    }

    public function testThePublishedWindowIsTheObjectTheGateEnforces(): void
    {
        // Wiring law, stated at the surface the operator reads: the controller
        // renders the window it was GIVEN, not one it rebuilds from config, so
        // the deadline in /health and the deadline at the gate cannot disagree.
        // AuthServicesProvider binds the single SignupWindow container node both
        // consumers resolve; this pins that the controller does its half.
        $window = self::openWindow();

        $detail = (new HealthController(null, null, self::gateAllow(), $window))(self::adminRequest());

        $field = $detail['signup_window'] ?? null;
        self::assertIsArray($field);
        self::assertSame($window->describe(), $field);
    }
}
