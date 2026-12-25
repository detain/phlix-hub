<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Hub\ClaimRequestHandler;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Shared\Hub\HeartbeatDto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * S-tunnel-006 (finding hub-tunnel-006): when a transaction fails because the
 * pooled connection died first (MySQL 2006/2013), rollBackTrans() itself
 * throws — and that secondary failure must not mask the original,
 * diagnosable error. Each catch arm in the claim/heartbeat/relay/sharing
 * family now rolls back best-effort (its own try/catch, logging the rollback
 * failure) and rethrows the original Throwable unchanged.
 *
 * Every test injects a throwing rollback behind a throwing statement and
 * pins three things: the ORIGINAL exception object propagates verbatim
 * (assertSame identity, not just message equality), the rollback was
 * actually attempted, and the secondary failure was announced through the
 * logger instead of swallowed.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class RollbackPreservesOriginalExceptionTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-rollback-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    #[\Override]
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

    /**
     * The failure the finding describes: connection death mid-transaction.
     */
    private function original(): RuntimeException
    {
        return new RuntimeException('SQLSTATE[HY000]: MySQL server has gone away (2006)');
    }

    /**
     * The secondary failure that used to swallow it: ROLLBACK on the dead
     * socket throws too.
     */
    private function rollbackFailure(): RuntimeException
    {
        return new RuntimeException('rollBackTrans failed: link dropped during ROLLBACK');
    }

    /**
     * Fake DB whose rollBackTrans throws the secondary failure exactly once.
     *
     * @param callable(string $sql): array<mixed> $answer
     *        statement classifier; throwing from it plays the original error.
     */
    private function dbWithThrowingRollback(callable $answer): Connection&MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @return array<mixed> */
            static fn (string $sql, mixed $params = null): array => $answer($sql),
        );
        $db->method('beginTrans')->willReturn(true);
        $db->expects($this->once())
            ->method('rollBackTrans')
            ->willThrowException($this->rollbackFailure());

        return $db;
    }

    /**
     * Run $call expecting the original Throwable to surface verbatim, and
     * pin that the logger announced the masked-rollback failure.
     */
    private function assertOriginalSurvivesThrowingRollback(
        Throwable $original,
        StructuredLogger&MockObject $logger,
        callable $call,
    ): void {
        $logger->expects($this->once())->method('error');

        try {
            $call();
        } catch (Throwable $surfaced) {
            self::assertSame(
                $original,
                $surfaced,
                'the original error must propagate unchanged — a throwing rollback must not replace it',
            );

            return;
        }

        $this->fail('expected the original failure to propagate');
    }

    public function testClaimRollbackFailurePreservesOriginalException(): void
    {
        $original = $this->original();
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'AAAA', 'kid' => 'k1', 'alg' => 'EdDSA'];

        $db = $this->dbWithThrowingRollback(static function (string $sql) use ($original, $jwk): array {
            if (str_contains($sql, 'FROM server_claims')) {
                return [[
                    'id' => 'claim-row-1',
                    'expires_at' => time() + 600,
                    'claimed_by' => null,
                    'public_key_jwk' => (string) json_encode($jwk),
                    'hostname_candidates_json' => '[]',
                    'server_name' => 'Srv',
                    'version' => '0.11.0',
                ]];
            }
            if (str_contains($sql, 'INSERT INTO servers')) {
                throw $original;
            }

            return [];
        });

        $logger = $this->createMock(StructuredLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService(
                new Ed25519KeyManager($this->tmpDir . '/key.pem'),
                'https://hub.example.com',
            ),
            $logger,
            $this->createMock(AuditLogger::class),
            'https://hub.example.com',
        );

        $this->assertOriginalSurvivesThrowingRollback(
            $original,
            $logger,
            static fn (): array => $handler->handleClaimCode('ABCD-EFGH', 'user-1'),
        );
    }

    public function testHeartbeatRollbackFailurePreservesOriginalException(): void
    {
        $serverId = 'server-rollback-1';
        $original = $this->original();

        $db = $this->dbWithThrowingRollback(static function (string $sql) use ($serverId, $original): array {
            if (str_contains($sql, 'FOR UPDATE')) {
                return [['id' => $serverId]];
            }
            if (str_contains($sql, 'UPDATE servers')) {
                throw $original;
            }

            return [];
        });

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/hb-key.pem');
        $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $token = $jwtService->createEnrollmentJwt($serverId);

        $logger = $this->createMock(StructuredLogger::class);
        $handler = new HeartbeatHandler($db, $jwtService, $logger, new RateLimiter(60, 30));

        $heartbeat = new HeartbeatDto(
            serverId: $serverId,
            version: '0.11.0',
            timestamp: time(),
            uptimeSeconds: 60,
            activeSessions: 0,
            activeTranscodes: 0,
            hostnameCandidates: [],
        );

        $this->assertOriginalSurvivesThrowingRollback(
            $original,
            $logger,
            static function () use ($handler, $serverId, $token, $heartbeat): void {
                $handler->handle($serverId, $token, $heartbeat);
            },
        );
    }

    public function testRelaySessionRollbackFailurePreservesOriginalException(): void
    {
        $serverId = 'server-rollback-2';
        $original = $this->original();

        $db = $this->dbWithThrowingRollback(static function (string $sql) use ($serverId, $original): array {
            if (str_contains($sql, 'FROM servers')) {
                return [['id' => $serverId]];
            }
            if (str_contains($sql, 'UPDATE relay_sessions')) {
                throw $original;
            }

            return [];
        });

        $logger = $this->createMock(StructuredLogger::class);
        $manager = new RelaySessionManager($db, $logger);

        $this->assertOriginalSurvivesThrowingRollback(
            $original,
            $logger,
            static fn (): string => $manager->registerServer($serverId, 'worker-1'),
        );
    }

    public function testLibraryShareRollbackFailurePreservesOriginalException(): void
    {
        $original = $this->original();

        $db = $this->dbWithThrowingRollback(static function (string $sql) use ($original): array {
            if (str_contains($sql, 'FOR UPDATE') && str_contains($sql, 'FROM servers')) {
                return [['id' => 'srv-1']];
            }
            if (str_contains($sql, 'FROM servers')) {
                return [['id' => 'srv-1']];
            }
            if (str_contains($sql, 'FROM library_shares')) {
                return [];
            }
            if (str_contains($sql, 'INSERT INTO library_shares')) {
                throw $original;
            }

            return [];
        });

        $users = $this->createMock(UserRepository::class);
        $users->method('findByEmail')->willReturn(['id' => 'collab-1', 'email' => 'friend@example.com']);

        $logger = $this->createMock(StructuredLogger::class);
        $handler = new LibrarySharingHandler($db, $users, $logger, null);

        $this->assertOriginalSurvivesThrowingRollback(
            $original,
            $logger,
            static fn (): object => $handler->shareLibrary('owner-1', 'friend@example.com', 'srv-1', 'lib-1', 'Movies'),
        );
    }
}
