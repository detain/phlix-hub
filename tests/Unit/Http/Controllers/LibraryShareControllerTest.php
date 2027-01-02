<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Common\RateLimit\RateLimitState;
use Phlix\Hub\Hub\LibraryShare;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Http\Controllers\LibraryShareController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Hub\SharedLibraryDto;
use Phlix\Hub\Tests\Support\RecordingRateLimiter;

/**
 * Unit tests for {@see LibraryShareController}.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
final class LibraryShareControllerTest extends TestCase
{
    private LibrarySharingHandler&MockObject $handler;
    private LibraryShareController $controller;

    /**
     * The exact JSON body the share-create fold must answer, spelled out as
     * a literal this file owns — deliberately NOT built from
     * LibraryShareController::REFUSAL_SENTENCE, since a byte-pin computed
     * from the constant it guards would move with it and stop pinning
     * anything. `'400 ' . self::REFUSAL_BODY` is the full status+frame wire
     * shape the folded arms collapse to.
     */
    private const REFUSAL_BODY =
        '{"error":"Request cannot be completed","code":"invalid_request",'
        . '"message":"Request cannot be completed"}';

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

    /**
     * S-edge-010 (finding phlix-hub-edge-010) rotation: the absent-collaborator
     * arm no longer answers 404 `user_not_found` — that frame WAS the oracle.
     * It answers the constant 400 refusal, and the registered code is gone from
     * the wire. `user_not_found` stays in the contracts vocabulary (admin
     * surfaces still emit it).
     */
    public function testCreateShareAbsentCollaboratorAnswersTheConstantRefusal(): void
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

        self::assertSame(400, $response->statusCode);
        self::assertSame(
            '{"error":"Request cannot be completed","code":"invalid_request","message":"Request cannot be completed"}',
            (string) $response->body,
        );
        self::assertStringNotContainsString('user_not_found', (string) $response->body);
        self::assertStringNotContainsString('nonexistent@example.com', (string) $response->body);
    }

    /**
     * S-edge-010 rotation of the S-hub-edge-22 fold: the not-server-owner arm
     * (handler 403) used to answer 404 `server.not_found`, which told the same
     * existence story this step exists to shut. It now answers the SAME
     * constant frame as the absent-collaborator arm; `server.not_found` and
     * `not_server_owner` stay registered and are no longer emitted here.
     */
    public function testCreateShareNotServerOwnerAnswersTheConstantRefusal(): void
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

        self::assertSame(400, $response->statusCode);
        self::assertSame(
            '{"error":"Request cannot be completed","code":"invalid_request","message":"Request cannot be completed"}',
            (string) $response->body,
        );
        self::assertStringNotContainsString('server.not_found', (string) $response->body);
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

    // ------------------------------------------------- S-edge-010 fold + budget

    /**
     * The share-create body every folded arm is probed with (only the thrown
     * exception differs between arms — the request shape is constant so the
     * byte comparison measures the FRAME, not the input).
     *
     * @return array<string, mixed>
     */
    private static function createBody(string $email = 'friend@example.com'): array
    {
        return [
            'collaborator_email' => $email,
            'server_id'          => 'server-1',
            'library_id'         => 'lib-1',
            'library_name'       => 'My Movies',
            'permission'         => 'read',
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createRequest(array $body, string $userId = 'owner-1'): Request
    {
        $request          = new Request();
        $request->path    = '/api/v1/me/shares';
        $request->method  = 'POST';
        $request->userId  = $userId;
        $request->body    = $body;
        $request->remoteIp = '203.0.113.7';

        return $request;
    }

    /**
     * THE acceptance pin (S-edge-010): unknown-email (handler 404),
     * cross-held/forbidden server (handler 403) and the invalid-permission
     * arm (handler 400) answer ONE byte-identical 400 frame — status AND body
     * bytes — and the self-grant arm (hub-tunnel-040's second 404) joins it.
     * Nothing on the wire can tell the four states apart, so none of them can
     * confirm or deny that an email is registered.
     */
    public function testCreateShareExistenceArmsAreByteIdentical(): void
    {
        /** @var array<string, InvalidArgumentException> $arms */
        $arms = [
            'unknown-email'   => new InvalidArgumentException('User not found', 404),
            'self-grant'      => new InvalidArgumentException('User not found', 404),
            'cross-held'      => new InvalidArgumentException('You do not own this server', 403),
            'forbidden-perm'  => new InvalidArgumentException('Invalid permission value', 400),
        ];

        $frames = [];
        foreach ($arms as $label => $throw) {
            $handler = $this->createMock(LibrarySharingHandler::class);
            $handler->method('shareLibrary')->willThrowException($throw);
            $controller = new LibraryShareController($handler);

            $response = $controller->createShare($this->createRequest(
                self::createBody($label === 'unknown-email' ? 'ghost@example.com' : 'friend@example.com'),
            ));

            $frames[$label] = $response->statusCode . ' ' . (string) $response->body;
        }

        // Non-vacuity before the comparison: the set must actually be the fold.
        self::assertSame(
            '400 ' . self::REFUSAL_BODY,
            $frames['unknown-email'],
            'the folded frame drifted from the bytes this pin exists to hold',
        );
        self::assertSame(
            ['400 ' . self::REFUSAL_BODY],
            array_values(array_unique($frames)),
            'the share-create existence arms are no longer ONE byte-identical frame',
        );
    }

    /**
     * Differential companion: the fold is NOT a blanket 400. The two DURABLE
     * refusals — the collaborator cap and the already-shared conflict — are
     * statements about the caller's own server and must stay distinguishable,
     * or the cure would break the portal's actionable copy.
     */
    public function testCreateShareDurableRefusalsStayDiscriminated(): void
    {
        $cap = $this->createMock(LibrarySharingHandler::class);
        $cap->method('shareLibrary')
            ->willThrowException(new InvalidArgumentException('SERVER_SHARE_CAP_REACHED', 409));

        $exists = $this->createMock(LibrarySharingHandler::class);
        $exists->method('shareLibrary')
            ->willThrowException(new InvalidArgumentException('Share already exists', 409));

        $capResponse = (new LibraryShareController($cap))->createShare($this->createRequest(self::createBody()));
        $existsResponse = (new LibraryShareController($exists))->createShare($this->createRequest(self::createBody()));

        self::assertSame(409, $capResponse->statusCode);
        self::assertSame(409, $existsResponse->statusCode);
        self::assertStringContainsString('"code":"quota.exceeded"', (string) $capResponse->body);
        self::assertStringContainsString('"code":"share_exists"', (string) $existsResponse->body);
        self::assertNotSame((string) $capResponse->body, (string) $existsResponse->body);
    }

    /**
     * The permission-branch constancy the seat names: whatever text the
     * handler's 400 carries — including a message that would have been echoed
     * on the wire under the edge-041 shape — the frame is the SAME bytes.
     */
    public function testCreateSharePermissionBranchFrameIsConstantAcrossMessages(): void
    {
        $messages = [
            'Invalid permission value',
            'Permission must be read, write, or admin',
            'driver said: column library_shares.permission_level cannot be null',
            '   ',
        ];

        $frames = [];
        foreach ($messages as $message) {
            $handler = $this->createMock(LibrarySharingHandler::class);
            $handler->method('shareLibrary')
                ->willThrowException(new InvalidArgumentException($message, 400));
            $controller = new LibraryShareController($handler);

            $frames[] = (string) $controller->createShare($this->createRequest(self::createBody()))->body;
        }

        self::assertSame(
            [self::REFUSAL_BODY],
            array_values(array_unique($frames)),
            'a handler 400 message reached the wire — the edge-041 echo is back',
        );
    }

    /**
     * The 403 arm of {@see RateLimitProfiles::CLIENT_SHARE_CREATE}'s surface:
     * a limiter hit is issued on the COMPOSITE userId+IP key BEFORE the
     * handler runs, so a tripped budget never costs the collaborator lookup.
     */
    public function testCreateShareIssuesCompositeUserIpLimiterHitBeforeHandler(): void
    {
        $recorder = new RecordingRateLimiter();

        $this->handler->expects(self::once())->method('shareLibrary')->willReturn(
            new LibraryShare(
                id: 'share-1',
                ownerUserId: 'owner-1',
                collaboratorUserId: 'collab-1',
                serverId: 'server-1',
                libraryId: 'lib-1',
                libraryName: 'My Movies',
                permissionLevel: LibraryShare::PERMISSION_READ,
                createdAt: time(),
            ),
        );

        $controller = new LibraryShareController($this->handler, $recorder);
        $response = $controller->createShare($this->createRequest(self::createBody(), 'owner-1'));

        self::assertSame(201, $response->statusCode);
        self::assertSame(['client_share_create:owner-1:203.0.113.7'], $recorder->hits);
    }

    /**
     * A guard that never trips is decoration. The limited verdict throws the
     * central {@see RateLimitException} (Application renders the canonical
     * 429 — no new wire code) and NEVER reaches the handler, so a rate-
     * limited probe cannot enumerate anything.
     */
    public function testCreateShareRateLimitedThrowsBeforeHandler(): void
    {
        $limiter = new class implements RateLimiterInterface {
            #[\Override]
            public function hit(string $key): RateLimitState
            {
                return new RateLimitState(
                    count: 10,
                    remaining: 0,
                    resetAt: time() + 30,
                    limited: true,
                    limit: 10,
                );
            }

            #[\Override]
            public function reset(string $key): void
            {
            }

            #[\Override]
            public function peek(string $key): RateLimitState
            {
                return new RateLimitState(0, 10, 0, false, 10);
            }
        };

        $handler = $this->createMock(LibrarySharingHandler::class);
        $handler->expects(self::never())->method('shareLibrary');

        $controller = new LibraryShareController($handler, $limiter);

        try {
            $controller->createShare($this->createRequest(self::createBody()));
            self::fail('the limiter trip must surface as RateLimitException');
        } catch (RateLimitException $e) {
            self::assertGreaterThan(time(), $e->resetAt);
            self::assertSame(0, $e->remaining);
        }
    }

    /**
     * A budget-guarded surface whose guard is UNWIRED in production is the
     * estate's known failure shape: PHP-DI skips defaulted constructor
     * parameters, so deleting the provider's `->parameter('createLimiter', …)`
     * line leaves every hand-wired test above green while the live hub serves
     * share-create with NO probe budget. Only a check at the DEFINITION sees
     * it (RequestCreateLimiterWiringTest precedent), so this reads the real
     * provider's definitions without building a container.
     */
    public function testCreateLimiterIsWiredToTheShareCreateProfile(): void
    {
        $params = self::factoryParametersFor(LibraryShareController::class);

        // Non-vacuity: a broken lookup returns [] and the assertions below
        // would measure nothing.
        self::assertArrayHasKey(
            'handler',
            $params,
            'Could not read the LibraryShareController factory definition from HubServicesProvider — '
            . 'either the binding moved or PHP-DI internals changed. Fix the lookup, do not delete this test.',
        );

        self::assertArrayHasKey(
            'createLimiter',
            $params,
            'LibraryShareController::$createLimiter is an optional dependency the container never supplies — '
            . 'production would resolve it to null and share-create would answer with NO email-enumeration '
            . "budget. Add ->parameter('createLimiter', get(...)) to the LibraryShareController definition.",
        );

        $limiterRef = $params['createLimiter'];
        self::assertInstanceOf(
            \DI\Definition\Reference::class,
            $limiterRef,
            'createLimiter must be an explicit container Reference, not an inline value.',
        );
        self::assertSame(
            RateLimitProfiles::CLIENT_SHARE_CREATE,
            $limiterRef->getTargetEntryName(),
            'createLimiter must bind the dedicated CLIENT_SHARE_CREATE profile — the DB-backed roster '
            . 'entry this step added, not a borrowed login or proxy bucket.',
        );
    }

    /**
     * @return array<string, mixed> Parameter name => raw definition value.
     */
    private static function factoryParametersFor(string $id): array
    {
        $builder = new \DI\ContainerBuilder();
        (new HubServicesProvider())->register($builder, []);

        $sources = new \ReflectionProperty(\DI\ContainerBuilder::class, 'definitionSources');
        /** @var mixed $rawSources */
        $rawSources = $sources->getValue($builder);
        if (!is_array($rawSources)) {
            return [];
        }

        foreach ($rawSources as $source) {
            if (!is_array($source) || !isset($source[$id])) {
                continue;
            }
            /** @var mixed $helper */
            $helper = $source[$id];
            if (!$helper instanceof \DI\Definition\Helper\FactoryDefinitionHelper) {
                continue;
            }
            $definition = $helper->getDefinition($id);

            /** @var array<string, mixed> $params */
            $params = $definition->getParameters();

            return $params;
        }

        return [];
    }
}
