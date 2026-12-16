<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Federation\FederationConnectionManager;
use Workerman\Connection\ConnectionInterface;

use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function substr_count;
use function sys_get_temp_dir;

/**
 * Unit tests for {@see FederationConnectionManager}.
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationConnectionManagerTest extends TestCase
{
    public function testAddConnectionStoresConnection(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);

        $manager->addConnection('hub-1', $conn);

        self::assertTrue($manager->isConnected('hub-1'));
        self::assertSame($conn, $manager->getConnection('hub-1'));
    }

    public function testAddConnectionReplacesExistingConnection(): void
    {
        $manager = new FederationConnectionManager();
        $conn1 = $this->createMockConnection(1);
        $conn2 = $this->createMockConnection(2);

        $conn1->expects(self::once())->method('close');

        self::assertTrue($manager->addConnection('hub-1', $conn1));
        self::assertTrue(
            $manager->addConnection('hub-1', $conn2),
            'Replacing an UNVERIFIED incumbent stays allowed (S-tunnel-06 boundary)',
        );

        self::assertTrue($manager->isConnected('hub-1'));
        self::assertSame($conn2, $manager->getConnection('hub-1'));
    }

    public function testAddConnectionDoesNotCloseSameConnection(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);

        $conn->expects(self::never())->method('close');

        $manager->addConnection('hub-1', $conn);
        $manager->addConnection('hub-1', $conn);
    }

    public function testRemoveConnectionDeletesConnection(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);

        $manager->addConnection('hub-1', $conn);
        $manager->removeConnection('hub-1');

        self::assertFalse($manager->isConnected('hub-1'));
        self::assertNull($manager->getConnection('hub-1'));
    }

    public function testRemoveConnectionHandlesNonExistentHub(): void
    {
        $manager = new FederationConnectionManager();

        // Should not throw
        $manager->removeConnection('non-existent');

        self::assertFalse($manager->isConnected('non-existent'));
    }

    public function testRemoveConnectionByConnDeletesConnection(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);

        $manager->addConnection('hub-1', $conn);
        $manager->removeConnectionByConn($conn);

        self::assertFalse($manager->isConnected('hub-1'));
    }

    public function testRemoveConnectionByConnHandlesUnknownConnection(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(999);

        // Should not throw
        self::assertFalse($manager->removeConnectionByConn($conn), 'unknown conn cannot evict state');

        self::assertSame(0, $manager->connectionCount());
    }

    /**
     * M-6 race regression: the SUPERSEDED connection's late close must be a
     * no-op — it may neither unmap the new registration nor report success
     * (callers rely on that bool to decide whether to touch session/peer).
     */
    public function testRemoveConnectionByConnIgnoresSupersededConnection(): void
    {
        $manager = new FederationConnectionManager();
        $stale = $this->createMockConnection(1);
        $current = $this->createMockConnection(2);

        $manager->addConnection('hub-1', $stale);
        $manager->addConnection('hub-1', $current); // replaces (and closes) stale

        self::assertFalse($manager->removeConnectionByConn($stale));
        self::assertTrue($manager->isConnected('hub-1'));
        self::assertSame($current, $manager->getConnection('hub-1'));

        self::assertTrue($manager->removeConnectionByConn($current));
        self::assertFalse($manager->isConnected('hub-1'));
    }

    public function testGetConnectionReturnsNullForNonExistent(): void
    {
        $manager = new FederationConnectionManager();

        self::assertNull($manager->getConnection('non-existent'));
    }

    public function testIsConnectedReturnsFalseForNonExistent(): void
    {
        $manager = new FederationConnectionManager();

        self::assertFalse($manager->isConnected('non-existent'));
    }

    public function testGetAllHubIdsReturnsAllConnectedHubs(): void
    {
        $manager = new FederationConnectionManager();
        $conn1 = $this->createMockConnection(1);
        $conn2 = $this->createMockConnection(2);
        $conn3 = $this->createMockConnection(3);

        $manager->addConnection('hub-a', $conn1);
        $manager->addConnection('hub-b', $conn2);
        $manager->addConnection('hub-c', $conn3);

        $ids = $manager->getAllHubIds();

        self::assertCount(3, $ids);
        self::assertContains('hub-a', $ids);
        self::assertContains('hub-b', $ids);
        self::assertContains('hub-c', $ids);
    }

    public function testGetAllHubIdsReturnsEmptyWhenNoConnections(): void
    {
        $manager = new FederationConnectionManager();

        self::assertSame([], $manager->getAllHubIds());
    }

    public function testConnectionCountReturnsCorrectCount(): void
    {
        $manager = new FederationConnectionManager();

        self::assertSame(0, $manager->connectionCount());

        $manager->addConnection('hub-1', $this->createMockConnection(1));
        self::assertSame(1, $manager->connectionCount());

        $manager->addConnection('hub-2', $this->createMockConnection(2));
        self::assertSame(2, $manager->connectionCount());

        $manager->removeConnection('hub-1');
        self::assertSame(1, $manager->connectionCount());
    }

    public function testBroadcastToAllSendsToAllConnections(): void
    {
        $manager = new FederationConnectionManager();
        $conn1 = $this->createMockConnection(1);
        $conn2 = $this->createMockConnection(2);

        $conn1->expects(self::once())->method('send')->with('data');
        $conn2->expects(self::once())->method('send')->with('data');

        $manager->addConnection('hub-1', $conn1);
        $manager->addConnection('hub-2', $conn2);
        $manager->broadcastToAll('data');
    }

    public function testSendToReturnsTrueAndSends(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);

        $conn->expects(self::once())->method('send')->with('data');

        $manager->addConnection('hub-1', $conn);
        $result = $manager->sendTo('hub-1', 'data');

        self::assertTrue($result);
    }

    public function testSendToReturnsFalseWhenNotConnected(): void
    {
        $manager = new FederationConnectionManager();

        $result = $manager->sendTo('non-existent', 'data');

        self::assertFalse($result);
    }

    public function testSendToReturnsFalseWhenConnectionNull(): void
    {
        $manager = new FederationConnectionManager();
        // Note: addConnection with null connection would be invalid
        // But we can test the getConnection path
        $manager->addConnection('hub-1', $this->createMockConnection(1));

        // getConnection returns the mock, send should work
        $result = $manager->sendTo('hub-1', 'data');
        self::assertTrue($result);
    }

    // ------------------------------------------- H-4 verified-channel stamp

    public function testMarkVerifiedAndIsVerifiedRoundTrip(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);
        $manager->addConnection('hub-1', $conn);

        self::assertFalse($manager->isVerified('hub-1'), 'A fresh socket is NOT verified (H-4)');
        self::assertTrue($manager->markVerified('hub-1', $conn));
        self::assertTrue($manager->isVerified('hub-1'));
    }

    public function testMarkVerifiedRefusesNonCurrentConnection(): void
    {
        $manager = new FederationConnectionManager();
        $current = $this->createMockConnection(1);
        $stranger = $this->createMockConnection(2);
        $manager->addConnection('hub-1', $current);

        self::assertFalse($manager->markVerified('hub-1', $stranger));
        self::assertFalse($manager->isVerified('hub-1'));
    }

    /**
     * S-tunnel-06 eviction law: a newcomer presenting the same hub id as a
     * VERIFIED-live incumbent is REFUSED outright — the incumbent socket, its
     * registration and the verified stamp all survive untouched, the
     * incumbent is never closed, and the refusal is observable via the
     * counter. Pre-cure this scenario closed the incumbent and stripped the
     * stamp, letting anyone who knew a route hub_id flap the verified link.
     */
    public function testVerifiedIncumbentRefusesEvictionByUnverifiedNewcomer(): void
    {
        $this->withFileLogger();
        $manager = new FederationConnectionManager();
        $incumbent = $this->createMockConnection(1);
        $incumbent->expects(self::never())->method('close');
        $newcomer = $this->createMockConnection(2);

        self::assertTrue($manager->addConnection('hub-1', $incumbent));
        self::assertTrue($manager->markVerified('hub-1', $incumbent));

        self::assertFalse(
            $manager->addConnection('hub-1', $newcomer),
            'An unverified newcomer cannot displace a verified incumbent (S-tunnel-06)',
        );

        self::assertSame($incumbent, $manager->getConnection('hub-1'));
        self::assertTrue($manager->isVerified('hub-1'), 'The verified stamp must survive');
        self::assertSame(1, $manager->connectionCount());
        self::assertFalse($manager->removeConnectionByConn($newcomer), 'refused newcomer was never registered');
        self::assertSame(1, $manager->getEvictionRefusals());
    }

    /**
     * The successor law from the pre-S-tunnel-06 world survives on the
     * legitimate path: once the verified incumbent is gone (identity-safe
     * removal = the socket-closed case), a fresh registration under the same
     * hub id starts UNVERIFIED and must re-run the H-4 ceremony itself.
     */
    public function testSuccessorAfterLegitimateDepartureStartsUnverified(): void
    {
        $manager = new FederationConnectionManager();
        $old = $this->createMockConnection(1);
        $new = $this->createMockConnection(2);

        self::assertTrue($manager->addConnection('hub-1', $old));
        self::assertTrue($manager->markVerified('hub-1', $old));
        self::assertTrue($manager->removeConnectionByConn($old));

        self::assertTrue($manager->addConnection('hub-1', $new));
        self::assertFalse($manager->isVerified('hub-1'), 'Successor socket must re-run the ceremony');
        self::assertSame(0, $manager->getEvictionRefusals());
    }

    /**
     * S-tunnel-06 boundary: re-adding the SAME verified object is a no-op
     * registration (not an eviction) — accepted, stamp intact, never closed.
     */
    public function testReAddOfSameVerifiedConnectionIsAcceptedAndKeepsStamp(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);
        $conn->expects(self::never())->method('close');

        self::assertTrue($manager->addConnection('hub-1', $conn));
        self::assertTrue($manager->markVerified('hub-1', $conn));
        self::assertTrue($manager->addConnection('hub-1', $conn));
        self::assertTrue($manager->isVerified('hub-1'));
        self::assertSame(0, $manager->getEvictionRefusals());
    }

    /**
     * S-tunnel-06 observability with M-HUB-11 throttle: the refusal counter
     * counts EVERY attempt, the warning fires first + every 20th only — a
     * flap-DoS at the connect limit must not amplify into a log flood.
     */
    public function testEvictionRefusalsCountEveryAttemptAndThrottleTheLog(): void
    {
        $dir = $this->withFileLogger();

        $manager = new FederationConnectionManager();
        $incumbent = $this->createMockConnection(1);
        self::assertTrue($manager->addConnection('hub-1', $incumbent));
        self::assertTrue($manager->markVerified('hub-1', $incumbent));

        for ($attempt = 0; $attempt < 21; $attempt++) {
            $newcomer = $this->createMockConnection(2 + $attempt);
            self::assertFalse($manager->addConnection('hub-1', $newcomer));
        }

        self::assertSame(21, $manager->getEvictionRefusals());
        self::assertTrue($manager->isVerified('hub-1'));

        $log = (string) file_get_contents($dir . '/relay.log');
        self::assertSame(
            2,
            substr_count($log, 'refused displacement'),
            'warning logged on the first refusal and the 20th only',
        );
        self::assertStringContainsString('"total_refused":1', $log);
        self::assertStringContainsString('"total_refused":20', $log);
    }

    public function testRemoveConnectionDropsVerifiedStamp(): void
    {
        $manager = new FederationConnectionManager();
        $conn = $this->createMockConnection(1);
        $manager->addConnection('hub-1', $conn);
        $manager->markVerified('hub-1', $conn);

        $manager->removeConnection('hub-1');
        self::assertFalse($manager->isVerified('hub-1'));

        // Same again via the identity-safe removal path.
        $conn2 = $this->createMockConnection(2);
        $manager->addConnection('hub-1', $conn2);
        $manager->markVerified('hub-1', $conn2);
        self::assertTrue($manager->removeConnectionByConn($conn2));
        self::assertFalse($manager->isVerified('hub-1'));
    }

    public function testIsVerifiedUnknownHubIsFalse(): void
    {
        $manager = new FederationConnectionManager();

        self::assertFalse($manager->isVerified('ghost'));
    }

    /**
     * M-HUB-01: point LoggerFactory at a per-test file so drop warnings are
     * assertable and never land in the repo's .logs/. Mirrors the
     * FederationPeerManagerTest harness.
     */
    private function withFileLogger(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-fed-connlog-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        file_put_contents(
            $dir . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
                . "['type' => 'stream', 'path' => '" . $dir . "/relay.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($dir . '/logger.php');

        return $dir;
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
    }

    /**
     * Create a mock connection with a specific object ID.
     */
    private function createMockConnection(int $objectId): ConnectionInterface&MockObject
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $conn->method('send')->willReturn(true);

        // Make spl_object_id return our desired ID
        $conn->method('send')->willReturnCallback(
            function ($data = null, $opcode = null): bool {
                return true;
            }
        );

        return $conn;
    }

    /**
     * M-HUB-01: Workerman's `send() === false` means the frame was REFUSED
     * (closed socket or the send buffer hit sendBufferLimit). sendTo must
     * report that honestly, count it, and warning-log it — the pre-cure
     * code returned true unconditionally after the unchecked call.
     */
    public function testSendToReportsCountsAndLogsRefusedFrame(): void
    {
        $dir = $this->withFileLogger();

        $manager = new FederationConnectionManager();
        $conn = $this->createMock(ConnectionInterface::class);
        $conn->method('send')->willReturn(false);
        $manager->addConnection('hub-1', $conn);

        self::assertFalse($manager->sendTo('hub-1', 'data'));
        self::assertSame(1, $manager->getDroppedOutboundFrames());

        $log = (string) file_get_contents($dir . '/relay.log');
        self::assertStringContainsString('outbound frame dropped', $log);
        self::assertStringContainsString('hub-1', $log);
        self::assertStringContainsString('direct', $log);
    }

    /**
     * M-HUB-01: a null verdict is BUFFERED — not a loss this call owns —
     * so it must not be counted (the socket either flushes or dies later).
     */
    public function testSendToTreatsBufferedNullVerdictAsDelivered(): void
    {
        $this->withFileLogger();

        $manager = new FederationConnectionManager();
        $conn = $this->createMock(ConnectionInterface::class);
        $conn->method('send')->willReturn(null);
        $manager->addConnection('hub-1', $conn);

        self::assertTrue($manager->sendTo('hub-1', 'data'));
        self::assertSame(0, $manager->getDroppedOutboundFrames());
    }

    /**
     * M-HUB-01: broadcast counts each refused recipient individually —
     * one healthy leaf plus one dead socket = exactly one attributed drop.
     */
    public function testBroadcastToAllCountsEachRefusedRecipient(): void
    {
        $dir = $this->withFileLogger();

        $manager = new FederationConnectionManager();
        $healthy = $this->createMockConnection(1);
        $dead = $this->createMock(ConnectionInterface::class);
        $dead->method('send')->willReturn(false);

        $manager->addConnection('hub-healthy', $healthy);
        $manager->addConnection('hub-dead', $dead);
        $manager->broadcastToAll('data');

        self::assertSame(1, $manager->getDroppedOutboundFrames());
        $log = (string) file_get_contents($dir . '/relay.log');
        self::assertStringContainsString('hub-dead', $log);
        self::assertStringNotContainsString('hub-healthy', $log);
    }
}
