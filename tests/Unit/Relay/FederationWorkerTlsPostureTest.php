<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Relay\FederationWorker;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;
use Workerman\Worker;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * M22 — bind-time TLS posture law for the :8805 federation listener.
 *
 * Review hub__secnet M-3: the listener had NO native TLS path and NO posture
 * warning at all (not even the pre-M21 :8802 shape — there was nothing to
 * opt into), while its own class docblock claimed "Leaf hubs connect via
 * WSS". Confidentiality of the hub↔hub link was silently delegated to an
 * upstream proxy nothing in the repo verifies; an active on-path adversary on
 * a raw-exposed :8805 relays the whole signature-based H-4 ceremony untouched
 * (no canonical string binds the TLS channel), gets both hubs to mark
 * VERIFIED, and reads/mutates every federation payload afterwards.
 *
 * The cure mirrors the :8802 sibling shipped at c32bb524 (review hub__secnet
 * M21) — warn-only default, fail-closed when mandated, one loud advisory,
 * native opt-in wss:// — plus the docblock/docs truth fixes. These tests pin:
 *
 *   1. the pure posture truth table (secure / advisory / refused);
 *   2. the wording duty of both messages (risk + every escape hatch named);
 *   3. `require_tls` + plaintext THROWS before any bind (red on the parent:
 *      the parent happily returned a cleartext Worker — worse than :8802's
 *      pre-M21 parent, which at least had a TLS path to enable);
 *   4. the mandate-OFF bind shape: plaintext + no mandate still boots (the
 *      constructor default stays false; the S-tunnel-003 flip lives in the
 *      config template + the boot seams' absent-key fallback, so this direct
 *      construction is the pinned-false OPT-OUT the managed install's
 *      proxy-terminated :8805 resolves to);
 *   5. the plaintext opt-out path logs the advisory EXACTLY ONCE (red on the
 *      parent: silence was the reviewed defect);
 *   6. the secure path logs no advisory and sets transport ssl;
 *   7. config/server.php ships federation_tls / federation_require_tls with
 *      the relay-block shapes and env truthiness (unset now reads the ARMED
 *      shipped default — the S-tunnel-003 flip; explicit =0 stays warn-only);
 *   8. the construction site (HubServicesProvider::boot()) actually READS the
 *      keys and hands them to the constructor (wiring, not theater).
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class FederationWorkerTlsPostureTest extends TestCase
{
    // start() builds a real Workerman Worker (process-global latch) and the
    // advisory path touches the LoggerFactory statics; both traits snapshot
    // before setUp() and restore after tearDown().
    use WorkermanTimerRuntimeControl;
    use LoggerFactoryIsolation;

    /** Port used everywhere: 0 never binds (bind happens only in runAll()). */
    private const PORT = 0;

    private ContainerInterface $container;

    /**
     * Warnings recorded by the seeded relay logger.
     *
     * @var array<int, string>
     */
    private array $recordedWarnings = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        FederationWorker::reset();
        // start() never resolves anything through the container (only
        // onWorkerStart does), so an empty mock satisfies construction.
        $this->container = $this->createMock(ContainerInterface::class);
        $this->recordedWarnings = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        FederationWorker::reset();
        LoggerFactory::reset();
        foreach ($this->scratchFiles as $path) {
            @unlink($path);
        }
        $this->scratchFiles = [];
    }

    /**
     * Pre-memoize a warning-recording StructuredLogger into LoggerFactory.
     *
     * LoggerFactory::get() returns the memo when present, so start()'s
     * advisory branch writes into $this->recordedWarnings and never needs a
     * real handler. LoggerFactoryIsolation restores the static cache after
     * each test. The advisory rides LogChannels::RELAY — the channel this
     * worker already logs its boot failures on, and the :8802 sibling's
     * advisory channel (M22 parity).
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

    // ---- 1. posture truth table -------------------------------------------

    /**
     * @return array<string, array{bool, bool, string}>
     */
    public static function postureProvider(): array
    {
        return [
            'tls on, no mandate -> secure' => [true, false, 'secure'],
            'tls on, mandate -> secure' => [true, true, 'secure'],
            'plaintext, no mandate -> advisory (DEFAULT, warn-only)' => [false, false, 'advisory'],
            'plaintext, mandate -> refused' => [false, true, 'refused'],
        ];
    }

    /**
     * @param bool $useTls     federation_tls posture.
     * @param bool $requireTls federation_require_tls mandate.
     * @param string $expected Posture the machine must decide.
     *
     */
    #[DataProvider('postureProvider')]
    public function testBootPostureTruthTable(bool $useTls, bool $requireTls, string $expected): void
    {
        self::assertSame(
            $expected,
            FederationWorker::tlsBootPosture($useTls, $requireTls),
        );
    }

    // ---- 2. wording duty ---------------------------------------------------

    public function testAdvisoryNamesTheRiskTheTopologyAndBothCureKnobs(): void
    {
        $text = FederationWorker::plaintextAdvisory(self::PORT);

        $needles = [
            'PLAINTEXT ws://',
            'H-4',
            'VERIFIED',
            'library metadata',
            'HAProxy',
            'HUB_FEDERATION_TLS=true',
            'HUB_FEDERATION_REQUIRE_TLS',
            ':' . self::PORT,
        ];
        foreach ($needles as $needle) {
            self::assertStringContainsString(
                $needle,
                $text,
                "advisory must carry '{$needle}' — operators need the risk, the one topology "
                    . 'where plaintext is intended, AND every way out in one line',
            );
        }
    }

    public function testRefusalNamesTheMandateTheConsequenceAndTheWayBack(): void
    {
        $text = FederationWorker::plaintextRefusal(self::PORT);

        $needles = [
            'Refusing to bind',
            'federation_require_tls',
            'HUB_FEDERATION_REQUIRE_TLS=1',
            'Federation inbound is NOT started',
            'HUB_FEDERATION_TLS=true',
            'warn-only behaviour',
            ':' . self::PORT,
        ];
        foreach ($needles as $needle) {
            self::assertStringContainsString(
                $needle,
                $text,
                'refusal must be actionable through boot()\'s skip log line: mandate, '
                    . 'consequence, and BOTH exits (secure it / drop the mandate)',
            );
        }
    }

    // ---- 3. mandate + plaintext = no listener, ever ------------------------

    public function testRequireTlsWithoutTlsRefusesToBindBeforeAnySocket(): void
    {
        $worker = new FederationWorker(
            $this->container,
            self::PORT,
            1,
            '127.0.0.1',
            RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
            false,
            null,
            null,
            true,
        );

        try {
            $worker->start();
            self::fail('require_tls + plaintext must throw, never bind a cleartext federation listener');
        } catch (RuntimeException $e) {
            self::assertSame(
                FederationWorker::plaintextRefusal(self::PORT),
                $e->getMessage(),
                'the boot failure must carry the actionable refusal text verbatim',
            );
        }
    }

    // ---- 4. the mandate-OFF (opt-out) bind shape ---------------------------

    public function testPlaintextDefaultStillBootsWarnOnly(): void
    {
        // Seed so the advisory branch has a memoized logger: the law under
        // test is "boots without throwing", the announcement itself is pinned
        // in testPlaintextDefaultLogsTheAdvisoryExactlyOnce.
        $this->seedRecordingLogger();

        $worker = new FederationWorker($this->container, self::PORT);

        // The constructor default stays false (direct construction = the
        // pinned-false OPT-OUT shape); the S-tunnel-003 flip lives one layer
        // up, in config/server.php + HubServicesProvider's absent-key fallback
        // (§7/§8), so a fresh CONFIG never builds this worker without the
        // mandate armed. This construction is the managed install's
        // proxy-terminated :8805 — the topology the opt-out exists for, and
        // it must keep binding warn-only, not refuse.
        self::assertInstanceOf(Worker::class, $worker->start());
    }

    // ---- 5. the plaintext opt-out path announces itself ---------------------

    public function testPlaintextDefaultLogsTheAdvisoryExactlyOnce(): void
    {
        $this->seedRecordingLogger();

        $worker = new FederationWorker($this->container, self::PORT);
        $worker->start();

        self::assertCount(
            1,
            $this->recordedWarnings,
            'one loud advisory per boot on the plaintext path — silence was the reviewed defect',
        );
        self::assertSame(
            FederationWorker::plaintextAdvisory(self::PORT),
            $this->recordedWarnings[0],
            'the logged line must be the advisory text verbatim',
        );
    }

    // ---- 6. secure path: no advisory, ssl transport --------------------------

    public function testTlsEnabledPostureLogsNoAdvisoryAndSetsSslTransport(): void
    {
        $this->seedRecordingLogger();

        // Audit §3.2 aligned the federation boot with its :8802 sibling: the
        // material decision now runs pre-bind, so the secure leg carries real
        // readable scratch PEMs (existence + readability is the law under
        // test, content is irrelevant before runAll()).
        $worker = new FederationWorker(
            $this->container,
            self::PORT,
            1,
            '127.0.0.1',
            RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
            true,
            $this->writeScratchPem('cert'),
            $this->writeScratchPem('key'),
            true,
        );
        $workerman = $worker->start();

        self::assertSame([], $this->recordedWarnings, 'a wss:// bind must never cry wolf');
        self::assertSame('ssl', $workerman->transport);
    }

    /** @var array<int, string> Scratch PEM paths removed in tearDown(). */
    private array $scratchFiles = [];

    /**
     * Write a throwaway file for the secure-path fixture (content is
     * irrelevant to the pre-bind law under test: existence + readability).
     */
    private function writeScratchPem(string $role): string
    {
        $path = sys_get_temp_dir() . '/phlix-m22-' . $role . '-' . bin2hex(random_bytes(6)) . '.pem';
        if (file_put_contents($path, "-----BEGIN PHLEX SCRATCH " . strtoupper($role) . "-----\n") === false) {
            self::fail("could not write scratch $role pem to $path");
        }
        $this->scratchFiles[] = $path;

        return $path;
    }

    public function testTlsEnabledWithoutCertKeyFailsLoud(): void
    {
        $worker = new FederationWorker(
            $this->container,
            self::PORT,
            1,
            '127.0.0.1',
            RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
            true,
            null,
            null,
            false,
        );

        try {
            $worker->start();
            self::fail('TLS on without cert/key must name the missing envs, never bind');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('HUB_FEDERATION_TLS_CERT', $e->getMessage());
            self::assertStringContainsString('HUB_FEDERATION_TLS_KEY', $e->getMessage());
        }
    }

    // ---- 7. config law -------------------------------------------------------

    public function testConfigShipsFederationTlsKnobs(): void
    {
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/../../../config/server.php';

        foreach (['federation_tls', 'federation_tls_cert', 'federation_tls_key', 'federation_require_tls'] as $key) {
            self::assertArrayHasKey(
                $key,
                $config,
                "the federation TLS knob '{$key}' must be config-visible, mirroring the relay block",
            );
        }

        self::assertIsBool($config['federation_tls']);
        self::assertIsBool($config['federation_require_tls']);
    }

    public function testConfigMandateHonorsEnvTruthinessWhenUnset(): void
    {
        $restore = getenv('HUB_FEDERATION_REQUIRE_TLS');
        putenv('HUB_FEDERATION_REQUIRE_TLS');

        try {
            // S-tunnel-003 fresh-config pin: the SHIPPED default flipped
            // false->true, so an env-less boot ARMS the mandate (a fresh hub
            // never binds a cleartext :8805). The conscious opt-out is the
            // explicit false pin, tested below.
            /** @var array<string, mixed> $config */
            $config = require __DIR__ . '/../../../config/server.php';
            self::assertTrue(
                $config['federation_require_tls'],
                'unset env MUST read the ARMED shipped default (S-tunnel-003 flip)',
            );

            putenv('HUB_FEDERATION_REQUIRE_TLS=0');
            /** @var array<string, mixed> $optOut */
            $optOut = require __DIR__ . '/../../../config/server.php';
            self::assertFalse(
                $optOut['federation_require_tls'],
                'an explicit false pin MUST keep working — existing operator files are untouched',
            );
        } finally {
            if (is_string($restore)) {
                putenv('HUB_FEDERATION_REQUIRE_TLS=' . $restore);
            } else {
                putenv('HUB_FEDERATION_REQUIRE_TLS');
            }
        }
    }

    // ---- 8. the construction site is real wiring -----------------------------

    /**
     * S-tunnel-003 fix wave (review r1 [minor]): the mandate arm of this pin used
     * to grep the seam's spelling (`$appConfig['federation_require_tls'] ?? true`)
     * — a source form that convicts a deletion but not a changed VALUE, and was
     * the only one of the four seams guarded at all. The provider now resolves
     * through the shared pure resolver the dial mirror publishes from, so the
     * mandate is pinned by EXECUTION here: an absent key must arm the listener,
     * exactly as it arms the dial (ApplicationTlsMandateSeamsTest and
     * FederationDialConfigMandateTest pin the same resolver from both ends).
     */
    public function testBootProviderReadsFederationTlsKeysAndPassesThem(): void
    {
        $provider = (string) file_get_contents(
            __DIR__ . '/../../../src/Common/Container/Providers/HubServicesProvider.php'
        );

        foreach (
            [
                '$appConfig[\'federation_tls\'] ?? false',
                '$appConfig[\'federation_tls_cert\'] ?? null',
                '$appConfig[\'federation_tls_key\'] ?? null',
                'FederationPeerManager::federationMandateFromConfig($appConfig)',
            ] as $read
        ) {
            self::assertStringContainsString(
                $read,
                $provider,
                'boot() must read the key (the constructor default alone is not wiring)',
            );
        }

        // Executed, not grepped: the value the provider hands the constructor is
        // the resolver's answer for the SAME array the dial mirror publishes
        // from — one resolution, both ends. A flipped absent-key fallback
        // (`?? false`) reddens this as well as the two fix-wave suites.
        self::assertTrue(
            FederationPeerManager::federationMandateFromConfig([]),
            'an absent key must arm the :8805 listener seam (S-tunnel-003 shipped default)',
        );
        self::assertFalse(
            FederationPeerManager::federationMandateFromConfig(['federation_require_tls' => false]),
            'the pinned-false opt-out must stay honoured at the listener seam',
        );

        self::assertStringContainsString(
            "                \$channelPort,
                \$federationTls,
                \$federationTlsCert,
                \$federationTlsKey,
                \$federationRequireTls,
                \$federationBindHost,
                \$federationHandshakeTimeout,
                // S-tunnel-043: named trailing params (per-listener cap + the
                // process-global budget the ctor installs).
                maxConnections: \$federationMaxConnections,
                inFlightByteBudget: \$federationInFlightByteBudget,
            );",
            $provider,
            'the parsed TLS values must be what is actually constructed'
            . ' (S-tunnel-043 extended the tail with the cap/budget args —'
            . ' the TLS legs above the tail are what this pin convicts)'
        );
    }
}
