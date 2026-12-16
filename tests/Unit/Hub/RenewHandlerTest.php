<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Hub\AuditLogRepository;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\RenewHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see RenewHandler}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class RenewHandlerTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-renew-test-' . uniqid();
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

    private function makeJwtService(): EnrollmentJwtService
    {
        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        return new EnrollmentJwtService($keyManager, 'https://hub.example.com');
    }

    public function testRenewReturnsFreshJwtForValidToken(): void
    {
        $serverId = 'server-renew';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => $serverId]]);

        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new RenewHandler($db, $jwtService, $logger);

        $currentToken = $jwtService->createEnrollmentJwt($serverId);
        $newToken = $handler->handle($serverId, $currentToken);

        self::assertNotSame('', $newToken);
        self::assertSame(3, substr_count($newToken, '.') + 1);

        // The freshly minted token must itself validate as a real enrollment JWT.
        $kid = $this->extractKid($newToken);
        $payload = $jwtService->validateEnrollmentJwt($newToken, $kid);
        self::assertNotNull($payload);
        self::assertSame($serverId, $payload['server_id'] ?? null);
    }

    public function testRenewThrowsOnInvalidToken(): void
    {
        $db = $this->createMock(Connection::class);
        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new RenewHandler($db, $jwtService, $logger);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ENROLLMENT_TOKEN_EXPIRED');
        $handler->handle('server-bad', 'bad-token');
    }

    public function testRenewThrowsOnExpiredToken(): void
    {
        $db = $this->createMock(Connection::class);
        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new RenewHandler($db, $jwtService, $logger);

        // TTL of -1 produces an already-expired token.
        $expiredToken = $jwtService->createEnrollmentJwt('server-exp', -1);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ENROLLMENT_TOKEN_EXPIRED');
        $handler->handle('server-exp', $expiredToken);
    }

    public function testRenewThrowsServerNotFoundOnIdMismatch(): void
    {
        $db = $this->createMock(Connection::class);
        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new RenewHandler($db, $jwtService, $logger);

        // Token is for a different server than the path id.
        $token = $jwtService->createEnrollmentJwt('server-a');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_NOT_FOUND');
        $handler->handle('server-b', $token);
    }

    public function testRenewThrowsServerNotFoundWhenRowMissing(): void
    {
        $serverId = 'server-gone';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new RenewHandler($db, $jwtService, $logger);

        $token = $jwtService->createEnrollmentJwt($serverId);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_NOT_FOUND');
        $handler->handle($serverId, $token);
    }

    public function testSecondRenewInsideWindowIsThrottled(): void
    {
        $serverId = 'server-throttle';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => $serverId]]);

        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        // Budget of 2: first hit passes, second hit inside the window is limited.
        $handler = new RenewHandler(
            $db,
            $jwtService,
            $logger,
            new RateLimiter(windowSeconds: 60, maxAttempts: 2),
        );

        $token = $jwtService->createEnrollmentJwt($serverId);
        self::assertNotSame('', $handler->handle($serverId, $token));

        $this->expectException(RateLimitException::class);
        $handler->handle($serverId, $token);
    }

    public function testAuditRowWrittenPerMint(): void
    {
        $serverId = 'server-audit';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => $serverId]]);

        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $rows = [];
        $audit = $this->recordingAuditRepo($rows);
        $handler = new RenewHandler($db, $jwtService, $logger, auditRepo: $audit);

        $token = $jwtService->createEnrollmentJwt($serverId);
        $handler->handle($serverId, $token);

        self::assertCount(1, $rows);
        self::assertSame('enrollment_renewed', $rows[0]['event']);
        self::assertSame($serverId, $rows[0]['resource']);
        self::assertTrue($rows[0]['success']);
        self::assertSame(['server_id' => $serverId], $rows[0]['context']);
    }

    public function testThrottledRenewWritesNoSecondAuditRow(): void
    {
        $serverId = 'server-throttle-audit';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => $serverId]]);

        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $rows = [];
        $audit = $this->recordingAuditRepo($rows);
        $handler = new RenewHandler(
            $db,
            $jwtService,
            $logger,
            new RateLimiter(windowSeconds: 60, maxAttempts: 2),
            $audit,
        );

        $token = $jwtService->createEnrollmentJwt($serverId);
        $handler->handle($serverId, $token);

        $throttled = false;
        try {
            $handler->handle($serverId, $token);
        } catch (RateLimitException) {
            $throttled = true;
        }

        self::assertTrue($throttled, 'Second renew inside the window must be throttled.');
        self::assertCount(1, $rows, 'A throttled renewal must mint no token and write no audit row.');
    }

    public function testRateLimitKeyedByServerId(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => 'any']]);

        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);
        $handler = new RenewHandler(
            $db,
            $jwtService,
            $logger,
            new RateLimiter(windowSeconds: 60, maxAttempts: 2),
        );

        $tokenA = $jwtService->createEnrollmentJwt('server-a');
        $tokenB = $jwtService->createEnrollmentJwt('server-b');

        // One renewal each: separate buckets, so server-b is not throttled by server-a.
        self::assertNotSame('', $handler->handle('server-a', $tokenA));
        self::assertNotSame('', $handler->handle('server-b', $tokenB));

        // server-a's second hit exhausts only server-a's bucket.
        $this->expectException(RateLimitException::class);
        $handler->handle('server-a', $tokenA);
    }

    public function testAuditFailureDoesNotFailRenew(): void
    {
        $serverId = 'server-audit-down';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['id' => $serverId]]);

        $jwtService = $this->makeJwtService();
        $logger = $this->createMock(StructuredLogger::class);

        $audit = $this->createMock(AuditLogRepository::class);
        $audit->method('log')->willThrowException(new RuntimeException('audit db down'));

        $handler = new RenewHandler($db, $jwtService, $logger, auditRepo: $audit);

        $token = $jwtService->createEnrollmentJwt($serverId);

        // A down audit database degrades the record, not the renewal.
        self::assertNotSame('', $handler->handle($serverId, $token));
    }

    /**
     * Recording stand-in for {@see AuditLogRepository}: every log() call is
     * captured into $rows instead of hitting the database, so a renewal can be
     * observed end-to-end without a real audit table.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function recordingAuditRepo(array &$rows): AuditLogRepository
    {
        $rows = [];
        $repo = $this->createMock(AuditLogRepository::class);
        $repo->method('log')->willReturnCallback(
            /**
             * @param array<string, mixed> $context
             */
            function (
                string $event,
                ?string $userId = null,
                ?string $sessionId = null,
                ?string $deviceId = null,
                ?string $resource = null,
                ?string $action = null,
                bool $success = true,
                ?string $reason = null,
                ?string $ipAddress = null,
                ?string $userAgent = null,
                array $context = []
            ) use (&$rows): void {
                $rows[] = ['event' => $event, 'resource' => $resource, 'success' => $success, 'context' => $context];
            }
        );

        return $repo;
    }

    /**
     * Extract the `kid` from a JWT header for validation in assertions.
     */
    private function extractKid(string $token): string
    {
        $parts = explode('.', $token);
        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        self::assertNotFalse($decoded);
        /** @var array<string, mixed> $header */
        $header = json_decode($decoded, true);
        /** @var string $kid */
        $kid = $header['kid'] ?? '';
        return $kid;
    }
}
