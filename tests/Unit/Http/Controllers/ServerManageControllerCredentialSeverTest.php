<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Http\Controllers\ServerManageController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Tests\Support\Hub\InMemoryRelayGraphConnection;
use PHPUnit\Framework\TestCase;
use Phlix\Shared\Hub\ServerInfoDto;

use function str_contains;
use function time;

/**
 * `DELETE /api/v1/me/servers/{id}` severs the relay credentials of the server
 * it deletes (phlix-hub-tunnel-008 / S-tunnel-008).
 *
 * The seat names an "admin delete"; the estate's real member-facing delete
 * surface is this controller (the admin surface the seat imagines does not
 * exist), so this is the file that carries that clause. Same end-state proof
 * as {@see \Phlix\Hub\Tests\Unit\Hub\DeregisterHandlerCredentialSeverTest}:
 * the assertion is that the scope holds zero ACTIVE tokens afterwards, read off
 * a store where both tables really exist — not a mock's call count, which a
 * mis-keyed revoke would satisfy.
 *
 * The ownership gate is re-pinned from the credential side: a 404 must leave
 * every token of every scope untouched, so the no-oracle fold cannot become a
 * way to kill another member's credentials by guessing their server id.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class ServerManageControllerCredentialSeverTest extends TestCase
{
    private const USER_ID = '11111111-2222-4333-8444-000000mgmt000001';
    private const OTHER_USER_ID = '11111111-2222-4333-8444-000000mgmt000002';
    private const SERVER_ID = '22222222-2222-4333-8444-000000mgmt000001';

    private InMemoryRelayGraphConnection $db;

    private ClientRelayTokenService $tokens;

    private ServerInfoHandler $serverInfo;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new InMemoryRelayGraphConnection();
        $this->db->seedServer(self::SERVER_ID, self::USER_ID);
        $this->tokens = new ClientRelayTokenService($this->db);

        $this->serverInfo = $this->createMock(ServerInfoHandler::class);
        $this->serverInfo
            ->method('getServerInfo')
            ->willReturnCallback(fn (string $id): ?ServerInfoDto => match ($id) {
                self::SERVER_ID => $this->dto(self::USER_ID),
                default => null,
            });
    }

    public function testDeleteOfAnOwnedServerKillsItsTokens(): void
    {
        $token = $this->tokens->mint(self::USER_ID, self::SERVER_ID)['token'];
        self::assertSame(1, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));

        $response = $this->controller($this->tokens)->deleteServer(
            $this->request(self::USER_ID),
            ['id' => self::SERVER_ID],
        );

        self::assertSame(204, $response->statusCode);
        self::assertSame(
            0,
            $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID),
            'a completed delete must never sit on top of a live token',
        );
        self::assertNull($this->tokens->validate($token), 'token death after the member delete');
        self::assertArrayNotHasKey(self::SERVER_ID, $this->db->serverRows);
    }

    public function testTheRevokeIsIssuedBeforeTheServersDelete(): void
    {
        $this->tokens->mint(self::USER_ID, self::SERVER_ID);

        $this->controller($this->tokens)->deleteServer($this->request(self::USER_ID), ['id' => self::SERVER_ID]);

        $revokeAt = null;
        $deleteAt = null;
        foreach ($this->db->statements as $index => $statement) {
            if (
                $revokeAt === null
                && str_contains($statement, 'UPDATE client_relay_tokens SET revoked_at = NOW()')
                && str_contains($statement, 'user_id = :user_id')
            ) {
                $revokeAt = $index;
            }
            if ($deleteAt === null && str_contains($statement, 'DELETE FROM servers')) {
                $deleteAt = $index;
            }
        }

        self::assertIsInt($revokeAt);
        self::assertIsInt($deleteAt);
        self::assertLessThan($deleteAt, $revokeAt, 'credentials die before the anchor they name');
    }

    public function testARefusedDeleteNeverTouchesAnyToken(): void
    {
        // 404 arm (unknown id AND foreign ownership fold to one frame): the
        // credential leg must not run at all, so the no-oracle fold can never
        // become a remote kill switch for someone else's tokens.
        $token = $this->tokens->mint(self::USER_ID, self::SERVER_ID)['token'];

        $controller = $this->controller($this->tokens);

        $unknown = $controller->deleteServer($this->request(self::USER_ID), ['id' => 'server-nope']);
        $foreign = $controller->deleteServer($this->request(self::OTHER_USER_ID), ['id' => self::SERVER_ID]);

        self::assertSame(404, $unknown->statusCode);
        self::assertSame(404, $foreign->statusCode);

        foreach ($this->db->statements as $statement) {
            self::assertStringNotContainsString(
                'UPDATE client_relay_tokens',
                $statement,
                'a refused delete issues no revoke — not even a mis-keyed one',
            );
        }

        self::assertSame(1, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));
        self::assertNotNull($this->tokens->validate($token));
        self::assertArrayHasKey(self::SERVER_ID, $this->db->serverRows);
    }

    public function testAnUnwiredControllerDeletesWithoutTheCredentialLeg(): void
    {
        // The null posture is the test posture; ServerManageTokenSeverWiringTest
        // pins that the container never ships it. Pinned here as behaviour so
        // the nullable parameter cannot quietly become "always skip".
        $this->tokens->mint(self::USER_ID, self::SERVER_ID);

        $response = $this->controller(null)->deleteServer(
            $this->request(self::USER_ID),
            ['id' => self::SERVER_ID],
        );

        self::assertSame(204, $response->statusCode);
        self::assertSame(
            1,
            $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID),
            'unwired means the leg does not run — which is why its wiring is guarded separately',
        );
    }

    private function controller(?ClientRelayTokenService $tokens): ServerManageController
    {
        return new ServerManageController($this->serverInfo, $this->db, $tokens);
    }

    private function dto(string $userId): ServerInfoDto
    {
        return new ServerInfoDto(
            serverId: self::SERVER_ID,
            userId: $userId,
            serverName: 'My NAS',
            version: '0.11.0',
            lastSeenAt: time(),
            status: 'online',
            hostnameCandidates: [],
            relayActive: false,
        );
    }

    private function request(string $userId): Request
    {
        $request = new Request();
        $request->userId = $userId;

        return $request;
    }
}
