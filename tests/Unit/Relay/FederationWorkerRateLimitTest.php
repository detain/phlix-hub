<?php

/**
 * Phlix hub test: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Common\RateLimit\RateLimitState;
use Phlix\Hub\Federation\FederationConnectionManager;
use Phlix\Hub\Federation\FederationFrameHandler;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Http\Controllers\FederationRelayController;
use Phlix\Hub\Relay\FederationWorker;
use Phlix\Hub\Relay\WebSocketCloseFrame;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\Relay\RecordingMountLimiter;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Workerman\Connection\TcpConnection;
use Workerman\MySQL\Connection;
use Workerman\Protocols\Http\Request as WorkermanRequest;

/**
 * M-HUB-14 (review hub__exploiter M3): the :8805 federation worker must
 * rate-limit inbound connects (master role, BEFORE the federation_peers DB
 * read) and per-peer inbound frames (BEFORE controller dispatch), refusing
 * over-budget traffic with a real WS close frame 1013 — the sibling law of
 * :8802 {@see \Phlix\Hub\SyncPlay\RelayWorker} and :8803
 * {@see \Phlix\Hub\Relay\ClientRelayWorker}. Limiter-unavailable must fail
 * OPEN (unlimited), never deny federation.
 */
final class FederationWorkerRateLimitTest extends TestCase
{
    use LoggerFactoryIsolation;
    use WorkermanTimerRuntimeControl;

    /** Hub id used by the canonical upgrade path below. */
    private const HUB_ID = 'hub-alpha-uuid';

    private string $tmpDir = '';

    #[\Override]
    protected function setUp(): void
    {
        FederationWorker::reset();
        // The REAL controller instance(s) built here share their static
        // connection/decoder maps process-wide; ids of freed mocks from a
        // previous test (or another suite's connections) can be REUSED by a
        // fresh mock and alias into stale entries. Wipe both before every
        // test so the unknown-connection refusal pin cannot flake on id
        // recycling (matters when this file runs alongside the full suite).
        (new ReflectionProperty(FederationRelayController::class, 'connHubIds'))->setValue(null, []);
        (new ReflectionProperty(FederationRelayController::class, 'connDecoders'))->setValue(null, []);

        // The production code logs (warnings + the fail-open error lines);
        // point the global factory at a memory stream so neither real files
        // nor an uninitialised-config ValueError is involved (house idiom,
        // RelayWorkerTest/ClientRelayWorkerTest).
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-fed-rl-' . uniqid('', true);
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
        FederationWorker::reset();
        LoggerFactory::reset();
        if (is_file($this->tmpDir . '/logger.php')) {
            unlink($this->tmpDir . '/logger.php');
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------ connect limiter

    /**
     * Over-budget connect: refused with the REAL 1013 close frame and — the
     * ordering law — with ZERO `federation_peers` reads. The whole point of
     * this limiter is that the refused path performs no DB work; a limiter
     * wired after the getPeerById() probe (the r1 defect shape) would still
     * pay the SELECT per hostile socket and would keep this test red.
     */
    public function testOverBudgetConnectCloses1013BeforeAnyDbRead(): void
    {
        $dbReads = 0;
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            function (string $id) use (&$dbReads): array {
                $dbReads++;

                return ['id' => $id];
            }
        );

        // RateLimiter semantics (pinned by the sibling suites): the hit whose
        // count REACHES max is the limited one — max=2 lets one through.
        $connectLimiter = new RateLimiter(60, 2, 10000, static fn (): int => 1_000_000);

        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_CONNECT => $connectLimiter,
            RateLimitProfiles::FEDERATION_FRAME => new RateLimiter(60, 1000, 10000),
        ]);
        $request = $this->upgradeRequest();

        $first = $this->connection('198.51.100.7');
        $worker->onWebSocketConnect($first, $request);
        self::assertSame(1, $dbReads, 'under-budget connect must still validate via the DB');

        $second = $this->connection('198.51.100.7');
        $worker->onWebSocketConnect($second, $request);
        self::assertSame(1, $dbReads, 'over-budget connect must NOT reach the federation_peers read');
        $this->assertRejectedWithCloseFrame($second, FederationWorker::CLOSE_TRY_AGAIN_LATER);
        self::assertSame(
            "\x88\x02\x03\xf5",
            WebSocketCloseFrame::bytes(FederationWorker::CLOSE_TRY_AGAIN_LATER),
            'the refused peer must observe RFC 6455 code 1013 (0x03F5) on the wire',
        );
        /** @var array<int, string> $map */
        $map = (new ReflectionProperty(FederationWorker::class, 'connHubIds'))->getValue();
        self::assertSame(
            [self::HUB_ID],
            array_values($map),
            'the refused connect must not enter the connection map (only the first one did)',
        );
    }

    /**
     * The connect bucket keys on the PROXY-RESOLVED client IP, never the raw
     * TCP peer: on the managed install every leaf arrives via the :8805
     * HAProxy leg, so a raw-peer key would collapse all leaves into one
     * bucket (self-DoS lever). Same fixture law as the client-mount suite's
     * trusted-proxy test.
     */
    public function testConnectLimiterKeysOnTrustedClientIpNotRawPeer(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn(['id' => self::HUB_ID]);

        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_CONNECT => $recorder,
        ]);
        $request = $this->upgradeRequest('/relay/federation/' . self::HUB_ID, [
            'X-Forwarded-For' => '203.0.113.50',
        ]);

        $connection = $this->connection('127.0.0.1');
        $worker->onWebSocketConnect($connection, $request);

        self::assertSame(['federation_connect:203.0.113.50'], $recorder->hits);
        self::assertNotContains('federation_connect:127.0.0.1', $recorder->hits);
    }

    /**
     * The other half of the walk law: XFF is honoured ONLY from a trusted
     * front. A raw peer outside the loopback default set (the managed
     * deployment's trusted list) is untrusted, so its self-supplied header
     * must be IGNORED and the bucket keyed on the actual peer — otherwise any
     * direct attacker could farm fresh client IPs inside the header to mint
     * unlimited buckets (the spoof-collapse this whole keying exists to
     * deny). Mirrors ClientRelayWorkerTest's forged-XFF negative arm.
     */
    public function testConnectLimiterIgnoresXffFromUntrustedPeer(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn(['id' => self::HUB_ID]);

        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_CONNECT => $recorder,
        ]);
        $request = $this->upgradeRequest('/relay/federation/' . self::HUB_ID, [
            'X-Forwarded-For' => '203.0.113.50',
            'X-Real-IP'       => '203.0.113.51',
        ]);

        $connection = $this->connection('198.51.100.7');
        $worker->onWebSocketConnect($connection, $request);

        self::assertSame(
            ['federation_connect:198.51.100.7'],
            $recorder->hits,
            'untrusted peer: key on the raw TCP peer, never on its forged headers',
        );
    }

    /**
     * Fail-open law (identical to :8802/:8803): when the container cannot
     * provide the limiter, federation stays reachable — the connect proceeds
     * to normal validation, and exactly ONE named error line records the
     * degraded posture (never silence, never a throw out of the hot path).
     */
    public function testConnectLimiterUnavailableFailsOpenWithOneErrorLine(): void
    {
        $dbReads = 0;
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            function (string $id) use (&$dbReads): array {
                $dbReads++;

                return ['id' => $id];
            }
        );

        // Container with the FEDERATION_CONNECT entry FORCED to throw, exactly
        // the production misconfiguration shape.
        $worker = $this->worker(
            [FederationHubRepository::class => $hubRepo],
            [RateLimitProfiles::FEDERATION_CONNECT],
        );

        $logger = $this->injectRelayLogger();
        $logger->expects(self::once())
            ->method('error')
            ->with(
                self::stringContains('failing open (unlimited)'),
                self::anything(),
            );

        $connection = $this->connection('198.51.100.7');
        $worker->onWebSocketConnect($connection, $this->upgradeRequest());

        self::assertSame(1, $dbReads, 'fail-open must let the connect reach validation');
        self::assertNull($connection->onWebSocketConnected ?? null);
    }

    /**
     * Fail-open law, R2 as relocated by S-tunnel-042 (hub-tunnel-032): the
     * arm whose containment USED to live in the gate — a supplied limiter
     * whose backend throws mid-probe — is now contained INSIDE the limiter
     * itself by the RateLimiterInterface MUST-NOT-THROW contract: hit()
     * returns the fail-open unlimited state, so the bare gate falls through
     * to normal DB validation and arms nothing. The connect proceeds
     * unlimited, degraded but alive — and the RELAY channel sees no error
     * line here anymore, because the worker no longer catches anything at
     * this site (the limiter names its own degradation on its own channel;
     * pinned by the RateLimiter contract unit test).
     */
    public function testConnectLimiterThrowingOnHitFailsOpenToValidation(): void
    {
        $dbReads = 0;
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            function (string $id) use (&$dbReads): array {
                $dbReads++;

                return ['id' => $id];
            }
        );

        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_CONNECT => $this->throwingBackendLimiter(),
        ]);

        $logger = $this->injectRelayLogger();
        $logger->expects(self::never())->method('error');

        $connection = $this->connection('198.51.100.7');
        $worker->onWebSocketConnect($connection, $this->upgradeRequest());

        self::assertSame(1, $dbReads, 'a throwing backend must not starve the connect of DB validation');
        self::assertNull($connection->onWebSocketConnected ?? null, 'no rejection may be armed on the fail-open path');
    }

    /**
     * The frame leg's twin (R2, third :8805 survivor-sweep site), under the
     * same relocation: the limiter backend throws, hit() degrades to the
     * unlimited state internally, the bare gate dispatches as if no limiter
     * were configured — the controller's own 'Missing frame type' refusal
     * is the reached marker (a 1013 frame would prove the limiter swallowed
     * the leg) — and the worker logs nothing on RELAY for this arm.
     */
    public function testFrameLimiterThrowingOnHitFailsOpenToDispatch(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $this->throwingBackendLimiter(),
        ]);

        $logger = $this->injectRelayLogger();
        $logger->expects(self::never())->method('error');

        $connection = $this->connection('198.51.100.9');
        $worker->onWebSocketConnect($connection, $this->upgradeRequest());
        $connection->context = $this->established();
        $worker->onMessage($connection, '[1,2]');

        self::assertSame(
            ['Missing frame type'],
            $this->closePayloads($connection),
            'a throwing frame backend must not starve dispatch — controller refusal is the reached marker',
        );
    }

    // ------------------------------------------------------- frame limiter

    /**
     * Per-peer frame budget at the master-side choke point, with the
     * N/(N+1) transition and the dispatch-order law: under budget frames
     * REACH the controller (invalid JSON → the controller's own
     * 'Invalid JSON payload' close), the first over-budget frame gets 1013
     * and dispatch never runs. S-tunnel-07 (phlix-hub-tunnel-041) keying:
     * pre-verification frames charge the socket's trusted client IP, not per
     * socket and NOT the claimed hub id — three sockets from one client IP
     * share one bucket (a reconnecting attacker cannot reset the window by
     * swapping connections), and the claimed-id identity bucket only opens
     * for the socket that carries the H-4 verified stamp (pinned below).
     */
    public function testFrameBudgetRefusesOverBudgetPeerBeforeDispatch(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $frameLimiter = new RateLimiter(60, 3, 10000, static fn (): int => 2_000_000);
        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $frameLimiter,
        ]);

        $invalidText = '[1,2]';
        // (Text classification per M-HUB-20: JSON objects AND arrays decode
        // assoc-first and classify as text; `[1,2]` is a flat-array payload
        // chosen because it reaches the handler's shape guard ('Missing
        // frame type') as the observable "dispatch reached the controller"
        // marker. Handshake objects classify as text too since the
        // classifier port; an array is simply the cheapest text refusal.)

        // First two frames are under budget (3rd hit is the limited one):
        // they reach the controller, which closes with its parse error —
        // proof the dispatch happened (1013 would prove the opposite).
        $first = $this->connection('198.51.100.9');
        $worker->onWebSocketConnect($first, $this->upgradeRequest());
        $first->context = $this->established();
        $worker->onMessage($first, $invalidText);
        self::assertSame(['Missing frame type'], $this->closePayloads($first));

        $second = $this->connection('198.51.100.9');
        $worker->onWebSocketConnect($second, $this->upgradeRequest());
        $second->context = $this->established();
        $worker->onMessage($second, $invalidText);
        self::assertSame(['Missing frame type'], $this->closePayloads($second));

        // Third frame from the SAME client IP — different socket, same
        // pre-verification bucket (the per-IP, not per-socket, law) — trips
        // the budget: one warning + real close 1013, controller dispatch
        // never ran (a reached-controller close payload would read 'Invalid
        // JSON payload', never the raw frame). The warning still names the
        // CLAIMED hub id — the observable identity of the session attacked.
        $logger = $this->injectRelayLogger();
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                self::stringContains('frame budget exceeded'),
                self::callback(
                    static fn (array $ctx): bool => ($ctx['hub_id'] ?? null) === self::HUB_ID
                        && is_int($ctx['reset_at'] ?? null)
                ),
            );

        $third = $this->connection('198.51.100.9');
        $worker->onWebSocketConnect($third, $this->upgradeRequest());
        $third->context = $this->established();
        $worker->onMessage($third, $invalidText);

        self::assertSame(
            ["\x88\x02\x03\xf5"],
            array_map(static fn (array $call): mixed => $call[0], $this->closeCalls($third)),
            'over-budget frames must die at the 1013 envelope (0x03F5), never at the controller',
        );
    }

    /**
     * Budgets are PER PEER: exhausting client B's bucket must not throttle
     * client A's traffic. Pre-verification the peer identity the master can
     * trust is the resolved client IP (S-tunnel-07), so one recorder proves
     * distinct IP keys end-to-end.
     */
    public function testFrameBudgetIsPerPeerNotGlobal(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $a = $this->connection('198.51.100.10');
        $worker->onWebSocketConnect($a, $this->upgradeRequest('/relay/federation/hub-a'));
        $a->context = $this->established();
        $worker->onMessage($a, '[1,2]');

        $b = $this->connection('198.51.100.11');
        $worker->onWebSocketConnect($b, $this->upgradeRequest('/relay/federation/hub-b'));
        $b->context = $this->established();
        $worker->onMessage($b, '[1,2]');

        self::assertSame(
            ['federation_frame_ip:198.51.100.10', 'federation_frame_ip:198.51.100.11'],
            $recorder->hits,
            'pre-verification frame keys must be the resolved client IPs, one bucket each',
        );
    }

    /**
     * S-tunnel-07 (phlix-hub-tunnel-041), the core victim-protection law:
     * pre-verification frames from a socket CLAIMING a hub id must charge the
     * socket's own resolved-IP bucket, never the claimed id's identity
     * bucket. A flood against a victim's id therefore burns the FLOODER's
     * headroom; the victim leaf's 120/60s budget stays whole.
     */
    public function testPreVerificationFramesChargeAttackerIpNeverClaimedIdentity(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $recorder = new RecordingMountLimiter();
        // Default controller(): its FederationConnectionManager is private to
        // the controller stack and NOT a container entry — the worker cannot
        // see any verified stamp, which is exactly the pre-verification view.
        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $attacker = $this->connection('198.51.100.20');
        $worker->onWebSocketConnect($attacker, $this->upgradeRequest());
        $attacker->context = $this->established();
        $worker->onMessage($attacker, '[1,2]');

        self::assertSame(
            ['federation_frame_ip:198.51.100.20'],
            $recorder->hits,
            'the socket pays its own IP bucket; the claimed id is untouched',
        );
        self::assertNotContains(
            'federation_frame:' . self::HUB_ID,
            $recorder->hits,
            'pre-verification frames must NEVER charge the claimed identity bucket',
        );
    }

    /**
     * S-tunnel-07, identity half of the law: once the registering socket
     * itself carries the H-4 verified stamp, frames charge the claimed-id
     * identity bucket (the real per-peer budget) instead of the IP bucket.
     */
    public function testVerifiedSocketChargesIdentityBucketNotIpBucket(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $connMgr = new FederationConnectionManager();
        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationRelayController::class => $this->controller($connMgr),
            // The SAME registry instance the controller registers into —
            // mirrors the PHP-DI singleton shared across the worker stack.
            FederationConnectionManager::class => $connMgr,
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $leaf = $this->connection('198.51.100.21');
        $worker->onWebSocketConnect($leaf, $this->upgradeRequest());
        // Ceremony shortcut: the H-4 stamp the real hello-auth path lays via
        // markVerified once the proof verifies, on the registered socket.
        self::assertTrue($connMgr->markVerified(self::HUB_ID, $leaf));

        $leaf->context = $this->established();
        $worker->onMessage($leaf, '[1,2]');

        self::assertSame(
            ['federation_frame:' . self::HUB_ID],
            $recorder->hits,
            'the verified socket pays the identity bucket, not the IP bucket',
        );
    }

    /**
     * S-tunnel-07 fix round (r1 M1): the registry half of the identity law. A
     * socket REGISTERED via the controller but not yet H-4-stamped (the exact
     * pre-verification flood window phlix-hub-tunnel-041 targets) must pay
     * its IP bucket: dropping the isVerified arm of frameBucketKey() must
     * redden this pin, which the pre-041 shape could never observe.
     */
    public function testRegisteredButUnverifiedSocketChargesIpBucketNotIdentity(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')
            ->willReturnCallback(fn (string $id): array => ['id' => $id]);

        $connMgr = new FederationConnectionManager();
        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationRelayController::class => $this->controller($connMgr),
            FederationConnectionManager::class => $connMgr,
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $leaf = $this->connection('198.51.100.25');
        $worker->onWebSocketConnect($leaf, $this->upgradeRequest());
        // No markVerified: the ceremony has not completed — the socket is
        // registered (getConnection(HUB_ID) === $leaf) yet unverified.
        $leaf->context = $this->established();

        $worker->onMessage($leaf, '[1,2]');

        self::assertSame(
            ['federation_frame_ip:198.51.100.25'],
            $recorder->hits,
            'the registered-but-unverified socket pays its IP bucket, never the identity bucket',
        );
        self::assertNotContains(
            'federation_frame:' . self::HUB_ID,
            $recorder->hits,
            'no identity charge before the H-4 stamp',
        );
    }

    /**
     * S-tunnel-07, superseded-socket law: a second socket claiming a
     * VERIFIED hub id is refused registration by the controller
     * ('verified_incumbent_present') but still lands in the worker maps
     * before dispatch; its frames can only ever charge its OWN IP bucket —
     * the incumbent's identity bucket is out of a stranger's reach.
     */
    public function testSupersededSocketFallsBackToItsIpBucket(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $connMgr = new FederationConnectionManager();
        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationRelayController::class => $this->controller($connMgr),
            FederationConnectionManager::class => $connMgr,
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $incumbent = $this->connection('198.51.100.22');
        $worker->onWebSocketConnect($incumbent, $this->upgradeRequest());
        self::assertTrue($connMgr->markVerified(self::HUB_ID, $incumbent));
        $incumbent->context = $this->established();
        $worker->onMessage($incumbent, '[1,2]');

        $stranger = $this->connection('198.51.100.23');
        $worker->onWebSocketConnect($stranger, $this->upgradeRequest());
        self::assertSame(
            ['verified_incumbent_present'],
            $this->closePayloads($stranger),
            'the controller must still refuse the stranger registration',
        );
        $stranger->context = $this->established();
        $worker->onMessage($stranger, '[1,2]');

        self::assertSame(
            ['federation_frame:' . self::HUB_ID, 'federation_frame_ip:198.51.100.23'],
            $recorder->hits,
            'incumbent identity bucket then stranger IP bucket — never a second identity charge',
        );
    }

    /**
     * S-tunnel-07 fail-open edge: a known-hub socket that can be attributed
     * NEITHER way (no registry visible AND no stored client IP) dispatches
     * UNCHARGED — the frame reaches the controller, no hit is recorded.
     */
    public function testUnattributableSocketDispatchesUncharged(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $orphan = $this->connection('198.51.100.24');
        $worker->onWebSocketConnect($orphan, $this->upgradeRequest());

        // Simulate the unattributable state: the per-socket IP map loses the
        // entry (e.g. a worker restart replaying only hub ids) while the
        // registry was never wired into this worker's container.
        $ips = new ReflectionProperty(FederationWorker::class, 'connClientIps');
        $ips->setValue(null, []);

        $orphan->context = $this->established();
        $worker->onMessage($orphan, '[1,2]');

        self::assertSame([], $recorder->hits, 'unattributable frames must not charge any bucket');
        self::assertSame(
            ['Missing frame type'],
            $this->closePayloads($orphan),
            'the frame must still dispatch (fail-open to the controller)',
        );
    }

    /**
     * S-tunnel-07 same-value law: the ONE resolve performed at connect time
     * feeds both the connect bucket and the pre-verification frame bucket —
     * an X-Forwarded-For from a TRUSTED (loopback) peer must surface in both
     * keys identically, so an attacker cannot dodge one gate by rotating the
     * header the other gate saw.
     */
    public function testConnectAndFrameBucketsShareTheResolvedIp(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            RateLimitProfiles::FEDERATION_CONNECT => $recorder,
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $proxied = $this->connection('127.0.0.1');
        $worker->onWebSocketConnect(
            $proxied,
            $this->upgradeRequest(null, ['x-forwarded-for' => '203.0.113.77']),
        );
        $proxied->context = $this->established();
        $worker->onMessage($proxied, '[1,2]');

        self::assertSame(
            ['federation_connect:203.0.113.77', 'federation_frame_ip:203.0.113.77'],
            $recorder->hits,
            'both gates must charge the same proxy-resolved client IP',
        );
    }

    /**
     * Frames on connections ABSENT from the worker map keep the unchanged
     * pass-through law (the controller owns that refusal and closes with
     * 'unknown_connection'): the limiter must neither hit a bucket nor
     * invent a 1013 there — no new behaviour on a path with no identity.
     */
    public function testFramesOnUnknownConnectionsPassThroughLimiterUnchanged(): void
    {
        $recorder = new RecordingMountLimiter();
        $worker = $this->worker([
            RateLimitProfiles::FEDERATION_FRAME => $recorder,
        ]);

        $connection = $this->connection('198.51.100.12');
        $connection->context = $this->established();
        $worker->onMessage($connection, '{"foo":"bar"}');

        self::assertSame([], $recorder->hits, 'no hub identity — no bucket to hit');
        self::assertSame(
            ['unknown_connection'],
            $this->closePayloads($connection),
            'the controller must still own the unknown-connection refusal',
        );
    }

    /**
     * Frame-limiter fail-open: container entry throws → onMessage dispatches
     * exactly as before the lane (controller reached, never a 1013), with
     * ONE named error line.
     */
    public function testFrameLimiterUnavailableFailsOpenToDispatch(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturnCallback(
            fn (string $id): array => ['id' => $id]
        );

        $worker = $this->worker(
            [FederationHubRepository::class => $hubRepo],
            [RateLimitProfiles::FEDERATION_FRAME],
        );

        $logger = $this->injectRelayLogger();
        $logger->expects(self::once())
            ->method('error')
            ->with(self::stringContains('frame rate limiter unavailable'), self::anything());

        $connection = $this->connection('198.51.100.13');
        $worker->onWebSocketConnect($connection, $this->upgradeRequest());
        $connection->context = $this->established();
        $worker->onMessage($connection, '[1,2]');

        self::assertSame(
            ['Missing frame type'],
            $this->closePayloads($connection),
            'fail-open must fall through to normal controller dispatch',
        );
    }

    // ------------------------------------------------------ shared-instance

    /**
     * The leaf leg must ride the SAME limiter instance as the master-side
     * listener (one :8805 process owns both roles; keys are remote hub ids
     * so the roles never share a bucket). Wiring law: FederationWorker's
     * onWorkerStart resolves the frame limiter and installs it into the peer
     * manager BEFORE bootstrapFromWorker(), so the very first dialled link is
     * guarded; the install must survive even when the broker join fails (the
     * existing guard's log-and-continue law is not weakened).
     */
    public function testWorkerStartInstallsFrameLimiterIntoPeerManagerFirst(): void
    {
        $frameLimiter = new RateLimiter(60, 120);
        $order = [];

        $peerManager = $this->createMock(FederationPeerManager::class);
        $peerManager->expects(self::once())
            ->method('setReceiveFrameLimiter')
            ->with($frameLimiter)
            ->willReturnCallback(
                function () use (&$order): void {
                    $order[] = 'install';
                }
            );
        $peerManager->expects(self::once())
            ->method('bootstrapFromWorker')
            ->willReturnCallback(
                function () use (&$order): void {
                    $order[] = 'bootstrap';
                }
            );

        $worker = $this->worker([
            FederationPeerManager::class => $peerManager,
            RateLimitProfiles::FEDERATION_FRAME => $frameLimiter,
        ]);

        // Pin the Workerman runtime branch before the join, exactly as the
        // sibling boot suites (FederationWorkerBootBootstrapTest,
        // PendingCommandChannelRoundTripTest) do: Channel\Client::connect()
        // latches on class_exists('Workerman\Worker', false), and
        // FederationWorker does NOT extend Worker — so without this the join
        // silently takes the non-Workerman blocking stream_socket_client arm
        // whenever no earlier test in the (randomised) bucket loaded
        // Workerman\Worker, and its "Connection refused" on the absent broker
        // is a PHP warning the failOnWarning gate then reds. With the registry
        // seeded, connect() takes the async arm and the join block still fails
        // downstream — the dispatcher stays unresolvable in this container —
        // which is the failure the assertion below is about.
        $this->forceWorkermanRuntime();

        // The join still fails (no FederationPushDispatcher in this container),
        // inside its guard; the peer-manager block precedes it and must have
        // completed both calls regardless.
        $worker->onWorkerStart();

        self::assertSame(['install', 'bootstrap'], $order);
    }

    // ------------------------------------------------- byte accounting (009)

    /**
     * S-tunnel-009 r1 (verdict minor 1): the ingress-key pin.
     *
     * FederationWorker::onMessage charges inbound bytes against the LOCAL
     * federation_peers.id cached at WS-connect, NOT the route hub id. The
     * route segment carries the LEAF's own hub uuid and getPeerById() matches
     * `id = :id OR leaf_hub_id = :id`, so for every peer bound by leaf_hub_id
     * (the normal case, not just the "late-bound" rows the landing's comment
     * named) the parent's key resolved nothing in federation_sessions.peer_id
     * and master inbound volume was silently dropped. This drives the REAL
     * onMessage on a socket whose row resolves via the leaf-hub leg and
     * asserts the accumulator key is the row PK. Reverting the key to the
     * route id (or dropping the $connPeerIds stamp) reddens this by name.
     */
    public function testInboundBytesAreChargedAgainstTheLocalPeerRowIdNotTheRouteHubId(): void
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        // The bound-peer shape: the route id is the leaf's own hub uuid; the
        // master's LOCAL row carries a different PK.
        $hubRepo->method('getPeerById')->willReturn([
            'id' => 'local-peer-row-9',
            'leaf_hub_id' => self::HUB_ID,
            'name' => 'Bound leaf',
            'status' => 'connected',
        ]);

        $sessions = $this->createMock(FederationSessionManager::class);
        /** @var list<array{0: string, 1: int}> $charges */
        $charges = [];
        $sessions->method('recordBytesInByPeerId')->willReturnCallback(
            static function (string $peerId, int $bytes) use (&$charges): void {
                $charges[] = [$peerId, $bytes];
            }
        );

        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            FederationSessionManager::class => $sessions,
        ]);

        $leaf = $this->connection('198.51.100.40');
        $worker->onWebSocketConnect($leaf, $this->upgradeRequest());
        $leaf->context = $this->established();

        $payload = '{"type":"hub_heartbeat"}';
        $worker->onMessage($leaf, $payload);

        self::assertSame(
            [['local-peer-row-9', strlen($payload)]],
            $charges,
            'inbound bytes key on the LOCAL peer-row PK the connect resolved — the route '
            . 'hub id matches no federation_sessions.peer_id for a bound peer',
        );
    }

    /**
     * S-tunnel-009 r1 (verdict MAJOR): the reaped-then-closed sequence.
     *
     * The reachable window the verdict names: beats stop while frames still
     * flow → the maintenance worker's 60 s reap flips the row alive=0 (a
     * DIFFERENT process whose flush-all sweeps an accumulator that never saw
     * these bytes) → the socket closes → handleConnectionClosed gates on
     * getActiveSession (`WHERE … alive = 1`), finds nothing, and closeSession
     * — the only flush in the controller's close chain — never runs. Pre-cure
     * the staged tail then rode until the peer's next registerSession, whose
     * flush lands BEFORE the new row is minted and zero-matches: silent
     * billing loss versus the parent's per-frame persistence.
     *
     * Drives the REAL worker sequence (connect → frames staged → row reaped →
     * onClose) against a REAL FederationSessionManager on a Connection double
     * that models the alive guard faithfully: the alive=1-guarded UPDATEs
     * match nothing once the row is dead; only the close-net statement can
     * still land the tail. Deleting the flushTailOnClose call from
     * FederationWorker::onClose reddens this test BY NAME with both byte
     * columns still 0.
     */
    public function testCloseAfterTheReaperFlippedTheRowDeadStillPersistsTheStagedTail(): void
    {
        $peerRowId = 'local-peer-row-9';
        $sessionId = 'sess-reaped-1';

        /**
         * The DB row as the maintenance worker's flip leaves it: alive=0.
         *
         * @var array{bytes_sent: int, bytes_received: int, alive: int} $row
         */
        $row = ['bytes_sent' => 0, 'bytes_received' => 0, 'alive' => 1];

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params) use (&$row, $sessionId): mixed {
                if (str_contains($sql, 'SELECT id, peer_id, established_at')) {
                    // getActiveSession: alive = 1 only — a reaped row reads as "no session".
                    return $row['alive'] === 1 ? [['id' => $sessionId]] : [];
                }
                if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                    $aliveGuarded = str_contains($sql, 'AND alive = 1');
                    if (!$aliveGuarded || $row['alive'] === 1) {
                        $row['bytes_sent'] += (int) $params['sent'];
                        $row['bytes_received'] += (int) $params['received'];
                    }

                    return 1;
                }
                if (str_contains($sql, 'SET alive = 0 WHERE id = :id')) {
                    return 0; // the close CAS loses: the reaper won the flip
                }

                return [];
            },
        );
        $db->method('beginTrans')->willReturnSelf();
        $db->method('commitTrans')->willReturnSelf();

        $sessions = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));

        // The ceremony completed IN THIS PROCESS: registerSession minted the
        // row (and arms the close net's attribution gate — the net may write
        // past the alive guard only into a row this container registered).
        $sessions->registerSession($peerRowId);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getPeerById')->willReturn([
            'id' => $peerRowId,
            'leaf_hub_id' => self::HUB_ID,
            'name' => 'Bound leaf',
            'status' => 'connected',
        ]);

        // The REAL controller stack over the SAME manager instance — the
        // production shape (PHP-DI memoises the factory, so worker and frame
        // handler share one accumulator).
        $keyDir = $this->tmpDir . '/keys';
        if (!is_dir($keyDir)) {
            mkdir($keyDir, 0700, true);
        }
        $connMgr = new FederationConnectionManager();
        $handler = new FederationFrameHandler(
            $hubRepo,
            $sessions,
            $this->createMock(FederationLibraryShareRepository::class),
            $connMgr,
            $this->createMock(AuditLogger::class),
            new Ed25519KeyManager($keyDir . '/master-ed25519.pem'),
        );
        $controller = new FederationRelayController($handler, $connMgr);

        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            FederationSessionManager::class => $sessions,
            FederationRelayController::class => $controller,
        ]);

        $leaf = $this->connection('198.51.100.41');
        $worker->onWebSocketConnect($leaf, $this->upgradeRequest());
        $leaf->context = $this->established();

        // Frames flow with the beats stopped: inbound bytes stage through the
        // real worker funnel; outbound egress stages through the same shared
        // accumulator the ACK/share-push charges feed.
        // The byte charge fires at the top of onMessage, BEFORE policy gates
        // and dispatch; '[1,2]' is the inert payload the sibling pins use —
        // the controller refuses it with 'Missing frame type' and no DB work.
        $inbound = '[1,2]';
        $worker->onMessage($leaf, $inbound);
        $sessions->recordBytesOutByPeerId($peerRowId, 321);

        // The maintenance worker's 60 s reap flips the row dead — in ITS
        // process, against ITS (empty) accumulator. The bytes above stay
        // stranded here.
        $row['alive'] = 0;
        self::assertNull(
            $sessions->getActiveSession($peerRowId),
            'precondition: the reaped row is invisible to the alive-gated close chain',
        );

        // The socket now closes. Pre-cure: nothing flushes. Cured: the
        // worker's onClose fires the close net and the tail lands.
        $worker->onClose($leaf);

        self::assertSame(
            strlen($inbound),
            $row['bytes_received'],
            'the staged inbound tail must PERSIST on the reaped row, not drop',
        );
        self::assertSame(
            321,
            $row['bytes_sent'],
            'the staged egress tail persists with it',
        );
        self::assertSame(0, $row['alive'], 'the net must not resurrect liveness while billing');
    }

    /**
     * S-tunnel-009 r1 — the close net's ORDERING law.
     *
     * The flush fires before the controller dispatch, so the tail survives
     * every way the teardown itself can fail: here the close chain's own DB
     * read throws (the S312 barrier contains it), and the flush above it has
     * ALREADY landed the tail. Pre-cure there was no flush at all; moving the
     * call below the controller dispatch reddens this by name.
     */
    public function testCloseNetLandsTheTailEvenWhenTheTeardownChainThrows(): void
    {
        $peerRowId = 'local-peer-row-9';

        /** @var array{bytes_sent: int, bytes_received: int, alive: int} $row */
        $row = ['bytes_sent' => 0, 'bytes_received' => 0, 'alive' => 1];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params) use (&$row): mixed {
                if (str_contains($sql, 'bytes_sent = bytes_sent + :sent')) {
                    $aliveGuarded = str_contains($sql, 'AND alive = 1');
                    if (!$aliveGuarded || $row['alive'] === 1) {
                        $row['bytes_sent'] += (int) $params['sent'];
                        $row['bytes_received'] += (int) $params['received'];
                    }

                    return 1;
                }

                return [];
            },
        );
        $db->method('beginTrans')->willReturnSelf();
        $db->method('commitTrans')->willReturnSelf();

        $sessions = new FederationSessionManager($db, $this->createMock(StructuredLogger::class));
        $sessions->registerSession($peerRowId);
        $row['alive'] = 0; // the maintenance worker's flip

        $hubRepo = $this->createMock(FederationHubRepository::class);
        /** @var array{closing: bool, reads: int} $state */
        $state = ['closing' => false, 'reads' => 0];
        // Connect and message legs resolve the row normally (the worker's
        // probe, then the controller's registration stamp); once the socket
        // is closing, the close chain's re-read THROWS — the dead-pool shape
        // handleConnectionClosed meets in production.
        $hubRepo->method('getPeerById')->willReturnCallback(
            function (string $id) use (&$state, $peerRowId): array {
                if ($state['closing']) {
                    $state['reads']++;

                    throw new RuntimeException('pool died mid-teardown');
                }

                return [
                    'id' => $peerRowId,
                    'leaf_hub_id' => self::HUB_ID,
                    'name' => 'Bound leaf',
                    'status' => 'connected',
                ];
            }
        );

        $keyDir = $this->tmpDir . '/keys';
        if (!is_dir($keyDir)) {
            mkdir($keyDir, 0700, true);
        }
        $connMgr = new FederationConnectionManager();
        $handler = new FederationFrameHandler(
            $hubRepo,
            $sessions,
            $this->createMock(FederationLibraryShareRepository::class),
            $connMgr,
            $this->createMock(AuditLogger::class),
            new Ed25519KeyManager($keyDir . '/master-ed25519.pem'),
        );
        $controller = new FederationRelayController($handler, $connMgr);

        $worker = $this->worker([
            FederationHubRepository::class => $hubRepo,
            FederationSessionManager::class => $sessions,
            FederationRelayController::class => $controller,
        ]);

        $leaf = $this->connection('198.51.100.42');
        $worker->onWebSocketConnect($leaf, $this->upgradeRequest());
        $leaf->context = $this->established();

        $payload = '[1,2]';
        $worker->onMessage($leaf, $payload);

        // The teardown chain throws INSIDE the worker's S312 barrier — onClose
        // must neither escape nor lose the staged tail.
        $state['closing'] = true;
        $worker->onClose($leaf);

        self::assertGreaterThan(
            0,
            $state['reads'],
            'the close chain must have reached its throwing DB read or this pin is vacuous',
        );
        self::assertSame(
            strlen($payload),
            $row['bytes_received'],
            'a throwing teardown chain must not strand the staged tail — the net runs before the dispatch',
        );
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A CONTRACTUAL limiter whose BACKEND explodes mid-probe — the
     * external-cache / dead-pool shape. S-tunnel-042 (hub-tunnel-032)
     * relocated the containment from the worker gates into the limiter:
     * hit() catches its own backend throw and returns the fail-open
     * unlimited state (the RateLimiterInterface MUST-NOT-THROW contract),
     * exactly what DbRateLimiter does against a dead pool. The worker
     * gates are bare now, so a fixture that let the throw escape would
     * violate the contract, not exercise it.
     */
    private function throwingBackendLimiter(): RateLimiterInterface
    {
        return new class implements RateLimiterInterface {
            #[\Override]
            public function hit(string $key): RateLimitState
            {
                try {
                    throw new RuntimeException('limiter backend exploded mid-probe');
                } catch (RuntimeException) {
                    return new RateLimitState(
                        count: 0,
                        remaining: PHP_INT_MAX,
                        resetAt: 0,
                        limited: false,
                        limit: PHP_INT_MAX,
                    );
                }
            }

            #[\Override]
            public function reset(string $key): void
            {
            }

            #[\Override]
            public function peek(string $key): RateLimitState
            {
                throw new RuntimeException('unreachable in this fixture');
            }
        };
    }

    /**
     * Fake container: every entry resolves; ids named in $throwOn ALWAYS
     * throw (the production misconfiguration shape the fail-open pins
     * measure) even when a default provides one.
     *
     * @param array<string, object> $entries
     * @param list<string>          $throwOn
     */
    private function worker(array $entries, array $throwOn = []): FederationWorker
    {
        $defaults = [
            FederationRelayController::class => $this->controller(),
            // Every frame/wiring test runs real connects first; give them an
            // inert unlimited connect limiter so the only limiter noise is the
            // one under test. (Fail-open pins override via $throwOn.)
            RateLimitProfiles::FEDERATION_CONNECT => new RateLimiter(60, PHP_INT_MAX, 10000),
        ];

        $container = new class (array_merge($defaults, $entries), $throwOn) implements ContainerInterface {
            /**
             * @param array<string, object> $entries
             * @param list<string>          $throwOn
             */
            public function __construct(
                private readonly array $entries,
                private readonly array $throwOn,
            ) {
            }

            #[\Override]
            public function get(string $id): object
            {
                if (in_array($id, $this->throwOn, true) || !isset($this->entries[$id])) {
                    throw new RuntimeException("unresolved: $id");
                }

                return $this->entries[$id];
            }

            #[\Override]
            public function has(string $id): bool
            {
                return !in_array($id, $this->throwOn, true) && isset($this->entries[$id]);
            }
        };

        return new FederationWorker($container);
    }

    /**
     * A REAL FederationRelayController over a REAL FederationFrameHandler
     * (both final — composition, not mocks) whose collaborators are inert:
     * invalid-JSON text frames are refused by the handler's first guard, so
     * no collaborator is touched and the 'Invalid JSON payload' close is the
     * observable "dispatch reached the controller" marker. The frame-handler
     * stack mirrors FederationFrameHandlerTest's venue exactly.
     */
    private function controller(?FederationConnectionManager $connMgr = null): FederationRelayController
    {
        $connMgr ??= new FederationConnectionManager();
        $keyDir = $this->tmpDir . '/keys';
        if (!is_dir($keyDir)) {
            mkdir($keyDir, 0700, true);
        }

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

    /** Mock TCP connection with a fixed raw peer address + close recorder. */
    private function connection(string $remoteIp): TcpConnection&MockObject
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('getRemoteIp')->willReturn($remoteIp);

        /** @var \ArrayObject<int, array<array-key, mixed>> $recorder */
        $recorder = new \ArrayObject();
        $connection->method('close')->willReturnCallback(
            static function (mixed ...$args) use ($recorder): void {
                $recorder->append($args);
            }
        );
        $this->closeRecorders[spl_object_id($connection)] = $recorder;

        return $connection;
    }

    /** @var array<int, \ArrayObject<int, array<array-key, mixed>>> side table: connection id → close calls */
    private array $closeRecorders = [];

    /** @return list<mixed> close() first arguments, in call order */
    private function closePayloads(TcpConnection $connection): array
    {
        return array_map(
            static fn (array $call): mixed => $call[0],
            $this->closeCalls($connection),
        );
    }

    /** @return list<array<array-key, mixed>> every close(...) argument list, in call order */
    private function closeCalls(TcpConnection $connection): array
    {
        $recorder = $this->closeRecorders[spl_object_id($connection)] ?? null;
        self::assertNotNull($recorder, 'close recorder must exist for a mocked connection');

        /** @var list<array<array-key, mixed>> $calls */
        $calls = $recorder->getArrayCopy();

        return $calls;
    }

    /** Mark a mocked connection as post-upgrade (reject() closes directly). */
    private function established(): stdClass
    {
        $context = new stdClass();
        $context->websocketHandshake = true;

        return $context;
    }

    /**
     * Real Workerman WS-upgrade request for the canonical federation path.
     *
     * @param array<string, string> $headers
     */
    private function upgradeRequest(?string $path = null, array $headers = []): WorkermanRequest
    {
        $allHeaders = array_merge([
            'Host' => 'master.example.com',
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Version' => '13',
            'Sec-WebSocket-Key' => 'dGhlIHNhbXBsZSBub25jZQ==',
        ], $headers);

        $lines = ['GET ' . ($path ?? '/relay/federation/' . self::HUB_ID) . ' HTTP/1.1'];
        foreach ($allHeaders as $name => $value) {
            $lines[] = "$name: $value";
        }

        return new WorkermanRequest(implode("\r\n", $lines) . "\r\n\r\n");
    }

    /**
     * Pre-upgrade rejection assertion (identical law to the sibling suites):
     * the refusal arms onWebSocketConnected so the close frame FOLLOWS the
     * 101 bytes, then delivers close(<frame>, true). Asserted on the shared
     * close recorder — one exact call, cleanup flag set.
     */
    private function assertRejectedWithCloseFrame(TcpConnection&MockObject $connection, int $code): void
    {
        $armed = $connection->onWebSocketConnected ?? null;
        self::assertInstanceOf(
            \Closure::class,
            $armed,
            'pre-upgrade rejection must arm onWebSocketConnected for a real close frame',
        );

        $armed($connection);

        self::assertSame(
            [[WebSocketCloseFrame::bytes($code), true]],
            $this->closeCalls($connection),
            'the peer must observe exactly one real close frame with that code',
        );
    }

    /**
     * Replace the memoised RELAY channel logger with a strict mock, letting a
     * test pin "exactly ONE line, with these context keys".
     */
    private function injectRelayLogger(): StructuredLogger&MockObject
    {
        $logger = $this->createMock(StructuredLogger::class);
        LoggerFactory::reset();

        $property = new ReflectionProperty(LoggerFactory::class, 'loggers');
        $property->setValue(null, [LogChannels::RELAY => $logger]);

        return $logger;
    }
}
