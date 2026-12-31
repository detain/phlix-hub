<?php

/**
 * Phlix hub component: Federation tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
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
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * S-tunnel-003 fix wave — review r1 [major]: the federation opt-out must reach
 * the LEAF DIAL, not only the :8805 listener.
 *
 * ## The arm this file exists for
 *
 * The security-default flip moved `federation_require_tls` to TRUE at every
 * layer, and the dial mirror (`FederationPeerManager::requireTlsForDial()`) was
 * flipped with it — but it read ONLY `getenv('HUB_FEDERATION_REQUIRE_TLS')`,
 * and nothing exported the config value into that env. An operator who opted
 * out the way the landing's own three texts describe — pinning the shipped key
 * `false` in their copy of `config/server.php`, with no env line — got the
 * listener warn-only while the DIAL stayed ARMED: a `ws://` peer that dialed
 * warn-only before the upgrade threw `plaintextDialRefusal()` after it. The two
 * arms agreed pre-flip precisely because both defaulted false; the flip
 * introduced the divergence, and no pin moved with it.
 *
 * ## The cure pinned here
 *
 * `Application::boot()` (master process, pre-fork) publishes the RESOLVED
 * config value into the dial mirror
 * ({@see FederationPeerManager::publishDialMandateFromConfig()}); the :8805
 * children inherit it across the fork, so:
 *
 *   1. a file-pinned `false` with NO env disarms the dial — executed through
 *      the REAL private `buildMasterDialPlan` seam (the plan comes back
 *      plaintext warn-only, advisory included), not through a source grep;
 *   2. a fresh config still arms BOTH ends (the dial refuses `ws://`);
 *   3. an explicit env pin still outranks the file value in either direction —
 *      the env stays the both-ends knob §2.1's recipe writes;
 *   4. a process that never booted a config falls back to ARMED: a missing
 *      export fails closed, it never silently disarms the link;
 *   5. the published value IS the listener seam's own expression, so the two
 *      ends cannot drift a second time;
 *   6. the publish really is in the boot path and really is pre-fork (wiring,
 *      not theater).
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationDialConfigMandateTest extends TestCase
{
    use LoggerFactoryIsolation;

    private const LEAF_HUB_ID = 'leaf-hub-config-mandate';

    /** The plaintext peer URL whose dial the mandate governs. */
    private const PLAINTEXT_MASTER = 'http://master.example:8805';

    /** Env names this file owns: unset for each test, restored after. */
    private const MANAGED_ENV = [
        'HUB_FEDERATION_REQUIRE_TLS',
        'PHLIX_FEDERATION_ALLOWED_HOSTS',
        'PHLIX_FEDERATION_CA_BUNDLE',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private string $dir = '';

    /**
     * Warnings the seeded relay logger recorded — the plaintext-dial advisory
     * arm (the recorder FederationWorkerTlsPostureTest uses).
     *
     * @var array<int, string>
     */
    private array $recordedWarnings = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/phlix-hub-dial-cfg-' . bin2hex(random_bytes(6));
        if (!mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            self::fail('could not create the scratch dir ' . $this->dir);
        }

        foreach (self::MANAGED_ENV as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }

        $this->recordedWarnings = [];
        // Both dial-side process statics: the advisory window (S-tunnel-08) and
        // the published config mandate this wave adds. Reset here means every
        // test observes its own boot.
        FederationPeerManager::resetPlaintextDialAdvisory();
        FederationPeerManager::resetDialMandateFromConfig();
        $this->seedRecordingLogger();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }

        FederationPeerManager::resetPlaintextDialAdvisory();
        FederationPeerManager::resetDialMandateFromConfig();
        LoggerFactory::reset();
        self::removeDir($this->dir);

        parent::tearDown();
    }

    // ---- 1. the file pin reaches the dial (the reviewed defect) -----------

    public function testFilePinnedFalseDisarmsTheDialAtTheRealSeam(): void
    {
        $config = $this->requireOperatorConfig(false);

        self::assertFalse(
            $config['federation_require_tls'],
            'the operator copy must resolve the false it was written with (no env involved)',
        );

        FederationPeerManager::publishDialMandateFromConfig($config);

        self::assertFalse(
            FederationPeerManager::requireTlsForDial(),
            'a file-pinned false with NO env must disarm the DIAL too — listener warn-only '
            . 'while the leaf dial stays armed is exactly the half-flip the r1-major finding names',
        );

        // And the behaviour the runbook promised, at the seam that decides it:
        // the plaintext peer still dials, warn-only, instead of throwing.
        $plan = $this->buildPlan(self::PLAINTEXT_MASTER);

        self::assertSame('ws://master.example:8805/relay/federation/' . self::LEAF_HUB_ID, $plan['uri']);
        self::assertSame('', $plan['transport'], 'the disarmed dial keeps the plaintext transport');
        self::assertSame([], $plan['socket_context']);
        self::assertCount(
            1,
            $this->recordedWarnings,
            'disarming the mandate must not silence the advisory — warn-only means WARNED',
        );
        self::assertSame(
            FederationPeerManager::plaintextDialAdvisory(self::PLAINTEXT_MASTER),
            $this->recordedWarnings[0],
        );
    }

    // ---- 2. a fresh config arms both ends ---------------------------------

    public function testFreshConfigArmsTheDialAndTheListenerTogether(): void
    {
        /** @var array<string, mixed> $fresh */
        $fresh = require dirname(__DIR__, 3) . '/config/server.php';

        self::assertTrue($fresh['federation_require_tls'], 'the shipped template arms the mandate');

        FederationPeerManager::publishDialMandateFromConfig($fresh);

        self::assertTrue(
            FederationPeerManager::requireTlsForDial(),
            'the published ARMED value must reach the dial mirror',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(FederationPeerManager::plaintextDialRefusal(self::PLAINTEXT_MASTER));

        $this->buildPlan(self::PLAINTEXT_MASTER);
    }

    // ---- 3. the env pin still outranks the file value ---------------------

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function envVersusFileProvider(): array
    {
        return [
            'env =0 over a file-pinned true -> disarmed' => ['0', true, false],
            'env =1 over a file-pinned false -> armed' => ['1', false, true],
            'no env over a file-pinned false -> disarmed' => ['', false, false],
            'no env over a file-pinned true -> armed' => ['', true, true],
        ];
    }

    /**
     * The env stays the primary both-ends knob (it is what §2.1's recipe
     * writes); the config export covers the half the env never reached.
     */
    #[DataProvider('envVersusFileProvider')]
    public function testEnvPinStillOutranksTheFileValue(string $envRaw, bool $fileValue, bool $expected): void
    {
        if ($envRaw !== '') {
            putenv('HUB_FEDERATION_REQUIRE_TLS=' . $envRaw);
        }

        FederationPeerManager::publishDialMandateFromConfig(['federation_require_tls' => $fileValue]);

        self::assertSame(
            $expected,
            FederationPeerManager::requireTlsForDial(),
            'HUB_FEDERATION_REQUIRE_TLS=' . var_export($envRaw, true) . ' against a file pin of '
            . var_export($fileValue, true),
        );
    }

    // ---- 4. never booted = fail closed ------------------------------------

    public function testProcessThatNeverBootedConfigFallsBackToTheArmedDefault(): void
    {
        self::assertNull(
            FederationPeerManager::dialMandateFromConfig(),
            'setUp leaves the mirror unpublished (the never-booted shape)',
        );
        self::assertTrue(
            FederationPeerManager::requireTlsForDial(),
            'no env and no published config read ARMED — a missing export must fail closed, '
            . 'never hand a cleartext dial away by accident',
        );
    }

    // ---- 5. the published value IS the listener's expression --------------

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function mandateShapeProvider(): array
    {
        return [
            'absent key -> armed' => [[], true],
            'true -> armed' => [['federation_require_tls' => true], true],
            'false -> disarmed' => [['federation_require_tls' => false], false],
            // The seam's `?? true` coalesces a null value into the shipped
            // ARMED default — it cannot tell null from absent.
            'null -> armed (?? coalesces it to the default)' => [['federation_require_tls' => null], true],
            // (bool) of the string "0" is false; (bool) of any other
            // non-empty string ('false' included) is true. The r1 info item
            // records the same asymmetry at the BootPosture token.
            "'0' -> disarmed" => [['federation_require_tls' => '0'], false],
            "'false' -> armed (non-empty string casts true)" => [['federation_require_tls' => 'false'], true],
            "'1' -> armed" => [['federation_require_tls' => '1'], true],
        ];
    }

    /**
     * The federation LISTENER seam resolves `(bool) ($appConfig['federation_require_tls']
     * ?? true)` in HubServicesProvider::boot() (pinned there by
     * FederationWorkerTlsPostureTest §8). The dial mirror must resolve the SAME
     * bool for the SAME array — that agreement is the both-ends law this step's
     * own config block cites, and its absence was the reviewed defect.
     *
     * @param array<string, mixed> $config
     */
    #[DataProvider('mandateShapeProvider')]
    public function testPublishAgreesWithTheListenerSeamExpression(array $config, bool $expected): void
    {
        /** @var mixed $raw */
        $raw = $config['federation_require_tls'] ?? true;
        $listenerArm = (bool) $raw;

        self::assertSame($expected, $listenerArm, 'the reference expression must read as documented');
        self::assertSame($listenerArm, FederationPeerManager::federationMandateFromConfig($config));
        self::assertSame($listenerArm, FederationPeerManager::publishDialMandateFromConfig($config));
        self::assertSame(
            $listenerArm,
            FederationPeerManager::requireTlsForDial(),
            'and the dial must answer with whatever the boot seam published',
        );
    }

    // ---- 6. the publish is wired, and wired pre-fork ----------------------

    public function testBootSeamPublishesTheMandatePreFork(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Application.php');
        self::assertIsString($source);

        self::assertSame(
            1,
            substr_count($source, 'FederationPeerManager::publishDialMandateFromConfig($this->config)'),
            'exactly one publish point in the master boot path — the same single-voice law as '
            . 'BootPosture::mandateOptOut(), which sits beside it',
        );

        // Order law: Workerman children are forks of the master, so the value
        // must be published before the federation worker exists. A publish
        // moved below the worker construction (or into a child) would leave the
        // dial reading the armed default forever.
        $publish = strpos($source, 'FederationPeerManager::publishDialMandateFromConfig(');
        $workerBuild = strpos($source, 'HubServicesProvider::boot();');
        self::assertIsInt($publish);
        self::assertIsInt($workerBuild);
        self::assertLessThan(
            $workerBuild,
            $publish,
            'the publish must run before the federation worker is constructed',
        );
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A real operator copy of the shipped template: the config dir is copied
     * into scratch and the federation mandate line replaced by the pinned
     * literal — the `config/server.php` file-pin shape §2.1 blesses. Copied
     * rather than hand-written so every other key boot reads stays the shipped
     * one.
     *
     * @param bool $fileValue the literal written into the operator's file
     *
     * @return array<string, mixed>
     */
    private function requireOperatorConfig(bool $fileValue): array
    {
        /** @var array<string, mixed> $config */
        $config = require $this->writeOperatorConfigCopy($fileValue);

        return $config;
    }

    private function writeOperatorConfigCopy(bool $fileValue): string
    {
        $src = dirname(__DIR__, 3) . '/config';
        $dst = $this->dir . '/config';
        if (!mkdir($dst, 0700, true) && !is_dir($dst)) {
            self::fail('could not create the scratch config dir ' . $dst);
        }

        foreach (glob($src . '/*.php') ?: [] as $file) {
            if (!copy($file, $dst . '/' . basename($file))) {
                self::fail('could not copy ' . $file . ' into the scratch config dir');
            }
        }

        $server = $dst . '/server.php';
        $body = file_get_contents($server);
        self::assertIsString($body);

        // The shipped line, verbatim. If the template's federation mandate ever
        // changes shape this fails LOUD: the operator-file fixture — and with it
        // the promise §2.1 makes about it — has to be re-read, not skipped.
        $shipped = "'federation_require_tls' => filter_var((\$v = getenv('HUB_FEDERATION_REQUIRE_TLS'))"
            . " !== false && \$v !== '' ? \$v : 'true', FILTER_VALIDATE_BOOLEAN),";
        self::assertStringContainsString(
            $shipped,
            $body,
            'the shipped federation mandate line moved — update this fixture (and the docs it pins) with it',
        );

        $pinned = $fileValue
            ? "'federation_require_tls' => true,"
            : "'federation_require_tls' => false,";

        if (file_put_contents($server, str_replace($shipped, $pinned, $body)) === false) {
            self::fail('could not write the operator config copy at ' . $server);
        }

        return $server;
    }

    /**
     * Pre-memoize a warning-recording StructuredLogger into LoggerFactory so the
     * advisory branch writes here instead of resolving a real handler.
     * {@see LoggerFactoryIsolation} puts the static cache back afterwards.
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
     * The REAL private seam (the same reflection FederationMasterTlsDialTest
     * uses): the 6-arg manager suffices — the dial plan never touches the
     * repos, and the settings-liveness closure is optional.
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
            new Ed25519KeyManager($this->dir . '/leaf-ed25519.pem'),
        );

        $method = new ReflectionMethod($manager, 'buildMasterDialPlan');

        /** @var array{uri: string, transport: string, socket_context: array<string, mixed>} */
        return $method->invoke($manager, $configured, self::LEAF_HUB_ID);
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
    }
}
