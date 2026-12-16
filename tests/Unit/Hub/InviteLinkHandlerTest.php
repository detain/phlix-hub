<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\InviteLinkHandler;
use Phlix\Hub\Hub\LibraryShare;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Tests\Support\SingleUseInviteConnection;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see InviteLinkHandler}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class InviteLinkHandlerTest extends TestCase
{
    private Connection&MockObject $db;
    private LibrarySharingHandler&MockObject $sharingHandler;
    private StructuredLogger&MockObject $logger;
    private InviteLinkHandler $handler;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->createMock(Connection::class);
        $this->sharingHandler = $this->createMock(LibrarySharingHandler::class);
        $this->logger = $this->createMock(StructuredLogger::class);

        $this->handler = new InviteLinkHandler(
            $this->db,
            $this->sharingHandler,
            $this->logger,
            'http://localhost:8800',
        );
    }

    public function testCreateInviteLinkSuccess(): void
    {
        $this->sharingHandler->method('isServerOwnedByUser')->willReturn(true);

        /** @var list<array{sql: string, params: array<string, mixed>}> $recorded */
        $recorded = [];
        $this->db->method('query')->willReturnCallback(
            static function (string $sql, $params = null) use (&$recorded): array {
                /** @var array<string, mixed> $bind */
                $bind = is_array($params) ? $params : [];
                $recorded[] = ['sql' => $sql, 'params' => $bind];
                return [];
            },
        );

        $link = $this->handler->createInviteLink(
            ownerId: 'owner-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            permission: 'read',
            maxUses: 1,
            expiresAt: null,
        );

        self::assertSame('owner-1', $link->ownerUserId);
        self::assertSame('server-1', $link->serverId);
        self::assertSame('lib-1', $link->libraryId);
        self::assertSame('read', $link->permission);
        self::assertSame(1, $link->maxUses);
        self::assertSame(0, $link->useCount);

        // F8/F9 wire law: the URL carries ONLY the opaque 64-hex token — never a
        // signed JWT (a JWT URL would hand the holder the owner's session).
        self::assertIsString($link->token);
        self::assertSame(1, preg_match('/\A[0-9a-f]{64}\z/', (string) $link->token));
        self::assertSame('http://localhost:8800/invite/' . $link->token, $link->url);

        // Exactly one INSERT, persisting only the sha256 of the token.
        self::assertCount(1, $recorded);
        self::assertStringContainsString('INSERT INTO invite_links', $recorded[0]['sql']);
        self::assertSame(hash('sha256', (string) $link->token), $recorded[0]['params']['token_hash']);
    }

    public function testCreateInviteLinkNotOwnerThrows(): void
    {
        $this->sharingHandler->method('isServerOwnedByUser')->willReturn(false);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(403);

        $this->handler->createInviteLink(
            ownerId: 'owner-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
        );
    }

    public function testCreateInviteLinkInvalidPermissionThrows(): void
    {
        $this->sharingHandler->method('isServerOwnedByUser')->willReturn(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(400);

        $this->handler->createInviteLink(
            ownerId: 'owner-1',
            serverId: 'server-1',
            libraryId: 'lib-1',
            permission: 'invalid',
        );
    }

    public function testCreateInviteLinkWithAllLibraries(): void
    {
        $this->sharingHandler->method('isServerOwnedByUser')->willReturn(true);

        $this->db->method('query')->willReturn([]);

        $link = $this->handler->createInviteLink(
            ownerId: 'owner-1',
            serverId: 'server-1',
            libraryId: null,
            permission: 'read',
            maxUses: 5,
        );

        self::assertNull($link->libraryId);
        self::assertTrue($link->isForAllLibraries());
        self::assertSame(5, $link->maxUses);
    }

    public function testListForOwnerReturnsEmptyArray(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->handler->listForOwner('owner-1');

        self::assertCount(0, $result);
    }

    public function testListForOwnerReturnsLinks(): void
    {
        $rows = [
            [
                'id' => 'link-1',
                'owner_user_id' => 'owner-1',
                'server_id' => 'server-1',
                'library_id' => 'lib-1',
                'permission' => 'read',
                'max_uses' => 5,
                'use_count' => 2,
                'expires_at' => null,
                'created_at' => time(),
                'token_hash' => 'abc123',
            ],
        ];

        $this->db->method('query')->willReturn($rows);

        $result = $this->handler->listForOwner('owner-1');

        self::assertCount(1, $result);
        self::assertSame('link-1', $result[0]->id);
        // F9: listed links never rebuild a URL (no token-hash leakage into
        // base64 pseudo-URLs); the plaintext token is creation-time only.
        self::assertNull($result[0]->url);
        self::assertNull($result[0]->token);
        $payload = $result[0]->toPayload();
        self::assertArrayNotHasKey('token', $payload);
        self::assertStringNotContainsString('abc123', json_encode($payload) ?: '');
    }

    public function testRevokeInviteLinkSuccess(): void
    {
        $row = [
            'id' => 'link-1',
            'owner_user_id' => 'owner-1',
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'permission' => 'read',
            'max_uses' => 5,
            'use_count' => 2,
            'expires_at' => null,
            'created_at' => time(),
            'token_hash' => 'abc123',
        ];

        $this->db->method('query')->willReturnCallback(function (string $sql) use ($row) {
            if (str_contains($sql, 'FROM invite_links')) {
                return [$row];
            }
            return [];
        });

        $this->handler->revokeInviteLink('owner-1', 'link-1');
        self::addToAssertionCount(1);
    }

    public function testRevokeInviteLinkNotFoundThrows(): void
    {
        $this->db->method('query')->willReturn([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(404);

        $this->handler->revokeInviteLink('owner-1', 'nonexistent');
    }

    public function testRevokeInviteLinkNotOwnerThrows(): void
    {
        $row = [
            'id' => 'link-1',
            'owner_user_id' => 'other-owner',
            'server_id' => 'server-1',
            'library_id' => 'lib-1',
            'permission' => 'read',
            'max_uses' => 5,
            'use_count' => 2,
            'expires_at' => null,
            'created_at' => time(),
            'token_hash' => 'abc123',
        ];

        $this->db->method('query')->willReturnCallback(function (string $sql) use ($row) {
            if (str_contains($sql, 'FROM invite_links')) {
                return [$row];
            }
            return [];
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(403);

        $this->handler->revokeInviteLink('owner-1', 'link-1');
    }

    // --- B5: atomic single-use invite redemption ------------------------------

    /**
     * Build a handler wired to a {@see SingleUseInviteConnection} double and a
     * stubbed sharing handler that echoes a share.
     */
    private function handlerWith(SingleUseInviteConnection $db): InviteLinkHandler
    {
        $sharing = $this->createMock(LibrarySharingHandler::class);
        $sharing->method('shareLibrary')->willReturnCallback(
            static fn (
                string $ownerId,
                string $collaboratorEmail,
                string $serverId,
                string $libraryId,
                string $libraryName,
                string $permission,
            ): LibraryShare => new LibraryShare(
                id: 'share-1',
                ownerUserId: $ownerId,
                collaboratorUserId: 'collab-1',
                serverId: $serverId,
                libraryId: $libraryId,
                libraryName: $libraryName,
                permissionLevel: $permission,
                createdAt: time(),
            ),
        );

        return new InviteLinkHandler(
            $db,
            $sharing,
            $this->createMock(StructuredLogger::class),
            'http://localhost:8800',
        );
    }

    /** A well-formed opaque invite token (64 lowercase hex chars). */
    private function opaqueInviteToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Two concurrent redemptions of a max_uses=1 invite: EXACTLY ONE succeeds,
     * the other is rejected as exhausted. The {@see SingleUseInviteConnection}
     * double replays the atomic conditional UPDATE (`use_count < max_uses`), so
     * the second redemption's UPDATE affects zero rows.
     */
    public function testConcurrentRedemptionOfSingleUseInviteOnlyOneSucceeds(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0);
        $handler = $this->handlerWith($db);
        $token = $this->opaqueInviteToken();

        $successes = 0;
        $exhausted = 0;
        // Interleaved attempts against the SAME shared invite row, modelling two
        // requests racing through the conditional UPDATE.
        for ($i = 0; $i < 2; $i++) {
            try {
                $share = $handler->redeemInviteLink($token, 'redeemer-' . $i);
                self::assertInstanceOf(LibraryShare::class, $share);
                $successes++;
            } catch (InvalidArgumentException $e) {
                self::assertSame(410, $e->getCode());
                self::assertSame('Invite link has been exhausted', $e->getMessage());
                $exhausted++;
            }
        }

        self::assertSame(1, $successes, 'exactly one redemption must succeed');
        self::assertSame(1, $exhausted, 'the losing redemption must be rejected');
        self::assertSame(1, $db->useCount(), 'use_count must never exceed max_uses');
    }

    /**
     * The redemption path issues EXACTLY ONE conditional UPDATE carrying the
     * `use_count < max_uses` guard (the atomic single-use claim) — never the old
     * unconditional `use_count = use_count + 1` write.
     */
    public function testRedemptionIssuesSingleConditionalUpdate(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0);
        $handler = $this->handlerWith($db);

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');

        $updates = array_values(array_filter(
            $db->calls,
            static fn (array $call): bool => str_contains($call['sql'], 'UPDATE invite_links'),
        ));

        self::assertCount(1, $updates, 'exactly one UPDATE statement issued');
        self::assertStringContainsString('use_count < max_uses', $updates[0]['sql']);
        self::assertStringContainsString('use_count = use_count + 1', $updates[0]['sql']);
        // Colon-free named placeholders per the workerman binding contract.
        self::assertArrayHasKey('token_hash', $updates[0]['params']);
        self::assertArrayHasKey('now', $updates[0]['params']);
        self::assertArrayNotHasKey(':token_hash', $updates[0]['params']);
    }

    /**
     * Minors campaign M-HUB-21: when a GRANT step fails AFTER the atomic
     * burn (here: the share cap tripping inside shareLibrary), the burned use
     * must be refunded — the failed redeem costs nothing and the link stays
     * redeemable. Pins the original error propagates unchanged, the refund
     * UPDATE shape, and the counter back where it started.
     */
    public function testGrantFailureAfterBurnRefundsTheUse(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0);

        $sharing = $this->createMock(LibrarySharingHandler::class);
        $sharing->method('shareLibrary')->willThrowException(
            new InvalidArgumentException('SERVER_SHARE_CAP_REACHED', 409),
        );
        $handler = new InviteLinkHandler($db, $sharing, $this->createMock(StructuredLogger::class));

        try {
            $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
            self::fail('The original cap failure must propagate');
        } catch (InvalidArgumentException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('SERVER_SHARE_CAP_REACHED', $e->getMessage());
        }

        self::assertSame(0, $db->useCount(), 'a failed redeem must leave the invite un-burned');

        $refund = array_values(array_filter(
            $db->calls,
            static fn (array $call): bool => str_contains($call['sql'], 'use_count - 1'),
        ));
        self::assertCount(1, $refund, 'exactly one refund UPDATE issued');
        self::assertStringContainsString('UPDATE invite_links', $refund[0]['sql']);
        self::assertStringContainsString('use_count > 0', $refund[0]['sql'], 'the refund is bounded at zero');
        self::assertArrayHasKey('token_hash', $refund[0]['params']);
    }

    /**
     * Minors campaign M-HUB-21, worst leg: if the REFUND statement itself
     * fails, the user still gets the ORIGINAL error (the refund failure must
     * never mask it), and the refund failure is logged loudly.
     */
    public function testRefundFailureMasksNothingAndPropagatesOriginalError(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, $params = null) {
                if (str_contains($sql, 'FROM invite_links')) {
                    return [[
                        'owner_user_id' => 'owner-1',
                        'server_id' => 'server-1',
                        'library_id' => 'lib-1',
                        'permission' => 'read',
                        'max_uses' => 1,
                        'use_count' => 0,
                        'expires_at' => null,
                    ]];
                }
                if (str_contains($sql, 'use_count = use_count + 1')) {
                    return 1; // the burn claims successfully
                }
                if (str_contains($sql, 'use_count - 1')) {
                    throw new \RuntimeException('refund statement exploded');
                }
                if (str_contains($sql, 'FROM servers')) {
                    return [['server_name' => 'Test Server']];
                }
                if (str_contains($sql, 'FROM library_shares')) {
                    return [['library_name' => 'Test Library']];
                }
                if (str_contains($sql, 'FROM users')) {
                    return [['email' => 'redeemer@example.com']];
                }

                return [];
            },
        );

        $sharing = $this->createMock(LibrarySharingHandler::class);
        $sharing->method('shareLibrary')->willThrowException(
            new InvalidArgumentException('SERVER_SHARE_CAP_REACHED', 409),
        );

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('refund FAILED'),
            self::callback(
                static fn (array $context): bool => ($context['original_error'] ?? '') === 'SERVER_SHARE_CAP_REACHED'
                    && str_contains((string) ($context['error'] ?? ''), 'exploded'),
            ),
        );

        $handler = new InviteLinkHandler($db, $sharing, $logger);

        try {
            $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
            self::fail('The original cap failure must propagate over the refund failure');
        } catch (InvalidArgumentException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('SERVER_SHARE_CAP_REACHED', $e->getMessage());
        }
    }

    /** Zero affected rows ⇒ rejection with the exhausted 410 error. */
    public function testRedemptionRejectedWhenAlreadyExhausted(): void
    {
        // useCount already at max_uses: the conditional UPDATE affects no rows.
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 1);
        $handler = $this->handlerWith($db);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(410);
        $this->expectExceptionMessage('Invite link has been exhausted');

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
    }

    /** A multi-use invite still allows up to max_uses distinct redemptions. */
    public function testMultiUseInviteAllowsUpToMaxUses(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 3, useCount: 0);
        $handler = $this->handlerWith($db);
        $token = $this->opaqueInviteToken();

        $successes = 0;
        $exhausted = 0;
        for ($i = 0; $i < 5; $i++) {
            try {
                $handler->redeemInviteLink($token, 'redeemer-' . $i);
                $successes++;
            } catch (InvalidArgumentException $e) {
                self::assertSame(410, $e->getCode());
                $exhausted++;
            }
        }

        self::assertSame(3, $successes, 'max_uses redemptions must be allowed');
        self::assertSame(2, $exhausted, 'redemptions beyond max_uses must be rejected');
        self::assertSame(3, $db->useCount());
    }

    /** Expired invites are still rejected with the existing 410 error. */
    public function testRedemptionRejectedWhenExpired(): void
    {
        $db = new SingleUseInviteConnection(
            maxUses: 1,
            useCount: 0,
            expiresAt: time() - 60,
        );
        $handler = $this->handlerWith($db);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(410);
        $this->expectExceptionMessage('Invite link has expired');

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
    }

    /** Unknown token hash is still rejected with the existing 404 error. */
    public function testRedemptionRejectedWhenNotFound(): void
    {
        $db = new SingleUseInviteConnection(exists: false);
        $handler = $this->handlerWith($db);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(404);

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
    }

    /** The owner cannot redeem their own invite (existing 400 error). */
    public function testRedemptionRejectedWhenRedeemerIsOwner(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0, ownerId: 'owner-1');
        $handler = $this->handlerWith($db);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Cannot redeem your own invite link');

        // redeemer == the invite row's owner_user_id
        $handler->redeemInviteLink($this->opaqueInviteToken(), 'owner-1');
    }

    /** A malformed token is rejected before any DB work (existing 400 error). */
    public function testRedemptionRejectedWhenTokenInvalid(): void
    {
        $db = new SingleUseInviteConnection();
        $handler = $this->handlerWith($db);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Malformed invite token');

        $handler->redeemInviteLink('not-a-valid-opaque-token', 'redeemer-1');

        self::assertSame([], $db->calls);
    }

    /**
     * phlix-hub-tunnel-001: an all-libraries invite (library_id NULL on the
     * invite row) redeems to the '' sentinel bound to the invite's OWN
     * server — under the server-scoped UNIQUE (migration 064) that sentinel
     * tuple is per-(owner, collaborator, server), so redeeming on server 9
     * can never collide with an all-libraries grant on another server. The
     * invite row's server_id must flow through to the grant unchanged.
     */
    public function testRedeemAllLibrariesInviteForwardsServerScopedSentinel(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0, serverId: 'server-9', libraryId: null);

        /** @var array{serverId: string, libraryId: string}|null $captured */
        $captured = null;
        $sharing = $this->createMock(LibrarySharingHandler::class);
        $sharing->method('shareLibrary')->willReturnCallback(
            static function (
                string $ownerId,
                string $collaboratorEmail,
                string $serverId,
                string $libraryId,
                string $libraryName,
                string $permission,
            ) use (&$captured): LibraryShare {
                $captured = ['serverId' => $serverId, 'libraryId' => $libraryId];

                return new LibraryShare(
                    id: 'share-1',
                    ownerUserId: $ownerId,
                    collaboratorUserId: 'collab-1',
                    serverId: $serverId,
                    libraryId: $libraryId,
                    libraryName: $libraryName,
                    permissionLevel: $permission,
                    createdAt: time(),
                );
            },
        );
        $handler = new InviteLinkHandler($db, $sharing, $this->createMock(StructuredLogger::class));

        $share = $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');

        self::assertInstanceOf(LibraryShare::class, $share);
        self::assertIsArray($captured, 'the redemption must reach the sharing handler');
        self::assertSame('server-9', $captured['serverId'], 'the grant binds the invite row server');
        self::assertSame('', $captured['libraryId'], 'NULL library_id redeems to the all-libraries sentinel');
    }

    // --- phlix-hub-tunnel-018: durable revocation ---------------------------

    /**
     * The revoke stamps the durable `revoked_at` fact via COALESCE — it no
     * longer rewrites `max_uses = use_count`, and the counter trick must be
     * gone from every statement the revoke issues.
     */
    public function testRevokeInviteLinkStampsRevokedAtDurableFact(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 5, useCount: 2);

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())->method('info')->with(
            self::stringContains('Invite link revoked'),
            self::callback(
                static fn (array $context): bool => ($context['invite_id'] ?? '') === 'link-1'
                    && ($context['owner_id'] ?? '') === 'owner-1',
            ),
        );

        $handler = new InviteLinkHandler(
            $db,
            $this->createMock(LibrarySharingHandler::class),
            $logger,
        );

        $handler->revokeInviteLink('owner-1', 'link-1');

        $revokes = array_values(array_filter(
            $db->calls,
            static fn (array $call): bool => str_contains($call['sql'], 'SET revoked_at = COALESCE'),
        ));
        self::assertCount(1, $revokes, 'the revoke must stamp revoked_at once');
        self::assertStringContainsString('WHERE id = :id', $revokes[0]['sql']);
        self::assertSame('link-1', $revokes[0]['params']['id']);
        self::assertIsNumeric($revokes[0]['params']['now']);

        foreach ($db->calls as $call) {
            self::assertStringNotContainsString(
                'max_uses = use_count',
                $call['sql'],
                'the counter-trick revoke is retired — revocation is a stamp, not arithmetic',
            );
        }
    }

    /**
     * A revoked row is dead even while its counters advertise uses left: the
     * redeem path rejects it up front with the dedicated 410, and no burn
     * UPDATE is ever issued against it.
     */
    public function testRevokedLinkCannotBeRedeemedEvenWithUsesLeft(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 5, useCount: 0, revokedAt: 123);
        $handler = $this->handlerWith($db);

        try {
            $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
            self::fail('a revoked link must never redeem');
        } catch (InvalidArgumentException $e) {
            self::assertSame(410, $e->getCode());
            self::assertSame('Invite link has been revoked', $e->getMessage());
        }

        foreach ($db->calls as $call) {
            self::assertStringNotContainsString(
                'use_count = use_count + 1',
                $call['sql'],
                'the revoked pre-check must reject before any burn is attempted',
            );
        }
    }

    /** The revocation fact outranks the expiry fact when both are set. */
    public function testRevokedPrecheckBeatsExpiryPrecheck(): void
    {
        $db = new SingleUseInviteConnection(
            maxUses: 5,
            useCount: 0,
            expiresAt: time() - 60,
            revokedAt: time() - 5,
        );
        $handler = $this->handlerWith($db);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(410);
        $this->expectExceptionMessage('Invite link has been revoked');

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
    }

    /**
     * ACCEPTANCE (tunnel-018): revoke landing WHILE a redemption is in flight
     * must leave the link non-redeemable even though the grant step then
     * fails and runs its refund. The old counter revoke was precisely undone
     * by that refund (`use_count = use_count - 1` dropping below the revoked
     * max); the `revoked_at IS NULL` guard on the refund makes resurrection
     * impossible — and the next redemption sees the durable stamp.
     */
    public function testRevokeThenRefundLeavesLinkNonRedeemable(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 5, useCount: 0);

        $sharing = $this->createMock(LibrarySharingHandler::class);
        $sharing->method('shareLibrary')->willReturnCallback(
            static function (
                string $ownerId,
                string $collaboratorEmail,
                string $serverId,
                string $libraryId,
                string $libraryName,
                string $permission,
            ) use ($db): LibraryShare {
                // Model the owner's DELETE /invites/{id} landing between this
                // redemption's burn and its grant step: the same durable UPDATE
                // the handler issues (COALESCE makes repeats idempotent, and a
                // revoked link never reaches this callback again anyway).
                $db->query(
                    'UPDATE invite_links SET revoked_at = COALESCE(revoked_at, :now) WHERE id = :id',
                    ['id' => 'link-1', 'now' => time()],
                );

                throw new InvalidArgumentException('SERVER_SHARE_CAP_REACHED', 409);
            },
        );
        $handler = new InviteLinkHandler($db, $sharing, $this->createMock(StructuredLogger::class));

        try {
            $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');
            self::fail('the cap failure must propagate');
        } catch (InvalidArgumentException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('SERVER_SHARE_CAP_REACHED', $e->getMessage());
        }

        self::assertIsInt($db->revokedAt(), 'the mid-flight revoke must have stamped the row');
        self::assertSame(
            1,
            $db->useCount(),
            'the refund must NOT decrement a revoked row — use_count 1 > 0 is the dead-link evidence',
        );

        $refunds = array_values(array_filter(
            $db->calls,
            static fn (array $call): bool => str_contains($call['sql'], 'use_count - 1'),
        ));
        self::assertCount(1, $refunds, 'the refund is attempted once');
        self::assertStringContainsString(
            'revoked_at IS NULL',
            $refunds[0]['sql'],
            'the refund predicate must carry the revocation guard',
        );

        // 1 < 5 uses "left" by the counters — and still the link is dead.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(410);
        $this->expectExceptionMessage('Invite link has been revoked');

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-2');
    }

    /** The burn UPDATE itself carries the `revoked_at IS NULL` guard. */
    public function testBurnPredicateCarriesRevokedAtGuard(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0);
        $handler = $this->handlerWith($db);

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');

        $burns = array_values(array_filter(
            $db->calls,
            static fn (array $call): bool => str_contains($call['sql'], 'use_count = use_count + 1'),
        ));
        self::assertCount(1, $burns);
        self::assertStringContainsString('AND revoked_at IS NULL', $burns[0]['sql']);
    }

    // --- phlix-hub-tunnel-030: honest first-grant library name --------------

    /**
     * The FIRST-ever grant for a library has no `library_shares` row yet —
     * the redemption is about to create it — so the old single-source read
     * rendered the 'Shared Library' sentinel. The server's own declared
     * `server_libraries` name must be consulted first and win.
     */
    public function testFirstEverGrantRendersDeclaredServerLibraryName(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0, serverLibraryName: 'Movies Vault');

        /** @var string|null $capturedName */
        $capturedName = null;
        $sharing = $this->createMock(LibrarySharingHandler::class);
        $sharing->method('shareLibrary')->willReturnCallback(
            static function (
                string $ownerId,
                string $collaboratorEmail,
                string $serverId,
                string $libraryId,
                string $libraryName,
                string $permission,
            ) use (&$capturedName): LibraryShare {
                $capturedName = $libraryName;

                return new LibraryShare(
                    id: 'share-1',
                    ownerUserId: $ownerId,
                    collaboratorUserId: 'collab-1',
                    serverId: $serverId,
                    libraryId: $libraryId,
                    libraryName: $libraryName,
                    permissionLevel: $permission,
                    createdAt: time(),
                );
            },
        );
        $handler = new InviteLinkHandler($db, $sharing, $this->createMock(StructuredLogger::class));

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');

        self::assertSame('Movies Vault', $capturedName, 'the declared server library name must reach the grant');
    }

    /**
     * With no declared `server_libraries` row (the arm answers `[]`), the
     * share-row fallback read still supplies the name — the widening is
     * additive, never a replacement.
     */
    public function testGrantNameFallsBackToShareRowWhenNothingDeclared(): void
    {
        $db = new SingleUseInviteConnection(maxUses: 1, useCount: 0);

        /** @var string|null $capturedName */
        $capturedName = null;
        $sharing = $this->createMock(LibrarySharingHandler::class);
        $sharing->method('shareLibrary')->willReturnCallback(
            static function (
                string $ownerId,
                string $collaboratorEmail,
                string $serverId,
                string $libraryId,
                string $libraryName,
                string $permission,
            ) use (&$capturedName): LibraryShare {
                $capturedName = $libraryName;

                return new LibraryShare(
                    id: 'share-1',
                    ownerUserId: $ownerId,
                    collaboratorUserId: 'collab-1',
                    serverId: $serverId,
                    libraryId: $libraryId,
                    libraryName: $libraryName,
                    permissionLevel: $permission,
                    createdAt: time(),
                );
            },
        );
        $handler = new InviteLinkHandler($db, $sharing, $this->createMock(StructuredLogger::class));

        $handler->redeemInviteLink($this->opaqueInviteToken(), 'redeemer-1');

        self::assertSame('Test Library', $capturedName, 'the share-row fallback stays intact');
    }
}
