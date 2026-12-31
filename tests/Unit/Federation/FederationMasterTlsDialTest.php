<?php

/**
 * REAL-TLS loopback E2E for the https-master federation dial.
 *
 * What this proves and why it is process-level: the seam under test is
 * FederationPeerManager's ws://-URI + `transport = 'ssl'` + strict-context
 * construction (buildMasterDialPlan → establishConnection). Trusting a fake
 * TLS peer would make the entire point — SNI, peer_name and verify_peer
 * actually biting through the seam — untestable. So the MASTER side runs as a
 * real workerman `websocket://` listener with `$worker->transport = 'ssl'`
 * and a throwaway-CA certificate (tests/Support/Federation/), launched as a
 * child process, exactly like the established Alexa TlsProbeServer pattern.
 * The venue demonstrably supports this (real openssl handshake + WS upgrade +
 * text/binary frames both ways on loopback with verify_peer TRUE).
 *
 * Positive leg: the REAL FederationPeerManager dials `https://127.0.0.1:<port>`
 * (literal IPv4 on purpose — CI runners and Docker map `localhost` to `::1`
 * before `127.0.0.1` in getaddrinfo order, while the child listener binds the
 * IPv4 wildcard, so a `localhost` dial dies at ECONNREFUSED before any TLS
 * byte; the strict plan — cafile = pinned test CA, peer_name = 127.0.0.1
 * verified against the cert's IP SAN — completes
 * TLS + upgrade, the genuine H-4 Ed25519 ceremony runs over the encrypted
 * channel, a master-pushed DATA offer is rebased to the local peer FK (M-5)
 * through the real socket, and the leaf's share push rides back DOWN the TLS
 * channel and is captured verbatim by the child.
 *
 * Negative leg (the proof that verification is not decorative): pointing the
 * same manager at the same TLS listener while trusting only an UNRELATED CA
 * must die at the handshake — before any application byte flows — and the
 * backoff chain must survive it (reconnect re-armed, nothing half-verified).
 *
 * S-tunnel-08 rides the DIAL-SIDE TLS POSTURE law in this same class (the
 * leaf end of the link these tests already speak over): the outboundDial
 * posture truth table, both wording duties, the mandate's fail-closed refusal
 * and the rate-limited advisory at the REAL buildMasterDialPlan seam, the
 * config-truth mirror, and the wiring pins. Those legs are plan-level — no
 * child process, no socket — and lean on the same env hygiene this class
 * already runs.
 *
 * @copyright 2026 Phlix
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Federation\FederationAdminDelegationRepository;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Tests\Support\Federation\FederationTlsMaterial;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;
use Phlix\Hub\Tests\Support\Narrow;

/**
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationMasterTlsDialTest extends TestCase
{
    use WorkermanTimerRuntimeControl;

    private const LEAF_HUB_ID = 'leaf-hub-uuid';
    private const MASTER_HUB_ID = 'master-hub-uuid';
    private const MASTER_PEER_ID = 'peer-tls-master';

    private string $dir = '';

    /** @var array{ca: string, server: string, other_ca: string} Set in setUp. */
    private array $certs;

    private string $leafPubB64 = '';

    private string $masterPubB64 = '';

    private string $masterKeyPem = '';

    private ?string $origCaBundle = null;

    private ?string $origRequireTls = null;

    /**
     * Warnings recorded by the seeded relay logger (S-tunnel-08 posture legs).
     *
     * @var array<int, string>
     */
    private array $recordedWarnings = [];

    /** @var resource|null */
    private $childProcess = null;

    private string $origStdoutFile = '/dev/null';

    /** Mixed on purpose: `Worker::$outputStream` is an untyped static. */
    private mixed $origOutputStream = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/phlix-hub-fed-tls-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        mkdir($this->dir . '/keys', 0700, true);

        $this->certs = FederationTlsMaterial::generate($this->dir);

        // Master identity: the PARENT creates the keypair file; the child
        // loads the very same PEM — one key, two processes, real signatures.
        $this->masterKeyPem = $this->dir . '/keys/master-ed25519.pem';
        $masterPair = (new Ed25519KeyManager($this->masterKeyPem))->getOrCreateKeyPair();
        $this->masterPubB64 = base64_encode((string) $masterPair['public']);

        $leafPair = (new Ed25519KeyManager($this->dir . '/keys/leaf-ed25519.pem'))->getOrCreateKeyPair();
        $this->leafPubB64 = base64_encode((string) $leafPair['public']);

        // LoggerFactory → a file in the test dir: assertion diagnostics when
        // a leg fails include the log tail.
        LoggerFactory::reset();
        file_put_contents(
            $this->dir . '/logger.php',
            "<?php return ['default' => 'e2e', 'handlers' => ['e2e' => "
            . "['type' => 'stream', 'path' => " . var_export($this->dir . '/leaf.log', true)
            . ", 'level' => 'debug']]];",
        );
        LoggerFactory::init($this->dir . '/logger.php');

        $this->origCaBundle = getenv('PHLIX_FEDERATION_CA_BUNDLE') ?: null;
        $this->origRequireTls = getenv('HUB_FEDERATION_REQUIRE_TLS') ?: null;

        // S-tunnel-08: the plaintext-dial advisory window is process-static;
        // reset it (and the recorder) so each test observes its own
        // once-per-window law. The S-tunnel-003 fix wave adds a second dial-side
        // process static — the config-published mandate the unset-env arm of the
        // truth-table pin below falls back to — so it is isolated here too:
        // this file's law is the ENV mirror, and it must never read another
        // suite's published config value.
        FederationPeerManager::resetPlaintextDialAdvisory();
        FederationPeerManager::resetDialMandateFromConfig();
        $this->recordedWarnings = [];

        // Workerman prints handshake/echo noise via Worker::safeEcho onto
        // STDOUT mid-test — route it into the test dir instead.
        $this->origStdoutFile = Worker::$stdoutFile;
        Worker::$stdoutFile = $this->dir . '/leaf-stdout.log';

        // Worker::$outputStream is initialised by Worker::runAll(), which an
        // in-process client loop never calls — and safeEcho's feof() guard
        // TypeErrors on null (it fired exactly here, on the untrusted-CA
        // handshake error). Provide the real stream the daemon would have.
        $stream = fopen($this->dir . '/leaf-stdout.log', 'a');
        if ($stream === false) {
            throw new RuntimeException('cannot open leaf-stdout.log for the client loop');
        }
        $this->origOutputStream = Worker::$outputStream;
        Worker::$outputStream = $stream;
    }

    #[\Override]
    protected function tearDown(): void
    {
        Worker::$stdoutFile = $this->origStdoutFile;

        if (is_resource(Worker::$outputStream)) {
            fclose(Worker::$outputStream);
        }
        // Reflection restore, not a plain assignment: the vendor static is
        // untyped and its PRE-test value is legitimately null (runAll was
        // never called in this process) — a typed assignment could not
        // represent "whatever it was".
        (new ReflectionProperty(Worker::class, 'outputStream'))->setValue(null, $this->origOutputStream);

        $this->stopChild();

        if ($this->origCaBundle === null) {
            putenv('PHLIX_FEDERATION_CA_BUNDLE');
        } else {
            putenv('PHLIX_FEDERATION_CA_BUNDLE=' . $this->origCaBundle);
        }

        if ($this->origRequireTls === null) {
            putenv('HUB_FEDERATION_REQUIRE_TLS');
        } else {
            putenv('HUB_FEDERATION_REQUIRE_TLS=' . $this->origRequireTls);
        }

        LoggerFactory::reset();

        // The trait restores Timer::$event and the Worker registries; the
        // loop object itself and globalEvent are this test's responsibility.
        Worker::$globalEvent = null;

        self::removeDir($this->dir);

        parent::tearDown();
    }

    /**
     * Happy path: real https-shaped URL → real TLS listener → signed ceremony
     * → offer rebased over the wire → leaf push captured on the master side.
     */
    public function testHttpsMasterOverRealTlsCompletesCeremonyAndSwapsDataFrames(): void
    {
        $port = $this->spawnChild();

        $offers = [];
        $auditCalls = [];
        /** @var FederationPeerManager|null $managerRef */
        $managerRef = null;

        $peerRow = $this->masterPeerRow($port);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getHubConfig')->willReturn([
            'id' => self::LEAF_HUB_ID,
            'name' => 'Leaf Hub',
            'role' => 'leaf',
            'is_active' => 1,
            'public_key' => $this->leafPubB64,
        ]);
        $hubRepo->method('getDialablePeers')->willReturn([$peerRow]);
        $hubRepo->method('getPeerById')->willReturnCallback(
            static fn (string $id): ?array => $id === self::MASTER_PEER_ID ? $peerRow : null,
        );
        // The ack's master_hub_id already matches the bound row — a second
        // bind write here would mean the identity leg regressed.
        $hubRepo->expects(self::never())->method('setPeerLeafHubId');

        $sessions = $this->createMock(FederationSessionManager::class);
        $sessions->method('registerSession')->willReturn('sess-e2e');

        $libraryShares = $this->createMock(FederationLibraryShareRepository::class);
        // hub-tunnel-010 leg 3: the sink seam takes the frame's whole batch
        // as a list; flatten so the offer-by-offer assertions below (and the
        // mid-callback leaf push, which must fire once per offer) are
        // unchanged in shape.
        $libraryShares->method('handleIncomingOffers')->willReturnCallback(
            function (array $batch) use (&$offers, &$managerRef): void {
                foreach ($batch as $offer) {
                    $offers[] = $offer;
                    // Answer over the SAME verified channel from inside the
                    // inbound handler — a mid-callback send through TLS.
                    if (!$managerRef instanceof FederationPeerManager) {
                        self::fail('precondition: manager wired before connect');
                    }
                    $managerRef->pushLibraryShare('share-out-1', 'lib-out', 'Out', 'read');
                }
            },
        );

        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logHubConnect')->willReturnCallback(
            static function (...$args) use (&$auditCalls): void {
                $auditCalls[] = $args;
            },
        );

        $manager = new FederationPeerManager(
            $hubRepo,
            $sessions,
            $libraryShares,
            $this->createMock(FederationAdminDelegationRepository::class),
            $audit,
            new Ed25519KeyManager($this->dir . '/keys/leaf-ed25519.pem'),
            static fn (): bool => true,
        );
        // Owner-side venue (review hub__asphp): real-socket ceremony tests run
        // in the worker's seat — claim before dialing.
        $manager->claimLeafLinkOwnership();
        $managerRef = $manager;

        putenv('PHLIX_FEDERATION_CA_BUNDLE=' . $this->certs['ca']);

        $loop = new Select();
        Worker::$globalEvent = $loop;
        Timer::init($loop);

        $manager->connectToMaster();

        $markerPath = $this->dir . '/leaf-data';
        Timer::add(0.05, static function () use ($markerPath, $loop): void {
            if (file_exists($markerPath)) {
                $loop->stop();
            }
        });
        $watchdogFired = false;
        Timer::add(20.0, static function () use (&$watchdogFired, $loop): void {
            $watchdogFired = true;
            $loop->stop();
        }, [], false);
        $loop->run();

        self::assertFalse(
            $watchdogFired,
            'the full https→TLS ceremony never completed through the real socket: ' . $this->diagnostics(),
        );

        // Offer crossed the wire and got rebased to the LOCAL FK (M-5): the
        // wire peer_id (master hub uuid) must be gone.
        self::assertCount(1, $offers, 'exactly one offer crossed: ' . $this->diagnostics());
        self::assertSame('tls-offer-1', $offers[0]['id'] ?? null);
        self::assertSame(self::MASTER_PEER_ID, $offers[0]['peer_id'] ?? null);
        self::assertSame('lib-tls', $offers[0]['library_id'] ?? null);

        // The leaf's own push rode back DOWN the TLS channel; the child saved
        // the payload frame verbatim.
        $written = json_decode((string) file_get_contents($this->dir . '/leaf-data.json'), true);
        $written = Narrow::arr($written);
        $shares = Narrow::arr($written['shares'] ?? null);
        $share = Narrow::arr($shares[0] ?? null);
        self::assertSame('share-out-1', $share['id'] ?? null);
        // M-5 ORIGIN law: outbound offers carry THIS hub's id, not a row id —
        // proven with two independent keypairs and a foreign process.
        self::assertSame(self::LEAF_HUB_ID, $share['peer_id'] ?? null);

        // The ceremony really flipped the leaf's verified/session state.
        self::assertTrue($manager->isConnected());
        self::assertNotNull($manager->getSessionId());
        self::assertTrue((bool) $this->readProp($manager, 'channelVerified'));

        // Audit trail for the success (logHubConnect(leafId, peerName, ackId, true)).
        self::assertNotEmpty($auditCalls);
        self::assertSame(
            [self::LEAF_HUB_ID, 'tls-master', self::MASTER_HUB_ID, true],
            array_slice($auditCalls[0], 0, 4),
        );

        // Child-side markers: the intended path, nothing on the refusal paths.
        self::assertFileExists($this->dir . '/hello-ok');
        self::assertFileExists($this->dir . '/verified');
        self::assertFileExists($this->dir . '/offer-pushed');
        self::assertFileDoesNotExist($this->dir . '/hello-ok-mismatch');
        self::assertFileDoesNotExist($this->dir . '/auth-rejected');
        self::assertFileDoesNotExist($this->dir . '/pre-verified-data');

        $manager->disconnectFromMaster();
    }

    /**
     * The verification-is-real pin: the identical dial against the identical
     * TLS listener, but trusting a DIFFERENT CA, must die inside the TLS
     * handshake — no hello marker on the master side, no session, no audit
     * success — and the reconnect chain must come up behind the wreckage.
     */
    public function testUntrustedCaKillsTheDialAtTheHandshakeAndReArmsTheChain(): void
    {
        $port = $this->spawnChild();

        $peerRow = $this->masterPeerRow($port);

        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getHubConfig')->willReturn([
            'id' => self::LEAF_HUB_ID,
            'name' => 'Leaf Hub',
            'role' => 'leaf',
            'is_active' => 1,
            'public_key' => $this->leafPubB64,
        ]);
        $hubRepo->method('getDialablePeers')->willReturn([$peerRow]);
        $hubRepo->method('getPeerById')->willReturn($peerRow);

        $sessions = $this->createMock(FederationSessionManager::class);
        $libraryShares = $this->createMock(FederationLibraryShareRepository::class);
        // hub-tunnel-010 leg 3: the sink seam is the batched method now.
        // Both legs are pinned never() — a mock does not execute the
        // singular method's delegation body, so a stray singular call would
        // slip past a plural-only pin.
        $libraryShares->expects(self::never())->method('handleIncomingOffers');
        $libraryShares->expects(self::never())->method('handleIncomingOffer');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logHubConnect');

        $manager = new FederationPeerManager(
            $hubRepo,
            $sessions,
            $libraryShares,
            $this->createMock(FederationAdminDelegationRepository::class),
            $audit,
            new Ed25519KeyManager($this->dir . '/keys/leaf-ed25519.pem'),
            static fn (): bool => true,
        );
        // Owner-side venue (review hub__asphp) — see the claim note above.
        $manager->claimLeafLinkOwnership();

        putenv('PHLIX_FEDERATION_CA_BUNDLE=' . $this->certs['other_ca']);

        $loop = new Select();
        Worker::$globalEvent = $loop;
        Timer::init($loop);

        $manager->connectToMaster();

        // onClose → scheduleReconnect nulls the connection and raises the
        // latch — that pair is the observable "the socket died, the chain
        // lives" state.
        $closed = false;
        Timer::add(0.05, function () use (&$closed, $loop, $manager): void {
            if (!$manager->isConnected() && (bool) $this->readProp($manager, 'reconnectScheduled')) {
                $closed = true;
                $loop->stop();
            }
        });
        $watchdogFired = false;
        Timer::add(8.0, static function () use (&$watchdogFired, $loop): void {
            $watchdogFired = true;
            $loop->stop();
        }, [], false);
        $loop->run();

        self::assertFalse(
            $watchdogFired,
            'the untrusted-CA dial never reached the closed-and-rearmed state: ' . $this->diagnostics(),
        );

        self::assertFalse($manager->isConnected());
        self::assertNull($manager->getSessionId());
        self::assertFalse((bool) $this->readProp($manager, 'channelVerified'));
        self::assertTrue((bool) $this->readProp($manager, 'reconnectScheduled'));
        self::assertSame(5, $this->readProp($manager, 'reconnectDelaySeconds'));

        // Nothing above the TLS layer was ever reached on the master side:
        // the child accepted the TCP connection and saw the handshake die.
        self::assertFileDoesNotExist($this->dir . '/hello-ok');
        self::assertFileDoesNotExist($this->dir . '/verified');
        self::assertFileDoesNotExist($this->dir . '/offer-pushed');

        $manager->disconnectFromMaster();
    }

    // ---- S-tunnel-08: DIAL-SIDE TLS POSTURE (leaf end of the link) --------
    //
    // Findings phlix-hub-tunnel-042/-028. These legs are plan-level — they
    // exercise the REAL FederationPeerManager::buildMasterDialPlan seam via
    // reflection (the same idiom FederationMasterDialConstructionTest uses);
    // the posture law is decided before any socket, so no child is needed.

    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function outboundPostureProvider(): array
    {
        return [
            'https, no mandate -> secure' => ['https', false, 'secure'],
            'https, mandate -> secure' => ['https', true, 'secure'],
            'wss, mandate -> secure' => ['wss', true, 'secure'],
            'bare host (legacy secure-by-default), mandate -> secure' => ['', true, 'secure'],
            'http, no mandate -> advisory (DEFAULT, warn-only)' => ['http', false, 'advisory'],
            'http, mandate -> refused' => ['http', true, 'refused'],
            'ws, no mandate -> advisory (DEFAULT, warn-only)' => ['ws', false, 'advisory'],
            'ws, mandate -> refused' => ['ws', true, 'refused'],
        ];
    }

    #[DataProvider('outboundPostureProvider')]
    public function testOutboundDialPostureTruthTable(string $scheme, bool $requireTls, string $expected): void
    {
        self::assertSame(
            $expected,
            FederationPeerManager::outboundDialPosture($scheme, $requireTls),
            "posture of scheme '{$scheme}' under mandate " . var_export($requireTls, true),
        );
    }

    public function testPlaintextDialAdvisoryNamesTheRiskTheTopologyAndBothWaysOut(): void
    {
        $text = FederationPeerManager::plaintextDialAdvisory('http://master.example:8805');

        $needles = [
            'PLAINTEXT ws://',
            'http://master.example:8805',
            'H-4',
            'nothing in its canonical strings binds the TLS channel',
            'proxy-fronted',
            'https://',
            'HUB_FEDERATION_REQUIRE_TLS',
        ];
        foreach ($needles as $needle) {
            self::assertStringContainsString(
                $needle,
                $text,
                "advisory must carry '{$needle}' — operators need the risk, the topology where "
                    . 'plaintext is intended, AND every way out in one line (leaf-dial mirror of '
                    . 'the M22 listener duty)',
            );
        }
    }

    public function testPlaintextDialRefusalNamesTheMandateTheConsequenceAndTheWayBack(): void
    {
        $text = FederationPeerManager::plaintextDialRefusal('ws://master.example:8805');

        $needles = [
            'Refusing to dial',
            'ws://master.example:8805',
            'HUB_FEDERATION_REQUIRE_TLS',
            'Federation outbound is NOT started',
            'backoff chain re-arms',
            'warn-only behaviour',
        ];
        foreach ($needles as $needle) {
            self::assertStringContainsString(
                $needle,
                $text,
                "refusal must carry '{$needle}' — the throw rides the dial catch sites, so it has "
                    . 'to explain itself in the operator log',
            );
        }
    }

    /**
     * The mandate env must parse EXACTLY like config/server.php's
     * federation_require_tls — one env, both ends, no truth-table drift.
     * S-tunnel-003 flipped the SHIPPED DEFAULT: unset/empty now reads ARMED
     * (true) on both sides — the config template and this dial-side getenv
     * mirror must move together. An explicit falsey pin ('false'/'0'/'' —
     * the opt-out shape, and what every pre-flip operator env file already
     * carries) still resolves warn-only.
     */
    public function testRequireTlsForDialMirrorsTheConfigTruthTable(): void
    {
        /** @var array<int, array{string, bool}> $table */
        $table = [
            ['1', true],
            ['true', true],
            ['TRUE', true],
            ['yes', true],
            ['on', true],
            ['false', false],
            ['0', false],
            // Set-but-empty folds into the shipped default (the estate
            // empty-means-unset semantics this key keeps on purpose): since
            // S-tunnel-003 the default is ARMED, so blanking the var must not
            // silently disarm the mandate.
            ['', true],
        ];

        foreach ($table as [$raw, $expected]) {
            putenv('HUB_FEDERATION_REQUIRE_TLS=' . $raw);
            /** @var array<string, mixed> $config */
            $config = require dirname(__DIR__, 3) . '/config/server.php';
            self::assertSame(
                $expected,
                $config['federation_require_tls'],
                "config key must read HUB_FEDERATION_REQUIRE_TLS='{$raw}' as this bool (pin the shared truth table)",
            );
            self::assertSame(
                $expected,
                FederationPeerManager::requireTlsForDial(),
                "dial-side read of HUB_FEDERATION_REQUIRE_TLS='{$raw}' must MIRROR the config key",
            );
        }

        putenv('HUB_FEDERATION_REQUIRE_TLS');
        self::assertTrue(
            FederationPeerManager::requireTlsForDial(),
            'the unset mandate default is ARMED since S-tunnel-003 (fresh-config TLS default; '
                . 'the opt-out is an explicit false pin, not silence)',
        );
        /** @var array<string, mixed> $fresh */
        $fresh = require dirname(__DIR__, 3) . '/config/server.php';
        self::assertTrue(
            $fresh['federation_require_tls'],
            'the config template must resolve the same ARMED default the dial side reads',
        );
    }

    public function testMandateRefusesThePlaintextDialAtTheRealSeamBeforeAnySocket(): void
    {
        putenv('HUB_FEDERATION_REQUIRE_TLS=1');
        $this->seedRecordingLogger();

        // No advisory is owed once the mandate is on — the throw IS the voice
        // (and the dial escape sites log it); warn + refuse would double-talk.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            FederationPeerManager::plaintextDialRefusal('http://master.example:8805'),
        );

        $this->buildPlan('http://master.example:8805');
    }

    public function testMandateRefusesTheWsSchemeVariantToo(): void
    {
        putenv('HUB_FEDERATION_REQUIRE_TLS=true');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            FederationPeerManager::plaintextDialRefusal('ws://master.example'),
        );

        $this->buildPlan('ws://master.example');
    }

    public function testDefaultWarnsExactlyOncePerWindowAndStillBuildsThePlaintextPlan(): void
    {
        // S-tunnel-003 flip: unset now means ARMED (refused), so the warn-only
        // window law this test pins lives on the explicit-false OPT-OUT path —
        // exactly what a pre-flip operator file holds. The pinned law is
        // unchanged: a plaintext dial under the opt-out says itself once per
        // window and still builds.
        putenv('HUB_FEDERATION_REQUIRE_TLS=0');
        $this->seedRecordingLogger();

        $plan = $this->buildPlan('http://master.example:8805');
        self::assertSame('', $plan['transport'], 'the warn-only opt-out still dials — the mandate owns refusal');
        self::assertSame([], $plan['socket_context']);
        self::assertCount(1, $this->recordedWarnings, 'the silent-downgrade defect: a plaintext plan spoke nothing');
        self::assertStringContainsString(
            'PLAINTEXT ws://',
            $this->recordedWarnings[0],
            'the logged warning must be the posture advisory',
        );

        // The ladder re-plans every 5..60s — second and third dials inside
        // the window stay silent (advisory, not wallpaper).
        $this->buildPlan('ws://master.example');
        $this->buildPlan('http://master.example:8806');
        self::assertCount(1, $this->recordedWarnings, 'inside the window the advisory is said once');

        // Past the window the posture speaks again (proves the limiter is a
        // WINDOW, not a one-per-process mute — directly observable, no 300s
        // sleep: shift the clock marker older than the window instead).
        (new ReflectionProperty(FederationPeerManager::class, 'lastPlaintextDialAdvisoryAt'))
            ->setValue(null, microtime(true) - FederationPeerManager::PLAINTEXT_DIAL_ADVISORY_WINDOW_SECONDS - 1);

        $this->buildPlan('http://master.example:8805');
        self::assertCount(2, $this->recordedWarnings, 'past the window the advisory re-arms');
    }

    public function testTlsAndBareHostMastersAreUntouchedByTheMandateAndSpeakNoAdvisory(): void
    {
        putenv('HUB_FEDERATION_REQUIRE_TLS=1');
        $this->seedRecordingLogger();

        $tls = $this->buildPlan('https://127.0.0.1:8805');
        self::assertSame('ssl', $tls['transport']);
        self::assertArrayHasKey('ssl', $tls['socket_context']);

        $bare = $this->buildPlan('master.example');
        self::assertSame('ssl', $bare['transport'], 'the legacy bare-host fallback is secure-by-default');

        self::assertSame(
            [],
            $this->recordedWarnings,
            'TLS masters never carry the cleartext advisory — posture decides, mandate does not punish',
        );
    }

    /**
     * Wiring law (mirrors FederationWorkerTlsPostureTest §8): the posture is
     * not a decorative API — buildMasterDialPlan's plaintext branch must
     * actually consult it, refuse through it, and advise through it, so a
     * future refactor that drops the branch back to silence reddens here.
     */
    public function testDialPlanBranchActuallyConsultsThePostureMachine(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Federation/FederationPeerManager.php');

        $needles = [
            'self::outboundDialPosture($scheme, self::requireTlsForDial())',
            'throw new RuntimeException(self::plaintextDialRefusal($masterUrl))',
            'self::advisoryPlaintextDial($masterUrl)',
        ];

        foreach ($needles as $needle) {
            self::assertStringContainsString(
                $needle,
                $src,
                "buildMasterDialPlan's plaintext branch must carry `{$needle}` — silence at the "
                    . 'dial plan was the reviewed defect (phlix-hub-tunnel-042)',
            );
        }
    }

    /**
     * S-tunnel-004 (finding hub-tunnel-004): the advisory throttle's window
     * clock is sourced from MonotonicClock, not wall time — an NTP step
     * BACKWARD stalls the once-per-window advisory, a step FORWARD bursts it
     * (the same defect class already cured for the byte buckets at
     * TokenBucket.php:29-35). Pin the BODY of advisoryPlaintextDial(): it
     * must read MonotonicClock::now() and must not read microtime(). The
     * marker shift in
     * testDefaultWarnsExactlyOncePerWindowAndStillBuildsThePlaintextPlan()
     * keeps its own wall-clock bookkeeping on purpose: MonotonicClock is
     * epoch-domain, so those writes stay comparable.
     */
    public function testAdvisoryThrottleIsSourcedFromTheMonotonicClock(): void
    {
        $method = new ReflectionMethod(FederationPeerManager::class, 'advisoryPlaintextDial');
        $lines = (array) file((string) $method->getFileName());
        $body = implode(
            "\n",
            array_slice(
                $lines,
                $method->getStartLine() - 1,
                $method->getEndLine() - $method->getStartLine() + 1,
            ),
        );

        self::assertStringContainsString(
            'MonotonicClock::now()',
            $body,
            'advisoryPlaintextDial() must read the hub monotonic clock — wall time was finding hub-tunnel-004',
        );
        self::assertStringNotContainsString(
            'microtime',
            $body,
            'advisoryPlaintextDial() must not consult wall time — an NTP step would stall or burst the window',
        );
    }

    /**
     * Pre-memoize a warning-recording StructuredLogger into LoggerFactory
     * (same seed idiom as FederationWorkerTlsPostureTest::seedRecordingLogger):
     * the advisory rides LogChannels::RELAY — the channel every dial escape
     * site already logs on. setUp's LoggerFactory::reset() bounds the seed
     * to the current test.
     */
    private function seedRecordingLogger(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            /**
             * @param string               $message
             * @param array<string, mixed> $context
             */
            function (string $message, array $context = []): void {
                $this->recordedWarnings[] = $message;
            },
        );

        $cache = new ReflectionProperty(LoggerFactory::class, 'loggers');
        /** @var array<string, StructuredLogger> $current */
        $current = $cache->getValue(null);
        $current[LogChannels::RELAY] = $logger;
        $cache->setValue(null, $current);
    }

    /**
     * REAL private seam (the same reflection FederationMasterDialConstructionTest
     * uses): 6-arg manager — the settings-liveness closure is optional and the
     * dial plan never touches the repos.
     *
     * @return array{uri: string, transport: string, socket_context: array<string, mixed>}
     */
    private function buildPlan(string $configured): array
    {
        $manager = new FederationPeerManager(
            $this->createMock(FederationHubRepository::class),
            $this->createMock(FederationSessionManager::class),
            $this->createMock(FederationLibraryShareRepository::class),
            $this->createMock(FederationAdminDelegationRepository::class),
            $this->createMock(AuditLogger::class),
            new Ed25519KeyManager(
                (string) (sys_get_temp_dir() . '/phlix-hub-tls-dial-posture-' . bin2hex(random_bytes(4)) . '.pem'),
            ),
        );

        $method = new ReflectionMethod($manager, 'buildMasterDialPlan');

        /** @var array{uri: string, transport: string, socket_context: array<string, mixed>} */
        return $method->invoke($manager, $configured, self::LEAF_HUB_ID);
    }

    // ------------------------------------------------------------------ harness

    /**
     * @return array<string, mixed>
     */
    private function masterPeerRow(int $port): array
    {
        return [
            'id' => self::MASTER_PEER_ID,
            // Literal IPv4, not 'localhost': see the class-docblock venue law —
            // `localhost` resolves ::1-first on CI/Docker hosts and the IPv4
            // wildcard listener would never see the SYN.
            'url' => 'https://127.0.0.1:' . $port,
            'name' => 'tls-master',
            'public_key' => $this->masterPubB64,
            'leaf_hub_id' => self::MASTER_HUB_ID,
            'status' => 'pending',
        ];
    }

    /**
     * Launch the child TLS master and hand back the port it ACTUALLY claimed.
     *
     * The child's bind is the claim (finding phlix-hub-tunnel-020): the parent
     * never probes-and-releases a reservation, so there is no free-rebind
     * window for a concurrent lane to steal the port between here and the
     * child's listen(). Collisions self-heal inside the claim protocol.
     */
    private function spawnChild(): int
    {
        try {
            $claim = FederationTlsMaterial::claimPortThroughChild(
                fn (int $port) => $this->launchTlsMasterChild($port),
                $this->dir . '/ready',
                $this->dir . '/child.log',
                fn ($proc) => $this->killChildProcess($proc),
                fn (): string => $this->diagnostics(),
            );
        } catch (RuntimeException $e) {
            self::fail($e->getMessage());
        }

        $this->childProcess = $claim['process'];

        return $claim['port'];
    }

    /**
     * One launch of the real-TLS master child on one candidate port.
     *
     * @return resource the proc_open handle
     */
    private function launchTlsMasterChild(int $port)
    {
        $script = dirname(__DIR__, 2) . '/Support/Federation/tls_federation_master_server.php';
        if (!is_file($script)) {
            throw new RuntimeException("TLS federation child script missing at $script");
        }

        $logFile = $this->dir . '/child.log';
        $proc = proc_open(
            [
                'setsid',
                PHP_BINARY,
                $script,
                (string) $port,
                $this->dir,
                $this->certs['server'],
                $this->masterKeyPem,
                $this->leafPubB64,
                self::MASTER_HUB_ID,
                'start',
            ],
            [
                1 => ['file', $logFile, 'a'],
                2 => ['file', $logFile, 'a'],
            ],
            $pipes,
        );

        if (!is_resource($proc)) {
            throw new RuntimeException('could not spawn the TLS master child process');
        }

        return $proc;
    }

    /**
     * @param resource $proc a handle from launchTlsMasterChild()
     */
    private function killChildProcess($proc): void
    {
        // The child was launched through setsid, so its pid doubles as
        // the process-group id: one signal covers the workerman master
        // AND its forked TLS worker.
        $status = proc_get_status($proc);
        if ($status['running']) {
            posix_kill(-(int) $status['pid'], SIGTERM);

            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                clearstatcache();
                $recheck = proc_get_status($proc);
                if (!$recheck['running']) {
                    break;
                }

                usleep(50_000);
            }

            $recheck = proc_get_status($proc);
            if ($recheck['running']) {
                posix_kill(-(int) $recheck['pid'], SIGKILL);
            }
        }

        proc_close($proc);
    }

    private function stopChild(): void
    {
        if (!is_resource($this->childProcess)) {
            return;
        }

        $this->killChildProcess($this->childProcess);
        $this->childProcess = null;
    }

    private function diagnostics(): string
    {
        $markers = array_map('basename', glob($this->dir . '/*') ?: []);
        $read = static fn (string $p): string => is_file($p)
            ? substr((string) file_get_contents($p), -1500)
            : '(absent)';

        return sprintf(
            "\nmarkers: %s\n--- child.log ---\n%s\n--- leaf-stdout.log ---\n%s\n--- leaf.log ---\n%s",
            json_encode($markers),
            $read($this->dir . '/child.log'),
            $read($this->dir . '/leaf-stdout.log'),
            $read($this->dir . '/leaf.log'),
        );
    }

    private function readProp(object $object, string $name): mixed
    {
        $prop = new ReflectionProperty($object, $name);

        return $prop->getValue($object);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                self::removeDir($entry);
            } else {
                @unlink($entry);
            }
        }

        @rmdir($dir);
        @unlink(sys_get_temp_dir() . '/phlix-federation-tls-' . getmypid() . '.cnf');
    }
}
