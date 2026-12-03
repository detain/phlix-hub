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

    public function testDeleteOtherUsersServerReturns403(): void
    {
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
        $ctrl = $this->controller($serverInfo, $db);

        $request = new Request();
        $request->userId = 'user-1';

        $response = $ctrl->deleteServer($request, ['id' => 'server-1']);
        self::assertSame(403, $response->statusCode);
        self::assertStringContainsString('server.not_owned', $response->body);
    }
}
