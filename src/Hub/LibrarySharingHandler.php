<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Shared\Database\MysqlError;
use Phlix\Hub\Common\Support\Ids;
use InvalidArgumentException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\ServerReaper;
use Phlix\Hub\Common\Logger\StructuredLogger;
use PDOException;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;
use Phlix\Shared\Database\RowMap;
use Phlix\Shared\Support\Json;

/**
 * Handles library sharing business logic.
 *
 * Library identity convention (tunnel-033, migration 065): every
 * `library_id` the hub stores is a CHAR(36) column. The all-libraries grant
 * is the empty string `''` on `library_shares` (the column is NOT NULL, so
 * '' — not NULL — is its sentinel; 064 gives it its own server-scoped UNIQUE
 * tuple), while `invite_links.library_id` uses NULL to mean "no library
 * picked" and maps NULL to '' only at redemption. The two sentinel forms are
 * deliberate; consumers of share payloads must treat `''` as the wildcard
 * and never as a library identifier.
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class LibrarySharingHandler
{
    /**
     * Default grace window (days) {@see pruneRetiredShares()} keeps a retired
     * share before the row is hard-deleted (hub-tunnel-046 / S-tunnel-029).
     *
     * Same value and same reasoning as {@see InviteLinkHandler::
     * DEFAULT_RETENTION_GRACE_DAYS}: one retention law for the two sharing
     * tables, so an operator's single dial cannot make invites and grants
     * age out on different clocks. Normalized through the shared
     * ServerReaper::normalizeRetentionDays() belt — a non-positive dial falls
     * back to this default rather than arming the delete-everything sweep.
     */
    public const int DEFAULT_RETENTION_GRACE_DAYS = 30;

    /** Seconds in a day — the grace window is held in days, computed here. */
    private const int DAY_SECONDS = 86400;

    /** Upper bound of rows one {@see pruneRetiredShares()} pass may retire. */
    private const int PRUNE_BATCH_SIZE = 1000;

    /**
     * The `$maxUsersResolver` seam in its stored form (hub-tunnel-065).
     *
     * It used to be a nullable-`mixed` slot that every read re-tested
     * with `is_callable()` — a type the checker could not see, so a wiring bug
     * (a resolver that is not callable at all) was indistinguishable from "no
     * cap configured" and quietly disabled the share cap forever. Callability
     * is now proven ONCE, at the constructor boundary, and normalised into a
     * Closure; the readers below only ever ask whether the seam is wired.
     *
     * @var (\Closure(): int)|null
     */
    private readonly ?\Closure $maxUsersResolver;

    /** Grace window in days, normalized at the boundary (never < 1). */
    private readonly int $retentionGraceDays;

    /**
     * @param Connection        $db         MySQL connection.
     * @param UserRepository    $users      User repository for email lookups.
     * @param StructuredLogger  $logger     Application logger.
     * @param (callable(): int)|null $maxUsersResolver LIVE reader of
     *        `server.max_users_per_server` (0 = unlimited;
     *        HubSettingsResolvers::int, clamped 0..10000, fail-safe to boot
     *        default). Null (tests, unbooted pool wiring) disables the cap —
     *        the pre-setting behavior. Typed `?callable` rather than `mixed`:
     *        the engine validates callability once here and the seam is stored
     *        as a `?\Closure` (hub-tunnel-065).
     * @param AuditLogger|null  $audit      Durable audit trail for the
     *        grant/revoke mutations (hub-tunnel-069, S-tunnel-049) AND for the
     *        nightly retention prune (hub-tunnel-046, S-tunnel-029). Null is
     *        the test/unwired posture — file-log only, no `audit_logs` rows;
     *        the container always passes the bound instance (see
     *        HubServicesProvider).
     * @param int              $retentionGraceDays Days past revoke/expiry
     *        before {@see self::pruneRetiredShares()} may hard-delete the row
     *        (S-tunnel-029). Raw operator dial, normalized HERE through the
     *        shared ServerReaper::normalizeRetentionDays() belt — the estate
     *        mass-delete law: a 0/negative window is not "keep nothing", it is
     *        "wipe the table", so it falls back to the default loudly.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly StructuredLogger $logger,
        ?callable $maxUsersResolver = null,
        private readonly ?AuditLogger $audit = null,
        int $retentionGraceDays = self::DEFAULT_RETENTION_GRACE_DAYS,
    ) {
        $this->maxUsersResolver = $maxUsersResolver === null
            ? null
            : \Closure::fromCallable($maxUsersResolver);
        $this->retentionGraceDays = ServerReaper::normalizeRetentionDays(
            $retentionGraceDays,
            self::DEFAULT_RETENTION_GRACE_DAYS,
        );
    }

    /**
     * Share a library with another user.
     *
     * @param string      $ownerId          Owner's user UUID.
     * @param string      $collaboratorEmail Email of the user to share with.
     * @param string      $serverId         Server UUID.
     * @param string      $libraryId        Library UUID on the server, or the
     *                                      '' all-libraries sentinel (never
     *                                      null — CHAR(36) NOT NULL storage
     *                                      per migration 065).
     * @param string      $libraryName      Human-readable library name.
     * @param string      $permission       Permission level (read or readwrite).
     * @param int|null     $expiresAt        Optional Unix timestamp expiry.
     *
     * @return LibraryShare The created share record.
     *
     * @throws InvalidArgumentException When collaborator email not found OR the
     *                                   grant targets the owner themselves —
     *                                   both answer the SAME 404 refusal
     *                                   (hub-tunnel-040) — when owner doesn't
     *                                   own the server (403), or when share
     *                                   already exists (409).
     */
    public function shareLibrary(
        string $ownerId,
        string $collaboratorEmail,
        string $serverId,
        string $libraryId,
        string $libraryName,
        string $permission = LibraryShare::PERMISSION_READ,
        ?int $expiresAt = null,
    ): LibraryShare {
        $collaborator = $this->users->findByEmail($collaboratorEmail);
        if ($collaborator === null) {
            throw new InvalidArgumentException('User not found', 404);
        }

        /** @var string $collaboratorId */
        $collaboratorId = $collaborator['id'];

        if ($collaboratorId === $ownerId) {
            // hub-tunnel-040 (S-tunnel-024): a present-but-unshareable
            // collaborator — the grant targets the owner themselves — answers
            // with the ABSENT-user refusal, byte-identical: same message,
            // same code. The old distinct 400 made the grant API an email
            // existence oracle (`User not found` proved the account missing,
            // any other answer proved it registered). The controller maps
            // this code (404) to its ONE constant share-create refusal frame
            // (S-edge-010, finding phlix-hub-edge-010): the absent-user,
            // not-server-owner (403) and invalid-permission (400) arms all
            // fold to the same 400 `invalid_request` bytes, so the wire
            // cannot tell any of these states apart — nor whether the
            // submitted email is registered at all. The probe is additionally
            // bounded by the DB-backed `client_share_create` budget
            // (RateLimitProfiles::CLIENT_SHARE_CREATE) hit in
            // LibraryShareController::assertCreateBudget() before this method
            // runs; the fold alone would leave enumeration free, which is
            // exactly what the pre-cure comment here claimed otherwise.
            throw new InvalidArgumentException('User not found', 404);
        }

        if (!$this->isServerOwnedByUser($serverId, $ownerId)) {
            throw new InvalidArgumentException('You do not own this server', 403);
        }

        if (!in_array($permission, [LibraryShare::PERMISSION_READ, LibraryShare::PERMISSION_READWRITE], true)) {
            throw new InvalidArgumentException('Invalid permission value', 400);
        }

        // SH-052 (review hub__dba-code): the check-then-write window — tuple
        // occupancy read, collaborator cap count, and the write that acts on
        // both — now runs in ONE transaction behind the server row's PK
        // anchor. Before this each statement autocommitted separately, so two
        // concurrent grants of the same tuple could BOTH read it free and one
        // INSERT died as a raw 1062→500, and two concurrent first-shares to
        // different collaborators could both count the same stale set and
        // land an overshoot past server.max_users_per_server. The anchor
        // serialises every grant for one server in the same order
        // (servers anchor → tuple read → count → write), so the loser of a
        // race waits for the winner's COMMIT and re-reads honestly — the
        // ClaimRequestHandler::assertWithinServerCap idiom, applied to the
        // surface whose docblock only had the caveat.
        $this->db->beginTrans();
        try {
            // Lock the server row BEFORE anything the grant decision depends
            // on. Ownership was proven above, before any lock — so a
            // stranger cannot park on server rows. If a raw-SQL operator
            // deletes the row between that check and this lock, the FOR
            // UPDATE still gap-locks the same key rival grants target.
            $this->db->query(
                'SELECT id FROM servers WHERE id = :sid FOR UPDATE',
                ['sid' => $serverId],
            );

            // uk_library_share_server_scoped (migration 064) is a PERMANENT
            // UNIQUE on (owner_user_id, collaborator_user_id, server_id,
            // library_id), and revoke is a soft-delete. So a revoked row still
            // occupies its server-scoped tuple: re-sharing the SAME tuple on
            // the SAME server after revoke must UPDATE-reactivate it, never
            // INSERT (which would hit a duplicate-key 500 forever). A grant
            // aimed at a different server is a different tuple and INSERTs
            // fresh — it must never re-home another server's audit row. Look
            // the tuple up across ALL states, then branch on the row's
            // revocation.
            $existingShare = $this->findAnyShareByTuple($ownerId, $collaboratorId, $serverId, $libraryId);
            if ($existingShare !== null && !$existingShare->isRevoked()) {
                throw new InvalidArgumentException('Share already exists', 409);
            }

            $now = time();

            if ($existingShare !== null) {
                // Minors campaign M-HUB-25: the quota is enforced on EVERY grant
                // path, reactivation included. The revoked collaborator is absent
                // from the distinct ACTIVE count, so the cap check projects them
                // as +1 — the old exemption let revoke-then-add-others-then-
                // reactivate overshoot server.max_users_per_server without bound.
                $this->assertWithinShareCap($serverId, $existingShare->collaboratorUserId, $now);

                $granted = $this->reactivateShare(
                    $existingShare,
                    $serverId,
                    $libraryName,
                    $permission,
                    $expiresAt,
                    $ownerId,
                    $now,
                );
            } else {
                // Per-server collaborator quota (server.max_users_per_server, W5).
                // A user already active on another library of this same server is
                // already inside the distinct count, so extending them a new
                // library is free (see assertWithinShareCap). 0 (default) =
                // unlimited, preserving the pre-setting behavior byte-for-byte.
                $this->assertWithinShareCap($serverId, $collaboratorId, $now);

                /** @var string $shareId */
                $shareId = Ids::uuidV4();

                try {
                    $this->db->query(
                        'INSERT INTO library_shares
                            (id, owner_user_id, collaborator_user_id, server_id, library_id, library_name,
                             permission_level, granted_by, created_at, expires_at)
                         VALUES
                            (:id, :owner_user_id, :collaborator_user_id, :server_id, :library_id, :library_name,
                             :permission_level, :granted_by, :created_at, :expires_at)',
                        [
                            'id' => $shareId,
                            'owner_user_id' => $ownerId,
                            'collaborator_user_id' => $collaboratorId,
                            'server_id' => $serverId,
                            'library_id' => $libraryId,
                            'library_name' => $libraryName,
                            'permission_level' => $permission,
                            'granted_by' => $ownerId,
                            'created_at' => $now,
                            'expires_at' => $expiresAt,
                        ],
                    );
                } catch (PDOException $duplicate) {
                    // Belt for the window the anchor cannot span on its own:
                    // since migration 064 the enforced UNIQUE is the
                    // server-scoped (owner, collaborator, server, library)
                    // tuple, so the cross-server collision this once mapped
                    // (a sibling server's row occupying the bare triple) is
                    // closed at the schema layer. What remains genuinely
                    // unreachable by the FOR UPDATE anchor is an out-of-band
                    // writer — a raw-SQL or restore INSERT racing our
                    // check-then-write window on the SAME server's tuple.
                    // Answer that 1062 as the conflict it is — byte-identical
                    // to the live-tuple 409 — instead of letting it surface
                    // as a 500. Every other SQL error rethrows untouched.
                    //
                    // D-16 (refactor): wire identity first. The old belt
                    // OR-accepted ANY message containing '1062' or 'Duplicate
                    // entry' — an unrelated failure whose echoed SQL template
                    // carried those digits was friendlied into a 409. When the
                    // wire renders a driver code, only 1062 maps to the
                    // conflict answer; the phrase belt survives solely for
                    // code-less renderings, exactly as before.
                    $code = MysqlError::driverCode($duplicate->errorInfo)
                        ?? MysqlError::driverCode($duplicate->getMessage());
                    if ($code !== null) {
                        if (!MysqlError::isDuplicateKey($code)) {
                            throw $duplicate;
                        }
                    } elseif (
                        !str_contains($duplicate->getMessage(), MysqlError::DUPLICATE_ENTRY_PHRASE)
                        && !str_contains($duplicate->getMessage(), (string) MysqlError::ER_DUP_ENTRY)
                    ) {
                        throw $duplicate;
                    }
                    throw new InvalidArgumentException('Share already exists', 409);
                }

                $this->logger->info('Library shared', [
                    'share_id' => $shareId,
                    'owner_id' => $ownerId,
                    'collaborator_id' => $collaboratorId,
                    'library_id' => $libraryId,
                    'permission' => $permission,
                ]);

                $granted = new LibraryShare(
                    id: $shareId,
                    ownerUserId: $ownerId,
                    collaboratorUserId: $collaboratorId,
                    serverId: $serverId,
                    libraryId: $libraryId,
                    libraryName: $libraryName,
                    permissionLevel: $permission,
                    createdAt: $now,
                    expiresAt: $expiresAt,
                );
            }

            $this->db->commitTrans();
        } catch (Throwable $e) {
            // hub-tunnel-006: when the pooled connection died first (MySQL
            // 2006/2013) rollBackTrans() itself throws — that secondary
            // failure must not mask the original, diagnosable error. Roll
            // back best-effort, announce the rollback failure, and rethrow
            // $e (mirrors AuthManager::register()'s rollback shape).
            try {
                $this->db->rollBackTrans();
            } catch (Throwable $rollbackError) {
                $this->logger->error('Failed to roll back failed library share grant', [
                    'owner_id'       => $ownerId,
                    'server_id'      => $serverId,
                    'rollback_error' => $rollbackError->getMessage(),
                ]);
            }

            throw $e;
        }

        // hub-tunnel-069 (S-tunnel-049): the durable grant row rides AFTER the
        // commit, never inside the transaction — the audit_logs INSERT runs on
        // the repository's own pooled connection, so a row written mid-window
        // would survive a rollback of the grant it certifies. One row covers
        // both grant shapes (fresh INSERT and reactivate); every refusal arm
        // threw above, so refusals leave no row (events, not attempts — the
        // logServerClaim law).
        $this->audit?->logLibraryShareGrant(
            ownerId: $granted->ownerUserId,
            shareId: $granted->id,
            collaboratorId: $granted->collaboratorUserId,
            serverId: $granted->serverId,
            libraryId: $granted->libraryId,
            permission: $granted->permissionLevel,
        );

        // No belt null-check here: the branch above is EXHAUSTIVE by
        // construction — every path that reaches commit assigns $granted
        // (reactivate or fresh), every failure throws before it, and phpstan
        // proves the type. A guard that cannot fire only launders a lie about
        // the states this method can produce.
        return $granted;
    }

    /**
     * Enforce `server.max_users_per_server` before a share admits a
     * collaborator — either as a first-ever INSERT or by reactivating a
     * revoked row (M-HUB-25).
     *
     * Counts DISTINCT active collaborator users on the server (unrevoked,
     * unexpired) — the same denominator the quota names. If the new
     * collaborator already appears in the count (active on another library of
     * this server) the add doesn't grow it, so it passes. A revoked share is
     * NOT in that count, which is why the reactivate path calls this too:
     * revoke-alice, admit others, reactivate-alice used to land her back
     * outside the quota.
     *
     * No resolver wired, or an effective cap of 0 → unlimited (historical
     * behavior).
     *
     * Expiry uses PHP's clock bound as a parameter — MySQL NOW() would mix
     * server timezones into the predicate (estate TZ-skew lesson).
     *
     * Locking: since SH-052 this count is NOT free-floating any more —
     * shareLibrary calls it strictly behind the `servers` PK-row
     * `FOR UPDATE` anchor inside one explicit transaction, so concurrent
     * grants of the same server serialise anchor → read → count → write and
     * the loser's count includes the winner's just-committed collaborator.
     * The claim path anchors on the `users` PK row
     * (ClaimRequestHandler::assertWithinServerCap); this one keys on the
     * dimension its invariant counts by — the server. Disjoint anchors cannot
     * cycle: every grant takes the servers row first and share/library rows
     * only afterwards, in this fixed order.
     *
     * @throws InvalidArgumentException ('SERVER_SHARE_CAP_REACHED', 409) when
     *         admitting this collaborator would exceed the cap.
     */
    private function assertWithinShareCap(string $serverId, string $collaboratorId, int $now): void
    {
        $resolver = $this->maxUsersResolver;
        if ($resolver === null) {
            return;
        }

        $cap = $resolver();
        if ($cap <= 0) {
            return;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT COUNT(DISTINCT collaborator_user_id) AS total,
                    MAX(collaborator_user_id = :cid) AS present
             FROM library_shares
             WHERE server_id = :sid
               AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > :now)',
            [
                'cid' => $collaboratorId,
                'sid' => $serverId,
                'now' => $now,
            ],
        );

        /** @var mixed $totalRaw */
        $totalRaw = $rows[0]['total'] ?? null;
        /** @var mixed $presentRaw */
        $presentRaw  = $rows[0]['present'] ?? null;
        $total       = is_numeric($totalRaw) ? (int) $totalRaw : 0;
        $present     = is_numeric($presentRaw) ? (int) $presentRaw : 0;
        $projected   = $present === 1 ? $total : $total + 1;

        if ($projected > $cap) {
            $this->logger->warning('Library share refused: per-server collaborator quota reached', [
                'server_id'        => $serverId,
                'collaborator_id'  => $collaboratorId,
                'projected_total'  => $projected,
                'cap'              => $cap,
            ]);
            throw new InvalidArgumentException('SERVER_SHARE_CAP_REACHED', 409);
        }
    }

    /**
     * Revoke a share.
     *
     * Authorisation is two-part (phlix-hub-tunnel-048): the caller must own
     * the grant row AND still own its SERVER. Server ownership is
     * schema-mutable (admin transfer path), so the grant-snapshot owner check
     * alone would leave an ex-owner a live write path over grants created
     * before a move. Post-transfer policy, stated here because the servers
     * JOIN below is where it bites: transferred servers leave their existing
     * share rows as audit facts of the transfer — the incoming owner acts on
     * the server through their own grants, and the outgoing owner is locked
     * out of every share write (revoke and permission alike) the instant
     * `servers.user_id` moves. Cleaning up the ex-owner's now-unmanageable
     * rows is a transfer-hook follow-up, not this write path's job.
     *
     * @param string $ownerId Owner of the share (must match the share owner
     *                        AND the server's current owner).
     * @param string $shareId Share UUID to revoke.
     *
     * @throws InvalidArgumentException When share not found (404), not owned
     *         by caller (403), caller no longer owns the server (403), or the
     *         row changed concurrently under the write (409).
     */
    public function revokeShare(string $ownerId, string $shareId): void
    {
        $share = $this->findShareById($shareId);
        if ($share === null) {
            throw new InvalidArgumentException('Share not found', 404);
        }

        if ($share->ownerUserId !== $ownerId) {
            throw new InvalidArgumentException('You do not own this share', 403);
        }

        if ($share->isRevoked()) {
            return;
        }

        // tunnel-048: fast-path refusal on CURRENT server ownership, before
        // any write is attempted. The UPDATE re-binds the same fact through
        // its servers JOIN, so a transfer racing this window still lands as a
        // refused no-op — this read only keeps the common case out of the
        // 409-retry envelope.
        if (!$this->isServerOwnedByUser($share->serverId, $ownerId)) {
            throw new InvalidArgumentException('You do not own this server', 403);
        }

        $now = time();
        /** @var mixed $affected */
        $affected = $this->db->query(
            'UPDATE library_shares ls
                JOIN servers s ON s.id = ls.server_id AND s.user_id = :current_owner
                SET ls.revoked_at = :revoked_at
              WHERE ls.id = :id
                AND ls.owner_user_id = :owner_id
                AND ls.revoked_at IS NULL',
            [
                'current_owner' => $ownerId,
                'revoked_at' => $now,
                'id' => $shareId,
                'owner_id' => $ownerId,
            ],
        );

        // tunnel-017 discipline, applied to revoke: the snapshot checks above
        // are advisory; this write is the authority. 0 affected rows means the
        // row vanished, a concurrent revoke won, or the server moved owners
        // inside the window — refuse loudly instead of logging a revocation
        // that never landed. The sequential double-revoke stays idempotent at
        // the read guard; only a true concurrent race takes this arm.
        if ((is_numeric($affected) ? (int) $affected : 0) !== 1) {
            throw new InvalidArgumentException('Share changed concurrently — retry', 409);
        }

        $this->logger->info('Library share revoked', [
            'share_id' => $shareId,
            'owner_id' => $ownerId,
        ]);

        // hub-tunnel-069 (S-tunnel-049): durable counterpart of the file line
        // above, written only after the UPDATE's affected-row verdict proved
        // the revocation landed — the idempotent already-revoked return and
        // the 404/403/409 arms above all skip this line.
        $this->audit?->logLibraryShareRevoke($ownerId, $shareId);
    }

    /**
     * Update the permission level of a share.
     *
     * Authorisation mirrors {@see revokeShare()} (phlix-hub-tunnel-048): the
     * caller must own the grant row AND still own its server; a transferred
     * server locks its ex-owner out of permission writes on the same law.
     *
     * @param string $ownerId    Owner of the share (must match the share owner
     *                           AND the server's current owner).
     * @param string $shareId    Share UUID to update.
     * @param string $permission New permission level (read or readwrite).
     *
     * @throws InvalidArgumentException When share not found (404), not owned
     *         (403), invalid permission (400), or the row changed concurrently
     *         under the write (409 — revoked, deleted, or its server moved).
     *         A same-value write against a live, fully-authorized row is an
     *         idempotent no-op and returns silently (see the zero-branch
     *         liveness re-read below).
     */
    public function updateSharePermission(string $ownerId, string $shareId, string $permission): void
    {
        if (!in_array($permission, [LibraryShare::PERMISSION_READ, LibraryShare::PERMISSION_READWRITE], true)) {
            throw new InvalidArgumentException('Invalid permission value', 400);
        }

        $share = $this->findShareById($shareId);
        if ($share === null) {
            throw new InvalidArgumentException('Share not found', 404);
        }

        if ($share->ownerUserId !== $ownerId) {
            throw new InvalidArgumentException('You do not own this share', 403);
        }

        // phlix-hub-tunnel-017 + -048: the UPDATE IS the authorisation, not
        // the snapshot read above. It binds the grant owner, the CURRENT
        // server owner through the servers JOIN (an ownership transfer
        // racing this window cannot leave the ex-owner a write path), and
        // revoked_at IS NULL (a concurrent revoke wins alone). The affected-
        // row count is the verdict: this method used to discard it, so a
        // share revoked between read and write answered with a success
        // response plus an audit line for a write that never landed. Refuse
        // exactly like reactivateShare — same law, same envelope.
        /** @var mixed $affected */
        $affected = $this->db->query(
            'UPDATE library_shares ls
                JOIN servers s ON s.id = ls.server_id AND s.user_id = :current_owner
                SET ls.permission_level = :permission
              WHERE ls.id = :id
                AND ls.owner_user_id = :owner_id
                AND ls.revoked_at IS NULL',
            [
                'current_owner' => $ownerId,
                'permission' => $permission,
                'id' => $shareId,
                'owner_id' => $ownerId,
            ],
        );

        if ((is_numeric($affected) ? (int) $affected : 0) !== 1) {
            // MySQL counts CHANGED rows, not matched rows, so a zero here is
            // ambiguous: no live authorized row matched (the race this guard
            // refuses) OR the live row already carried the requested value
            // (an idempotent client retry, which must converge). reactivateShare
            // never faces the second reading — its SET flips
            // revoked_at between NULL and NOT NULL, so a match always
            // mutates. Resolve the ambiguity with a liveness re-read under
            // the SAME authorization arms plus value equality: present means
            // the state is already exactly what was asked for, so return
            // silently — and no audit line, because no write landed (the
            // tunnel-017 log law cuts both ways). Absent means the row moved
            // out from under the write: keep the 409.
            /** @var mixed $live */
            $live = $this->db->query(
                'SELECT ls.id FROM library_shares ls
                    JOIN servers s ON s.id = ls.server_id AND s.user_id = :current_owner
                  WHERE ls.id = :id
                    AND ls.owner_user_id = :owner_id
                    AND ls.revoked_at IS NULL
                    AND ls.permission_level = :permission',
                [
                    'current_owner' => $ownerId,
                    'id' => $shareId,
                    'owner_id' => $ownerId,
                    'permission' => $permission,
                ],
            );
            if (is_array($live) && $live !== []) {
                return;
            }

            throw new InvalidArgumentException('Share changed concurrently — retry', 409);
        }

        // Logged only after a write that actually landed — the audit line is
        // evidence of the UPDATE, not of the intent (tunnel-017).
        $this->logger->info('Library share permission updated', [
            'share_id' => $shareId,
            'owner_id' => $ownerId,
            'new_permission' => $permission,
        ]);
    }

    /**
     * Get all outgoing shares (libraries I've shared with others).
     *
     * @param string $ownerId User UUID.
     *
     * @return array<int, LibraryShare>
     */
    public function getSharesForOwner(string $ownerId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT ls.*, u.display_name AS collaborator_name, u.username AS collaborator_username
             FROM library_shares ls
             LEFT JOIN users u ON u.id = ls.collaborator_user_id
             WHERE ls.owner_user_id = :owner_id AND ls.revoked_at IS NULL
             ORDER BY ls.created_at DESC',
            ['owner_id' => $ownerId],
        );

        $shares = [];
        foreach ($rows as $row) {
            $share = LibraryShare::fromRow($row);
            if ($share->isActive()) {
                $shares[] = $share;
            }
        }
        return $shares;
    }

    /**
     * Get all incoming shares (libraries shared with me).
     *
     * @param string $userId User UUID.
     *
     * @return array<int, SharedLibraryDto>
     */
    public function getSharedWithMe(string $userId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT
                ls.id,
                ls.owner_user_id,
                ls.collaborator_user_id,
                ls.server_id,
                ls.library_id,
                ls.library_name,
                ls.permission_level,
                ls.created_at,
                ls.expires_at,
                u.display_name AS owner_name,
                s.server_name,
                s.hostname_candidates_json,
                s.status AS server_status,
                UNIX_TIMESTAMP(s.last_seen_at) AS server_last_seen_at,
                EXISTS(
                    SELECT 1 FROM relay_sessions r
                    WHERE r.server_id = s.id AND r.closed_at IS NULL
                ) AS server_relay_active
             FROM library_shares ls
             JOIN users u ON u.id = ls.owner_user_id
             JOIN servers s ON s.id = ls.server_id
             WHERE ls.collaborator_user_id = :user_id
               AND ls.revoked_at IS NULL
             ORDER BY ls.created_at DESC',
            ['user_id' => $userId],
        );

        $shares = [];
        foreach ($rows as $row) {
            $share = LibraryShare::fromRow($row);
            if (!$share->isActive()) {
                continue;
            }

            /** @var array<int, string> $hostnames */
            $hostnames = [];
            /** @var mixed $hostnameJson */
            $hostnameJson = $row['hostname_candidates_json'] ?? null;
            if (is_string($hostnameJson) && $hostnameJson !== '') {
                // S-tunnel-53 (hub-tunnel-059): the stored candidates column is
                // a FLAT list of strings — one bracket level, which the seam
                // counts with its root at a depth argument of 2. Malformed
                // bytes take the seam's null arm and yield no access URLs,
                // exactly as the bare decode's false did; an over-deep document
                // is the seam's structural class and this display path answers
                // it the same way (the JwtHeader adoption precedent) — zero
                // hostnames, never a 500 on the shares listing.
                try {
                    /** @var mixed $decoded */
                    $decoded = Json::decodeInbound($hostnameJson, 2);
                } catch (\JsonException) {
                    $decoded = null;
                }
                if (is_array($decoded)) {
                    /** @var mixed $h */
                    foreach ($decoded as $h) {
                        if (is_string($h)) {
                            $hostnames[] = $h;
                        }
                    }
                }
            }

            /** @var mixed $rawPermission */
            $rawPermission = $row['permission_level'] ?? null;
            $permissionLevel = is_string($rawPermission) ? $rawPermission : 'read';
            $expiresAt = RowMap::nullableIntFromNumeric($row, 'expires_at');
            // `ls.created_at` is selected above and stored as UNIX seconds, same as
            // `expires_at`; null when the column is absent/non-numeric so the UI
            // renders a placeholder rather than a 1970 date.
            $createdAt = RowMap::nullableIntFromNumeric($row, 'created_at');

            /** @var mixed $rawOwnerName */
            $rawOwnerName = $row['owner_name'] ?? null;
            /** @var mixed $rawServerId */
            $rawServerId = $row['server_id'] ?? null;
            /** @var mixed $rawServerName */
            $rawServerName = $row['server_name'] ?? null;

            // Hub-vantage liveness of the hosting server [review hub__casualgamer M3].
            // All three signals come from rows the hub already maintains — the
            // heartbeat (HeartbeatHandler) and the reaper-visible relay tunnels
            // (ServerInfoHandler::getOwnerAndStatus idiom, verbatim) — and the
            // freshness law is the reaper's own constant (ShareServerLiveness).
            // A missing column degrades to UNKNOWN, never to false-live.
            /** @var mixed $rawServerStatus */
            $rawServerStatus = $row['server_status'] ?? null;
            /** @var mixed $rawLastSeen */
            $rawLastSeen = $row['server_last_seen_at'] ?? null;
            /** @var mixed $rawRelayActive */
            $rawRelayActive = $row['server_relay_active'] ?? false;
            $serverRelayActive = is_numeric($rawRelayActive)
                ? (int) $rawRelayActive === 1
                : (bool) $rawRelayActive;
            $serverLiveness = ShareServerLiveness::derive(
                status: is_string($rawServerStatus) ? $rawServerStatus : '',
                lastSeenAt: is_numeric($rawLastSeen) ? (int) $rawLastSeen : null,
                relayActive: $serverRelayActive,
                now: time(),
            );

            $shares[] = new SharedLibraryDto(
                shareId: $share->id,
                ownerUserId: $share->ownerUserId,
                ownerName: is_string($rawOwnerName) ? $rawOwnerName : '',
                serverId: is_string($rawServerId) ? $rawServerId : '',
                serverName: is_string($rawServerName) ? $rawServerName : '',
                libraryId: $share->libraryId,
                libraryName: $share->libraryName,
                libraryItemCount: 0,
                permissionLevel: $permissionLevel,
                accessUrls: $hostnames,
                expiresAt: $expiresAt,
                createdAt: $createdAt,
                serverLiveness: $serverLiveness,
                serverLastSeenAt: is_numeric($rawLastSeen) ? (int) $rawLastSeen : null,
                serverRelayActive: $serverRelayActive,
            );
        }
        return $shares;
    }

    /**
     * Get a single share by ID.
     */
    public function getShareById(string $shareId): ?LibraryShare
    {
        return $this->findShareById($shareId);
    }

    /**
     * Get distinct library_id/library_name pairs visible to a user on a server.
     *
     * Dual-vantage read (phlix-hub-tunnel-025 made the second arm honest —
     * it used to filter by `owner_user_id`, which can only ever answer for
     * the grant's owner, i.e. exactly the caller the first arm already
     * served, while its docblock promised the incoming direction):
     *
     *  - The server's CURRENT owner (`servers.user_id`, read live — after an
     *    admin transfer the incoming user takes this arm and the outgoing
     *    user drops to the other): every cached library of the server from
     *    the `server_libraries` report.
     *  - Anyone else, collaborator vantage: only libraries explicitly shared
     *    TO them on that server — `library_shares` rows bound by
     *    `collaborator_user_id`, unrevoked and unexpired, the same liveness
     *    law every other share read applies.
     *
     * The '' all-libraries sentinel never surfaces as a pair on either arm:
     * it is a wildcard grant, not a library identifier (class convention).
     *
     * @param string $userId    The requesting user (authenticated caller —
     *                          server owner or collaborator; the arms decide).
     * @param string $serverId  The server UUID.
     *
     * @return list<array{library_id: string, library_name: string}>
     */
    public function getDistinctLibrariesForServer(string $userId, string $serverId): array
    {
        // First check if user owns the server
        $isOwner = $this->isServerOwnedByUser($serverId, $userId);

        if ($isOwner) {
            // Owner gets all libraries from server_libraries cache
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->db->query(
                'SELECT library_id, library_name
                 FROM server_libraries
                 WHERE server_id = :server_id
                 ORDER BY library_name ASC',
                ['server_id' => $serverId],
            );

            $result = [];
            foreach ($rows as $row) {
                $libId = RowMap::str($row, 'library_id', '');
                $libName = RowMap::str($row, 'library_name', '');
                if ($libId !== '') {
                    $result[] = [
                        'library_id' => $libId,
                        'library_name' => $libName,
                    ];
                }
            }
            return $result;
        }

        // Non-owner: libraries shared WITH this user on this server. The
        // expiry predicate binds the PHP clock as a parameter (estate TZ
        // law, assertWithinShareCap precedent) — MySQL NOW() would mix
        // server timezones into the visibility decision. The revoked/expired
        // arms mirror isActive(): a share that can no longer authorize reads
        // must not advertise itself in a picker either.
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT DISTINCT library_id, library_name
             FROM library_shares
             WHERE collaborator_user_id = :user_id
               AND server_id = :server_id
               AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > :now)
             ORDER BY library_name ASC',
            [
                'user_id' => $userId,
                'server_id' => $serverId,
                'now' => time(),
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $libId = RowMap::str($row, 'library_id', '');
            $libName = RowMap::str($row, 'library_name', '');
            if ($libId !== '') {
                $result[] = [
                    'library_id' => $libId,
                    'library_name' => $libName,
                ];
            }
        }
        return $result;
    }

    /**
     * Check if a server is owned by a specific user.
     */
    public function isServerOwnedByUser(string $serverId, string $userId): bool
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM servers WHERE id = :id AND user_id = :user_id LIMIT 1',
            ['id' => $serverId, 'user_id' => $userId],
        );
        return !empty($rows);
    }

    /**
     * Find a share by ID (internal helper).
     */
    private function findShareById(string $shareId): ?LibraryShare
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, owner_user_id, collaborator_user_id, server_id, library_id, library_name, '
             . 'permission_level, granted_by, created_at, expires_at, revoked_at FROM library_shares WHERE id = :id',
            ['id' => $shareId],
        );

        if (!isset($rows[0])) {
            return null;
        }

        return LibraryShare::fromRow($rows[0]);
    }

    /**
     * Find the row occupying the server-scoped (owner, collaborator, server,
     * library) tuple, whichever state (active or revoked) it is in.
     */
    private function findAnyShareByTuple(
        string $ownerId,
        string $collaboratorId,
        string $serverId,
        string $libraryId,
    ): ?LibraryShare {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, owner_user_id, collaborator_user_id, server_id, library_id, library_name, '
             . 'permission_level, granted_by, created_at, expires_at, revoked_at FROM library_shares'
             . "\n             WHERE owner_user_id = :owner_id"
             . "\n               AND collaborator_user_id = :collaborator_id"
             . "\n               AND server_id = :server_id"
             . "\n               AND library_id = :library_id"
             . "\n             LIMIT 1",
            [
                'owner_id' => $ownerId,
                'collaborator_id' => $collaboratorId,
                'server_id' => $serverId,
                'library_id' => $libraryId,
            ],
        );

        if (!isset($rows[0])) {
            return null;
        }

        return LibraryShare::fromRow($rows[0]);
    }

    /**
     * Re-activate a revoked share row in place (the server-scoped unique
     * tuple is already taken; a fresh INSERT would duplicate-key). Only the
     * row's own server may reactivate it — the UPDATE below deliberately has
     * no server_id arm, so a re-grant never re-homes another server's audit
     * row (phlix-hub-tunnel-001).
     *
     * @param LibraryShare $revoked      The revoked row occupying the tuple.
     * @param string       $serverId     Server UUID (re-granted target); must
     *                                   equal the revoked row's server.
     * @param string       $libraryName  Human-readable library name.
     * @param string       $permission   Permission level for the new grant.
     * @param int|null     $expiresAt    Optional expiry UNIX timestamp.
     * @param string       $grantedBy    Granting owner UUID.
     * @param int          $now          Grant timestamp.
     */
    private function reactivateShare(
        LibraryShare $revoked,
        string $serverId,
        string $libraryName,
        string $permission,
        ?int $expiresAt,
        string $grantedBy,
        int $now,
    ): LibraryShare {
        if ($revoked->serverId !== $serverId) {
            // phlix-hub-tunnel-001: a revoked row is an audit fact of the
            // server that created it — with the server-scoped UNIQUE (064) a
            // cross-server re-grant resolves to a different tuple and never
            // reaches this method on honest data. Landing here is a broken
            // invariant upstream, not user input: fail loud, never re-home.
            throw new RuntimeException(
                'LibrarySharingHandler: reactivateShare called with a server different from the revoked row',
            );
        }

        /** @var mixed $affected */
        $affected = $this->db->query(
            'UPDATE library_shares
                SET revoked_at = NULL,
                    library_name = :library_name,
                    permission_level = :permission_level,
                    granted_by = :granted_by,
                    created_at = :created_at,
                    expires_at = :expires_at
              WHERE id = :id
                AND revoked_at IS NOT NULL',
            [
                'library_name' => $libraryName,
                'permission_level' => $permission,
                'granted_by' => $grantedBy,
                'created_at' => $now,
                'expires_at' => $expiresAt,
                'id' => $revoked->id,
            ],
        );

        // Fail loud on a lost race (e.g. the row was hard-deleted concurrently):
        // the caller must not receive a share it does not own on the wire.
        if ((is_numeric($affected) ? (int) $affected : 0) !== 1) {
            throw new InvalidArgumentException('Share changed concurrently — retry', 409);
        }

        $this->logger->info('Library share reactivated', [
            'share_id' => $revoked->id,
            'owner_id' => $revoked->ownerUserId,
            'collaborator_id' => $revoked->collaboratorUserId,
            'library_id' => $revoked->libraryId,
            'permission' => $permission,
        ]);

        return new LibraryShare(
            id: $revoked->id,
            ownerUserId: $revoked->ownerUserId,
            collaboratorUserId: $revoked->collaboratorUserId,
            serverId: $serverId,
            libraryId: $revoked->libraryId,
            libraryName: $libraryName,
            permissionLevel: $permission,
            createdAt: $now,
            expiresAt: $expiresAt,
        );
    }

    /**
     * Nightly retention sweep: hard-delete shares retired past the grace window.
     *
     * hub-tunnel-046 (S-tunnel-029). `library_shares` soft-deletes forever:
     * revoke stamps `revoked_at` and the row is kept ON PURPOSE, because
     * `uk_library_share_server_scoped` (migration 064) is a permanent UNIQUE
     * over (owner, collaborator, server, library) and the re-grant path
     * UPDATE-reactivates the occupying row rather than colliding with it. That
     * design has no exit: nothing ever retired the dead rows, so the table
     * grew one permanent corpse per revoke and per lapse.
     *
     * ⚠ THE GRACE WINDOW IS WHAT MAKES THE DELETE SAFE, NOT AN OPTIONAL
     * EXTRA. Deleting a revoked row frees its UNIQUE tuple, and the re-grant
     * then takes the fresh-INSERT branch instead of the reactivate branch —
     * which is why the S-tunnel-029 integration pins
     * (`tests/Integration/Hub/InviteShareRetentionSweepRealDbTest.php`) prove
     * BOTH halves: a re-share after the prune inserts cleanly, and an
     * in-window revoke MUST survive the sweep so reactivation stays the law
     * for recent history. Inside the window the row still occupies the tuple;
     * past the window the history is old enough that a new grant is honestly a
     * new fact, and the durable trail this method writes is what keeps the
     * retired one attributable.
     *
     * Two disjoint arms, mirroring {@see \Phlix\Hub\Hub\InviteLinkHandler::pruneRetiredLinks()}
     * so both sharing tables age out under one law and every deleted row is
     * attributed to exactly one end state:
     *
     *  - `revoked` — `revoked_at IS NOT NULL AND revoked_at < :cutoff`;
     *  - `expired` — `revoked_at IS NULL AND expires_at IS NOT NULL AND
     *    expires_at < :cutoff` (lapsed and never revoked; the `revoked_at IS
     *    NULL` arm is what keeps a doubly-retired row in the revoke bucket).
     *
     * Shape: non-locking batch SELECT carrying the attribution columns, then a
     * per-row DELETE that RE-ASSERTS the arm predicate, then the audit write —
     * only on that DELETE's affected-row verdict of 1 (tunnel-017 log law:
     * evidence of the write, never of the intent). The batch is bounded at
     * {@see self::PRUNE_BATCH_SIZE} so one tick cannot hold a wide lock range;
     * a backlog converges over the following nightly ticks.
     *
     * The cutoff binds PHP's clock as a parameter (estate TZ law —
     * `revoked_at`/`expires_at` are INT UNSIGNED epochs written from PHP's
     * `time()`, so this is the same clock; MySQL NOW() would mix server
     * timezones into a delete decision).
     *
     * @return int Number of share rows hard-deleted this sweep.
     */
    public function pruneRetiredShares(): int
    {
        $cutoff = time() - $this->retentionGraceDays * self::DAY_SECONDS;

        /** @var array<string, string> $arms reason => collectible predicate */
        $arms = [
            'revoked' => 'revoked_at IS NOT NULL AND revoked_at < :cutoff',
            'expired' => 'revoked_at IS NULL AND expires_at IS NOT NULL AND expires_at < :cutoff',
        ];

        $deleted = 0;
        foreach ($arms as $reason => $predicate) {
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->db->query(
                'SELECT id, owner_user_id, collaborator_user_id, server_id, library_id,'
                . ' permission_level, revoked_at, expires_at'
                . ' FROM library_shares'
                . ' WHERE ' . $predicate
                . ' ORDER BY id LIMIT ' . self::PRUNE_BATCH_SIZE,
                ['cutoff' => $cutoff],
            );

            foreach ($rows as $row) {
                $id = RowMap::str($row, 'id', '');
                if ($id === '') {
                    continue;
                }

                /** @var mixed $affected */
                $affected = $this->db->query(
                    'DELETE FROM library_shares WHERE id = :id AND ' . $predicate,
                    ['id' => $id, 'cutoff' => $cutoff],
                );
                if ((is_numeric($affected) ? (int) $affected : 0) !== 1) {
                    continue;
                }
                $deleted++;

                $this->audit?->logLibrarySharePruned(
                    ownerId: RowMap::str($row, 'owner_user_id', ''),
                    shareId: $id,
                    collaboratorId: RowMap::str($row, 'collaborator_user_id', ''),
                    serverId: RowMap::str($row, 'server_id', ''),
                    libraryId: RowMap::str($row, 'library_id', ''),
                    permission: RowMap::str($row, 'permission_level', LibraryShare::PERMISSION_READ),
                    reason: $reason,
                    endedAt: $reason === 'revoked'
                        ? RowMap::nullableIntFromNumeric($row, 'revoked_at')
                        : RowMap::nullableIntFromNumeric($row, 'expires_at'),
                );
            }
        }

        if ($deleted > 0) {
            $this->logger->info('Library share retention sweep pruned retired rows', [
                'deleted' => $deleted,
                'grace_days' => $this->retentionGraceDays,
            ]);
        }

        return $deleted;
    }
}
