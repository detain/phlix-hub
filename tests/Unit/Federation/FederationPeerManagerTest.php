<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Federation\FederationAdminDelegationRepository;
use Phlix\Hub\Federation\FederationAdminDelegationRequestRepository;
use Phlix\Hub\Federation\FederationFrameHandler;
use Phlix\Hub\Federation\FederationHandshake;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Relay\FrameDecoder;
use Phlix\Hub\Relay\FrameEncoder;
use Phlix\Hub\Tests\Support\Federation\InMemoryAdminDelegationRequestStore;
use Phlix\Hub\Tests\Support\Federation\InMemoryAdminDelegationStore;
use Phlix\Hub\Tests\Support\FederationFrameAssertions;
use Phlix\Hub\Tests\Support\RecordingAuditLogger;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use Phlix\Shared\Relay\RelayFrameType;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Events\Select;
use Workerman\Worker;

/**
 * Unit tests for {@see FederationPeerManager} leaf-side logic that can be
 * exercised without sockets: dial-URL construction (M-8), the H-4 signed
 * HELLO_ACK verification + HELLO_AUTH proof, incoming-offer rebasing (M-5),
 * the pre-verification DATA gate, and the deliberate-disconnect guard (M-7).
 *
 * H-4 ack tests run on REAL sodium keypairs: a master keypair signs the ack
 * (its public half is stored on the master peer row), and this leaf's real
 * Ed25519KeyManager produces the outbound proof.
 *
 * @phpstan-type DialPlan array{
 *     uri: string,
 *     transport: string,
 *     socket_context: array{
 *         ssl?: array{
 *             verify_peer: bool,
 *             verify_peer_name: bool,
 *             SNI_enabled: bool,
 *             peer_name: string,
 *             cafile?: string
 *         }
 *     }
 * }
 * @psalm-type DialPlan = array{
 *     uri: string,
 *     transport: string,
 *     socket_context: array{
 *         ssl?: array{
 *             verify_peer: bool,
 *             verify_peer_name: bool,
 *             SNI_enabled: bool,
 *             peer_name: string,
 *             cafile?: string
 *         }
 *     }
 * }
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationPeerManagerTest extends TestCase
{
    use FederationFrameAssertions;
    use WorkermanTimerRuntimeControl;

    /**
     * @var FederationHubRepository&\PHPUnit\Framework\MockObject\MockObject
     */
    private $hubRepo;

    /**
     * @var FederationSessionManager&\PHPUnit\Framework\MockObject\MockObject
     */
    private $sessions;

    /**
     * @var FederationLibraryShareRepository&\PHPUnit\Framework\MockObject\MockObject
     */
    private $libraryShares;

    /**
     * @var FederationAdminDelegationRepository&\PHPUnit\Framework\MockObject\MockObject
     */
    private $adminDel;

    /**
     * @var AuditLogger&\PHPUnit\Framework\MockObject\MockObject
     */
    private $audit;

    private FederationPeerManager $manager;

    private ?string $loggerTmp = null;

    private ?string $keyDir = null;

    private Ed25519KeyManager $leafKeyManager;

    /**
     * Test-side "master" keypair (sodium_crypto_sign_keypair output): the
     * private half signs the acks, the public half is stored on the master
     * peer row exactly as an operator would register it.
     *
     * @var non-empty-string
     */
    private string $masterKp;

    private string|false $origCaBundle = false;

    private string|false $origRequireTls = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The dial plan reads PHLIX_FEDERATION_CA_BUNDLE at plan time; pin a
        // known-empty env so the strict-default pins are absolute regardless
        // of what the surrounding shell exports, and so a CA-bundle leak from
        // another test can never flip them.
        $this->origCaBundle = getenv('PHLIX_FEDERATION_CA_BUNDLE');
        putenv('PHLIX_FEDERATION_CA_BUNDLE');

        // S-tunnel-003 flip (honest hardening): unset now resolves the ARMED
        // shipped default, and this suite's law is the plaintext dial-plan
        // legs (byte-preserved ws://, no-openssl proceed) — i.e. the opt-out
        // shape a pre-flip operator file pins. The armed-default refusal law
        // is pinned in FederationMasterTlsDialTest, not weakened here.
        $this->origRequireTls = getenv('HUB_FEDERATION_REQUIRE_TLS');
        putenv('HUB_FEDERATION_REQUIRE_TLS=0');

        $this->hubRepo = $this->createMock(FederationHubRepository::class);
        $this->sessions = $this->createMock(FederationSessionManager::class);
        $this->libraryShares = $this->createMock(FederationLibraryShareRepository::class);
        $this->adminDel = $this->createMock(FederationAdminDelegationRepository::class);
        $this->audit = $this->createMock(AuditLogger::class);

        $this->keyDir = sys_get_temp_dir() . '/phlix-hub-fed-peer-keys-' . bin2hex(random_bytes(6));
        mkdir($this->keyDir, 0700, true);
        $this->leafKeyManager = new Ed25519KeyManager($this->keyDir . '/leaf-ed25519.pem');
        $this->masterKp = sodium_crypto_sign_keypair();

        $this->manager = new FederationPeerManager(
            $this->hubRepo,
            $this->sessions,
            $this->libraryShares,
            $this->adminDel,
            $this->audit,
            $this->leafKeyManager,
        );
        // Review hub__asphp law rotation: every lifecycle call in this file is
        // an OWNER-side exercise (the :8805 worker's venue); the manager must
        // carry the boot claim for those doors to open. The non-owner refusal
        // is pinned separately in FederationLeafLinkOwnershipTest.
        $this->manager->claimLeafLinkOwnership();

        // Ack/rebase paths log through LoggerFactory::get(RELAY).
        $this->loggerTmp = sys_get_temp_dir() . '/phlix-hub-fed-peer-' . bin2hex(random_bytes(6));
        mkdir($this->loggerTmp, 0700, true);
        file_put_contents(
            $this->loggerTmp . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($this->loggerTmp . '/logger.php');

        // Successful ack arms the 15s heartbeat timer; a refused ack arms the
        // reconnect timer. Seed the Workerman registry so Timer::add() takes
        // its succeeding task-table arm instead of throwing outside a real
        // runtime; the trait restores everything after each test.
        $this->forceWorkermanRuntime();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->origCaBundle === false) {
            putenv('PHLIX_FEDERATION_CA_BUNDLE');
        } else {
            putenv('PHLIX_FEDERATION_CA_BUNDLE=' . $this->origCaBundle);
        }
        if ($this->origRequireTls === false) {
            putenv('HUB_FEDERATION_REQUIRE_TLS');
        } else {
            putenv('HUB_FEDERATION_REQUIRE_TLS=' . $this->origRequireTls);
        }
        LoggerFactory::reset();
        if ($this->loggerTmp !== null && is_file($this->loggerTmp . '/logger.php')) {
            unlink($this->loggerTmp . '/logger.php');
            rmdir($this->loggerTmp);
        }
        $this->loggerTmp = null;
        if ($this->keyDir !== null) {
            foreach (glob($this->keyDir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            @rmdir($this->keyDir);
        }
        $this->keyDir = null;
        parent::tearDown();
    }

    // ---------------------------------------------- buildMasterDialPlan (M-8)

    /**
     * The owner finding this lane closes: an `https://` peer used to map to
     * a `wss://` URI whose CONSTRUCTOR throws (vendored workerman has no
     * Protocols\Wss), so https masters could never connect. The shipped
     * idiom is `ws://` + transport `ssl` + a strict ssl stream context —
     * pinned here at the seam, and proven over a real TLS socket end to end
     * by FederationMasterTlsDialTest.
     */
    public function testHttpsMasterPlanIsWsUriWithSslTransportAndExplicitPort(): void
    {
        $plan = $this->buildPlan('https://master.example.com:8443', 'leaf id');

        self::assertSame('ws://master.example.com:8443/relay/federation/leaf%20id', $plan['uri']);
        self::assertSame('ssl', $plan['transport']);
        self::assertSame(
            [
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'SNI_enabled' => true,
                    'peer_name' => 'master.example.com',
                ],
            ],
            $plan['socket_context'],
            'The scheme is ws://, so peer_name/SNI must name the real host EXPLICITLY',
        );
    }

    /**
     * Portless https keeps the bare host in the URI — workerman's connect()
     * resolves transport==='ssl' && port 0 to :443 itself (pinned against
     * the vendor in FederationMasterDialConstructionTest).
     */
    public function testHttpsMasterPlanOmitsPortAndLetsSslDefaultTo443(): void
    {
        $plan = $this->buildPlan('https://master.example.com', 'l1');

        self::assertSame('ws://master.example.com/relay/federation/l1', $plan['uri']);
        self::assertSame('ssl', $plan['transport']);
        $ssl = $plan['socket_context']['ssl'] ?? null;
        self::assertIsArray($ssl, 'a TLS plan must carry an ssl stream context');
        self::assertTrue($ssl['verify_peer']);
    }

    /**
     * Plaintext masters are byte-preserved from the pre-fix path: plain
     * ws:// URI, no transport override, no stream context at all.
     */
    public function testHttpMasterPlanIsPlainWsBytePreserved(): void
    {
        $plan = $this->buildPlan('http://master.lan', 'l1');

        self::assertSame('ws://master.lan/relay/federation/l1', $plan['uri']);
        self::assertSame('', $plan['transport']);
        self::assertSame([], $plan['socket_context']);
    }

    /**
     * Owner lane 2026-10-06 (scheme-table completion): an EXPLICIT `ws://`
     * peer is plaintext by intent — the same leg as `http://`, no transport
     * override, no stream context. The first cut of the table had only
     * `http` on the plaintext side, which forced TLS on operators who
     * deliberately configured a plaintext scheme; the phlix-server
     * RelayConsumer::resolveHubTransport precedent keeps `ws://` plain
     * ("no SSL context and no ssl transport (plain tcp)"), and the ratified
     * spec table names ws alongside http.
     *
     * @return array<array-key, array{0: string, 1: string}>
     */
    public static function plaintextWsUrlProvider(): array
    {
        return [
            'ws explicit port' => ['ws://master.lan:8805', 'ws://master.lan:8805/relay/federation/l1'],
            'ws default port'  => ['ws://master.lan', 'ws://master.lan/relay/federation/l1'],
        ];
    }

    /**
     * @param string $configured    explicitly plaintext-configured ws:// URL
     * @param string $expectedUri   the exact dial URI the plan must emit
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('plaintextWsUrlProvider')]
    public function testExplicitWsSchemeStaysOnThePlaintextLeg(string $configured, string $expectedUri): void
    {
        $plan = $this->buildPlan($configured, 'l1');

        self::assertSame($expectedUri, $plan['uri']);
        self::assertSame('', $plan['transport'], 'a ws:// master must not acquire the ssl transport');
        self::assertSame([], $plan['socket_context'], 'a ws:// master must not carry a stream context');
    }

    /**
     * The legacy secure-by-default fallbacks — bare host AND an
     * operator-written wss:// (which used to be the constructor-throw
     * itself) — both map onto the TLS leg.
     *
     * @return array<array-key, array{0: string, 1: string}>
     */
    public static function tlsFallbackUrlProvider(): array
    {
        return [
            'bare host' => ['master.example.com', 'master.example.com'],
            'literal wss config' => ['wss://master.example.com:8805', 'master.example.com'],
            'foreign scheme' => ['https://198.51.100.7:8443', '198.51.100.7'],
        ];
    }

    /**
     * @param string $configured    configured URL (any scheme OUTSIDE the
     *                              plaintext http/ws pair)
     * @param string $expectedHost  host the plan must carry into peer_name
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tlsFallbackUrlProvider')]
    public function testNonPlaintextSchemesMapToTlsLegNeverToWssUri(string $configured, string $expectedHost): void
    {
        $plan = $this->buildPlan($configured, 'l1');

        self::assertStringStartsNotWith('wss://', $plan['uri']);
        self::assertStringStartsWith('ws://' . $expectedHost, $plan['uri']);
        self::assertSame('ssl', $plan['transport']);
        $ssl = $plan['socket_context']['ssl'] ?? null;
        self::assertIsArray($ssl, 'a TLS plan must carry an ssl stream context');
        self::assertSame($expectedHost, $ssl['peer_name']);
    }

    /**
     * Trust-anchor seam, default posture: with no PHLIX_FEDERATION_CA_BUNDLE
     * the context carries NO cafile key at all — the wrapper falls back to
     * the php.ini/system store — and every strict flag stays pinned true.
     * The strict-default assertion is byte-exact on purpose: a future
     * "convenience" key (allow_self_signed, crypto_method relaxation,
     * peer_name override) would break this pin and force a deliberate talk.
     */
    public function testTlsContextDefaultsToStrictSystemStoreWithNoCafileKey(): void
    {
        $plan = $this->buildPlan('https://master.example.com', 'l1');

        self::assertSame(
            [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
                'peer_name' => 'master.example.com',
            ],
            $plan['socket_context']['ssl'] ?? null,
        );
    }

    /**
     * Private-CA operators point the bundle env at a PEM file; the plan
     * threads it through as ssl.cafile WITHOUT touching any strict flag —
     * selecting a trust anchor is not an escape hatch.
     */
    public function testCaBundleEnvSelectsTrustAnchorKeepingVerificationStrict(): void
    {
        $bundle = tempnam(sys_get_temp_dir(), 'phlix-ca-pin-');
        self::assertIsString($bundle);
        file_put_contents($bundle, "-----BEGIN CERTIFICATE-----\nplaceholder\n");
        try {
            putenv('PHLIX_FEDERATION_CA_BUNDLE=' . $bundle);
            $plan = $this->buildPlan('https://master.example.com', 'l1');

            $ssl = $plan['socket_context']['ssl'] ?? null;
            self::assertIsArray($ssl, 'a TLS plan must carry an ssl stream context');
            self::assertSame($bundle, $ssl['cafile'] ?? null);
            self::assertTrue($ssl['verify_peer']);
            self::assertTrue($ssl['verify_peer_name']);
            self::assertTrue($ssl['SNI_enabled']);
        } finally {
            @unlink($bundle);
        }
    }

    /**
     * Fail-loud law: a configured-but-unreadable bundle aborts the plan at
     * dial time. Silently falling through to the system store would be the
     * dangerous mutation this pin kills — the dial would either confuse
     * later or verify against an unintended trust root.
     */
    public function testUnreadableCaBundleRefusesTheDialLoudly(): void
    {
        $bundle = sys_get_temp_dir() . '/phlix-no-such-ca-' . bin2hex(random_bytes(4)) . '.pem';
        putenv('PHLIX_FEDERATION_CA_BUNDLE=' . $bundle);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PHLIX_FEDERATION_CA_BUNDLE');

        $this->buildPlan('https://master.example.com', 'l1');
    }

    // --------------------------- dial-time openssl guard (2026-10-06 lane)

    /**
     * Spec law (owner 2026-10-06): a TLS dial in a process WITHOUT the
     * openssl extension must fail LOUD at dial time — a clear log line
     * naming the missing extension, an early return, NO throw that bricks
     * the chain — instead of surfacing as an opaque stream-socket error.
     * The refused dial re-arms the backoff so the chain survives the way
     * every other dial failure does.
     */
    public function testTlsDialWithoutOpensslRefusesLoudlyAndKeepsChainAlive(): void
    {
        $logFile = $this->startFileLogger();
        $prevLoop = Worker::$globalEvent;

        try {
            Worker::$globalEvent = null;
            $manager = $this->managerWithTlsProbe(static fn (): bool => false);
            $plan = $this->buildPlan('https://master.example.com', 'l1');

            // Must NOT throw — the whole point is "log + early return".
            $this->invokeEstablish($manager, $plan);

            self::assertNull(
                $this->readPropOn($manager, 'masterConnection'),
                'the refusal must happen BEFORE any AsyncTcpConnection is constructed',
            );
            self::assertSame(
                1,
                $this->pendingTimerTaskCount(),
                'a refused dial re-arms the backoff chain — the link recovers after the '
                . 'operator enables php-openssl and restarts, no explicit trigger needed',
            );

            $contents = (string) file_get_contents($logFile);
            self::assertStringContainsString(
                'openssl',
                $contents,
                'the log line must name the missing extension by its real name',
            );
            self::assertStringNotContainsString(
                'failed to connect',
                $contents,
                'no socket attempt may have been made — the guard precedes construction',
            );
        } finally {
            Worker::$globalEvent = $prevLoop;
            $this->stopFileLogger($logFile);
        }
    }

    /**
     * Positive control (probe-injected true): the guard must be invisible to
     * a process that HAS the extension — the TLS dial proceeds past the
     * check into real construction with transport='ssl' in place.
     */
    public function testTlsDialWithOpensslPresentReachesConstruction(): void
    {
        $this->assertDialReachesConstruction(static fn (): bool => true, 'https://127.0.0.1:1', 'ssl');
    }

    /**
     * Scope law: the guard is TLS-only. A plaintext plan (http:// peer) must
     * construct normally even in a process WITHOUT openssl — killing the
     * mutation "guard dropped the transport check".
     */
    public function testPlaintextDialProceedsWithoutOpenssl(): void
    {
        $this->assertDialReachesConstruction(static fn (): bool => false, 'http://127.0.0.1:1', 'tcp');
    }

    /**
     * Wiring law: with NO probe injected (the production construction), the
     * guard consults the REAL extension_loaded('openssl'). Pinned via the
     * host premise: openssl is loaded here (S258 asserts it in CI), so a
     * default-wired TLS dial must reach construction, never the refusal.
     */
    public function testDefaultProbeUsesRealOpensslAvailability(): void
    {
        self::assertTrue(
            extension_loaded('openssl'),
            'premise: this suite runs on the S258-asserted image where openssl is loaded',
        );

        $this->assertDialReachesConstruction(null, 'https://127.0.0.1:1', 'ssl');
    }

    /**
     * Shared body: run the REAL establishConnection for the given plan shape
     * and assert it reached AsyncTcpConnection construction (no refusal log,
     * connection live, transport as pinned) — then tear the socket down.
     *
     * @param (callable(): bool)|null $probe    extension seam under test
     * @param string                  $peerUrl  configured peer URL to plan
     * @param string                  $expected 'ssl' for TLS legs, 'tcp' for
     *                                          workerman's untouched default
     */
    private function assertDialReachesConstruction(?callable $probe, string $peerUrl, string $expected): void
    {
        $logFile = $this->startFileLogger();
        $prevLoop = Worker::$globalEvent;

        try {
            Worker::$globalEvent = new Select();
            $manager = $this->managerWithTlsProbe($probe);
            $plan = $this->buildPlan($peerUrl, 'l1');

            $this->invokeEstablish($manager, $plan);

            $conn = $this->readPropOn($manager, 'masterConnection');
            self::assertInstanceOf(
                AsyncTcpConnection::class,
                $conn,
                'the dial must reach construction when the guard does not fire',
            );
            self::assertSame($expected, $conn->transport);
            self::assertStringNotContainsString(
                'openssl',
                (string) file_get_contents($logFile),
                'the refusal line must never appear when the guard does not fire',
            );

            $conn->destroy();
        } finally {
            Worker::$globalEvent = $prevLoop;
            $this->stopFileLogger($logFile);
        }
    }

    /**
     * @param (callable(): bool)|null $probe null = production wiring
     */
    private function managerWithTlsProbe(?callable $probe): FederationPeerManager
    {
        $manager = new FederationPeerManager(
            $this->hubRepo,
            $this->sessions,
            $this->libraryShares,
            $this->adminDel,
            $this->audit,
            $this->leafKeyManager,
            null,
            $probe,
        );
        // Owner-side venue (review hub__asphp) — see the setUp note.
        $manager->claimLeafLinkOwnership();

        return $manager;
    }

    /**
     * Fire the private dial site exactly as connectToMaster does.
     *
     * @param array{uri: string, transport: string, socket_context: array<string, mixed>} $plan
     */
    private function invokeEstablish(FederationPeerManager $manager, array $plan): void
    {
        $method = new ReflectionMethod($manager, 'establishConnection');
        $method->invoke($manager, $plan, ['id' => 'l1']);
    }

    private function readPropOn(FederationPeerManager $manager, string $name): mixed
    {
        $property = new ReflectionProperty($manager, $name);

        return $property->getValue($manager);
    }

    /**
     * Re-point the RELAY logger at a readable temp file (the class default
     * is php://memory, which cannot be re-read). Mirrors the
     * FederationDisabledTransportTest stream-handler config shape.
     */
    private function startFileLogger(): string
    {
        $logFile = (string) tempnam((string) $this->loggerTmp, 'guard-log-');
        file_put_contents(
            (string) $this->loggerTmp . '/logger-guard.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $logFile . "', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init((string) $this->loggerTmp . '/logger-guard.php');

        return $logFile;
    }

    private function stopFileLogger(string $logFile): void
    {
        @unlink($logFile);
        @unlink((string) $this->loggerTmp . '/logger-guard.php');
    }

    /**
     * The exact dial-plan shape via the class-level DialPlan alias: the
     * strict inner ssl shape keeps every flag/peer_name assertion typed, so
     * a future src change that loosens the context reddens here at analysis
     * time, not just at assertion time.
     *
     * @phpstan-return DialPlan
     * @psalm-return DialPlan
     */
    private function buildPlan(string $configured, string $leafHubId): array
    {
        $method = new ReflectionMethod($this->manager, 'buildMasterDialPlan');

        /**
         * @phpstan-var DialPlan
         * @psalm-var DialPlan
         */
        $plan = $method->invoke($this->manager, $configured, $leafHubId);

        return $plan;
    }

    // ---------------------------- HELLO_ACK verification (M-8 + H-4)

    public function testHelloAckWithoutDialedPeerAuditsFailure(): void
    {
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::identicalTo('own-leaf-id'), self::identicalTo('master'), self::anything(), false);

        $ack = $this->signedAck(sodium_crypto_sign_secretkey($this->masterKp), 's1', 'master-uuid');
        $this->invokeHandleHelloAck($ack);

        self::assertNull($this->readProperty('sessionId'));
    }

    /**
     * H-4: an ack signed by a key the master peer row does NOT vouch for is
     * not the master's word — refused BEFORE any of its claims (identity
     * binding included) touch state, with audit-fail and backoff.
     */
    public function testHelloAckForgedByForeignKeyIsRefused(): void
    {
        $foreignKp = sodium_crypto_sign_keypair();
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            '',
        ));
        $this->hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $this->sessions->expects(self::never())->method('registerSession');
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::anything(), self::anything(), self::anything(), false, 'hello_ack_signature_invalid');

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($foreignKp),
            's1',
            'claimed-master-uuid',
        ));

        self::assertNull($this->readProperty('sessionId'));
        self::assertFalse((bool) $this->readProperty('channelVerified'));
    }

    /**
     * H-4: the ceremony is mandatory — a legacy UNSIGNED ack (no nonce /
     * signature fields) is refused outright, never grandfathered.
     */
    public function testHelloAckWithoutProofFieldsIsRefused(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            'the-real-master-uuid',
        ));
        $this->sessions->expects(self::never())->method('registerSession');
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::anything(), self::anything(), self::anything(), false, 'hello_ack_missing_proof_fields');

        $this->invokeHandleHelloAck(['session_id' => 's1', 'master_hub_id' => 'the-real-master-uuid']);

        self::assertNull($this->readProperty('sessionId'));
    }

    /**
     * M-8: the ack's master_hub_id must match the peer's BOUND identity.
     * A contradicting (but properly signed) ack is refused — never silently
     * adopted.
     */
    public function testHelloAckRejectsContradictingMasterIdentity(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            'the-real-master-uuid',
        ));
        $this->hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $this->sessions->expects(self::never())->method('registerSession');
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::anything(), self::anything(), self::anything(), false, 'hello_ack_identity_mismatch');

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($this->masterKp),
            's1',
            'IMPOSTOR-uuid',
        ));

        self::assertNull($this->readProperty('sessionId'), 'Refused ack must not adopt the session');
    }

    /**
     * S-tunnel-012 (hub-tunnel-012): a VALIDLY SIGNED ack that names no
     * master identity (`master_hub_id` empty) is a ceremony failure, not a
     * silent skip of the bind. It used to complete with channelVerified=true
     * over a permanently unbound peer row — the invisible split posture in
     * which DATA offers were tolerated while admin_delegation refused.
     */
    public function testHelloAckWithEmptyMasterIdentityIsRefused(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            null,
        ));
        $this->hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $this->sessions->expects(self::never())->method('registerSession');
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::anything(), self::anything(), self::anything(), false, 'hello_ack_missing_master_identity');

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($this->masterKp),
            's1',
            '',
        ));

        self::assertNull($this->readProperty('sessionId'), 'Empty-identity ack must not adopt the session');
        self::assertFalse(
            (bool) $this->readProperty('channelVerified'),
            'Empty-identity ack must not verify the channel',
        );
    }

    /**
     * S-tunnel-012: the acceptance pin — DATA tolerance and
     * admin_delegation refusal can no longer diverge. An empty-identity ack
     * (signed by the REAL master key, so the old code completed the ceremony)
     * must leave the channel unverified, which drops the DATA frame at the
     * H-4 gate outright: no share offer is tolerated and no delegation is
     * refused-on-unbound either — both arms share one posture.
     */
    public function testEmptyIdentityAckCannotSplitDataToleranceFromDelegationRefusal(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            null,
        ));

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($this->masterKp),
            's1',
            '',
        ));
        self::assertFalse((bool) $this->readProperty('channelVerified'));

        $this->libraryShares->expects(self::never())->method('handleIncomingOffers');
        $this->adminDel->expects(self::never())->method('grant');
        $this->adminDel->expects(self::never())->method('revoke');
        $this->audit->expects(self::once())
            ->method('logFailedAuth')
            ->with('federation_data_frame_before_verification', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'shares' => [['peer_id' => 'master-hub-uuid', 'share_id' => 'sh-1']],
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * M-8 + H-4: a VALID signed ack binds the reported master identity and
     * the leaf registers its local mirror session under the DIALED peer id —
     * not via the old getConnectedPeers()[0] probe that found nothing while
     * the master row was still 'pending' (C-1(1)/H-2 bootstrap breakage).
     */
    public function testHelloAckBindsIdentityAndRegistersLocalSession(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            null,
        ));
        $this->hubRepo->expects(self::once())
            ->method('setPeerLeafHubId')
            ->with('peer-master-1', 'master-uuid-77');
        $this->sessions->expects(self::once())
            ->method('registerSession')
            ->with('peer-master-1')
            ->willReturn('local-sess-1');
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::anything(), self::anything(), self::anything(), true);

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($this->masterKp),
            'master-sess-9',
            'master-uuid-77',
        ));

        self::assertSame('master-sess-9', $this->readProperty('sessionId'));
        // Tear down the heartbeat timer the ack armed, so it cannot leak.
        $this->manager->disconnectFromMaster();
    }

    /**
     * H-4 leaf leg: after a verified ack the leaf must immediately answer
     * with HELLO_AUTH proving possession of ITS registered key over the
     * canonical {session_id, nonce, leaf_hub_id} string.
     */
    public function testVerifiedAckTriggersHelloAuthProofFromRegisteredKey(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            'master-uuid-77',
        ));
        $this->sessions->method('registerSession')->willReturn('local-sess-1');

        // Fake socket that records what the leaf sends.
        $sent = [];
        $conn = $this->createMock(AsyncTcpConnection::class);
        $conn->method('send')->willReturnCallback(
            static function (string $data) use (&$sent): bool {
                $sent[] = $data;
                return true;
            },
        );
        $property = new ReflectionProperty($this->manager, 'masterConnection');
        $property->setValue($this->manager, $conn);

        $ack = $this->signedAck(sodium_crypto_sign_secretkey($this->masterKp), 'master-sess-9', 'master-uuid-77');
        $this->invokeHandleHelloAck($ack);

        self::assertCount(1, $sent, 'Exactly one HELLO_AUTH frame expected');
        /** @var array<string, mixed> $auth */
        $auth = json_decode($sent[0], true, 4, JSON_THROW_ON_ERROR);
        self::assertSame('hub_hello_auth', $auth['type']);
        self::assertSame('own-leaf-id', $auth['leaf_hub_id']);
        self::assertSame('master-sess-9', $auth['session_id']);

        $leafPub = $this->leafKeyManager->getOrCreateKeyPair()['public'];
        self::assertTrue(FederationHandshake::verify(
            FederationHandshake::helloAuthCanonical(
                'master-sess-9',
                self::frameStringField($ack, 'nonce'),
                'own-leaf-id',
            ),
            self::frameStringField($auth, 'signature'),
            base64_encode($leafPub),
        ), 'The proof must verify against the registered public key of this leaf');

        self::assertTrue((bool) $this->readProperty('channelVerified'));
        $this->manager->disconnectFromMaster();
    }

    /**
     * Minors campaign M-HUB-11: a master claiming a protocol version this
     * build does not speak is refused on the FRAME law — before the proof
     * fields are even consulted — with the same loud close + audited refusal
     * + backoff every other ack refusal gets, and zero state adoption.
     */
    public function testHelloAckWithMismatchedProtocolVersionIsRefusedBeforeProof(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            'the-real-master-uuid',
        ));
        $this->hubRepo->expects(self::never())->method('setPeerLeafHubId');
        $this->sessions->expects(self::never())->method('registerSession');
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::anything(), self::anything(), self::anything(), false, 'protocol_version_mismatch');

        $ack = $this->signedAck(sodium_crypto_sign_secretkey($this->masterKp), 's1', 'the-real-master-uuid');
        $ack[FederationHandshake::PROTOCOL_VERSION_FIELD] = FederationHandshake::PROTOCOL_VERSION + 1;
        $this->invokeHandleHelloAck($ack);

        self::assertNull($this->readProperty('sessionId'), 'Mismatched-version ack must not adopt the session');
        self::assertFalse((bool) $this->readProperty('channelVerified'));
    }

    /**
     * Minors campaign M-HUB-11, positive leg: an ack explicitly carrying THIS
     * protocol version verifies and completes the ceremony exactly like the
     * legacy (field-absent) acks the other tests drive — presence must not
     * itself be treated as a disagreement.
     */
    public function testHelloAckWithMatchingProtocolVersionCompletesCeremony(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            'master-uuid-77',
        ));
        $this->sessions->method('registerSession')->willReturn('local-sess-1');
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with(self::anything(), self::anything(), self::anything(), true);

        $ack = $this->signedAck(sodium_crypto_sign_secretkey($this->masterKp), 'master-sess-9', 'master-uuid-77');
        $ack[FederationHandshake::PROTOCOL_VERSION_FIELD] = FederationHandshake::PROTOCOL_VERSION;
        $this->invokeHandleHelloAck($ack);

        self::assertSame('master-sess-9', $this->readProperty('sessionId'));
        $this->manager->disconnectFromMaster();
    }

    /**
     * Minors campaign M-HUB-11 wire pin: the leaf's `hub_hello` must carry
     * the negotiated protocol version on the wire (the master-side legacy
     * acceptance is pinned in FederationFrameHandlerTest).
     */
    public function testSendHubHelloCarriesProtocolVersionOnTheWire(): void
    {
        $this->hubRepo->method('getHubConfig')->willReturn([
            'id' => 'own-leaf-id',
            'name' => 'Leaf',
            'public_key' => 'leaf-pub-key',
        ]);

        /** @var list<string> $sent */
        $sent = [];
        $conn = $this->createMock(AsyncTcpConnection::class);
        $conn->method('send')->willReturnCallback(
            static function (string $data) use (&$sent): bool {
                $sent[] = $data;
                return true;
            },
        );
        $property = new ReflectionProperty($this->manager, 'masterConnection');
        $property->setValue($this->manager, $conn);

        $method = new ReflectionMethod($this->manager, 'sendHubHello');
        $method->invoke($this->manager, $this->hubRepo->getHubConfig());

        self::assertCount(1, $sent);
        /** @var array<string, mixed> $hello */
        $hello = json_decode($sent[0], true, 4, JSON_THROW_ON_ERROR);
        self::assertSame('hub_hello', $hello['type']);
        self::assertSame(
            FederationHandshake::PROTOCOL_VERSION,
            $hello[FederationHandshake::PROTOCOL_VERSION_FIELD] ?? null,
            'hub_hello must advertise the negotiated protocol version',
        );
    }

    // -------------------------------------- pre-verification DATA gate (H-4)

    /**
     * H-4 (leaf side): offers/revocations/admin-delegation payloads arriving
     * before the channel is verified are dropped and audited — admin
     * delegation in particular must NEVER grant from an unauthenticated
     * source. This IS the gate protecting handleAdminDelegation(): the
     * `!$this->channelVerified` guard opening handleDataFrame() is its only
     * entry point, and every delegation test below drives the payload through
     * handleDataFrame() (never by reflecting into the handler directly), so
     * all of them ride this same gate — the R17-07 validations only ever run
     * on a cryptographically verified channel.
     */
    public function testDataFrameBeforeVerificationIsRefused(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->adminDel->expects(self::never())->method('grant');
        $this->adminDel->expects(self::never())->method('revoke');
        $this->libraryShares->expects(self::never())->method('handleIncomingOffers');
        $this->audit->expects(self::once())
            ->method('logFailedAuth')
            ->with('federation_data_frame_before_verification', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'peer-master-1',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Gate-off control with a fully valid payload (R17-07 law): the wire
     * peer_id equals the channel's ceremony-bound hub uuid and the local user
     * probe resolves the user — the push is PROCESSED, and under the shipped
     * S-tunnel-011 consent posture "processed" means it lands as a pending
     * request stamped with the LOCAL channel peer row id, never the
     * frame-carried identity string, while the privilege table stays empty.
     *
     * (Pre-lane this leg asserted a direct `grant()` write. The law it pinned —
     * a validated payload reaches the store and the write carries the local row
     * id — is unchanged; only the destination table moved. The ungated
     * pass-through is not lost: it is the auto-consent arm below.)
     */
    public function testDataFrameAfterVerificationIsProcessed(): void
    {
        $requests = new InMemoryAdminDelegationRequestStore();
        $this->verifiedChannel($this->knownUsersProbe(), $requests);
        $this->boundPeerRow('master-hub-uuid');

        $this->adminDel->expects(self::never())->method('grant');
        $this->audit->expects(self::never())->method('logFailedAuth');
        $this->audit->expects(self::never())->method('logAdminDelegation');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));

        self::assertSame(
            'grant',
            $requests->pendingActionFor('peer-master-1', 'u-1'),
            'a validated push must land as an unanswered ask keyed by the LOCAL peer row id',
        );
    }

    /**
     * S-tunnel-011, the shipped default: an authentic grant is not a consented
     * grant. The payload clears all four R17-07 checks and STILL writes no
     * privilege row — the assertion is on the state a reader would consume
     * (`isUserAdminOnPeer`), not merely on which method the manager called, so
     * a future second write path cannot slip a privilege in under a green
     * `expects(never())`.
     */
    public function testAdminDelegationGrantWithoutConsentWritesNoPrivilege(): void
    {
        $delegations = new InMemoryAdminDelegationStore();
        $requests = new InMemoryAdminDelegationRequestStore();
        $audit = new RecordingAuditLogger();
        $this->manager = $this->managerWithDelegationSinks($delegations, $requests, $audit);
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        self::assertFalse(
            $delegations->isUserAdminOnPeer('peer-master-1', 'u-1'),
            'precondition: this hub holds no delegation for the pair',
        );

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));

        self::assertFalse(
            $delegations->isUserAdminOnPeer('peer-master-1', 'u-1'),
            'the privilege-bearing table an authorization decision reads must be untouched',
        );
        self::assertSame(0, $delegations->activeCount(), 'no delegation row of any shape');
        self::assertSame([], $delegations->grantCalls, 'and none via the grant door either');
        self::assertSame(1, $requests->pendingCount(), 'the ask is what landed instead');
        self::assertSame([], $audit->failedAuthReasons(), 'a pending request is not a refusal');
        self::assertSame(
            [['peer_id' => 'peer-master-1', 'user_id' => 'u-1', 'requested_action' => 'grant']],
            $audit->requestedLines,
            'the ask is audited under the LOCAL peer row id',
        );
    }

    /**
     * The operator's explicit opt-in is the ONLY door from a peer's push to a
     * privilege row without a local decision, and it restores the pre-lane
     * write exactly (direct grant + the 'grant' audit line, no request row).
     */
    public function testAdminDelegationAutoConsentOptInWritesThePrivilegeDirectly(): void
    {
        $delegations = new InMemoryAdminDelegationStore();
        $requests = new InMemoryAdminDelegationRequestStore();
        $audit = new RecordingAuditLogger();
        $this->manager = $this->managerWithDelegationSinks(
            $delegations,
            $requests,
            $audit,
            static fn (): bool => true,
        );
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));

        self::assertTrue($delegations->isUserAdminOnPeer('peer-master-1', 'u-1'));
        self::assertSame(0, $requests->pendingCount(), 'an auto-consented grant never queues an ask');
        self::assertSame(
            [['peer_id' => 'peer-master-1', 'user_id' => 'u-1', 'action' => 'grant']],
            $audit->delegationLines,
        );
    }

    /**
     * The consent flag is a LEAF fact, never a frame field: a payload that
     * carries its own `auto_consent` (or any other truthy key) still cannot
     * open the door — the resolver is the only input the gate reads.
     */
    public function testAdminDelegationFrameCannotTalkPastTheConsentGate(): void
    {
        $delegations = new InMemoryAdminDelegationStore();
        $requests = new InMemoryAdminDelegationRequestStore();
        $audit = new RecordingAuditLogger();
        $this->manager = $this->managerWithDelegationSinks(
            $delegations,
            $requests,
            $audit,
            static fn (): bool => false,
        );
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
            'auto_consent' => true,
            'consent' => 'granted',
        ], JSON_THROW_ON_ERROR));

        self::assertFalse($delegations->isUserAdminOnPeer('peer-master-1', 'u-1'));
        self::assertSame(1, $requests->pendingCount());
    }

    /**
     * Fail-closed wiring law, sibling of the `localUserProbe` one below: a
     * construction site that forgets the request store must NOT fall back to
     * the ungated write. "Nowhere honest to put the ask" means no privilege,
     * with its own audit reason.
     */
    public function testAdminDelegationFailsClosedWhenConsentStoreUnwired(): void
    {
        $delegations = new InMemoryAdminDelegationStore();
        $audit = new RecordingAuditLogger();
        $this->manager = $this->managerWithDelegationSinks($delegations, null, $audit);
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));

        self::assertFalse($delegations->isUserAdminOnPeer('peer-master-1', 'u-1'));
        self::assertSame(0, $delegations->activeCount());
        self::assertSame(
            ['admin_delegation_consent_store_unwired'],
            $audit->failedAuthReasons(),
        );
        self::assertSame([], $audit->requestedLines, 'nothing was recorded, so nothing is audited as asked');
    }

    /**
     * A RE-_PUSH for the same (peer, user) pair refreshes the one ask rather
     * than stacking a second — the ask is about a pair, not about an event, and
     * a UI listing pending asks must not show the same request twice.
     */
    public function testAdminDelegationRePushRefreshesTheSinglePendingAsk(): void
    {
        $delegations = new InMemoryAdminDelegationStore();
        $requests = new InMemoryAdminDelegationRequestStore();
        $audit = new RecordingAuditLogger();
        $this->manager = $this->managerWithDelegationSinks($delegations, $requests, $audit);
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        $payload = json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR);
        $this->invokeHandleDataFrame($payload);
        $this->invokeHandleDataFrame($payload);

        self::assertSame(1, $requests->pendingCount());
        self::assertSame(0, $delegations->activeCount());
        self::assertCount(2, $audit->requestedLines, 'each push is its own auditable event');
    }

    /**
     * The asymmetry clause: a WITHDRAWAL is never consent-gated, because a gate
     * that could block a removal is the attack. The revoke leg therefore still
     * lands immediately on a verified channel — and it carries away the pending
     * ask, so a master's "take it back" can never be answered by a stale
     * "grant" applied afterwards.
     */
    public function testAdminDelegationRevokeLandsImmediatelyAndDropsThePendingAsk(): void
    {
        $delegations = new InMemoryAdminDelegationStore();
        $delegations->grant('d-1', 'peer-master-1', 'u-1');
        $requests = new InMemoryAdminDelegationRequestStore();
        $requests->recordRequest('r-1', 'peer-master-1', 'u-1', 'grant');
        $audit = new RecordingAuditLogger();
        $this->manager = $this->managerWithDelegationSinks($delegations, $requests, $audit);
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'revoke',
        ], JSON_THROW_ON_ERROR));

        self::assertFalse($delegations->isUserAdminOnPeer('peer-master-1', 'u-1'), 'the privilege is gone');
        self::assertSame(['d-1'], $delegations->revokeCalls);
        self::assertSame(0, $requests->pendingCount(), 'the ask went with it');
        self::assertSame([], $audit->failedAuthReasons());
        self::assertSame(
            [['peer_id' => 'peer-master-1', 'user_id' => 'u-1', 'action' => 'revoke']],
            $audit->delegationLines,
        );
    }

    /**
     * A withdrawal with no privilege row still removes a pending ask: the
     * master's word is "this pair must not hold a delegation", and leaving an
     * unanswered grant standing would let a later confirm contradict it.
     */
    public function testAdminDelegationRevokeDropsAPendingAskWithNothingToRevoke(): void
    {
        $delegations = new InMemoryAdminDelegationStore();
        $requests = new InMemoryAdminDelegationRequestStore();
        $requests->recordRequest('r-1', 'peer-master-1', 'u-1', 'grant');
        $audit = new RecordingAuditLogger();
        $this->manager = $this->managerWithDelegationSinks($delegations, $requests, $audit);
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'revoke',
        ], JSON_THROW_ON_ERROR));

        self::assertSame(0, $requests->pendingCount());
        self::assertSame([], $delegations->revokeCalls, 'nothing active to soft-revoke');
        self::assertSame([], $audit->delegationLines, 'and therefore no effect line');
    }

    // --------------------------------- admin delegation validation (R17-07)

    /**
     * A signed frame from a DIFFERENT authenticated channel could still name
     * the wrong peer space — the wire peer_id must equal THIS channel's bound
     * hub identity (learned from the verified HELLO_ACK ceremony) or the
     * payload is refused with zero writes.
     */
    public function testAdminDelegationWirePeerIdMustMatchBoundChannelIdentity(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->boundPeerRow('master-hub-uuid');

        $this->adminDel->expects(self::never())->method('grant');
        $this->adminDel->expects(self::never())->method('revoke');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_peer_id_mismatch', [
                'peer_id' => 'peer-master-1',
                'bound_hub_id' => 'master-hub-uuid',
                'wire_peer_id' => 'OTHER-hub-uuid',
            ]);

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'OTHER-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The user_id column has no FK — validation is the only thing keeping
     * dangling privilege rows out of the table. Unknown local user → refused.
     */
    public function testAdminDelegationUnknownLocalUserIsRefused(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->boundPeerRow('master-hub-uuid');

        $this->adminDel->expects(self::never())->method('grant');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_unknown_user', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'ghost-not-in-users',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Privilege writes refuse an UNBOUND channel identity outright (stricter
     * than the M-5 offer rebase's tolerate-unbound posture): a completed
     * ceremony always persists the binding, so an unbound row here is an
     * anomalous state, not a bootstrap race.
     */
    public function testAdminDelegationUnboundChannelIdentityIsRefused(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->boundPeerRow('');

        $this->adminDel->expects(self::never())->method('grant');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_no_bound_peer', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The dialed peer row vanished from under a live channel — there is no
     * local FK target, so nothing may be written.
     */
    public function testAdminDelegationMissingPeerRowIsRefused(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->hubRepo->method('getPeerById')->willReturn(null);

        $this->adminDel->expects(self::never())->method('grant');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_no_bound_peer', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * No dialed peer at all (masterPeerId never captured): the refusal must
     * fire without touching the repository — an unauthenticated channel space
     * has no row to bind to.
     */
    public function testAdminDelegationWithoutDialedPeerIsRefused(): void
    {
        $this->manager = $this->managerWithUserProbe($this->knownUsersProbe());
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);

        $this->hubRepo->expects(self::never())->method('getPeerById');
        $this->adminDel->expects(self::never())->method('grant');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_no_bound_peer', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Fail-closed wiring law: a construction site that forgets the
     * localUserProbe must NOT silently regain the pre-lane dangling-row write
     * path — every delegation is refused under its own audit reason. (Rides
     * the DEFAULT manager, built without the probe in setUp.)
     */
    public function testAdminDelegationFailsClosedWhenUserProbeUnwired(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
        $this->boundPeerRow('master-hub-uuid');

        $this->adminDel->expects(self::never())->method('grant');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_user_probe_unwired', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    public function testAdminDelegationUnknownActionIsRefused(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->boundPeerRow('master-hub-uuid');

        $this->adminDel->expects(self::never())->method('grant');
        $this->adminDel->expects(self::never())->method('revoke');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_unknown_action', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'demote',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Shape failures that USED to drop silently (pre-R17-07) are now audited:
     * a non-string user_id reaches the handler via handleDataFrame's isset()
     * dispatch and must refuse with admin_delegation_missing_fields.
     */
    public function testAdminDelegationMissingFieldsAreRefusedAndAudited(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->hubRepo->expects(self::never())->method('getPeerById');

        $this->adminDel->expects(self::never())->method('grant');
        $this->audit->expects(self::once())->method('logFailedAuth')
            ->with('admin_delegation_missing_fields', self::anything());

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 1066,
            'peer_id' => 'master-hub-uuid',
            'action' => 'grant',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Revoke rides the same validation chain; the row it soft-revokes is the
     * one stamped with the LOCAL channel peer id (what grant writes), and the
     * audit carries the local id too.
     */
    public function testAdminDelegationRevokeMatchesRowStampedWithLocalChannelId(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->boundPeerRow('master-hub-uuid');

        $this->adminDel->expects(self::once())->method('getActiveDelegationsForUser')
            ->with('u-1')
            ->willReturn([['id' => 'd-1', 'peer_id' => 'peer-master-1', 'user_id' => 'u-1']]);
        $this->adminDel->expects(self::once())->method('revoke')->with('d-1');
        $this->audit->expects(self::never())->method('logFailedAuth');
        $this->audit->expects(self::once())->method('logAdminDelegation')
            ->with('peer-master-1', 'u-1', 'revoke');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'revoke',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * A delegation row from another peer's id-space must never be revoked by
     * THIS channel's frame — the match is against the channel's local row id.
     */
    public function testAdminDelegationRevokeIgnoresRowsOfOtherPeerSpace(): void
    {
        $this->verifiedChannel($this->knownUsersProbe());
        $this->boundPeerRow('master-hub-uuid');

        $this->adminDel->method('getActiveDelegationsForUser')
            ->willReturn([['id' => 'd-9', 'peer_id' => 'some-other-peer', 'user_id' => 'u-1']]);
        $this->adminDel->expects(self::never())->method('revoke');
        $this->audit->expects(self::never())->method('logAdminDelegation');

        $this->invokeHandleDataFrame(json_encode([
            'user_id' => 'u-1',
            'peer_id' => 'master-hub-uuid',
            'action' => 'revoke',
        ], JSON_THROW_ON_ERROR));
    }

    // --------------------------------------------------- offer rebasing (M-5)

    public function testOfferWithoutDialedPeerIsDropped(): void
    {
        // No dialed peer id: the caller's hoist yields a null row and the
        // rebase refuses — the same posture as the old per-share lookup miss.
        self::assertNull($this->rebase(['id' => 'o1', 'peer_id' => 'x', 'library_id' => 'l1'], null));
    }

    public function testOfferRebasesToMasterPeerLocalRowId(): void
    {
        $this->setMasterPeerId('peer-master-1');

        $out = $this->rebase(
            ['id' => 'o1', 'peer_id' => 'master-uuid', 'library_id' => 'l1'],
            $this->masterPeerRowForRebase('master-uuid'),
        );

        self::assertNotNull($out);
        self::assertSame('peer-master-1', $out['peer_id']);
    }

    public function testOfferWithContradictingWirePeerIdIsDropped(): void
    {
        $this->setMasterPeerId('peer-master-1');

        self::assertNull($this->rebase(
            ['id' => 'o1', 'peer_id' => 'OTHER-uuid', 'library_id' => 'l1'],
            $this->masterPeerRowForRebase('master-uuid'),
        ));
    }

    /**
     * hub-tunnel-010 leg 2 (finding hub-tunnel-030) — THE QUERY-COUNT PIN.
     *
     * Pre-fix, `rebaseOfferIdentity()` ran `$this->hubRepo->getPeerById()`
     * INSIDE the share loop, so a frame carrying N offers paid N peer-row
     * SELECTs (the master sink already read once). The cure hoists the read
     * to the frame. The observable is the call count on the repository
     * seam: 5 shares must still mean exactly ONE getPeerById().
     */
    public function testMultiShareFrameReadsThePeerRowOnceNotOncePerShare(): void
    {
        $this->verifiedChannel();

        $peerReads = 0;
        $this->hubRepo->method('getPeerById')->willReturnCallback(
            function (string $id) use (&$peerReads): array {
                $peerReads++;

                return $this->masterPeerRowForRebase('master-hub-uuid');
            },
        );

        $captured = null;
        $this->libraryShares->expects(self::once())
            ->method('handleIncomingOffers')
            ->willReturnCallback(static function (array $offers) use (&$captured): void {
                $captured = $offers;
            });
        $this->audit->expects(self::never())->method('logFailedAuth');

        $shares = [];
        for ($i = 0; $i < 5; $i++) {
            $shares[] = [
                'id' => sprintf('aaaaaaaa-1111-4222-8333-%012d', $i),
                'peer_id' => 'master-hub-uuid',
                'library_id' => sprintf('cccccccc-1111-4222-8333-%012d', $i),
                'library_name' => 'Library ' . $i,
                'permission' => 'read',
            ];
        }

        $this->invokeHandleDataFrame(json_encode(['shares' => $shares], JSON_THROW_ON_ERROR));

        self::assertSame(
            1,
            $peerReads,
            'a 5-share frame must read the peer row ONCE — N shares must not mean N peer-row SELECTs',
        );
        self::assertIsArray($captured, 'the frame must hand the sink its offers in one batch');
        self::assertCount(5, $captured, 'all five entries survive the rebase');
        foreach ($captured as $offer) {
            self::assertSame('peer-master-1', $offer['peer_id'], 'M-5: local FK, never the wire id');
        }
    }

    /**
     * hub-tunnel-010 leg 1 (leaf sink): an over-cap shares[] frame is
     * dropped WHOLE and audited — under the SAME event name the master
     * sink emits, and the drop covers the frame's other legs (the
     * revocation riding the same payload must not run either).
     */
    public function testOverCapDataFrameIsDroppedAndAuditedOnTheLeafSide(): void
    {
        $this->verifiedChannel();
        $this->hubRepo->method('getPeerById')->willReturn($this->masterPeerRowForRebase('master-hub-uuid'));

        $this->libraryShares->expects(self::never())->method('handleIncomingOffers');
        $this->libraryShares->expects(self::never())->method('deleteIncomingOffer');
        $this->audit->expects(self::once())
            ->method('logFailedAuth')
            ->with('federation_data_frame_shares_over_cap', self::callback(
                static fn (array $c): bool => ($c['share_count'] ?? null) === 257,
            ));

        $this->invokeHandleDataFrame(json_encode([
            'shares' => $this->shareEntries(FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME + 1),
            // The revocation leg rides the same payload: a whole-frame drop
            // must refuse it too, or "drop the frame" would be a lie.
            'share_id' => 'dddddddd-1111-4222-8333-444444444444',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The cap boundary, leaf side: a frame AT the cap passes (the cap is a
     * ceiling, not a target) — zero refusals, one batched upsert of every
     * entry.
     */
    public function testAtCapDataFramePassesTheLeafGate(): void
    {
        $this->verifiedChannel();
        $this->hubRepo->method('getPeerById')->willReturn($this->masterPeerRowForRebase('master-hub-uuid'));

        $batches = [];
        $this->libraryShares->expects(self::once())
            ->method('handleIncomingOffers')
            ->willReturnCallback(static function (array $offers) use (&$batches): void {
                $batches[] = count($offers);
            });
        $this->audit->expects(self::never())->method('logFailedAuth');

        $this->invokeHandleDataFrame(json_encode(
            ['shares' => $this->shareEntries(FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME)],
            JSON_THROW_ON_ERROR,
        ));

        self::assertSame(
            [FederationFrameHandler::MAX_SHARE_ENTRIES_PER_DATA_FRAME],
            $batches,
            'an at-cap frame must be accepted as ONE batch of exactly the cap',
        );
    }

    /**
     * hub-tunnel-010 leg 3 (leaf sink): the multi-share frame reaches the
     * repository as ONE batched call, not one call per entry.
     */
    public function testMultiShareFrameIsUpsertedAsOneBatchOnTheLeafSide(): void
    {
        $this->verifiedChannel();
        $this->hubRepo->method('getPeerById')->willReturn($this->masterPeerRowForRebase('master-hub-uuid'));

        $this->libraryShares->expects(self::exactly(1))->method('handleIncomingOffers');
        $this->libraryShares->expects(self::never())->method('handleIncomingOffer');

        $this->invokeHandleDataFrame(json_encode(
            ['shares' => $this->shareEntries(3)],
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * @return list<array<string, string>>
     */
    private function shareEntries(int $count): array
    {
        $shares = [];
        for ($i = 0; $i < $count; $i++) {
            $shares[] = [
                'id' => sprintf('aaaaaaaa-1111-4222-8333-%012d', $i),
                'peer_id' => 'master-hub-uuid',
                'library_id' => sprintf('cccccccc-1111-4222-8333-%012d', $i),
                'library_name' => 'Library ' . $i,
                'permission' => 'read',
            ];
        }

        return $shares;
    }

    /**
     * Master peer row in the shape the rebase reads (local row id + the
     * ceremony-bound hub uuid).
     *
     * @return array<string, mixed>
     */
    private function masterPeerRowForRebase(string $boundHubId): array
    {
        return [
            'id' => 'peer-master-1',
            'leaf_hub_id' => $boundHubId,
        ];
    }

    /**
     * @param array<string, mixed>      $offer
     * @param array<string, mixed>|null $masterPeer The row the FRAME handler
     *        hoists (hub-tunnel-010: one read per frame, passed down).
     *
     * @return array<string, mixed>|null
     */
    private function rebase(array $offer, ?array $masterPeer): ?array
    {
        $method = new ReflectionMethod($this->manager, 'rebaseOfferIdentity');

        /** @var array<string, mixed>|null $result */
        $result = $method->invoke($this->manager, $offer, $masterPeer);
        return $result;
    }

    // ------------------------------------------------ reconnect guard (M-7)

    /**
     * M-7 regression: after a deliberate disconnect, scheduleReconnect must
     * refuse to arm — the close its own onClose handler sees may no longer
     * resurrect the link the operator dropped.
     */
    public function testDeliberateDisconnectSuppressesReconnect(): void
    {
        $this->manager->disconnectFromMaster();

        $schedule = new ReflectionMethod($this->manager, 'scheduleReconnect');
        $schedule->invoke($this->manager);

        self::assertFalse((bool) $this->readProperty('reconnectScheduled'));
        self::assertTrue((bool) $this->readProperty('intentionalDisconnect'));
    }

    // ------------------------------------------- text/binary frame routing (E2E-found)

    /**
     * hub-tunnel-028 (S-tunnel-052): the leaf binary arm drains EVERY
     * complete frame batched into one WS message, the twin of the relay-side
     * L-3 law (ClientConnection/Tunnel) and of the master-side federation
     * arm. Pre-fix the leaf ran a single decode() per message, so the second
     * frame of a batch stranded in the decoder buffer until the next message
     * arrived — invisible only while senders kept the undocumented
     * one-frame-per-message invariant.
     *
     * The observable is the H-4 pre-verification DATA refusal: an UNVERIFIED
     * channel audits every DATA frame it reaches, so a two-frame batch must
     * produce exactly two refusals. Pre-fix: one refusal, one stranded frame.
     */
    public function testBatchedBinaryFramesDrainFully(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->audit->expects(self::exactly(2))
            ->method('logFailedAuth')
            ->with('federation_data_frame_before_verification', self::anything());

        $encoder = new FrameEncoder();
        $batch = $encoder->encodeFederation(RelayFrameType::DATA, 0, '{"n":1}')
            . $encoder->encodeFederation(RelayFrameType::DATA, 0, '{"n":2}');

        $binary = new ReflectionMethod($this->manager, 'handleBinaryFrame');
        $binary->invoke($this->manager, $batch);

        $decoder = (new ReflectionProperty($this->manager, 'decoder'))->getValue($this->manager);
        self::assertInstanceOf(FrameDecoder::class, $decoder);
        self::assertSame(
            0,
            $decoder->getBufferSize(),
            'the whole batch must be consumed — residue in the buffer is the stall this finding names',
        );
    }

    /**
     * Regression pin from the real-TLS E2E: the leaf's ONLY text-frame entry
     * point is isTextFrame, and its pre-fix form (`json_decode` assoc=false +
     * array-or-scalar acceptance) classified EVERY JSON-object payload —
     * including the master's hub_hello_ack — as binary, because an object
     * decodes to a stdClass. The whole :8805 leaf handshake was dead on real
     * sockets and invisible to reflection-driven tests. These pins hold the
     * dispatch law itself, without needing a socket.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function frameClassificationProvider(): array
    {
        // Hand-built rather than json_encode: the payload's exact shape is
        // the fixture here, and the literal keeps the provider string-typed.
        $ack = '{"type":"hub_hello_ack","session_id":"sess-1","master_hub_id":"master-1",'
            . '"capabilities":["library_shares","relay"],"nonce":"n","signature":"s"}';

        return [
            'handshake ack object is TEXT' => [$ack, true],
            'bare object is TEXT' => ['{"type":"x"}', true],
            'array is TEXT' => ['[1,2,3]', true],
            'empty payload is BINARY' => ['', false],
            'scalar json is BINARY' => ['5', false],
            'seq-zero DATA frame is BINARY' => ["\x00\x00\x00\x00\x05payload", false],
            'random binary is BINARY' => ["\x01\x02\x7bnot json\x7b", false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('frameClassificationProvider')]
    public function testIsTextFrameRoutesObjectsToTheTextPath(string $payload, bool $expectedText): void
    {
        $method = new ReflectionMethod($this->manager, 'isTextFrame');

        self::assertSame($expectedText, $method->invoke($this->manager, $payload));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function masterPeerRow(string $publicKeyB64, ?string $leafHubId): array
    {
        return [
            'id' => 'peer-master-1',
            'name' => 'Master',
            'leaf_hub_id' => $leafHubId,
            'public_key' => $publicKeyB64,
        ];
    }

    /**
     * Build a HELLO_ACK array whose signature is made over the canonical
     * string with $secret64 — pass a foreign secret to forge.
     *
     * @return array<string, mixed>
     */
    private function signedAck(string $secret64, string $sessionId, string $masterHubId): array
    {
        $nonce = FederationHandshake::newNonce();

        return [
            'type' => 'hub_hello_ack',
            'session_id' => $sessionId,
            'master_hub_id' => $masterHubId,
            'role' => 'master',
            'nonce' => $nonce,
            'signature' => FederationHandshake::sign(
                FederationHandshake::helloAckCanonical($sessionId, $masterHubId, $nonce),
                $secret64,
            ),
        ];
    }

    private function setMasterPeerId(string $peerId): void
    {
        $property = new ReflectionProperty($this->manager, 'masterPeerId');
        $property->setValue($this->manager, $peerId);
    }

    /**
     * Rebuild the manager with the R17-07 localUserProbe seam and bring it to
     * the post-ceremony state: dialed master peer id captured + channel
     * verified. Order matters — the rebuild must precede the state stamps
     * because the reflection targets live on $this->manager.
     *
     * @param (callable(string): bool)|null $userProbe null = unwired (fail-closed path)
     * @param FederationAdminDelegationRequestRepository|null $requests
     *        S-tunnel-011 pending-ask store; null = the fail-closed arm. Every
     *        pre-lane caller passes nothing, so the delegation legs that only
     *        pin a refusal (unknown user, peer-id mismatch, ...) need no edit —
     *        they refuse long before the gate, and the ones that reach it are
     *        the legs above that name their store explicitly.
     */
    private function verifiedChannel(
        ?callable $userProbe = null,
        ?FederationAdminDelegationRequestRepository $requests = null,
    ): void {
        $this->manager = $this->managerWithUserProbe($userProbe, null, $requests);
        $this->setMasterPeerId('peer-master-1');
        $property = new ReflectionProperty($this->manager, 'channelVerified');
        $property->setValue($this->manager, true);
    }

    /**
     * Stub the dialed master peer row with the given ceremony-bound hub
     * identity ('' = unbound) — the same row shape handleHelloAck worked on.
     */
    private function boundPeerRow(string $boundHubId): void
    {
        $this->hubRepo->method('getPeerById')->willReturn([
            'id' => 'peer-master-1',
            'name' => 'Master',
            'leaf_hub_id' => $boundHubId,
            'public_key' => base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
        ]);
    }

    /**
     * Probe resolving exactly the local account 'u-1' (the fixture user id the
     * delegation payloads carry).
     *
     * @return callable(string): bool
     */
    private function knownUsersProbe(): callable
    {
        return static fn (string $userId): bool => $userId === 'u-1';
    }

    /**
     * @param (callable(string): bool)|null $probe 8th/9th positional seams:
     *        tls probe stays null, the R17-07 user probe is the subject.
     * @param (callable(): bool)|null $consentResolver 11th seam (S-tunnel-011).
     * @param FederationAdminDelegationRequestRepository|null $requests 12th seam.
     */
    private function managerWithUserProbe(
        ?callable $probe,
        ?callable $consentResolver = null,
        ?FederationAdminDelegationRequestRepository $requests = null,
    ): FederationPeerManager {
        return new FederationPeerManager(
            $this->hubRepo,
            $this->sessions,
            $this->libraryShares,
            $this->adminDel,
            $this->audit,
            $this->leafKeyManager,
            null,
            null,
            $probe,
            null,
            $consentResolver,
            $requests,
        );
    }

    /**
     * Rebuild the manager on the row-holding delegation doubles (S-tunnel-011).
     *
     * The three seams a consent decision is made of — the privilege store, the
     * pending-request store, the audit trail — are swapped together so a leg
     * can read the END STATE of both tables plus the trail, which is the only
     * way to assert "nothing was granted" as a fact about the database rather
     * than about which method the manager happened to call.
     *
     * The R17-07 `localUserProbe` is wired to resolve 'u-1' (the fixture's
     * local user) because the consent gate sits AFTER that check; a leg that
     * never gets the user resolved never reaches the gate at all.
     *
     * @param FederationAdminDelegationRequestRepository|null $requests null = the fail-closed arm
     * @param (callable(): bool)|null $consentResolver null = gated (shipped default)
     */
    private function managerWithDelegationSinks(
        FederationAdminDelegationRepository $delegations,
        ?FederationAdminDelegationRequestRepository $requests,
        AuditLogger $audit,
        ?callable $consentResolver = null,
    ): FederationPeerManager {
        $knownUsers = $this->knownUsersProbe();

        return new FederationPeerManager(
            $this->hubRepo,
            $this->sessions,
            $this->libraryShares,
            $delegations,
            $audit,
            $this->leafKeyManager,
            null,
            null,
            $knownUsers,
            null,
            $consentResolver,
            $requests,
        );
    }

    private function readProperty(string $name): mixed
    {
        $property = new ReflectionProperty($this->manager, $name);

        return $property->getValue($this->manager);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function invokeHandleHelloAck(array $msg): void
    {
        $method = new ReflectionMethod($this->manager, 'handleHelloAck');
        $method->invoke($this->manager, $msg);
    }

    private function invokeHandleDataFrame(string $payload): void
    {
        $method = new ReflectionMethod($this->manager, 'handleDataFrame');
        $method->invoke($this->manager, $payload);
    }

    /**
     * Attach a fake master socket whose send() answers with a fixed verdict,
     * stamped as the worker-owner's live VERIFIED link.
     *
     * Review hub__asphp law rotation (disclosed): the old push site checked
     * only `masterConnection !== null`, so the old fixture set only the
     * socket. Outbound pushes now ride the same H-4 verified channel the
     * inbound gate enforces — an unverified fixture must (and separately
     * does, in FederationLeafLinkOwnershipTest) get refused, so reaching the
     * send verdict requires the stamp. The M-HUB-01 verdict law these tests
     * pin is otherwise untouched.
     */
    private function attachSendVerdictConnection(?bool $verdict): void
    {
        $conn = $this->createMock(AsyncTcpConnection::class);
        $conn->method('send')->willReturn($verdict);
        $property = new ReflectionProperty($this->manager, 'masterConnection');
        $property->setValue($this->manager, $conn);
        $verified = new ReflectionProperty($this->manager, 'channelVerified');
        $verified->setValue($this->manager, true);
    }

    /**
     * M-HUB-01: a refused leaf→master send (Workerman false: closed socket
     * or full send buffer) is COUNTED — before the cure all six push sites
     * discarded the verdict and the loss was invisible.
     */
    public function testRefusedMasterSendIsCounted(): void
    {
        $this->attachSendVerdictConnection(false);

        self::assertFalse($this->manager->pushLibraryShareRevoked('share-uuid-1'));

        self::assertSame(1, $this->manager->getDroppedOutboundFrames());
    }

    /**
     * M-HUB-01: the null verdict is BUFFERED (arrives or the link dies
     * later) — counting it would cry wolf at ordinary backpressure.
     */
    public function testBufferedNullSendVerdictIsNotCounted(): void
    {
        $this->attachSendVerdictConnection(null);

        // Buffered (null verdict): the frame was TAKEN — the push's own bool
        // says so, the counter stays silent (backpressure is not loss).
        self::assertTrue($this->manager->pushLibraryShareRevoked('share-uuid-1'));

        self::assertSame(0, $this->manager->getDroppedOutboundFrames());
    }

    /**
     * M-HUB-01: the count accumulates across frame kinds (offer + revoke
     * both refused = 2) so an operator sees total loss, not just the last.
     */
    public function testDropCounterAccumulatesAcrossFrameKinds(): void
    {
        $this->attachSendVerdictConnection(false);
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);

        $this->manager->pushLibraryShare('share-uuid-1', 'lib-1', 'Movies', 'read');
        $this->manager->pushLibraryShareRevoked('share-uuid-1');

        self::assertSame(2, $this->manager->getDroppedOutboundFrames());
    }

    /**
     * Stamp the ack-timeout timer slot as if connectToMaster()'s one-shot
     * were armed (the production arm lives at :1440-era; reflection keeps the
     * test off the real dial path).
     */
    private function stampAckTimeoutTimer(?int $id): void
    {
        $property = new ReflectionProperty($this->manager, 'ackTimeoutTimerId');
        $property->setValue($this->manager, $id);
    }

    /**
     * SH-048 (review hub__asphp #2): a HELLO_ACK that arrives while the hub
     * config cannot be read must NOT disarm the M-6 reaper. The old
     * handleHelloAck() cancelled the ack timeout as its FIRST statement, so
     * both silent gates below (config miss, dial-less ack) could leave the
     * link permanently half-open: TCP up, no session, no heartbeat, no
     * timer — exactly the zombie class the timer exists to reap, and
     * isConnected() kept reporting it live to the admin surfaces. The cure
     * cancels only at ceremony success, so the one-shot now closes the link
     * and rejoins the reconnect ladder.
     */
    public function testHubConfigMissKeepsAckTimeoutArmed(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(null);

        $conn = $this->createMock(AsyncTcpConnection::class);
        $conn->expects(self::never())->method('close');
        $property = new ReflectionProperty($this->manager, 'masterConnection');
        $property->setValue($this->manager, $conn);

        $this->stampAckTimeoutTimer(4242);

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($this->masterKp),
            'unbound-session',
            'master-uuid-miss',
        ));

        self::assertSame(4242, $this->readProperty('ackTimeoutTimerId'));
        self::assertNull($this->readProperty('sessionId'));
    }

    /**
     * SH-048, dial-less arm: an ack that belongs to no dial keeps the reaper
     * armed too (audited refusal, socket left for the timeout — the audit
     * false-row stays pinned as shipped law).
     */
    public function testDiallessAckKeepsAckTimeoutArmed(): void
    {
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->audit->expects(self::once())
            ->method('logHubConnect')
            ->with('own-leaf-id', 'master', 'master-uuid-dialless', false);

        $conn = $this->createMock(AsyncTcpConnection::class);
        $conn->expects(self::never())->method('close');
        $property = new ReflectionProperty($this->manager, 'masterConnection');
        $property->setValue($this->manager, $conn);

        $this->stampAckTimeoutTimer(777);

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($this->masterKp),
            'unbound-session',
            'master-uuid-dialless',
        ));

        self::assertSame(777, $this->readProperty('ackTimeoutTimerId'));
        self::assertNull($this->readProperty('sessionId'));
    }

    /**
     * The other half of the SH-048 law: ceremony success DOES release the
     * reaper (deterministic slot free — failHelloTimeout()'s own guard would
     * no-op a late tick, but the armed-until-fire state must not linger).
     */
    public function testCeremonySuccessCancelsAckTimeout(): void
    {
        $this->setMasterPeerId('peer-master-1');
        $this->hubRepo->method('getHubConfig')->willReturn(['id' => 'own-leaf-id']);
        $this->hubRepo->method('getPeerById')->with('peer-master-1')->willReturn($this->masterPeerRow(
            base64_encode(sodium_crypto_sign_publickey($this->masterKp)),
            null,
        ));
        $this->sessions->method('registerSession')->willReturn('local-sess-1');

        $this->stampAckTimeoutTimer(555);

        $this->invokeHandleHelloAck($this->signedAck(
            sodium_crypto_sign_secretkey($this->masterKp),
            'master-sess-9',
            'master-uuid-77',
        ));

        self::assertSame('master-sess-9', $this->readProperty('sessionId'));
        self::assertNull($this->readProperty('ackTimeoutTimerId'));
        $this->manager->disconnectFromMaster();
    }

    /**
     * SH-048 (#3): the heartbeat mirror write may stay fail-soft, but a
     * persistently-failing mirror must not be silent either — the class law
     * counts and logs refusals. Warning fires on the FIRST consecutive
     * failure and every 20th tick (~5 min at the 15 s cadence); one success
     * resets the ledger so the next first-failure warns again.
     */
    public function testHeartbeatMirrorWriteFailuresWarnThrottled(): void
    {
        $this->attachSendVerdictConnection(true);
        $this->setMasterPeerId('peer-master-1');
        $logFile = $this->startFileLogger();

        $calls = 0;
        $this->sessions->method('touchHeartbeatByPeerId')->willReturnCallback(
            static function (string $peerId) use (&$calls): bool {
                $calls++;
                if ($calls <= 20 || $calls === 22) {
                    throw new \RuntimeException('db down');
                }
                return true;
            },
        );

        $method = new ReflectionMethod($this->manager, 'sendHeartbeat');
        try {
            for ($i = 0; $i < 22; $i++) {
                $method->invoke($this->manager);
            }

            // Failures #1 and #20 warn; #21 succeeds (ledger reset); #22 is a
            // NEW first-failure and warns again. 1..19 stay quiet.
            $log = (string) file_get_contents($logFile);
            self::assertSame(22, $calls);
            self::assertSame(
                3,
                substr_count($log, 'local heartbeat mirror write failed'),
                'Expected exactly warn-at-1, warn-at-20, warn-again-after-reset',
            );
            self::assertStringContainsString('db down', $log);
        } finally {
            $this->stopFileLogger($logFile);
        }
    }
}
