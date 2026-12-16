<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Phlix\Hub\Hub\LibraryShare;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Http\Controllers\LibraryShareController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Hub\SharedLibraryDto;

/**
 * Unit tests for {@see LibraryShareController}.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class LibraryShareControllerTest extends TestCase
{
    private LibrarySharingHandler&MockObject $handler;
    private LibraryShareController $controller;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = $this->createMock(LibrarySharingHandler::class);
        $this->controller = new LibraryShareController($this->handler);
    }

    public function testCreateShareReturns401WhenNotAuthenticated(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'POST';

        $response = $this->controller->createShare($request);

        self::assertSame(401, $response->statusCode);
    }

    public function testCreateShareReturns400WhenBodyMissing(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->createShare($request);

        self::assertSame(400, $response->statusCode);
    }

    public function testCreateShareReturns201OnSuccess(): void
    {
        $share = new LibraryShare(
            id: 'share-1',
            ownerUserId: 'owner-1',
            collaboratorUserId: 'collab-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            libraryName: 'My Movies',
            permissionLevel: LibraryShare::PERMISSION_READ,
            createdAt: time(),
        );

        $this->handler->method('shareLibrary')->willReturn($share);

        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'POST';
        $request->userId = 'owner-1';
        $request->body = [
            'collaborator_email' => 'friend@example.com',
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'library_name' => 'My Movies',
            'permission' => 'read',
        ];

        $response = $this->controller->createShare($request);

        self::assertSame(201, $response->statusCode);
    }

    public function testCreateShareReturns404WhenUserNotFound(): void
    {
        $this->handler->method('shareLibrary')
            ->willThrowException(new InvalidArgumentException('User not found', 404));

        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'POST';
        $request->userId = 'owner-1';
        $request->body = [
            'collaborator_email' => 'nonexistent@example.com',
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'library_name' => 'My Movies',
        ];

        $response = $this->controller->createShare($request);

        self::assertSame(404, $response->statusCode);
    }

    // S-hub-edge-22 fix1 rotation (finding phlix-hub-edge-025): the handler
    // throws ONE 403 for unknown AND foreign-owned servers, and the controller
    // now folds it into the uniform byte-identical 404 — no existence oracle.
    // `not_server_owner` stays registered in the contracts vocabulary.
    public function testCreateShareReturns404WhenNotServerOwner(): void
    {
        $this->handler->method('shareLibrary')
            ->willThrowException(new InvalidArgumentException('You do not own this server', 403));

        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'POST';
        $request->userId = 'owner-1';
        $request->body = [
            'collaborator_email' => 'friend@example.com',
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'library_name' => 'My Movies',
        ];

        $response = $this->controller->createShare($request);

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('"code":"server.not_found"', (string) $response->body);
        self::assertStringNotContainsString('not_server_owner', (string) $response->body);
    }

    public function testCreateShareReturns409WhenShareExists(): void
    {
        $this->handler->method('shareLibrary')
            ->willThrowException(new InvalidArgumentException('Share already exists', 409));

        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'POST';
        $request->userId = 'owner-1';
        $request->body = [
            'collaborator_email' => 'friend@example.com',
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'library_name' => 'My Movies',
        ];

        $response = $this->controller->createShare($request);

        self::assertSame(409, $response->statusCode);
    }

    public function testListSharesReturnsOutgoingAndIncoming(): void
    {
        $outgoing = [
            new LibraryShare(
                id: 'share-1',
                ownerUserId: 'user-1',
                collaboratorUserId: 'collab-1',
                serverId: 'server-1',
                libraryId: 'lib-1',
                libraryName: 'My Movies',
                permissionLevel: LibraryShare::PERMISSION_READ,
                createdAt: time(),
            ),
        ];

        $incoming = [
            new SharedLibraryDto(
                shareId: 'share-2',
                ownerUserId: 'owner-2',
                ownerName: 'Other User',
                serverId: 'server-2',
                serverName: 'Other Server',
                libraryId: 'lib-2',
                libraryName: 'Their Movies',
                libraryItemCount: 50,
                permissionLevel: LibraryShare::PERMISSION_READ,
                accessUrls: ['https://other.example.com'],
                expiresAt: null,
                createdAt: 1700000123,
            ),
        ];

        $this->handler->method('getSharesForOwner')->willReturn($outgoing);
        $this->handler->method('getSharedWithMe')->willReturn($incoming);

        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'GET';
        $request->userId = 'user-1';

        $response = $this->controller->listShares($request);

        self::assertSame(200, $response->statusCode);

        // Pin the incoming wire contract the SPA's "Shared With Me" page consumes.
        /** @var array{incoming: list<array<string, mixed>>} $body */
        $body = json_decode((string) $response->body, true);
        self::assertCount(1, $body['incoming']);
        $share = $body['incoming'][0];
        self::assertSame('share-2', $share['share_id']);
        self::assertSame('Other User', $share['owner_name']);
        self::assertSame('read', $share['permission_level']);
        self::assertSame(1700000123, $share['created_at']);
        self::assertNull($share['expires_at']);
        // Keys the SPA must NOT expect — there is no status field because
        // getSharedWithMe() never returns a revoked share.
        self::assertArrayNotHasKey('status', $share);
        self::assertArrayNotHasKey('owner_email', $share);
    }

    public function testListSharesReturns401WhenNotAuthenticated(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/shares';
        $request->method = 'GET';

        $response = $this->controller->listShares($request);

        self::assertSame(401, $response->statusCode);
    }

    public function testDeleteShareReturns204OnSuccess(): void
    {
        $this->handler->expects(self::once())->method('revokeShare')
            ->with('user-1', 'share-1');

        $request = new Request();
        $request->path = '/api/v1/me/shares/share-1';
        $request->method = 'DELETE';
        $request->userId = 'user-1';

        $response = $this->controller->deleteShare($request, ['id' => 'share-1']);

        self::assertSame(204, $response->statusCode);
    }

    public function testDeleteShareReturns404WhenShareNotFound(): void
    {
        $this->handler->method('revokeShare')
            ->willThrowException(new InvalidArgumentException('Share not found', 404));

        $request = new Request();
        $request->path = '/api/v1/me/shares/nonexistent';
        $request->method = 'DELETE';
        $request->userId = 'user-1';

        $response = $this->controller->deleteShare($request, ['id' => 'nonexistent']);

        self::assertSame(404, $response->statusCode);
    }

    // S-hub-edge-22 fix1 rotation: a foreign-owned share now answers the SAME
    // 404 frame as an unknown share (M-HUB-27 uniform law); the
    // `not_share_owner` code stays registered but is never emitted on the wire.
    public function testDeleteShareReturns404WhenNotOwner(): void
    {
        $this->handler->method('revokeShare')
            ->willThrowException(new InvalidArgumentException('You do not own this share', 403));

        $request = new Request();
        $request->path = '/api/v1/me/shares/share-1';
        $request->method = 'DELETE';
        $request->userId = 'user-1';

        $response = $this->controller->deleteShare($request, ['id' => 'share-1']);

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('"code":"share_not_found"', (string) $response->body);
        self::assertStringNotContainsString('not_share_owner', (string) $response->body);
    }

    /**
     * S-hub-edge-22 fix1 differential pin: the foreign-id DELETE probe is
     * byte-identical (status + body) to the unknown-id probe — the controller
     * folds both handler arms (404 unknown / 403 foreign) into one frame, so a
     * member cannot tell whether a share id exists.
     */
    public function testDeleteForeignShareIsByteIdenticalToUnknownShare(): void
    {
        $this->handler->method('revokeShare')
            ->willReturnCallback(
                static function (string $userId, string $shareId): void {
                    if ($shareId === 'share-1') {
                        throw new InvalidArgumentException('You do not own this share', 403);
                    }
                    throw new InvalidArgumentException('Share not found', 404);
                },
            );

        $unknown = new Request();
        $unknown->path = '/api/v1/me/shares/nope';
        $unknown->method = 'DELETE';
        $unknown->userId = 'user-1';

        $foreign = new Request();
        $foreign->path = '/api/v1/me/shares/share-1';
        $foreign->method = 'DELETE';
        $foreign->userId = 'user-1';

        $unknownResponse = $this->controller->deleteShare($unknown, ['id' => 'nope']);
        $foreignResponse = $this->controller->deleteShare($foreign, ['id' => 'share-1']);

        self::assertSame(404, $unknownResponse->statusCode);
        self::assertSame($unknownResponse->statusCode, $foreignResponse->statusCode);
        self::assertSame((string) $unknownResponse->body, (string) $foreignResponse->body);
    }

    public function testUpdateShareReturnsUpdatedShare(): void
    {
        $updatedShare = new LibraryShare(
            id: 'share-1',
            ownerUserId: 'user-1',
            collaboratorUserId: 'collab-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            libraryName: 'My Movies',
            permissionLevel: LibraryShare::PERMISSION_READWRITE,
            createdAt: time(),
        );

        $this->handler->expects(self::once())->method('updateSharePermission')
            ->with('user-1', 'share-1', LibraryShare::PERMISSION_READWRITE);
        $this->handler->method('getShareById')->willReturn($updatedShare);

        $request = new Request();
        $request->path = '/api/v1/me/shares/share-1';
        $request->method = 'PATCH';
        $request->userId = 'user-1';
        $request->body = ['permission' => 'readwrite'];

        $response = $this->controller->updateShare($request, ['id' => 'share-1']);

        self::assertSame(200, $response->statusCode);
    }

    public function testUpdateShareReturns400WhenPermissionMissing(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/shares/share-1';
        $request->method = 'PATCH';
        $request->userId = 'user-1';
        $request->body = [];

        $response = $this->controller->updateShare($request, ['id' => 'share-1']);

        self::assertSame(400, $response->statusCode);
    }

    /**
     * S-hub-edge-22 fix1 differential pin: the foreign-id PATCH probe is
     * byte-identical (status + body) to the unknown-id probe — updateShare
     * folds the handler's 403/404 arms into one `share_not_found` 404 frame.
     */
    public function testPatchForeignShareIsByteIdenticalToUnknownShare(): void
    {
        $this->handler->method('updateSharePermission')
            ->willReturnCallback(
                static function (string $ownerId, string $shareId, string $permission): void {
                    if ($shareId === 'share-1') {
                        throw new InvalidArgumentException('You do not own this share', 403);
                    }
                    throw new InvalidArgumentException('Share not found', 404);
                },
            );

        $unknown = new Request();
        $unknown->path = '/api/v1/me/shares/nope';
        $unknown->method = 'PATCH';
        $unknown->userId = 'user-1';
        $unknown->body = ['permission' => 'read'];

        $foreign = new Request();
        $foreign->path = '/api/v1/me/shares/share-1';
        $foreign->method = 'PATCH';
        $foreign->userId = 'user-1';
        $foreign->body = ['permission' => 'read'];

        $unknownResponse = $this->controller->updateShare($unknown, ['id' => 'nope']);
        $foreignResponse = $this->controller->updateShare($foreign, ['id' => 'share-1']);

        self::assertSame(404, $unknownResponse->statusCode);
        self::assertSame($unknownResponse->statusCode, $foreignResponse->statusCode);
        self::assertSame((string) $unknownResponse->body, (string) $foreignResponse->body);
    }
}
