<?php

/**
 * S-tunnel-046 (finding hub-tunnel-031): IPv4 address-family fallback for the
 * federation leaf dial.
 *
 * ## The defect
 *
 * Workerman's AsyncTcpConnection dials ONLY the first getaddrinfo answer. When
 * that answer is a black-holed IPv6 route (a dead AAAA / a dead anycast POP)
 * while the A record answers, the leaf link can never come up — the whole
 * reconnect ladder re-burns on the same dead family forever. The cure rotates
 * to the NEXT address family on a CONNECT-stage failure, BOUNDED, and never
 * lets the fallback change the TLS posture (the tunnel-003 security shape).
 *
 * ## What loopback actually offers here (MEASURED, not assumed)
 *
 * The brief offers two shapes for the "black-holed AAAA" and this box answers
 * them differently, so the fixture uses the right one per leg:
 *
 *   - an IPv6 address NOTHING listens on ([::1]:<ephemeral port bound only on
 *     127.0.0.1>) → an immediate connect-stage ECONNREFUSED. This is the shape
 *     that drives the CONNECT-stage family fallback, and it is what the
 *     acceptance criterion pins: leg 0 (::1) fails at connect, leg 1
 *     (127.0.0.1) is a real accepting server and the dial CONNECTS on it.
 *   - a bound-but-not-accepting IPv6 listener → the kernel completes the TCP
 *     handshake into the accept backlog, so connect() SUCCEEDS. That is NOT a
 *     connect-stage black hole (it is the HELLO_ACK-zombie shape the M-6
 *     reaper already owns), so it deliberately must NOT trigger a family
 *     rotation — and {@see testGateStaysShutOnceTheLegConnected} pins that the
 *     rotation gate stays shut once onConnect has fired. (Honest scope: that
 *     pin drives the gate seam after a markDialLegConnected(), exactly as the
 *     watchdog pin drives its seam; the not-accepting listener itself is not
 *     dialed here — on loopback it CONNECTS, which is why it is not the
 *     black-hole shape.)
 *
 * The TRUE black hole (a SYN that is silently dropped and never answered)
 * cannot be produced hermetically on loopback without a firewall rule, so its
 * cure — the connect-watchdog rotation — is pinned by driving the watchdog
 * seam ({@see FederationPeerManager::handleDialConnectTimeout()}) directly,
 * exactly as the existing suite drives failHelloTimeout() for the same reason.
 *
 * Every socket here is on loopback with an EPHEMERAL port (bind :0, read the
 * port back); nothing dials a fixed port or a real host.
 *
 * @copyright 2026 Phlix
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Federation\FederationAdminDelegationRepository;
use Phlix\Hub\Federation\FederationHubRepository;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationSessionManager;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationDialFamilyFallbackTest extends TestCase
{
    use WorkermanTimerRuntimeControl;

    private const LEAF_HUB_ID = 'leaf-hub-uuid-046';
    private const MASTER_PEER_ID = 'peer-046';

    private string $dir = '';

    private ?string $origRequireTls = null;

    private ?string $origAllowedHosts = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/phlix-hub-fed-046-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);

        $this->origRequireTls = getenv('HUB_FEDERATION_REQUIRE_TLS') ?: null;
        $this->origAllowedHosts = getenv('PHLIX_FEDERATION_ALLOWED_HOSTS') ?: null;

        // The family legs are the subject here, so the plaintext pair is the
        // honest venue (a mandated-TLS dial is pinned separately, at the plan
        // level, in the posture test). Advisory window + config mirror are
        // process-statics the dial reads — isolate them.
        putenv('HUB_FEDERATION_REQUIRE_TLS=0');
        putenv('PHLIX_FEDERATION_ALLOWED_HOSTS');
        FederationPeerManager::resetPlaintextDialAdvisory();
        FederationPeerManager::resetDialMandateFromConfig();

        // Workerman safeEcho noise → the test dir, not STDOUT.
        Worker::$stdoutFile = $this->dir . '/leaf-stdout.log';
        $stream = fopen($this->dir . '/leaf-stdout.log', 'a');
        if ($stream === false) {
            throw new RuntimeException('cannot open leaf-stdout.log');
        }
        $this->origOutputStream = Worker::$outputStream;
        Worker::$outputStream = $stream;
    }

    /** Mixed on purpose: `Worker::$outputStream` is an untyped static. */
    private mixed $origOutputStream = null;

    #[\Override]
    protected function tearDown(): void
    {
        if (is_resource(Worker::$outputStream)) {
            fclose(Worker::$outputStream);
        }
        (new ReflectionProperty(Worker::class, 'outputStream'))->setValue(null, $this->origOutputStream);
        Worker::$stdoutFile = '/dev/null';
        Worker::$globalEvent = null;

        if ($this->origRequireTls === null) {
            putenv('HUB_FEDERATION_REQUIRE_TLS');
        } else {
            putenv('HUB_FEDERATION_REQUIRE_TLS=' . $this->origRequireTls);
        }
        if ($this->origAllowedHosts === null) {
            putenv('PHLIX_FEDERATION_ALLOWED_HOSTS');
        } else {
            putenv('PHLIX_FEDERATION_ALLOWED_HOSTS=' . $this->origAllowedHosts);
        }

        self::rrmdir($this->dir);

        parent::tearDown();
    }

    /**
     * A leaf manager wired to the given peer URL and resolver seam.
     *
     * @param (callable(string): list<string>)|null $resolver
     */
    private function manager(string $peerUrl, ?callable $resolver): FederationPeerManager
    {
        $hubRepo = $this->createMock(FederationHubRepository::class);
        $hubRepo->method('getHubConfig')->willReturn([
            'id' => self::LEAF_HUB_ID,
            'name' => 'Leaf Hub',
            'role' => 'leaf',
            'is_active' => 1,
            'public_key' => '',
        ]);
        $hubRepo->method('getDialablePeers')->willReturn([
            ['id' => self::MASTER_PEER_ID, 'url' => $peerUrl, 'name' => 'master'],
        ]);

        $manager = new FederationPeerManager(
            $hubRepo,
            $this->createMock(FederationSessionManager::class),
            $this->createMock(FederationLibraryShareRepository::class),
            $this->createMock(FederationAdminDelegationRepository::class),
            $this->createMock(AuditLogger::class),
            new Ed25519KeyManager($this->dir . '/leaf-ed25519.pem'),
            static fn (): bool => true,
            static fn (): bool => true,
            null,
            $resolver,
        );
        $manager->claimLeafLinkOwnership();

        return $manager;
    }

    /**
     * @return array{resource, int} an IPv4-only ephemeral listener + its port.
     */
    private function ipv4Listener(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            self::fail("could not bind an IPv4 loopback listener: $errstr");
        }
        stream_set_blocking($server, false);
        $addr = (string) stream_socket_get_name($server, false);

        return [$server, (int) substr($addr, (int) strrpos($addr, ':') + 1)];
    }

    /**
     * ACCEPTANCE: a black-holed AAAA answer falls through to the A answer and
     * the dial CONNECTS.
     *
     * The resolver seam returns ['::1', '127.0.0.1']; only 127.0.0.1:<port>
     * has a listener, so leg 0 ([::1]:<port>) dies at connect-stage
     * ECONNREFUSED (measured above) and leg 1 must connect — the server sees
     * exactly one accepted socket, and the manager's rotation counter is 1.
     */
    public function testBlackHoledAaaaFallsBackToAAndConnects(): void
    {
        [$server, $port] = $this->ipv4Listener();

        $manager = $this->manager(
            "http://master.example:$port",
            static fn (string $host): array => ['::1', '127.0.0.1'],
        );

        $loop = new Select();
        Worker::$globalEvent = $loop;
        Timer::init($loop);

        $acceptedPeer = null;
        $sawConnection = false;
        $hardStop = false;

        Timer::add(0.02, static function () use ($server, $loop, &$acceptedPeer, &$sawConnection): void {
            $conn = @stream_socket_accept($server, 0);
            if ($conn !== false) {
                $acceptedPeer = stream_socket_get_name($conn, true);
                fclose($conn);
                $sawConnection = true;
                $loop->stop();
            }
        });
        Timer::add(10.0, static function () use ($loop, &$hardStop): void {
            $hardStop = true;
            $loop->stop();
        }, [], false);

        $manager->connectToMaster();
        $loop->run();

        self::assertFalse($hardStop, 'the A fallback never connected within the window');
        self::assertTrue($sawConnection, 'the IPv4 listener never accepted a connection');
        self::assertIsString($acceptedPeer);
        self::assertStringStartsWith(
            '127.0.0.1:',
            (string) $acceptedPeer,
            'the accepted dial must ride the IPv4 answer',
        );

        self::assertSame(
            1,
            $manager->getDialFamilyRotations(),
            'exactly one family rotation (::1 -> 127.0.0.1)',
        );

        $manager->disconnectFromMaster();
        fclose($server);
    }

    /**
     * BOUNDED rotation: a resolver with MORE candidates than the cap yields at
     * most DIAL_FAMILY_ROTATION_MAX_LEGS pinned legs, and every leg keeps the
     * plan's transport + ssl context (the TLS posture is decided per-peer by
     * the mandate, never per-family). This is the mutation target for the
     * bound: drop the cap in buildDialLegs and the count reddens.
     */
    public function testRotationIsBoundedAndPreservesTlsPosture(): void
    {
        // A resolver seam returning 6 candidates — more than the cap.
        $manager = $this->manager(
            'https://master.example:8805',
            static fn (): array => ['::1', '2001:db8::1', '127.0.0.1', '127.0.0.2', '127.0.0.3', '127.0.0.4'],
        );

        $build = new ReflectionMethod($manager, 'buildDialLegs');
        $build->setAccessible(true);

        $plan = [
            'uri' => 'ws://master.example:8805/relay/federation/' . self::LEAF_HUB_ID,
            'transport' => 'ssl',
            'socket_context' => ['ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
                'peer_name' => 'master.example',
            ]],
        ];

        /** @var array<int, array{uri: string, transport: string, socket_context: array<string,mixed>}> $legs */
        $legs = $build->invoke($manager, $plan);

        self::assertCount(
            FederationPeerManager::DIAL_FAMILY_ROTATION_MAX_LEGS,
            $legs,
            'rotation is hard-capped at the documented number of legs',
        );

        foreach ($legs as $i => $leg) {
            self::assertSame('ssl', $leg['transport'], "leg $i must keep the mandated TLS transport");
            self::assertSame(
                $plan['socket_context'],
                $leg['socket_context'],
                "leg $i must keep the ssl context verbatim",
            );
            self::assertStringStartsWith('ws://', $leg['uri'], "leg $i stays a ws:// URI (TLS rides transport)");
        }

        // The addresses rotate and are bracketed for IPv6, port + path preserved.
        self::assertStringContainsString('[::1]:8805/relay/federation/', $legs[0]['uri']);
        self::assertStringContainsString('127.0.0.1:8805/relay/federation/', $legs[2]['uri']);
        // peer_name still names the CONFIGURED host on every leg — a literal
        // address dial must still verify the cert against master.example.
        foreach ($legs as $i => $leg) {
            self::assertSame('master.example', $leg['socket_context']['ssl']['peer_name'], "leg $i peer_name");
        }
    }

    /**
     * NO-FALLBACK-NEEDED: a healthy first family connects on leg 0 and the
     * gate closes — zero rotations, and a later close on that connected link
     * is NOT re-rotated (it belongs to the backoff ladder). This is the
     * mutation target for "rotate even when the first answer was fine".
     */
    public function testHealthyFirstFamilyDoesNotRotate(): void
    {
        [$server, $port] = $this->ipv4Listener();

        // First candidate IS the live one.
        $manager = $this->manager(
            "http://master.example:$port",
            static fn (string $host): array => ['127.0.0.1', '::1'],
        );

        $loop = new Select();
        Worker::$globalEvent = $loop;
        Timer::init($loop);

        $sawConnection = false;
        $hardStop = false;
        Timer::add(0.02, static function () use ($server, $loop, &$sawConnection): void {
            $conn = @stream_socket_accept($server, 0);
            if ($conn !== false) {
                fclose($conn);
                $sawConnection = true;
                $loop->stop();
            }
        });
        Timer::add(10.0, static function () use ($loop, &$hardStop): void {
            $hardStop = true;
            $loop->stop();
        }, [], false);

        $manager->connectToMaster();
        $loop->run();

        self::assertTrue($sawConnection, 'the healthy first family must connect');
        self::assertFalse($hardStop);
        self::assertSame(0, $manager->getDialFamilyRotations(), 'a healthy first answer needs no rotation');

        $manager->disconnectFromMaster();
        fclose($server);
    }

    /**
     * The CONNECT gate: once the current leg reached onConnect, the fallback
     * is shut — a link that connected then died must NOT churn families
     * (that would mask a protocol failure behind address rotation). Drive the
     * rotation gate directly against a manager whose handshake-started flag
     * is set, exactly as the suite drives failHelloTimeout().
     */
    public function testGateStaysShutOnceTheLegConnected(): void
    {
        $manager = $this->manager('http://master.example:8805', static fn (): array => ['::1', '127.0.0.1']);

        // Build a 2-leg cycle without dialing (reflection on the private seam).
        $build = new ReflectionMethod($manager, 'buildDialLegs');
        $build->setAccessible(true);
        $legsProp = new ReflectionProperty($manager, 'dialLegs');
        $legsProp->setAccessible(true);
        $legsProp->setValue($manager, $build->invoke($manager, [
            'uri' => 'ws://master.example:8805/relay/federation/x',
            'transport' => '',
            'socket_context' => [],
        ]));

        // Simulate the leg having connected.
        $manager->markDialLegConnected();

        $rotate = new ReflectionMethod($manager, 'attemptFamilyRotation');
        $rotate->setAccessible(true);

        self::assertFalse(
            $rotate->invoke($manager, 'post-connect close'),
            'a connected leg must never rotate families',
        );
    }

    /**
     * The TRUE black hole (SYN dropped, never answered) is cured by the
     * connect-watchdog. That shape is not producible hermetically on loopback,
     * so the watchdog seam is driven directly: handleDialConnectTimeout() on a
     * leg that never connected must drop it and rotate to the next family.
     * This is the mutation target for "the timeout path forgets to rotate".
     */
    public function testConnectWatchdogRotatesTheLeg(): void
    {
        $prevLoop = Worker::$globalEvent;
        Worker::$globalEvent = new Select();

        try {
            // establishConnection arms the per-leg watchdog via Timer::add, which
            // needs a Workerman runtime; seed one (the trait restores it).
            $this->forceWorkermanRuntime();

            // Port 1: privileged, nothing listens — the successor leg it dials
            // is never run (no loop->run()), and disconnect() tears it down.
            $manager = $this->manager('http://master.example:1', static fn (): array => ['::1', '127.0.0.1']);

            $build = new ReflectionMethod($manager, 'buildDialLegs');
            $build->setAccessible(true);
            $legsProp = new ReflectionProperty($manager, 'dialLegs');
            $legsProp->setAccessible(true);
            $legsProp->setValue($manager, $build->invoke($manager, [
                'uri' => 'ws://master.example:1/relay/federation/x',
                'transport' => '',
                'socket_context' => [],
            ]));

            // A connecting (not connected) leg — the black-hole state.
            $staleLeg = $this->createMock(AsyncTcpConnection::class);
            $connProp = new ReflectionProperty($manager, 'masterConnection');
            $connProp->setAccessible(true);
            $connProp->setValue($manager, $staleLeg);

            // The watchdog fires for THIS leg; it must drop the slot and dial
            // leg 1. We assert the rotation itself — the successor's own
            // failure belongs to the bounded-gate pins above.
            $manager->handleDialConnectTimeout($staleLeg);

            self::assertSame(
                1,
                $manager->getDialFamilyRotations(),
                'the connect-watchdog must rotate to the next family',
            );

            $manager->disconnectFromMaster();
        } finally {
            Worker::$globalEvent = $prevLoop;
        }
    }

    /**
     * A stale watchdog event (a superseded leg) is refused — the identity
     * guard the vendor-event arms already enforce, applied to the new timer.
     */
    public function testStaleWatchdogEventIsRefused(): void
    {
        $prevLoop = Worker::$globalEvent;
        Worker::$globalEvent = new Select();

        try {
            $manager = $this->manager('http://master.example:8805', static fn (): array => ['::1', '127.0.0.1']);

            $current = $this->createMock(AsyncTcpConnection::class);
            $connProp = new ReflectionProperty($manager, 'masterConnection');
            $connProp->setAccessible(true);
            $connProp->setValue($manager, $current);

            $manager->handleDialConnectTimeout($this->createMock(AsyncTcpConnection::class));

            self::assertSame(0, $manager->getDialFamilyRotations(), 'a stale timeout must not rotate');
        } finally {
            Worker::$globalEvent = $prevLoop;
        }
    }

    /**
     * Production wiring: the container resolves the leaf dial's family
     * fallback through the class's own getaddrinfo reader. A dual-stack
     * host must answer IPv6-first (the vendor's own try-order), so the happy
     * path is unchanged and the fallback reaches the A record.
     */
    public function testSystemResolverIsIPv6FirstAndDeduplicated(): void
    {
        $addresses = FederationPeerManager::systemDialAddresses('localhost');

        self::assertNotEmpty($addresses, 'localhost must resolve to at least one family');

        // Dedup: no repeats.
        self::assertCount(count(array_unique($addresses)), $addresses);

        // Every returned token is a valid IP literal (the dial brackets v6).
        foreach ($addresses as $address) {
            self::assertNotFalse(filter_var($address, FILTER_VALIDATE_IP), "resolver returned a non-IP: $address");
        }

        // On a dual-stack box the first candidate is IPv6 — the posture the
        // finding describes. On a v4-only box the list is just the A answer.
        $hasV6 = false;
        $hasV4 = false;
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $hasV6 = true;
            }

            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $hasV4 = true;
            }
        }

        if ($hasV6 && $hasV4) {
            self::assertNotFalse(
                filter_var($addresses[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6),
                'with both families present, the first candidate must be IPv6 (getaddrinfo order)',
            );
        } else {
            // Single-family box: disclose which one loopback offered.
            self::markTestIncomplete(sprintf(
                'this box resolves localhost to %s only; the IPv6-first ordering '
                . 'cannot be observed here (v6=%s v4=%s)',
                $hasV6 ? 'IPv6' : 'IPv4',
                $hasV6 ? 'yes' : 'no',
                $hasV4 ? 'yes' : 'no',
            ));
        }
    }

    /**
     * An unresolvable host answers the resolver with nothing, and the dial
     * falls back to the historical single unpinned leg (fail-quiet) rather
     * than stranding on an empty leg list.
     */
    public function testResolverMissFallsBackToUnpinnedSingleLeg(): void
    {
        $manager = $this->manager('https://master.example:8805', static fn (): array => []);

        $build = new ReflectionMethod($manager, 'buildDialLegs');
        $build->setAccessible(true);

        $plan = ['uri' => 'ws://master.example:8805/relay/federation/x', 'transport' => '', 'socket_context' => []];

        /** @var array<int, array{uri: string}> $legs */
        $legs = $build->invoke($manager, $plan);

        self::assertCount(1, $legs, 'a resolver miss yields the single unpinned leg');
        self::assertSame($plan['uri'], $legs[0]['uri'], 'the unpinned leg is the plan verbatim');
    }

    /**
     * An IP-literal peer host has no families to rotate through: the plan
     * stays a single leg even with a resolver wired (which would otherwise be
     * a pointless second dial of the same address).
     */
    public function testIpLiteralHostNeverRotates(): void
    {
        $manager = $this->manager(
            'https://127.0.0.1:8805',
            static fn (): array => ['::1', '127.0.0.1'],
        );

        $build = new ReflectionMethod($manager, 'buildDialLegs');
        $build->setAccessible(true);

        $plan = ['uri' => 'ws://127.0.0.1:8805/relay/federation/x', 'transport' => '', 'socket_context' => []];

        /** @var array<int, array{uri: string}> $legs */
        $legs = $build->invoke($manager, $plan);

        self::assertCount(1, $legs, 'a literal IPv4 host dials exactly one leg');
        self::assertSame($plan['uri'], $legs[0]['uri']);
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::rrmdir($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
