<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitState;
use Phlix\Hub\Hub\InviteLink;
use Phlix\Hub\Hub\InviteLinkHandler;
use Phlix\Hub\Hub\LibraryShare;
use Phlix\Hub\Http\Controllers\InviteLinkController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Tests\Support\RecordingRateLimiter;

/**
 * Unit tests for {@see InviteLinkController}.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class InviteLinkControllerTest extends TestCase
{
    private InviteLinkHandler&MockObject $handler;
    private InviteLinkController $controller;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = $this->createMock(InviteLinkHandler::class);
        $this->controller = new InviteLinkController($this->handler);
    }

    public function testCreateInviteLinkReturns401WhenNotAuthenticated(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'POST';

        $response = $this->controller->createInviteLink($request);

        self::assertSame(401, $response->statusCode);
    }

    public function testCreateInviteLinkReturns400WhenBodyMissing(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->createInviteLink($request);

        self::assertSame(400, $response->statusCode);
    }

    public function testCreateInviteLinkReturns400WhenServerIdMissing(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'POST';
        $request->userId = 'user-1';
        $request->body = [
            'library_id' => 'lib-1',
        ];

        $response = $this->controller->createInviteLink($request);

        self::assertSame(400, $response->statusCode);
    }

    public function testCreateInviteLinkReturns201OnSuccess(): void
    {
        $link = new InviteLink(
            id: 'link-1',
            ownerUserId: 'user-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            permission: 'read',
            maxUses: 1,
            useCount: 0,
            expiresAt: time() + 604800,
            createdAt: time(),
            url: 'https://hub.example.com/invite/token123',
            token: 'token123',
        );

        $this->handler->method('createInviteLink')->willReturn($link);

        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'POST';
        $request->userId = 'user-1';
        $request->body = [
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'permission' => 'read',
            'max_uses' => 1,
            'expires_in' => 604800,
        ];

        $response = $this->controller->createInviteLink($request);

        self::assertSame(201, $response->statusCode);

        // Spec law: the create response carries the opaque token + its URL so the
        // sharee can actually redeem (this was missing before the F9 fix).
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('token123', $decoded['token']);
        self::assertSame('https://hub.example.com/invite/token123', $decoded['url']);
        self::assertSame('link-1', $decoded['id']);
        // HUB-m29 [review hub__webux]: the 201 echoes the EFFECTIVE fields
        // too, so silent coercion can no longer happen invisibly to the owner.
        self::assertSame('read', $decoded['permission']);
        self::assertSame(1, $decoded['max_uses']);
        self::assertSame('lib-1', $decoded['library_id']);
        self::assertSame($link->expiresAt, $decoded['expires_at']);
    }

    /**
     * HUB-m29 [review hub__webux]: the coercion arms (non-numeric max_uses
     * falls to 1, a non-positive expires_in means "never expires") must be
     * VISIBLE on the response — the body carries what the link will actually
     * enforce, not what the caller typed. Permission is forwarded verbatim to
     * the handler, which admits only read/readwrite (any other value 400s
     * "Invalid permission value" before persisting).
     */
    public function testCreateInviteLinkEchoesCoercedEffectiveValues(): void
    {
        $this->handler->method('createInviteLink')
            ->willReturnCallback(
                function (
                    string $ownerId,
                    string $serverId,
                    ?string $libraryId,
                    string $permission,
                    int $maxUses,
                    ?int $expiresAt,
                ): InviteLink {
                    // The handler double persists EXACTLY what the controller
                    // normalized — proving the echo is server-side truth
                    // (the model), not an echo of the request body.
                    self::assertSame('godmode', $permission);
                    self::assertSame(1, $maxUses);
                    self::assertNull($expiresAt);

                    return new InviteLink(
                        id: 'link-2',
                        ownerUserId: $ownerId,
                        serverId: $serverId,
                        libraryId: $libraryId,
                        permission: $permission,
                        maxUses: $maxUses,
                        useCount: 0,
                        expiresAt: $expiresAt,
                        createdAt: time(),
                        url: 'https://hub.example.com/invite/token456',
                        token: 'token456',
                    );
                },
            );

        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'POST';
        $request->userId = 'user-1';
        $request->body = [
            'server_id' => 'server-1',
            'permission' => 'godmode',
            'max_uses' => 'two',
            'expires_in' => 0,
        ];

        $response = $this->controller->createInviteLink($request);
        self::assertSame(201, $response->statusCode);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);
        // The mock stands in for an accepted permission; the real handler 400s
        // anything outside read/readwrite before persisting. The law pinned
        // here: the 201 echoes the DTO's STORED permission verbatim — never a
        // re-guess of the request body — so what the owner sees is exactly
        // what enforcement will use.
        self::assertSame('godmode', $decoded['permission']);
        self::assertSame(1, $decoded['max_uses']);
        self::assertNull($decoded['library_id']);
        self::assertNull($decoded['expires_at']);
    }

    // S-hub-edge-22 fix1 rotation: InviteLinkHandler:67-68 throws ONE 403 for
    // unknown AND foreign-owned servers (isServerOwnedByUser is false for both),
    // and the controller now folds it into the uniform byte-identical 404 — no
    // existence oracle. `not_server_owner` stays registered, never emitted here.
    public function testCreateInviteLinkReturns404WhenNotServerOwner(): void
    {
        $this->handler->method('createInviteLink')
            ->willThrowException(new InvalidArgumentException('You do not own this server', 403));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'POST';
        $request->userId = 'user-1';
        $request->body = [
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
        ];

        $response = $this->controller->createInviteLink($request);

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('"code":"server.not_found"', (string) $response->body);
        self::assertStringNotContainsString('not_server_owner', (string) $response->body);
    }

    public function testListInviteLinksReturns401WhenNotAuthenticated(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'GET';

        $response = $this->controller->listInviteLinks($request);

        self::assertSame(401, $response->statusCode);
    }

    public function testListInviteLinksReturns200WithLinks(): void
    {
        $links = [
            new InviteLink(
                id: 'link-1',
                ownerUserId: 'user-1',
                serverId: 'server-1',
                libraryId: 'lib-1',
                permission: 'read',
                maxUses: 5,
                useCount: 2,
                expiresAt: null,
                createdAt: time(),
                url: 'https://hub.example.com/invite/token123',
            ),
        ];

        $this->handler->method('listForOwner')->willReturn($links);

        $request = new Request();
        $request->path = '/api/v1/me/invite-links';
        $request->method = 'GET';
        $request->userId = 'user-1';

        $response = $this->controller->listInviteLinks($request);

        self::assertSame(200, $response->statusCode);
    }

    public function testDeleteInviteLinkReturns401WhenNotAuthenticated(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links/link-1';
        $request->method = 'DELETE';

        $response = $this->controller->deleteInviteLink($request, ['id' => 'link-1']);

        self::assertSame(401, $response->statusCode);
    }

    public function testDeleteInviteLinkReturns400WhenIdMissing(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links/';
        $request->method = 'DELETE';
        $request->userId = 'user-1';

        $response = $this->controller->deleteInviteLink($request, []);

        self::assertSame(400, $response->statusCode);
    }

    public function testDeleteInviteLinkReturns204OnSuccess(): void
    {
        $this->handler->expects(self::once())->method('revokeInviteLink')
            ->with('user-1', 'link-1');

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/link-1';
        $request->method = 'DELETE';
        $request->userId = 'user-1';

        $response = $this->controller->deleteInviteLink($request, ['id' => 'link-1']);

        self::assertSame(204, $response->statusCode);
    }

    public function testDeleteInviteLinkReturns404WhenLinkNotFound(): void
    {
        $this->handler->method('revokeInviteLink')
            ->willThrowException(new InvalidArgumentException('Invite link not found', 404));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/nonexistent';
        $request->method = 'DELETE';
        $request->userId = 'user-1';

        $response = $this->controller->deleteInviteLink($request, ['id' => 'nonexistent']);

        self::assertSame(404, $response->statusCode);
    }

    // S-hub-edge-22 fix1 rotation: a foreign-owned link now answers the SAME
    // 404 frame as an unknown link (M-HUB-27 uniform law); `not_link_owner`
    // stays registered in the contracts vocabulary but is never emitted here.
    public function testDeleteInviteLinkReturns404WhenNotOwner(): void
    {
        $this->handler->method('revokeInviteLink')
            ->willThrowException(new InvalidArgumentException('You do not own this invite link', 403));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/link-1';
        $request->method = 'DELETE';
        $request->userId = 'user-1';

        $response = $this->controller->deleteInviteLink($request, ['id' => 'link-1']);

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('"code":"invite_link_not_found"', (string) $response->body);
        self::assertStringNotContainsString('not_link_owner', (string) $response->body);
    }

    /**
     * S-hub-edge-22 fix1 differential pin: the foreign-id DELETE probe is
     * byte-identical (status + body) to the unknown-id probe — InviteLinkHandler
     * still splits 404-null / 403-foreign internally (revokeInviteLink:374-380),
     * the controller folds both into one `invite_link_not_found` 404 frame.
     */
    public function testDeleteForeignInviteLinkIsByteIdenticalToUnknownLink(): void
    {
        $this->handler->method('revokeInviteLink')
            ->willReturnCallback(
                static function (string $ownerId, string $linkId): void {
                    if ($linkId === 'link-1') {
                        throw new InvalidArgumentException('You do not own this invite link', 403);
                    }
                    throw new InvalidArgumentException('Invite link not found', 404);
                },
            );

        $unknown = new Request();
        $unknown->path = '/api/v1/me/invite-links/nonexistent';
        $unknown->method = 'DELETE';
        $unknown->userId = 'user-1';

        $foreign = new Request();
        $foreign->path = '/api/v1/me/invite-links/link-1';
        $foreign->method = 'DELETE';
        $foreign->userId = 'user-1';

        $unknownResponse = $this->controller->deleteInviteLink($unknown, ['id' => 'nonexistent']);
        $foreignResponse = $this->controller->deleteInviteLink($foreign, ['id' => 'link-1']);

        self::assertSame(404, $unknownResponse->statusCode);
        self::assertSame($unknownResponse->statusCode, $foreignResponse->statusCode);
        self::assertSame((string) $unknownResponse->body, (string) $foreignResponse->body);
    }

    public function testRedeemReturns401WhenNotAuthenticated(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links/token123/redeem';
        $request->method = 'POST';

        $response = $this->controller->redeem($request, ['token' => 'token123']);

        self::assertSame(401, $response->statusCode);
    }

    public function testRedeemReturns400WhenTokenMissing(): void
    {
        $request = new Request();
        $request->path = '/api/v1/me/invite-links//redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->redeem($request, []);

        self::assertSame(400, $response->statusCode);
    }

    public function testRedeemReturns201OnSuccess(): void
    {
        $share = new LibraryShare(
            id: 'share-1',
            ownerUserId: 'user-owner',
            collaboratorUserId: 'user-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            libraryName: 'My Library',
            permissionLevel: 'read',
            createdAt: time(),
        );

        $this->handler->expects(self::once())->method('redeemInviteLink')
            ->with('jwt-token-123', 'user-1')
            ->willReturn($share);

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/jwt-token-123/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->redeem($request, ['token' => 'jwt-token-123']);

        self::assertSame(201, $response->statusCode);
        $payload = json_decode($response->body, true);
        self::assertIsArray($payload);
        self::assertSame('share-1', $payload['id']);
        self::assertSame('user-owner', $payload['owner_user_id']);
        self::assertSame('user-1', $payload['collaborator_user_id']);
        self::assertSame('server-1', $payload['server_id']);
        self::assertSame('lib-1', $payload['library_id']);
        self::assertSame('read', $payload['permission_level']);
    }

    public function testRedeemReturns400ForInvalidToken(): void
    {
        $this->handler->method('redeemInviteLink')
            ->willThrowException(new InvalidArgumentException('Invalid or expired invite token', 400));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/bad-token/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->redeem($request, ['token' => 'bad-token']);

        self::assertSame(400, $response->statusCode);
        $payload = json_decode($response->body, true);
        self::assertIsArray($payload);
        self::assertSame('invalid_invite', $payload['code']);
    }

    public function testRedeemReturns400ForSelfRedemption(): void
    {
        $this->handler->method('redeemInviteLink')
            ->willThrowException(new InvalidArgumentException('Cannot redeem your own invite link', 400));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/own-token/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->redeem($request, ['token' => 'own-token']);

        self::assertSame(400, $response->statusCode);
        $payload = json_decode($response->body, true);
        self::assertIsArray($payload);
        self::assertSame('invalid_invite', $payload['code']);
    }

    public function testRedeemReturns404WhenLinkNotFound(): void
    {
        $this->handler->method('redeemInviteLink')
            ->willThrowException(new InvalidArgumentException('Invite link not found', 404));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/nonexistent/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->redeem($request, ['token' => 'nonexistent']);

        self::assertSame(404, $response->statusCode);
        $payload = json_decode($response->body, true);
        self::assertIsArray($payload);
        self::assertSame('invite_link_not_found', $payload['code']);
    }

    public function testRedeemReturns410WhenExpired(): void
    {
        $this->handler->method('redeemInviteLink')
            ->willThrowException(new InvalidArgumentException('Invite link has expired', 410));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/expired-token/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->redeem($request, ['token' => 'expired-token']);

        self::assertSame(410, $response->statusCode);
        $payload = json_decode($response->body, true);
        self::assertIsArray($payload);
        self::assertSame('invite_expired_or_exhausted', $payload['code']);
    }

    public function testRedeemReturns410WhenExhausted(): void
    {
        $this->handler->method('redeemInviteLink')
            ->willThrowException(new InvalidArgumentException('Invite link has been exhausted', 410));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/exhausted-token/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $this->controller->redeem($request, ['token' => 'exhausted-token']);

        self::assertSame(410, $response->statusCode);
        $payload = json_decode($response->body, true);
        self::assertIsArray($payload);
        self::assertSame('invite_expired_or_exhausted', $payload['code']);
    }

    // --- minors campaign M-HUB-21: invite_redeem budget ---------------------

    /**
     * A member-keyed hit is issued BEFORE the handler runs, and a not-limited
     * verdict passes redemption through untouched.
     */
    public function testRedeemIssuesMemberKeyedLimiterHitBeforeHandler(): void
    {
        $recorder = new RecordingRateLimiter();
        $controller = new InviteLinkController($this->handler, null, $recorder);

        $this->handler->expects(self::once())->method('redeemInviteLink')
            ->with('tok-1', 'user-1')
            ->willReturn(new LibraryShare(
                id: 'share-1',
                ownerUserId: 'owner-1',
                collaboratorUserId: 'user-1',
                serverId: 'server-1',
                libraryId: 'lib-1',
                libraryName: 'My Library',
                permissionLevel: 'read',
                createdAt: time(),
            ));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/tok-1/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $response = $controller->redeem($request, ['token' => 'tok-1']);

        self::assertSame(201, $response->statusCode);
        self::assertSame(['invite_redeem:user-1'], $recorder->hits);
    }

    /**
     * A limited verdict throws the central RateLimitException (Application
     * renders the 429 envelope — no new wire codes) and NEVER reaches the
     * handler, so no burn can happen through a rate-limited redeem.
     */
    public function testRedeemRateLimitedThrowsBeforeHandlerAndAuditsOnceTransition(): void
    {
        $limiter = new class implements RateLimiterInterface {
            #[\Override]
            public function hit(string $key): RateLimitState
            {
                return new RateLimitState(count: 20, remaining: 0, resetAt: time() + 30, limited: true, limit: 20);
            }

            #[\Override]
            public function reset(string $key): void
            {
            }

            #[\Override]
            public function peek(string $key): RateLimitState
            {
                return new RateLimitState(0, 0, 0, false, 20);
            }
        };

        $audit = $this->createMock(AuditLogger::class);
        // count === limit is the once-transition arm: audited on the trip.
        $audit->expects(self::once())->method('logFailedAuth')
            ->with('invite_redeem_rate_limited', ['user_id' => 'user-1']);

        $controller = new InviteLinkController($this->handler, null, $limiter, $audit);
        $this->handler->expects(self::never())->method('redeemInviteLink');

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/tok-1/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        try {
            $controller->redeem($request, ['token' => 'tok-1']);
            self::fail('The limiter trip must surface as RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(0, $e->remaining);
            self::assertGreaterThan(time(), $e->resetAt, 'the window reset stamp must be in the future');
        }
    }

    /**
     * Past the once-transition (count > limit) the trip stays hard but the
     * audit log is not re-written per hammering request.
     */
    public function testRedeemRateLimitAuditsOnlyTheOnceTransition(): void
    {
        $limiter = new class implements RateLimiterInterface {
            public int $count = 21;

            #[\Override]
            public function hit(string $key): RateLimitState
            {
                return new RateLimitState(
                    count: $this->count++,
                    remaining: 0,
                    resetAt: time() + 30,
                    limited: true,
                    limit: 20,
                );
            }

            #[\Override]
            public function reset(string $key): void
            {
            }

            #[\Override]
            public function peek(string $key): RateLimitState
            {
                return new RateLimitState(0, 0, 0, false, 20);
            }
        };

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logFailedAuth');

        $controller = new InviteLinkController($this->handler, null, $limiter, $audit);

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/tok-1/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        $trips = 0;
        for ($i = 0; $i < 2; $i++) {
            try {
                $controller->redeem($request, ['token' => 'tok-1']);
            } catch (RateLimitException) {
                $trips++;
            }
        }

        self::assertSame(2, $trips, 'every over-limit redeem attempt must be refused');
    }

    /**
     * Null limiter (unbooted pool, tests) = unlimited fail-open with the
     * guard documented at the constructor — redeem proceeds.
     */
    public function testRedeemWithoutLimiterProceedsUnlimited(): void
    {
        $this->handler->expects(self::once())->method('redeemInviteLink')->willReturn(new LibraryShare(
            id: 'share-1',
            ownerUserId: 'owner-1',
            collaboratorUserId: 'user-1',
            serverId: 'server-1',
            libraryId: '',
            libraryName: 'All Libraries',
            permissionLevel: 'read',
            createdAt: time(),
        ));

        $request = new Request();
        $request->path = '/api/v1/me/invite-links/tok-1/redeem';
        $request->method = 'POST';
        $request->userId = 'user-1';

        self::assertSame(201, $this->controller->redeem($request, ['token' => 'tok-1'])->statusCode);
    }
}
