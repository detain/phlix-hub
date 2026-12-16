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
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\Relay\WsTlsContext;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;

/**
 * TLS-lane laws for the :8802 bind material (successor seam to M21).
 *
 *   1. {@see WsTlsContext::forListener()} is the ONE canonical hardened
 *      context builder — the shape every production listener binds with (the
 *      :8802 surface migrated onto it from relayTlsContext() in F-11, pins
 *      re-pointed in the same move) and the shape the real-TLS loopback E2E
 *      child (RelayWorkerTlsHandshakeE2ETest) exercises byte-for-byte;
 *   2. {@see RelayWorker::assertTlsMaterialReadable()} fails FAST, pre-bind,
 *      on cert/key paths that are not readable files — naming the env knob,
 *      the resolved path, and both ways out (red on the parent: it happily
 *      built an ssl context around nonexistent paths and left the hub to die
 *      cryptically inside stream_socket_server, half-booted);
 *   3. start() consults the material decision before any Worker exists —
 *      through the shared {@see \Phlix\Hub\Relay\WsTlsBoot} seam since F-12
 *      (policy unchanged here):
 *      MISSING keeps the fail-fast throw (audit §3.2 — the historical text,
 *      byte-ident), exists-but-unreadable degrades to a loud RELAY-channel
 *      boot warning + the armed per-connection watch + onError loud line.
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class RelayWorkerTlsMaterialTest extends TestCase
{
    use WorkermanTimerRuntimeControl;
    use LoggerFactoryIsolation;

    private ContainerInterface $container;

    /** @var array<int, string> Scratch paths removed in tearDown(). */
    private array $scratchFiles = [];

    /** @var array<int, string> Warnings recorded by the seeded relay logger. */
    private array $recordedWarnings = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        RelayWorker::reset();
        $this->container = $this->createMock(ContainerInterface::class);
        $this->recordedWarnings = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        RelayWorker::reset();
        LoggerFactory::reset();
        foreach ($this->scratchFiles as $path) {
            @chmod($path, 0600);
            @unlink($path);
        }
        $this->scratchFiles = [];
    }

    /**
     * Pre-memoize a warning-recording StructuredLogger into LoggerFactory on
     * the RELAY channel (same seam as FederationWorkerTlsPostureTest).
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

    private function scratchPem(string $role): string
    {
        $path = sys_get_temp_dir() . '/phlix-relay-tls-' . $role . '-' . bin2hex(random_bytes(6)) . '.pem';
        if (file_put_contents($path, "-----BEGIN SCRATCH $role-----\n") === false) {
            self::fail("could not write scratch $role pem to $path");
        }
        $this->scratchFiles[] = $path;

        return $path;
    }

    // ---- 1. canonical context shape ------------------------------------------

    public function testTheCanonicalContextBuilderCarriesTheHardenedServerShape(): void
    {
        $cert = $this->scratchPem('cert');
        $key = $this->scratchPem('key');

        $context = WsTlsContext::forListener($cert, $key);

        self::assertSame(['ssl'], array_keys($context), 'exactly one top-level section: ssl');

        $ssl = $context['ssl'];
        self::assertSame(
            [
                'ciphers',
                'ecdh_curve',
                'disable_compression',
                'security_level',
                'local_cert',
                'local_pk',
                'allow_self_signed',
                'verify_peer',
            ],
            array_keys($ssl),
        );
        self::assertSame($cert, $ssl['local_cert']);
        self::assertSame($key, $ssl['local_pk']);
        self::assertSame(
            'ECDHE+AESGCM:ECDHE+CHACHA20:DHE+AESGCM:DHE+CHACHA20:!aNULL:!MD5:!DSS',
            $ssl['ciphers'],
            'AEAD-only suites — the audited hardening list, not an OpenSSL default drift',
        );
        self::assertSame('secp384r1', $ssl['ecdh_curve']);
        self::assertTrue($ssl['disable_compression'], 'compression off (CRIME)');
        self::assertSame(2, $ssl['security_level'], 'OpenSSL security level 2: >=TLS1.2-grade material');
        self::assertTrue($ssl['allow_self_signed'], 'server-side ctx: it validates NO client certs');
        self::assertFalse($ssl['verify_peer'], 'tunnel auth is the HELLO enrollment JWT, not mTLS');
    }

    // ---- 2. pre-bind readability guard ---------------------------------------

    public function testGuardAcceptsReadableMaterial(): void
    {
        RelayWorker::assertTlsMaterialReadable($this->scratchPem('cert'), $this->scratchPem('key'));

        $this->expectNotToPerformAssertions();
    }

    public function testGuardNamesTheMissingCertPathAndBothExits(): void
    {
        $missing = '/tmp/phlix-relay-tls-no-such-cert-' . bin2hex(random_bytes(6)) . '.pem';

        try {
            RelayWorker::assertTlsMaterialReadable($missing, $this->scratchPem('key'));
            self::fail('unreadable TLS material must throw before any bind');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('HUB_RELAY_TLS_CERT', $e->getMessage());
            self::assertStringContainsString($missing, $e->getMessage());
            self::assertStringContainsString('does not exist', $e->getMessage());
            self::assertStringContainsString('HUB_RELAY_TLS=false', $e->getMessage());
        }
    }

    public function testGuardNamesTheMissingKeyPathWhenTheCertIsFine(): void
    {
        $missing = '/tmp/phlix-relay-tls-no-such-key-' . bin2hex(random_bytes(6)) . '.pem';

        try {
            RelayWorker::assertTlsMaterialReadable($this->scratchPem('cert'), $missing);
            self::fail('unreadable TLS material must throw before any bind');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('HUB_RELAY_TLS_KEY', $e->getMessage());
            self::assertStringContainsString($missing, $e->getMessage());
        }
    }

    // ---- 3. start() consults the guard before constructing anything ----------

    public function testStartWithAbsentCertFileThrowsInsteadOfHandingBackAWorker(): void
    {
        // Red on the parent: this exact construction returned a fully
        // configured cleartext-blind Worker whose bind would only explode
        // inside runAll() — after ChannelServer and any earlier listeners.
        $worker = new RelayWorker(
            $this->container,
            0,
            1,
            '127.0.0.1',
            RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
            true,
            '/tmp/phlix-relay-tls-absent-cert-' . bin2hex(random_bytes(6)) . '.pem',
            $this->scratchPem('key'),
            false,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/HUB_RELAY_TLS_CERT/');

        $worker->start();
    }

    public function testStartWithReadableMaterialStillBuildsTheSslWorker(): void
    {
        $worker = new RelayWorker(
            $this->container,
            0,
            1,
            '127.0.0.1',
            RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
            true,
            $this->scratchPem('cert'),
            $this->scratchPem('key'),
            false,
        );

        self::assertSame('ssl', $worker->start()->transport);
    }

    // ---- 4. audit §3.2 boot split + runtime arming ---------------------------

    public function testStartWithUnreadableKeyDegradesToLoudBootWarningNotThrow(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped(
                'root reads 0000 files; the unreadable arm is proven probe-side in TlsMaterialWatchTest',
            );
        }
        $this->seedRecordingLogger();

        $cert = $this->scratchPem('cert');
        $key = $this->scratchPem('key');
        if (!chmod($key, 0000)) {
            self::markTestSkipped('venue cannot chmod 0000 the scratch key');
        }

        $worker = new RelayWorker(
            $this->container,
            0,
            1,
            '127.0.0.1',
            RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
            true,
            $cert,
            $key,
            false,
        );

        // The cure: perms misses must NOT kill the hub boot (parent: the
        // boot-only assert threw here — an off-pipeline rotation bricked the
        // whole hub over one unreadable key), and must NOT be silent.
        $workerman = $worker->start();

        self::assertSame('ssl', $workerman->transport);
        self::assertCount(1, $this->recordedWarnings);
        self::assertStringContainsString('exists and is not readable', $this->recordedWarnings[0]);
        self::assertStringContainsString('HUB_RELAY_TLS_KEY', $this->recordedWarnings[0]);
        self::assertStringContainsString('phlix-tls', $this->recordedWarnings[0]);
    }

    public function testTlsStartArmsTheRuntimeWatchAndErrorLoudLine(): void
    {
        $worker = new RelayWorker(
            $this->container,
            0,
            1,
            '127.0.0.1',
            RelayProxyProtocol::DEFAULT_CHANNEL_PORT,
            true,
            $this->scratchPem('cert'),
            $this->scratchPem('key'),
            false,
        );

        $workerman = $worker->start();

        // Audit §3.2: silent close with zero log WAS the defect — the TLS
        // bind must own both a per-accept material guard (wrapped onConnect)
        // and a loud enable_crypto failure line (onError).
        self::assertNotNull($workerman->onConnect);
        self::assertNotNull($workerman->onError);
    }

    public function testPlaintextStartWiresNoTlsErrorWatch(): void
    {
        // The plaintext bind cries its advisory through the RELAY logger —
        // seed the recording seam so LoggerFactory needs no real config.
        $this->seedRecordingLogger();

        $worker = new RelayWorker($this->container, 0);

        $workerman = $worker->start();

        // The cap/guard chain stays; the TLS watch must not pretend to run
        // without material (no onError on the plaintext bind).
        self::assertNotNull($workerman->onConnect);
        self::assertNull($workerman->onError);
    }
}
