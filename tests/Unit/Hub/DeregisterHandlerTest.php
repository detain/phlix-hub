<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\DeregisterHandler;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\RelaySessionManager;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see DeregisterHandler}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class DeregisterHandlerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-deregister-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $files = glob($this->tmpDir . '/*');
        self::assertIsArray($files);
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    public function testDeregisterDeletesRow(): void
    {
        $serverId = 'server-to-delete';

        $db = $this->createMock(Connection::class);
        // MySQL dialect: plain DELETE, decision by affected-row count (int),
        // never `DELETE ... RETURNING` (PostgreSQL-only — raised ERROR 1064).
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::logicalAnd(
                    self::stringStartsWith('DELETE FROM servers'),
                    self::logicalNot(self::stringContains('RETURNING')),
                ),
                ['id' => $serverId],
            )
            ->willReturn(1);

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new DeregisterHandler($db, $jwtService, $logger);

        $token = $jwtService->createEnrollmentJwt($serverId);
        $handler->handle($serverId, $token);
        self::addToAssertionCount(1);
    }

    public function testDeregisterThrowsWhenDeleteAffectsNoRows(): void
    {
        $serverId = 'server-already-gone';

        $db = $this->createMock(Connection::class);
        // Row vanished between JWT check and DELETE → rowCount 0 → 404 path.
        $db->method('query')->willReturn(0);

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new DeregisterHandler($db, $jwtService, $logger);

        $token = $jwtService->createEnrollmentJwt($serverId);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_NOT_FOUND');
        $handler->handle($serverId, $token);
    }

    public function testDeregisterThrowsOnInvalidToken(): void
    {
        $db = $this->createMock(Connection::class);
        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new DeregisterHandler($db, $jwtService, $logger);

        $this->expectException(\InvalidArgumentException::class);
        $handler->handle('server-bad', 'bad-token');
    }

    public function testDeregisterThrowsOnUnknownServer(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(0);

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new DeregisterHandler($db, $jwtService, $logger);

        $token = $jwtService->createEnrollmentJwt('unknown-server');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_NOT_FOUND');
        $handler->handle('unknown-server', $token);
    }

    public function testDeregisterSeversLiveTunnelImmediately(): void
    {
        // S-tunnel-19 (phlix-hub-tunnel-046): deleting the servers row must be
        // paired with an immediate tunnel-sever publish for that server_id —
        // the fake severer stands in for the channel-broker publish.
        $serverId = 'server-to-sever';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(1);

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $logger = $this->createMock(StructuredLogger::class);

        $severed = [];
        $handler = new DeregisterHandler(
            $db,
            $jwtService,
            $logger,
            null,
            static function (string $id) use (&$severed): void {
                $severed[] = $id;
            },
        );

        $token = $jwtService->createEnrollmentJwt($serverId);
        $handler->handle($serverId, $token);

        self::assertSame([$serverId], $severed);
    }

    public function testDeregisterClosesActiveRelaySessionAsBelt(): void
    {
        // With a session manager wired, the open relay_sessions row is closed
        // from the HTTP side too (belt for broker-down; idempotent with the
        // relay-side Tunnel::close()).
        $serverId = 'server-belt';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(1);

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $logger = $this->createMock(StructuredLogger::class);

        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager
            ->expects($this->once())
            ->method('getActiveSession')
            ->with($serverId)
            ->willReturn(['id' => 'sess-9']);
        $sessionManager
            ->expects($this->once())
            ->method('closeSession')
            ->with('sess-9', 'server_deregistered');

        $handler = new DeregisterHandler(
            $db,
            $jwtService,
            $logger,
            $sessionManager,
            static function (string $id): void {
            },
        );

        $token = $jwtService->createEnrollmentJwt($serverId);
        $handler->handle($serverId, $token);
    }

    public function testDeregisterSucceedsWhenSeverPublishFails(): void
    {
        // A broker outage must never fail an already-successful deregistration:
        // the publish failure is caught and logged as a warning.
        $serverId = 'server-broker-down';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(1);

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $logger = $this->createMock(StructuredLogger::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                'Server deregistered but tunnel-sever publish failed',
                ['server_id' => $serverId, 'error' => 'broker down'],
            );

        $handler = new DeregisterHandler(
            $db,
            $jwtService,
            $logger,
            null,
            static function (string $id): void {
                throw new \RuntimeException('broker down');
            },
        );

        $token = $jwtService->createEnrollmentJwt($serverId);
        $handler->handle($serverId, $token);
        self::addToAssertionCount(1);
    }
}
