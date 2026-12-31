<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Federation\FederationLibraryShareRepository;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see FederationLibraryShareRepository}.
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationLibraryShareRepositoryTest extends TestCase
{
    // M-HUB-29 rotated the incoming-offer happy-path fixtures from labels
    // like 'incoming-offer-1' to REAL UUIDs: the sink now parses its wire
    // fields (CHAR(36) columns hold UUIDs minted by the origin hub), so a
    // fixture that wants the INSERT leg must speak the wire shape. Local-
    // trust methods (createOutgoingShare, getIncomingOfferById) are not wire
    // sinks and keep their labels. deleteIncomingOffer IS one (hub-tunnel-026
    // — the revocation carries the origin hub's wire id) and speaks UUIDs.
    private const OFFER_UUID = 'aaaaaaaa-1111-4222-8333-444444444444';
    private const PEER_UUID  = 'bbbbbbbb-1111-4222-8333-444444444444';
    private const LIB_UUID   = 'cccccccc-1111-4222-8333-444444444444';

    public function testCreateOutgoingShareInsertsShare(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('INSERT INTO federation_library_shares'),
                self::callback(function (array $params) {
                    return $params['id'] === 'share-1'
                        && $params['library_id'] === 'lib-123'
                        && $params['library_name'] === 'My Library'
                        && $params['peer_id'] === 'peer-abc'
                        && $params['permission'] === 'read'
                        // Shares must land 'active' — the hello-time push only
                        // queries active rows, 'pending' would never converge.
                        && $params['status'] === 'active';
                })
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->createOutgoingShare('share-1', 'lib-123', 'My Library', 'peer-abc', 'read');
    }

    public function testGetOutgoingSharesReturnsAllShares(): void
    {
        $db = $this->createMock(Connection::class);
        $shares = [
            ['id' => 'share-1', 'library_id' => 'lib-1'],
            ['id' => 'share-2', 'library_id' => 'lib-2'],
        ];

        $db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('FROM federation_library_shares'))
            ->willReturn($shares);

        $repo = new FederationLibraryShareRepository($db);
        $result = $repo->getOutgoingShares();

        self::assertSame($shares, $result);
    }

    public function testGetOutgoingShareByIdReturnsShareWhenFound(): void
    {
        $db = $this->createMock(Connection::class);
        $share = ['id' => 'share-find', 'library_id' => 'lib-x'];

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('FROM federation_library_shares WHERE id'),
                ['id' => 'share-find']
            )
            ->willReturn([$share]);

        $repo = new FederationLibraryShareRepository($db);
        $result = $repo->getOutgoingShareById('share-find');

        self::assertSame($share, $result);
    }

    public function testGetOutgoingShareByIdReturnsNullWhenNotFound(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::once())
            ->method('query')
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $result = $repo->getOutgoingShareById('non-existent');

        self::assertNull($result);
    }

    public function testGetActiveOutgoingSharesForPeerFiltersByPeer(): void
    {
        $db = $this->createMock(Connection::class);
        $activeShares = [
            ['id' => 'share-active', 'status' => 'active'],
        ];

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(function (string $sql) {
                    return str_contains($sql, 'WHERE status = :status')
                        && str_contains($sql, 'AND peer_id = :peer_id');
                }),
                ['status' => 'active', 'peer_id' => 'peer-1']
            )
            ->willReturn($activeShares);

        $repo = new FederationLibraryShareRepository($db);
        $result = $repo->getActiveOutgoingSharesForPeer('peer-1');

        self::assertSame($activeShares, $result);
    }

    public function testGetActiveOutgoingSharesForPeerIgnoresEmptyPeerId(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::never())->method('query');

        $repo = new FederationLibraryShareRepository($db);

        self::assertSame([], $repo->getActiveOutgoingSharesForPeer(''));
    }

    public function testRevokeOutgoingShareUpdatesStatus(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('UPDATE federation_library_shares'),
                self::callback(function (array $params) {
                    return $params['id'] === 'share-revoke'
                        && $params['status'] === 'revoked';
                })
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->revokeOutgoingShare('share-revoke');
    }

    public function testGetIncomingOffersReturnsAllOffers(): void
    {
        $db = $this->createMock(Connection::class);
        $offers = [
            ['id' => 'offer-1', 'library_id' => 'lib-incoming'],
        ];

        $db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('FROM federation_incoming_share_offers'))
            ->willReturn($offers);

        $repo = new FederationLibraryShareRepository($db);
        $result = $repo->getIncomingOffers();

        self::assertSame($offers, $result);
    }

    public function testGetIncomingOfferByIdReturnsOfferWhenFound(): void
    {
        $db = $this->createMock(Connection::class);
        $offer = ['id' => 'offer-find', 'library_id' => 'lib-offer'];

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('FROM federation_incoming_share_offers WHERE id'),
                ['id' => 'offer-find']
            )
            ->willReturn([$offer]);

        $repo = new FederationLibraryShareRepository($db);
        $result = $repo->getIncomingOfferById('offer-find');

        self::assertSame($offer, $result);
    }

    public function testAcceptIncomingOfferUpdatesStatusAndAcceptedBy(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                // M-HUB-29: the decision UPDATE must be atomic on the
                // pending state, not merely read-guarded by the controller.
                self::logicalAnd(
                    self::stringContains('UPDATE federation_incoming_share_offers'),
                    self::stringContains("AND status = 'pending'"),
                ),
                self::callback(function (array $params) {
                    return $params['id'] === 'offer-accept'
                        && $params['status'] === 'accepted'
                        && $params['accepted_by'] === 'user-123';
                })
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->acceptIncomingOffer('offer-accept', 'user-123');
    }

    public function testRejectIncomingOfferUpdatesStatusWithRejected(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::logicalAnd(
                    self::stringContains('UPDATE federation_incoming_share_offers'),
                    self::stringContains("AND status = 'pending'"),
                ),
                self::callback(function (array $params) {
                    return $params['id'] === 'offer-reject'
                        && $params['status'] === 'rejected'
                        && $params['accepted_by'] === 'user-456';
                })
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->rejectIncomingOffer('offer-reject', 'user-456');
    }

    public function testHandleIncomingOfferInsertsOrUpdatesOffer(): void
    {
        $db = $this->createMock(Connection::class);

        // hub-tunnel-010 leg 3: the frame sink upserts as a batch, so even a
        // single offer rides the index-suffixed tuple form. Pin the suffix,
        // not just the column name.
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('INSERT INTO federation_incoming_share_offers'),
                self::callback(function (array $params) {
                    return ($params['id_0'] ?? null) === self::OFFER_UUID
                        && ($params['peer_id_0'] ?? null) === self::PEER_UUID
                        && ($params['library_id_0'] ?? null) === self::LIB_UUID
                        && ($params['library_name_0'] ?? null) === 'Shared Library'
                        && ($params['permission_0'] ?? null) === 'readwrite';
                })
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => self::OFFER_UUID,
            'peer_id' => self::PEER_UUID,
            'library_id' => self::LIB_UUID,
            'library_name' => 'Shared Library',
            'permission' => 'readwrite',
        ]);
    }

    public function testHandleIncomingOfferIgnoresInvalidOfferWithMissingId(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::never())
            ->method('query');

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'peer_id' => 'peer-offer',
            'library_id' => 'lib-offer',
        ]);
    }

    public function testHandleIncomingOfferIgnoresInvalidOfferWithMissingPeerId(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::never())
            ->method('query');

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => 'offer-id',
            'library_id' => 'lib-offer',
        ]);
    }

    public function testHandleIncomingOfferIgnoresInvalidOfferWithMissingLibraryId(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::never())
            ->method('query');

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => 'offer-id',
            'peer_id' => 'peer-offer',
        ]);
    }

    public function testHandleIncomingOfferDefaultsPermissionToRead(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::anything(),
                self::callback(static fn (array $params): bool => ($params['permission_0'] ?? null) === 'read')
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => self::OFFER_UUID,
            'peer_id' => self::PEER_UUID,
            'library_id' => self::LIB_UUID,
            'library_name' => 'Library',
            // permission missing - should default to 'read'
        ]);
    }

    /**
     * M-5 regression: re-pushing an offer on every reconnect must NOT reset
     * an accepted/rejected decision back to 'pending'. The upsert used to
     * carry `status = VALUES(status)` (which evaluated to the column default
     * 'pending' since status is not in the INSERT column list).
     */
    public function testHandleIncomingOfferUpsertPreservesLocalDecision(): void
    {
        $db = $this->createMock(Connection::class);

        $capturedSql = '';
        $db->expects(self::once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$capturedSql): array {
                $capturedSql = $sql;
                return [];
            });

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => self::OFFER_UUID,
            'peer_id' => self::PEER_UUID,
            'library_id' => self::LIB_UUID,
            'library_name' => 'Library',
            'permission' => 'read',
        ]);

        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $capturedSql);
        self::assertStringNotContainsString('status = VALUES(status)', $capturedSql);
        // The batched statement (hub-tunnel-010) still never names `status`
        // anywhere — the strictest form of the M-5 law survives unchanged.
        self::assertStringNotContainsString('status', $capturedSql);
    }

    // ------------------------------------------------------------------
    // M-HUB-29 — the sink parses: malformed wire offers are refused
    // without reaching SQL, loudly in the relay log, channel stays up.
    // ------------------------------------------------------------------

    public function testHandleIncomingOfferRefusesNonUuidIdsWithoutQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                self::stringContains('offer refused'),
                self::callback(static fn (array $c): bool => ($c['reason'] ?? '') !== ''
                    && ($c['peer_id'] ?? '') === 'not-a-uuid'),
            );

        $repo = new FederationLibraryShareRepository($db, $logger);
        $repo->handleIncomingOffer([
            'id' => self::OFFER_UUID,
            'peer_id' => 'not-a-uuid',
            'library_id' => self::LIB_UUID,
            'library_name' => 'Library',
            'permission' => 'read',
        ]);
    }

    public function testHandleIncomingOfferRefusesUnknownPermission(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => self::OFFER_UUID,
            'peer_id' => self::PEER_UUID,
            'library_id' => self::LIB_UUID,
            'library_name' => 'Library',
            'permission' => 'sudo',
        ]);
    }

    public function testHandleIncomingOfferRefusesOversizedLibraryName(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => self::OFFER_UUID,
            'peer_id' => self::PEER_UUID,
            'library_id' => self::LIB_UUID,
            'library_name' => str_repeat('x', 256),
            'permission' => 'read',
        ]);
    }

    public function testHandleIncomingOfferTrimsLibraryNameBeforeStoring(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::anything(),
                self::callback(static fn (array $p): bool => ($p['library_name_0'] ?? null) === 'Shared Library'),
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->handleIncomingOffer([
            'id' => self::OFFER_UUID,
            'peer_id' => self::PEER_UUID,
            'library_id' => self::LIB_UUID,
            'library_name' => "  Shared Library\t \n",
            'permission' => 'read',
        ]);
    }

    public function testDeleteIncomingOfferRemovesRowScopedByPeer(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects(self::once())
            ->method('query')
            ->with(
                self::callback(function (string $sql) {
                    return str_contains($sql, 'DELETE FROM federation_incoming_share_offers WHERE id = :id')
                        && str_contains($sql, 'AND peer_id = :peer_id');
                }),
                ['id' => self::OFFER_UUID, 'peer_id' => self::PEER_UUID],
            )
            ->willReturn([]);

        $repo = new FederationLibraryShareRepository($db);
        $repo->deleteIncomingOffer(self::OFFER_UUID, self::PEER_UUID);
    }

    /**
     * hub-tunnel-026: the revocation carries a WIRE share id (the offering
     * hub's own minted UUID, relayed verbatim by both verified-channel frame
     * sinks), so it enforces the SAME parse-or-refuse valve as
     * handleIncomingOffer — the boundary parses, the SQL never re-validates.
     * A malformed id is refused loudly in the log and never reaches the
     * DELETE as an opaque string.
     */
    public function testDeleteIncomingOfferRefusesMalformedIds(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::exactly(4))
            ->method('warning')
            ->with(
                self::stringContains('offer refused'),
                self::callback(static fn (array $c): bool => ($c['reason'] ?? '') !== ''
                    && str_contains((string) ($c['reason'] ?? ''), 'revocation')),
            );

        $repo = new FederationLibraryShareRepository($db, $logger);
        $repo->deleteIncomingOffer('', self::PEER_UUID);
        $repo->deleteIncomingOffer(self::OFFER_UUID, '');
        $repo->deleteIncomingOffer('offer-gone', self::PEER_UUID);
        $repo->deleteIncomingOffer(self::OFFER_UUID, 'peer-1');
    }
}
