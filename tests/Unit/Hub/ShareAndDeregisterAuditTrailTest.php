<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\DeregisterHandler;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\LibraryShare;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Workerman\MySQL\Connection;

/**
 * hub-tunnel-069 (S-tunnel-049): the share grant/revoke and server
 * deregister mutations must leave DURABLE audit rows — one per mutation that
 * actually landed, none on a refusal. Before this step the three writes were
 * visible only as app-log prose (StructuredLogger lines); the audit_logs
 * table, which is what the admin activity feed and GET /api/v1/me/audit-logs
 * read, stayed silent while neighbors (claim, signup, login) persisted their
 * security-relevant transitions.
 *
 * The law these pins hold: the audit write rides the VERIFIED success —
 * after the commit for a grant, after the affected-row verdict for revoke
 * and deregister — so a rolled-back or refused mutation can never leave a
 * row claiming it happened (tunnel-017's log law, applied durably).
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class ShareAndDeregisterAuditTrailTest extends TestCase
{
    private Connection&MockObject $db;
    private UserRepository&MockObject $users;
    private StructuredLogger&MockObject $logger;
    private AuditLogger&MockObject $audit;

    /** @var list<array<string, mixed>> rows captured from logLibraryShareGrant */
    private array $grantRows = [];

    /** @var list<array<string, mixed>> rows captured from logLibraryShareRevoke */
    private array $revokeRows = [];

    /** @var list<array<string, mixed>> rows captured from logServerDeregister */
    private array $deregisterRows = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->createMock(Connection::class);
        $this->users = $this->createMock(UserRepository::class);
        $this->logger = $this->createMock(StructuredLogger::class);
        $this->audit = $this->createMock(AuditLogger::class);

        $this->audit->method('logLibraryShareGrant')
            ->willReturnCallback(function (
                string $ownerId,
                string $shareId,
                string $collaboratorId,
                string $serverId,
                string $libraryId,
                string $permission,
            ): void {
                $this->grantRows[] = [
                    'owner' => $ownerId,
                    'share' => $shareId,
                    'collab' => $collaboratorId,
                    'server' => $serverId,
                    'library' => $libraryId,
                    'permission' => $permission,
                ];
            });
        $this->audit->method('logLibraryShareRevoke')
            ->willReturnCallback(function (string $ownerId, string $shareId): void {
                $this->revokeRows[] = ['owner' => $ownerId, 'share' => $shareId];
            });
        $this->audit->method('logServerDeregister')
            ->willReturnCallback(function (string $serverId): void {
                $this->deregisterRows[] = ['server' => $serverId];
            });
    }

    private function sharingHandler(): LibrarySharingHandler
    {
        return new LibrarySharingHandler($this->db, $this->users, $this->logger, null, $this->audit);
    }

    /** Stub answering a fresh-tuple grant: owner owns the server, tuple free. */
    private function grantableDb(): void
    {
        $this->users->method('findByEmail')->willReturn(['id' => 'collab-1']);
        $this->db->method('query')->willReturnCallback(function (string $sql) {
            if (str_contains($sql, 'SELECT id FROM servers')) {
                return [['id' => 'server-1']];
            }
            if (str_contains($sql, 'FROM library_shares')) {
                return [];
            }
            return [];
        });
    }

    public function testFreshGrantWritesExactlyOneAuditRow(): void
    {
        $this->grantableDb();

        $share = $this->sharingHandler()->shareLibrary(
            ownerId: 'owner-1',
            collaboratorEmail: 'friend@example.com',
            serverId: 'server-1',
            libraryId: 'lib-1',
            libraryName: 'My Movies',
            permission: LibraryShare::PERMISSION_READ,
        );

        self::assertCount(1, $this->grantRows, 'one durable row per landed grant');
        self::assertSame('owner-1', $this->grantRows[0]['owner']);
        self::assertSame($share->id, $this->grantRows[0]['share']);
        self::assertSame('collab-1', $this->grantRows[0]['collab']);
        self::assertSame('server-1', $this->grantRows[0]['server']);
        self::assertSame('lib-1', $this->grantRows[0]['library']);
        self::assertSame('read', $this->grantRows[0]['permission']);
    }

    public function testReactivatedGrantWritesExactlyOneAuditRow(): void
    {
        $revokedRow = [
            'id' => 'old-share',
            'owner_user_id' => 'owner-1',
            'collaborator_user_id' => 'collab-1',
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'library_name' => 'My Movies',
            'permission_level' => 'read',
            'granted_by' => 'owner-1',
            'created_at' => time() - 86400,
            'expires_at' => null,
            'revoked_at' => time() - 3600,
        ];
        $this->users->method('findByEmail')->willReturn(['id' => 'collab-1']);
        $this->db->method('query')->willReturnCallback(
            static function (string $sql) use ($revokedRow) {
                if (str_contains($sql, 'SELECT id FROM servers')) {
                    return [['id' => 'server-1']];
                }
                if (str_contains($sql, 'UPDATE library_shares') && str_contains($sql, 'revoked_at = NULL')) {
                    return 1;
                }
                if (str_contains($sql, 'FROM library_shares')) {
                    return [$revokedRow];
                }
                return [];
            },
        );

        $this->sharingHandler()->shareLibrary(
            ownerId: 'owner-1',
            collaboratorEmail: 'friend@example.com',
            serverId: 'server-1',
            libraryId: 'lib-1',
            libraryName: 'My Movies',
            permission: LibraryShare::PERMISSION_READWRITE,
        );

        self::assertCount(1, $this->grantRows, 'the reactivate arm is a grant and certifies as one');
        self::assertSame('old-share', $this->grantRows[0]['share']);
        self::assertSame('readwrite', $this->grantRows[0]['permission']);
    }

    public function testRefusedGrantsWriteNoAuditRow(): void
    {
        // Absent collaborator (404).
        $this->users->method('findByEmail')->willReturn(null);
        try {
            $this->sharingHandler()->shareLibrary('owner-1', 'ghost@example.com', 'server-1', 'lib-1', 'My Movies');
            self::fail('expected the absent-user refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(404, $e->getCode());
        }

        // Non-owner of the server (403). Fresh collaborators so the first
        // scenario's null-stub cannot shadow the second (PHPUnit binds the
        // FIRST matching method() rule).
        $this->users = $this->createMock(UserRepository::class);
        $this->users->method('findByEmail')->willReturn(['id' => 'collab-1']);
        $this->db = $this->createMock(Connection::class);
        $this->db->method('query')->willReturnCallback(
            static fn (string $sql): array => str_contains($sql, 'SELECT id FROM servers') ? [] : [],
        );
        try {
            $this->sharingHandler()->shareLibrary('owner-1', 'friend@example.com', 'server-1', 'lib-1', 'My Movies');
            self::fail('expected the ownership refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(403, $e->getCode());
        }

        self::assertSame([], $this->grantRows, 'a refusal must never certify a grant that did not land');
    }

    public function testDuplicateGrantRefusalWritesNoAuditRow(): void
    {
        $live = new LibraryShare(
            id: 'live-share',
            ownerUserId: 'owner-1',
            collaboratorUserId: 'collab-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            libraryName: 'My Movies',
            permissionLevel: 'read',
            createdAt: time(),
        );
        $this->users->method('findByEmail')->willReturn(['id' => 'collab-1']);
        $this->db->method('query')->willReturnCallback(
            static function (string $sql) use ($live) {
                if (str_contains($sql, 'SELECT id FROM servers')) {
                    return [['id' => 'server-1']];
                }
                if (str_contains($sql, 'FROM library_shares')) {
                    return [$live->toPayload()];
                }
                return [];
            },
        );

        try {
            $this->sharingHandler()->shareLibrary('owner-1', 'friend@example.com', 'server-1', 'lib-1', 'My Movies');
            self::fail('expected the duplicate-tuple refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(409, $e->getCode());
        }

        self::assertSame([], $this->grantRows);
    }

    /**
     * The share row findShareById reads: live, owned by owner-1.
     *
     * @return array<string, mixed>
     */
    private function liveShareRow(): array
    {
        $share = new LibraryShare(
            id: 'share-1',
            ownerUserId: 'owner-1',
            collaboratorUserId: 'collab-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            libraryName: 'My Movies',
            permissionLevel: 'read',
            createdAt: time(),
        );

        return $share->toPayload();
    }

    public function testLandedRevokeWritesExactlyOneAuditRow(): void
    {
        $row = $this->liveShareRow();
        $this->db->method('query')->willReturnCallback(
            static function (string $sql) use ($row) {
                if (str_contains($sql, 'UPDATE library_shares')) {
                    return 1;
                }
                if (str_contains($sql, 'FROM servers')) {
                    return [['id' => 'server-1']];
                }
                if (str_contains($sql, 'FROM library_shares')) {
                    return [$row];
                }
                return [];
            },
        );

        $this->sharingHandler()->revokeShare('owner-1', 'share-1');

        self::assertCount(1, $this->revokeRows);
        self::assertSame('owner-1', $this->revokeRows[0]['owner']);
        self::assertSame('share-1', $this->revokeRows[0]['share']);
    }

    public function testRefusedAndIdempotentRevokesWriteNoAuditRow(): void
    {
        // Missing share (404): every read answers empty.
        $this->db->method('query')->willReturn([]);
        try {
            $this->sharingHandler()->revokeShare('owner-1', 'nope');
            self::fail('expected the not-found refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(404, $e->getCode());
        }

        // Lost concurrent race (UPDATE affects 0).
        $row = $this->liveShareRow();
        $this->db = $this->createMock(Connection::class);
        $this->db->method('query')->willReturnCallback(
            static function (string $sql) use ($row) {
                if (str_contains($sql, 'UPDATE library_shares')) {
                    return 0;
                }
                if (str_contains($sql, 'FROM servers')) {
                    return [['id' => 'server-1']];
                }
                if (str_contains($sql, 'FROM library_shares')) {
                    return [$row];
                }
                return [];
            },
        );
        try {
            $this->sharingHandler()->revokeShare('owner-1', 'share-1');
            self::fail('expected the concurrent-change refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(409, $e->getCode());
        }

        // Already-revoked: the idempotent return is not a mutation.
        $revoked = $this->liveShareRow();
        $revoked['revoked_at'] = time() - 60;
        $this->db = $this->createMock(Connection::class);
        $this->db->method('query')->willReturnCallback(
            static function (string $sql) use ($revoked) {
                if (str_contains($sql, 'FROM library_shares')) {
                    return [$revoked];
                }
                return [];
            },
        );
        $this->sharingHandler()->revokeShare('owner-1', 'share-1');

        self::assertSame([], $this->revokeRows, 'no row for a revoke that did not change anything');
    }

    public function testLandedDeregisterWritesExactlyOneAuditRow(): void
    {
        $serverId = 'server-to-deregister';
        $tmpDir = sys_get_temp_dir() . '/phlix-hub-dereg-audit-' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturn(1);

            $keyManager = new Ed25519KeyManager($tmpDir . '/key.pem');
            $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
            $handler = new DeregisterHandler(
                $db,
                $jwtService,
                $this->logger,
                null,
                static function (string $id): void {
                },
                $this->audit,
            );

            $handler->handle($serverId, $jwtService->createEnrollmentJwt($serverId));

            self::assertCount(1, $this->deregisterRows);
            self::assertSame($serverId, $this->deregisterRows[0]['server']);
        } finally {
            foreach ((glob($tmpDir . '/*') ?: []) as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    }

    public function testRefusedDeregistersWriteNoAuditRow(): void
    {
        $tmpDir = sys_get_temp_dir() . '/phlix-hub-dereg-audit-ref-' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $keyManager = new Ed25519KeyManager($tmpDir . '/key.pem');
            $jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');

            // Refused JWT: throws before any write.
            $db = $this->createMock(Connection::class);
            $handler = new DeregisterHandler(
                $db,
                $jwtService,
                $this->logger,
                null,
                static function (string $id): void {
                },
                $this->audit,
            );
            try {
                $handler->handle('server-x', 'not-a-token');
                self::fail('expected the token refusal');
            } catch (InvalidArgumentException $e) {
                self::assertSame('ENROLLMENT_TOKEN_INVALID', $e->getMessage());
            }

            // Row already gone: DELETE affects 0 → SERVER_NOT_FOUND.
            $gone = $this->createMock(Connection::class);
            $gone->method('query')->willReturn(0);
            $handler2 = new DeregisterHandler(
                $gone,
                $jwtService,
                $this->logger,
                null,
                static function (string $id): void {
                },
                $this->audit,
            );
            try {
                $handler2->handle('server-gone', $jwtService->createEnrollmentJwt('server-gone'));
                self::fail('expected the not-found refusal');
            } catch (InvalidArgumentException $e) {
                self::assertSame('SERVER_NOT_FOUND', $e->getMessage());
            }

            self::assertSame([], $this->deregisterRows, 'a refusal must never certify a deregistration');
        } finally {
            foreach ((glob($tmpDir . '/*') ?: []) as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    }
}
