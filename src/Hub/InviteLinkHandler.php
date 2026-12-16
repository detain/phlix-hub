<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Hub\Common\Support\Ids;
use InvalidArgumentException;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Throwable;
use Workerman\MySQL\Connection;
use Phlix\Shared\Database\RowMap;

/**
 * Handles invite link business logic.
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class InviteLinkHandler
{
    private string $hubBaseUrl;

    /**
     * @param Connection            $db             MySQL connection.
     * @param LibrarySharingHandler $sharingHandler Library sharing handler for redeeming links.
     * @param StructuredLogger     $logger         Application logger.
     * @param string               $hubBaseUrl     Base URL of the hub for building invite URLs.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly LibrarySharingHandler $sharingHandler,
        private readonly StructuredLogger $logger,
        string $hubBaseUrl = 'http://localhost:8800',
    ) {
        $this->hubBaseUrl = rtrim($hubBaseUrl, '/');
    }

    /**
     * Create a new invite link.
     *
     * @param string      $ownerId          Owner's user UUID.
     * @param string      $serverId         Server UUID.
     * @param string|null $libraryId        Library UUID on the server, or null for all libraries.
     * @param string      $permission       Permission level (read or readwrite).
     * @param int         $maxUses          Maximum number of uses (default 1).
     * @param int|null    $expiresAt        Optional UNIX timestamp expiry.
     *
     * @return InviteLink The created invite link.
     *
     * @throws InvalidArgumentException When the owner doesn't own the server (403).
     */
    public function createInviteLink(
        string $ownerId,
        string $serverId,
        ?string $libraryId,
        string $permission = 'read',
        int $maxUses = 1,
        ?int $expiresAt = null,
    ): InviteLink {
        if (!$this->sharingHandler->isServerOwnedByUser($serverId, $ownerId)) {
            throw new InvalidArgumentException('You do not own this server', 403);
        }

        if (!in_array($permission, [LibraryShare::PERMISSION_READ, LibraryShare::PERMISSION_READWRITE], true)) {
            throw new InvalidArgumentException('Invalid permission value', 400);
        }

        if ($maxUses < 1) {
            throw new InvalidArgumentException('Maximum uses must be at least 1', 400);
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        $now = time();
        /** @var string $inviteId */
        $inviteId = Ids::uuidV4();

        $this->db->query(
            'INSERT INTO invite_links
                (id, owner_user_id, server_id, library_id, permission, token_hash,
                 max_uses, use_count, expires_at, created_at)
             VALUES
                (:id, :owner_user_id, :server_id, :library_id, :permission, :token_hash,
                 :max_uses, :use_count, :expires_at, :created_at)',
            [
                'id' => $inviteId,
                'owner_user_id' => $ownerId,
                'server_id' => $serverId,
                'library_id' => $libraryId,
                'permission' => $permission,
                'token_hash' => $tokenHash,
                'max_uses' => $maxUses,
                'use_count' => 0,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ],
        );

        // The URL carries the OPAQUE token only. It is never a session-grade
        // credential: holding the URL grants exactly one invite redemption,
        // bounded by max_uses/expiry, and revocable via revokeInviteLink().
        $inviteUrl = sprintf('%s/invite/%s', $this->hubBaseUrl, $token);

        $this->logger->info('Invite link created', [
            'invite_id' => $inviteId,
            'owner_id' => $ownerId,
            'server_id' => $serverId,
            'library_id' => $libraryId,
            'permission' => $permission,
            'max_uses' => $maxUses,
            'expires_at' => $expiresAt,
        ]);

        return new InviteLink(
            id: $inviteId,
            ownerUserId: $ownerId,
            serverId: $serverId,
            libraryId: $libraryId,
            permission: $permission,
            maxUses: $maxUses,
            useCount: 0,
            expiresAt: $expiresAt,
            createdAt: $now,
            url: $inviteUrl,
            token: $token,
        );
    }

    /**
     * Redeem an invite link.
     *
     * @param string $token          The opaque invite token from the invite URL.
     * @param string $redeemerUserId The user UUID redeeming the link.
     *
     * @return LibraryShare The created library share.
     *
     * @throws InvalidArgumentException When token is malformed (400), revoked (410),
     *                                   expired (410), exhausted (410), or not found (404).
     */
    public function redeemInviteLink(string $token, string $redeemerUserId): LibraryShare
    {
        // Parse, don't validate: the only redeemable shape is the 64-hex opaque
        // token minted by createInviteLink(). Anything else (including legacy
        // JWT URLs minted before this fix) can never match a stored hash, so
        // reject it up front instead of hashing junk at the database.
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            throw new InvalidArgumentException('Malformed invite token', 400);
        }

        // Hashed lookup: the row is keyed by sha256(token), so a stolen DB dump
        // yields no usable tokens, and the comparison itself never touches the
        // plaintext beyond this one-way derivation.
        $tokenHash = hash('sha256', $token);

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, owner_user_id, server_id, library_id, permission, token_hash, max_uses, '
            . 'use_count, expires_at, created_at, revoked_at FROM invite_links '
            . 'WHERE token_hash = :token_hash LIMIT 1',
            ['token_hash' => $tokenHash],
        );

        if (!isset($rows[0])) {
            throw new InvalidArgumentException('Invite link not found', 404);
        }

        $row = $rows[0];

        // The invite_links row is the authoritative record for ownership, target
        // and permission — read them from the row so the conditional UPDATE below
        // and the resulting share both agree with the persisted invite.
        $ownerId = RowMap::str($row, 'owner_user_id', '');
        $serverId = RowMap::str($row, 'server_id', '');
        $libraryId = RowMap::nullableStr($row, 'library_id');
        $permission = RowMap::str($row, 'permission', 'read');
        $rowExpiresAt = RowMap::nullableIntFromNumeric($row, 'expires_at');
        $rowRevokedAt = RowMap::nullableIntFromNumeric($row, 'revoked_at');

        // Revocation is the owner's durable fact and gates first (tunnel-018):
        // a revoked row is dead even while its counters still advertise uses
        // left — revoked_at outranks the counter arithmetic in every state.
        if ($rowRevokedAt !== null) {
            throw new InvalidArgumentException('Invite link has been revoked', 410);
        }

        if ($rowExpiresAt !== null && time() > $rowExpiresAt) {
            throw new InvalidArgumentException('Invite link has expired', 410);
        }

        if ($redeemerUserId === $ownerId) {
            throw new InvalidArgumentException('Cannot redeem your own invite link', 400);
        }

        // Atomic single-use claim. The previous code read `use_count`, decided the
        // invite was still valid, then UPDATEd `use_count = use_count + 1` in a
        // SEPARATE statement — a check-then-act race where two concurrent
        // redemptions could both pass the read and both increment, redeeming a
        // `max_uses = 1` invite twice. Collapse the decision and the increment
        // into ONE conditional UPDATE that the database evaluates atomically:
        // the row is incremented if and only if it still has uses left, has
        // not been revoked and has not expired. `use_count < max_uses` compares
        // the columns DB-side (the
        // authoritative source), and the expiry predicate is re-checked in the
        // WHERE so an invite that expires between the SELECT and the UPDATE is
        // not claimed. Exactly one of N concurrent redemptions will see one
        // affected row; the losers see zero. Affected-rows is reported correctly
        // under the connection's emulated + buffered prepares (see B4).
        // workerman's Connection::query() returns the PDOStatement rowCount for
        // UPDATE statements (an int); narrow the mixed return defensively.
        /** @var mixed $updateResult */
        $updateResult = $this->db->query(
            'UPDATE invite_links
                SET use_count = use_count + 1
             WHERE token_hash = :token_hash
               AND revoked_at IS NULL
               AND use_count < max_uses
               AND (expires_at IS NULL OR expires_at > :now)',
            ['token_hash' => $tokenHash, 'now' => time()],
        );
        $affected = is_numeric($updateResult) ? (int) $updateResult : 0;

        if ($affected !== 1) {
            // Zero affected rows: another redemption already consumed the last
            // use, or the invite expired/was revoked in the race window (the
            // revoked_at predicate makes a mid-window revoke decisive). Reject
            // with the same error an exhausted invite has always returned.
            throw new InvalidArgumentException('Invite link has been exhausted', 410);
        }

        try {
            $serverName = $this->getServerName($serverId);
            /** @var string $libraryName */
            $libraryName = $libraryId !== null ? $this->getLibraryName($serverId, $libraryId) : 'All Libraries';

            $redeemerEmail = $this->getUserEmail($redeemerUserId);
            if ($redeemerEmail === null) {
                throw new InvalidArgumentException('User not found', 404);
            }

            // phlix-hub-tunnel-001: the all-libraries '' sentinel occupies its
            // OWN server-scoped tuple under uk_library_share_server_scoped
            // (migration 064) — a server-A all-libraries grant never collides
            // with server B's, and the invite row's server_id flows through
            // unchanged so the grant binds to the server the invite named.
            $share = $this->sharingHandler->shareLibrary(
                ownerId: $ownerId,
                collaboratorEmail: $redeemerEmail,
                serverId: $serverId,
                libraryId: $libraryId ?? '',
                libraryName: $libraryName,
                permission: $permission,
            );
        } catch (Throwable $e) {
            // Minors campaign M-HUB-21: the burn above is the ONLY persisted
            // fact if any grant step fails — a server-row rename, a deleted
            // user, or the share-cap 409 all used to leave the use consumed
            // with nothing granted: the invite died on an error the redeemer
            // could not act on. Refund the increment before rethrowing, so a
            // failed redeem costs nothing and the (still-valid) link may be
            // retried. The refund is a conditional decrement bounded at zero:
            // it can never underflow the counter, and a refund that itself
            // fails is logged loudly — the ORIGINAL error always propagates.
            $this->refundInviteUse($tokenHash, $e);

            throw $e;
        }

        $this->logger->info('Invite link redeemed', [
            'owner_id' => $ownerId,
            'redeemer_id' => $redeemerUserId,
            'server_id' => $serverId,
            'library_id' => $libraryId,
            'permission' => $permission,
        ]);

        return $share;
    }

    /**
     * Give a use back to an invite whose redemption failed after the atomic
     * burn (minors campaign M-HUB-21).
     *
     * Best-effort by law: any failure here is logged and swallowed so the
     * caller's original exception — the actual user-facing problem — is what
     * propagates. The `use_count > 0` guard makes the decrement un-underflow-
     * able even against a concurrent refund of the same row, and the
     * `revoked_at IS NULL` guard (tunnel-018) makes the refund incapable of
     * resurrecting a link the owner revoked while this redemption was in
     * flight: the old counter-trick revoke (`max_uses = use_count`) was
     * precisely undone by this decrement landing after the revoke.
     *
     * @param string   $tokenHash sha256 of the invite token (the row key).
     * @param Throwable $failure   The original error, for the log context.
     *
     * @return void
     */
    private function refundInviteUse(string $tokenHash, Throwable $failure): void
    {
        try {
            /** @var mixed $refundResult */
            $refundResult = $this->db->query(
                'UPDATE invite_links
                    SET use_count = use_count - 1
                 WHERE token_hash = :token_hash
                   AND revoked_at IS NULL
                   AND use_count > 0',
                ['token_hash' => $tokenHash],
            );
            $refunded = is_numeric($refundResult) ? (int) $refundResult : 0;

            $this->logger->warning('Invite redemption failed after burn — use refunded', [
                'error' => $failure->getMessage(),
                'refunded' => $refunded === 1,
            ]);
        } catch (Throwable $refundFailure) {
            $this->logger->error('Invite use refund FAILED — invite may be one use short', [
                'error' => $refundFailure->getMessage(),
                'original_error' => $failure->getMessage(),
            ]);
        }
    }

    /**
     * List all invite links for an owner.
     *
     * Listed links carry NO shareable URL: the plaintext token is shown once at
     * creation and only its sha256 is stored, so a usable URL cannot (and by
     * design never again will) be rebuilt from the row.
     *
     * @param string $ownerId User UUID.
     *
     * @return array<int, InviteLink>
     */
    public function listForOwner(string $ownerId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, owner_user_id, server_id, library_id, permission, token_hash, max_uses, '
            . 'use_count, expires_at, created_at, revoked_at FROM invite_links WHERE owner_user_id = :owner_id '
            . 'ORDER BY created_at DESC',
            ['owner_id' => $ownerId],
        );

        $links = [];
        foreach ($rows as $row) {
            $links[] = InviteLink::fromRow($row, null);
        }
        return $links;
    }

    /**
     * Revoke an invite link — durably.
     *
     * tunnel-018: the revoke used to be a counter rewrite (`max_uses =
     * use_count`), which an in-flight redemption's refund silently undid by
     * decrementing use_count back below the revoked-max. The revoke now
     * stamps the durable revoked_at fact; COALESCE keeps the FIRST revoke
     * time across re-revokes, and the burn/refund `revoked_at IS NULL`
     * predicates make the revocation binding against every interleaving.
     *
     * @param string $ownerId Owner of the invite link.
     * @param string $linkId Invite link UUID to revoke.
     *
     * @throws InvalidArgumentException When link not found (404) or not owned by caller (403).
     */
    public function revokeInviteLink(string $ownerId, string $linkId): void
    {
        $link = $this->findLinkById($linkId);
        if ($link === null) {
            throw new InvalidArgumentException('Invite link not found', 404);
        }

        if (($link['owner_user_id'] ?? '') !== $ownerId) {
            throw new InvalidArgumentException('You do not own this invite link', 403);
        }

        $this->db->query(
            'UPDATE invite_links SET revoked_at = COALESCE(revoked_at, :now) WHERE id = :id',
            ['id' => $linkId, 'now' => time()],
        );

        $this->logger->info('Invite link revoked', [
            'invite_id' => $linkId,
            'owner_id' => $ownerId,
        ]);
    }

    /**
     * Find an invite link by ID (internal helper).
     *
     * @return array<string, mixed>|null
     */
    private function findLinkById(string $linkId): ?array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, owner_user_id, server_id, library_id, permission, token_hash, max_uses, '
            . 'use_count, expires_at, created_at, revoked_at FROM invite_links WHERE id = :id',
            ['id' => $linkId],
        );

        return $rows[0] ?? null;
    }

    /**
     * Get server name by ID.
     */
    private function getServerName(string $serverId): string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT server_name FROM servers WHERE id = :id LIMIT 1',
            ['id' => $serverId],
        );

        /** @var string $serverName */
        $serverName = $rows[0]['server_name'] ?? 'Unknown Server';
        return $serverName;
    }

    /**
     * Get library name by ID.
     *
     * tunnel-030: `server_libraries` is the server's own declared name for
     * the library and exists before anybody holds a share row, so it is
     * consulted first. The old single-source read of `library_shares` fell
     * back to 'Shared Library' on exactly the FIRST-EVER grant for a library
     * — the share row the redemption is about to create is not there to be
     * looked up yet. The share-row read stays as the fallback for rows whose
     * server_libraries entry has since been pruned, and the sentinel last.
     */
    private function getLibraryName(string $serverId, string $libraryId): string
    {
        /** @var list<array<string, mixed>> $serverRows */
        $serverRows = $this->db->query(
            'SELECT library_name FROM server_libraries
             WHERE server_id = :server_id AND library_id = :library_id
             LIMIT 1',
            ['server_id' => $serverId, 'library_id' => $libraryId],
        );

        $declaredName = RowMap::nullableStr($serverRows[0] ?? [], 'library_name');
        if ($declaredName !== null && $declaredName !== '') {
            return $declaredName;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT library_name FROM library_shares
             WHERE server_id = :server_id AND library_id = :library_id
             LIMIT 1',
            ['server_id' => $serverId, 'library_id' => $libraryId],
        );

        /** @var string $libraryName */
        $libraryName = $rows[0]['library_name'] ?? 'Shared Library';
        return $libraryName;
    }

    /**
     * Get user email by user ID.
     */
    private function getUserEmail(string $userId): ?string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT email FROM users WHERE id = :id LIMIT 1',
            ['id' => $userId],
        );

        if (!isset($rows[0])) {
            return null;
        }

        /** @var string $email */
        $email = RowMap::nullableStr($rows[0], 'email');
        return $email;
    }
}
