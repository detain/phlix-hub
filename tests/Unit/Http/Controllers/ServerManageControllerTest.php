<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Http\Controllers\ServerManageController;
use Phlix\Hub\Http\Request;
use PHPUnit\Framework\TestCase;
use Phlix\Shared\Hub\ServerInfoDto;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see ServerManageController}.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class ServerManageControllerTest extends TestCase
{
    private function controller(
        ServerInfoHandler $serverInfo,
        Connection $db,
    ): ServerManageController {
        return new ServerManageController($serverInfo, $db);
    }

    public function testDeleteServerReturns401WhenUserIdMissing(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $db = $this->createMock(Connection::class);
        $ctrl = $this->controller($serverInfo, $db);

        $request = new Request();
        $response = $ctrl->deleteServer($request, ['id' => 'server-1']);

        self::assertSame(401, $response->statusCode);
        self::assertStringContainsString('auth.required', $response->body);
    }

    public function testDeleteServerReturns404WhenServerNotFound(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->with('server-no')->willReturn(null);

        $db = $this->createMock(Connection::class);
        $ctrl = $this->controller($serverInfo, $db);

        $request = new Request();
        $request->userId = 'user-1';

        $response = $ctrl->deleteServer($request, ['id' => 'server-no']);
        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('server.not_found', $response->body);
    }

    public function testDeleteOwnedServerReturns204(): void
    {
        $dto = new ServerInfoDto(
            serverId: 'server-1',
            userId: 'user-1',
            serverName: 'My NAS',
            version: '0.11.0',
            lastSeenAt: time(),
            status: 'online',
            hostnameCandidates: [],
            relayActive: false,
        );

        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->with('server-1')->willReturn($dto);

        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('DELETE FROM servers'),
                self::callback(fn ($args): bool => $args['id'] === 'server-1' && $args['user_id'] === 'user-1'),
            );

        $ctrl = $this->controller($serverInfo, $db);

        $request = new Request();
        $request->userId = 'user-1';

        $response = $ctrl->deleteServer($request, ['id' => 'server-1']);
        self::assertSame(204, $response->statusCode);
    }

    public function testDeleteOtherUsersServerReturns404(): void
    {
        // S-hub-edge-22: foreign ownership folds into the same 404 as an
        // unknown id — no existence oracle. The db write must never run.
        $dto = new ServerInfoDto(
            serverId: 'server-1',
            userId: 'other-user',
            serverName: 'My NAS',
            version: '0.11.0',
            lastSeenAt: time(),
            status: 'online',
            hostnameCandidates: [],
            relayActive: false,
        );

        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->with('server-1')->willReturn($dto);

        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $request = new Request();
        $request->userId = 'user-1';

        $response = $ctrl->deleteServer($request, ['id' => 'server-1']);
        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('server.not_found', $response->body);
        self::assertStringNotContainsString('server.not_owned', $response->body);
    }

    public function testDeleteForeignServerIsByteIdenticalToUnknownServer(): void
    {
        // Differential pin (S-hub-edge-22 acceptance): unknown-uuid and
        // foreign-owned-uuid answers are identical in status AND body —
        // byte for byte, not merely "both 404".
        $foreign = new ServerInfoDto(
            serverId: 'server-1',
            userId: 'other-user',
            serverName: 'My NAS',
            version: '0.11.0',
            lastSeenAt: time(),
            status: 'online',
            hostnameCandidates: [],
            relayActive: false,
        );

        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturnCallback(
            static fn (string $id): ?ServerInfoDto => $id === 'server-1' ? $foreign : null,
        );

        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $request = new Request();
        $request->userId = 'user-1';

        $unknownResponse = $ctrl->deleteServer($request, ['id' => 'server-no']);
        $foreignResponse = $ctrl->deleteServer($request, ['id' => 'server-1']);

        self::assertSame($unknownResponse->statusCode, $foreignResponse->statusCode);
        self::assertSame($unknownResponse->body, $foreignResponse->body);
    }

    // ---- S-hub-once-15 (finding 065): PATCH /me/servers/{id} rename ----

    private function ownedDto(string $userId = 'user-1'): ServerInfoDto
    {
        return new ServerInfoDto(
            serverId: 'server-1',
            userId: $userId,
            serverName: 'Old Name',
            version: '0.11.0',
            lastSeenAt: time(),
            status: 'online',
            hostnameCandidates: [],
            relayActive: false,
        );
    }

    /** @param array<string, mixed> $body */
    private function authenticatedRequest(array $body): Request
    {
        $request = new Request();
        $request->userId = 'user-1';
        $request->body = $body;

        return $request;
    }

    public function testRenameServerReturns401WhenUserIdMissing(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->expects(self::never())->method('getServerInfo');
        $db = $this->createMock(Connection::class);
        $ctrl = $this->controller($serverInfo, $db);

        $request = new Request();
        $request->body = ['serverName' => 'New Name'];

        $response = $ctrl->renameServer($request, ['id' => 'server-1']);

        self::assertSame(401, $response->statusCode);
        self::assertStringContainsString('auth.required', $response->body);
    }

    public function testRenameServerReturns404WhenServerNotFound(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn(null);
        $db = $this->createMock(Connection::class);
        $ctrl = $this->controller($serverInfo, $db);

        $response = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => 'New Name']),
            ['id' => 'server-no'],
        );

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('server.not_found', $response->body);
    }

    public function testRenameServerReturns404WhenNotOwned(): void
    {
        // S-hub-edge-22: foreign ownership now answers the unknown-id 404
        // frame; the write leg must never run.
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn($this->ownedDto('other-user'));
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $response = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => 'New Name']),
            ['id' => 'server-1'],
        );

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('server.not_found', $response->body);
        self::assertStringNotContainsString('server.not_owned', $response->body);
    }

    public function testRenameForeignServerIsByteIdenticalToUnknownServer(): void
    {
        // Differential pin (S-hub-edge-22 acceptance), rename surface.
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturnCallback(
            fn (string $id): ?ServerInfoDto => $id === 'server-1' ? $this->ownedDto('other-user') : null,
        );
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $unknownResponse = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => 'New Name']),
            ['id' => 'server-no'],
        );
        $foreignResponse = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => 'New Name']),
            ['id' => 'server-1'],
        );

        self::assertSame($unknownResponse->statusCode, $foreignResponse->statusCode);
        self::assertSame($unknownResponse->body, $foreignResponse->body);
    }

    public function testRenameServerReturns400WhenNameMissing(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn($this->ownedDto());
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $response = $ctrl->renameServer($this->authenticatedRequest([]), ['id' => 'server-1']);

        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('Bad Request', $decoded['error'] ?? null);
        self::assertSame('invalid_payload', $decoded['code'] ?? null);
        self::assertIsString($decoded['message'] ?? null);
    }

    public function testRenameServerReturns400WhenNameNotAString(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn($this->ownedDto());
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $response = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => 42]),
            ['id' => 'server-1'],
        );

        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('invalid_payload', $decoded['code'] ?? null);
    }

    public function testRenameServerReturns400WhenNameOversized(): void
    {
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn($this->ownedDto());
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $response = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => str_repeat('x', 256)]),
            ['id' => 'server-1'],
        );

        self::assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('invalid_payload', $decoded['code'] ?? null);
    }

    public function testRenameServerAcceptsNameAtClaimLengthBoundary(): void
    {
        // The rename law is byte-for-byte the claim law (ClaimRequestHandler
        // validates non-empty AND strlen <= 255): 255 stays legal, 256 does
        // not. The oversized arm is pinned by the previous test; this one
        // proves the boundary itself is not tightened.
        $dto = $this->ownedDto();
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn($dto);
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('query');
        $ctrl = $this->controller($serverInfo, $db);

        $response = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => str_repeat('x', 255)]),
            ['id' => 'server-1'],
        );

        self::assertSame(200, $response->statusCode);
    }

    public function testRenameServerUpdatesOnlyTheNameAndReturns200Envelope(): void
    {
        $dto = $this->ownedDto();
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn($dto);

        $sqls = [];
        $binds = [];
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(function ($sql) use (&$sqls): bool {
                    $sqls[] = $sql;

                    return true;
                }),
                self::callback(function ($args) use (&$binds): bool {
                    $binds[] = $args;

                    return true;
                }),
            );

        $ctrl = $this->controller($serverInfo, $db);

        $response = $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => 'New Name']),
            ['id' => 'server-1'],
        );

        self::assertSame(200, $response->statusCode);

        // NAME-ONLY LAW (finding 065): the update writes server_name alone.
        // Claim-flow fields (version, jwks_json, hostname_candidates_json,
        // status) must never appear in the statement — a rename that could
        // clobber claim state would re-open the exact drift the claim flow
        // owns. Pinned against the SQL text and the bind key-set.
        self::assertCount(1, $sqls);
        self::assertStringContainsString('UPDATE servers', $sqls[0]);
        self::assertStringContainsString('server_name', $sqls[0]);
        foreach (['version', 'jwks', 'hostname_candidates', 'status'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sqls[0]);
        }
        self::assertSame(
            ['server_name', 'id', 'user_id'],
            array_values(array_map('strval', array_keys((array) $binds[0]))),
        );
        self::assertSame('New Name', $binds[0]['server_name']);
        self::assertSame('server-1', $binds[0]['id']);
        self::assertSame('user-1', $binds[0]['user_id']);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('server-1', $decoded['serverId'] ?? null);
        self::assertSame('Old Name', $decoded['serverName'] ?? null);
    }

    public function testRenameServerIsScopedToOwnerInSql(): void
    {
        // Defense in depth: the write leg is keyed on id AND user_id, so a
        // stale ownership read can never widen the update across accounts.
        $serverInfo = $this->createMock(ServerInfoHandler::class);
        $serverInfo->method('getServerInfo')->willReturn($this->ownedDto());
        $db = $this->createMock(Connection::class);
        $sql = '';
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(function ($s) use (&$sql): bool {
                    $sql = (string) $s;

                    return true;
                }),
                self::anything(),
            );
        $ctrl = $this->controller($serverInfo, $db);

        $ctrl->renameServer(
            $this->authenticatedRequest(['serverName' => 'New Name']),
            ['id' => 'server-1'],
        );

        self::assertStringContainsString('WHERE id = :id AND user_id = :user_id', $sql);
    }
}
