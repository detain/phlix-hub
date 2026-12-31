<?php

/**
 * Phlix hub component: Hub tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Hub\AuditLogRepository;
use Phlix\Hub\Hub\InviteLinkHandler;
use Phlix\Hub\Hub\LibraryShare;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Nightly retention sweeps for `invite_links` and `library_shares` against
 * REAL MySQL (findings hub-tunnel-045 / hub-tunnel-046, S-tunnel-029).
 *
 * Both tables soft-delete forever: a revoked invite keeps its row via
 * `revoked_at` (migration 066) and a revoked share keeps its row so the
 * server-scoped UNIQUE tuple (migration 064) can be UPDATE-reactivated. The
 * defect this file pins is the OTHER half of that design — nothing ever
 * retired those rows, so both tables grew one dead row per revoke/expiry and
 * migration 066's `idx_invite_revoked_at` stayed the orphan index its own
 * header predicted a sweep for. The sweep law proven here, both arms,
 * count-pinned:
 *
 *  - revoked/expired rows PAST the grace window are HARD-DELETED;
 *  - rows INSIDE the grace window (fresh revoke, fresh expiry, unstamped,
 *    live) SURVIVE untouched — the window keeps the reactivate path honest
 *    for recent history and protects in-flight redemption;
 *  - after the prune, re-sharing the SAME tuple INSERTS cleanly (the UNIQUE
 *    slot the dead row held is released — no FK/unique collision);
 *  - every deleted row leaves exactly ONE durable `audit_logs` row written
 *    WITH the delete (affected-row verdict first, tunnel-017 log law), so a
 *    pruned row stays attributable by owner, server, library and end-time;
 *  - the sweep's revoked-arm DELETE predicate is the exact shape migration
 *    066's index was built for — EXPLAIN offers `idx_invite_revoked_at` as
 *    possible_keys (possible_keys only, never the chosen key: the
 *    TokenPruneRealDbTest law);
 *  - the sweep converges: a second pass deletes nothing new.
 *
 * Grace window is 7 days HERE (constructor seam); production default is 30.
 * Backdating writes epoch integers directly onto `revoked_at` / `expires_at`
 * (both INT UNSIGNED), so every boundary is computed against the SAME PHP
 * clock the handler's cutoff uses — no DB-clock drift inside a test.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set.
 *
 * @package Phlix\Hub\Tests\Integration\Hub
 */
#[Group('integration')]
final class InviteShareRetentionSweepRealDbTest extends RealDatabaseTestCase
{
    /** Grace window the handlers under test are built with (days). */
    private const GRACE_DAYS = 7;

    /** "Clearly past grace" backdate (days) — 8 > 7 with a full day of slack. */
    private const PAST_DAYS = 8;

    /** "Clearly inside grace" backdate (days) — 1 < 7. */
    private const FRESH_DAYS = 1;

    private const DAY_SECONDS = 86400;

    private InviteLinkHandler $invites;

    private LibrarySharingHandler $shares;

    private string $ownerId = '';

    private string $collaboratorId = '';

    private string $collaboratorEmail = '';

    private string $serverId = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $logger = new StructuredLogger('test', [
            'handlers' => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            'processors' => [],
        ]);

        $this->ownerId = $this->insertUser('retention-owner');
        $this->collaboratorId = $this->insertUser('retention-collab');
        $this->collaboratorEmail = 'retention-collab-' . substr($this->collaboratorId, 0, 8) . '@example.com';
        $this->serverId = $this->insertServer($this->ownerId);

        $audit = new AuditLogger($logger, new AuditLogRepository($this->db));
        $this->shares = new LibrarySharingHandler(
            $this->db,
            new UserRepository($this->db),
            $logger,
            null,
            $audit,
            self::GRACE_DAYS,
        );
        $this->invites = new InviteLinkHandler(
            $this->db,
            $this->shares,
            $logger,
            'https://hub.example.test',
            $audit,
            self::GRACE_DAYS,
        );
    }

    // ------------------------------------------------------------------
    // invite_links: both arms, count-pinned
    // ------------------------------------------------------------------

    public function testInviteSweepDeletesExactlyPastGraceRowsAndSparesEverySurvivor(): void
    {
        $deadRevoked = $this->seedInvite(revokedDaysAgo: self::PAST_DAYS, expiredDaysAgo: null);
        $deadExpired = $this->seedInvite(revokedDaysAgo: null, expiredDaysAgo: self::PAST_DAYS);
        $deadBoth = $this->seedInvite(revokedDaysAgo: self::PAST_DAYS, expiredDaysAgo: self::PAST_DAYS);

        $liveRevokedFresh = $this->seedInvite(revokedDaysAgo: self::FRESH_DAYS, expiredDaysAgo: null);
        $liveExpiredFresh = $this->seedInvite(revokedDaysAgo: null, expiredDaysAgo: self::FRESH_DAYS);
        $liveUnstamped = $this->seedInvite(revokedDaysAgo: null, expiredDaysAgo: null);
        $liveFutureExpiry = $this->seedInvite(revokedDaysAgo: null, expiredDaysAgo: -3);

        self::assertSame(3, $this->invites->pruneRetiredLinks());

        self::assertSame(0, $this->countInvite($deadRevoked), 'revoked past grace is hard-deleted');
        self::assertSame(0, $this->countInvite($deadExpired), 'expired past grace is hard-deleted');
        self::assertSame(0, $this->countInvite($deadBoth), 'the doubly-dead row dies ONCE (arms are disjoint)');
        self::assertSame(1, $this->countInvite($liveRevokedFresh), 'a fresh revoke stays inside the grace window');
        self::assertSame(1, $this->countInvite($liveExpiredFresh), 'a fresh expiry stays inside the grace window');
        self::assertSame(1, $this->countInvite($liveUnstamped), 'a live invite is untouchable');
        self::assertSame(1, $this->countInvite($liveFutureExpiry), 'future expiry is not retired at all');
    }

    public function testInviteSweepIsIdempotentOnAPopulatedThenEmptyTail(): void
    {
        self::assertSame(0, $this->invites->pruneRetiredLinks(), 'empty table converges immediately');

        $dead = $this->seedInvite(revokedDaysAgo: 400, expiredDaysAgo: null);
        self::assertSame(1, $this->invites->pruneRetiredLinks());
        self::assertSame(0, $this->invites->pruneRetiredLinks(), 'second pass finds nothing new');
        self::assertSame(0, $this->countInvite($dead));
    }

    public function testInvitePruneWritesOneAuditRowPerDeletedRowWithAttribution(): void
    {
        $deadRevoked = $this->seedInvite(revokedDaysAgo: self::PAST_DAYS, expiredDaysAgo: null);
        $deadExpired = $this->seedInvite(revokedDaysAgo: null, expiredDaysAgo: self::PAST_DAYS);
        $survivor = $this->seedInvite(revokedDaysAgo: self::FRESH_DAYS, expiredDaysAgo: null);

        self::assertSame(2, $this->invites->pruneRetiredLinks());

        self::assertSame(1, $this->countAudit('invite_link_pruned', $deadRevoked));
        self::assertSame(1, $this->countAudit('invite_link_pruned', $deadExpired));
        self::assertSame(0, $this->countAudit('invite_link_pruned', $survivor), 'survivors leave no trail row');

        $revokedRow = $this->auditRow('invite_link_pruned', $deadRevoked);
        self::assertSame($this->ownerId, Narrow::castString($revokedRow['user_id']));
        self::assertSame('prune', Narrow::castString($revokedRow['action']));
        // ⚠ The end state is asserted on `audit_logs.reason`, NOT on a
        // context_json key: AuditLogRepository::log() takes `reason` as its own
        // parameter and binds it to its own column (line 116 of that class) —
        // it is deliberately not merged into the context blob. Reading it from
        // the column is what pins where the trail actually lives.
        self::assertSame(
            'revoked',
            Narrow::castString($revokedRow['reason']),
            'a pruned row stays attributable to HOW it ended',
        );

        $revokedContext = json_decode(
            Narrow::castString($revokedRow['context_json']),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($revokedContext);
        self::assertSame(
            $this->serverId,
            $revokedContext['server_id'] ?? null,
            'deleted row stays attributable to its server',
        );

        $expiredRow = $this->auditRow('invite_link_pruned', $deadExpired);
        self::assertSame(
            'expired',
            Narrow::castString($expiredRow['reason']),
            'the expired arm says expired, not revoked',
        );

        $expiredContext = json_decode(
            Narrow::castString($expiredRow['context_json']),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($expiredContext);
    }

    public function testMigration066IndexIsOfferedToTheSweepsRevokedArmDeletePredicate(): void
    {
        // possible_keys, never the chosen key (TokenPruneRealDbTest law): this
        // pins that the sweep's revoked-arm predicate is the shape 066's
        // header predicted — `revoked_at IS NOT NULL AND revoked_at < :cutoff`
        // — so the index it added is finally used by a real reader.
        $this->seedInvite(revokedDaysAgo: self::PAST_DAYS, expiredDaysAgo: null);

        $cutoff = time() - self::GRACE_DAYS * self::DAY_SECONDS;
        /** @var array<string, mixed>|false|null $plan */
        $plan = $this->db->row(
            'EXPLAIN DELETE FROM invite_links WHERE revoked_at IS NOT NULL AND revoked_at < ' . $cutoff,
        );
        self::assertIsArray($plan, 'EXPLAIN of the sweep DELETE must plan');

        /** @var mixed $keysRaw */
        $keysRaw = $plan['possible_keys'] ?? '';
        $possible = explode(',', is_string($keysRaw) ? $keysRaw : '');
        self::assertContains(
            'idx_invite_revoked_at',
            $possible,
            'migration 066 must be IN SCOPE for the sweep predicate; possible_keys: '
                . implode(',', $possible),
        );
    }

    // ------------------------------------------------------------------
    // library_shares: both arms, count-pinned, audit, re-share clean
    // ------------------------------------------------------------------

    public function testShareSweepDeletesExactlyPastGraceRowsAndSparesEverySurvivor(): void
    {
        $deadRevoked = $this->seedShare(
            revokedDaysAgo: self::PAST_DAYS,
            expiredDaysAgo: null,
            libraryId: $this->libraryId(),
        );
        $deadExpired = $this->seedShare(
            revokedDaysAgo: null,
            expiredDaysAgo: self::PAST_DAYS,
            libraryId: $this->libraryId(),
        );

        $liveRevokedFresh = $this->seedShare(
            revokedDaysAgo: self::FRESH_DAYS,
            expiredDaysAgo: null,
            libraryId: $this->libraryId(),
        );
        $liveUnstamped = $this->seedShare(
            revokedDaysAgo: null,
            expiredDaysAgo: null,
            libraryId: $this->libraryId(),
        );

        self::assertSame(2, $this->shares->pruneRetiredShares());

        self::assertSame(0, $this->countShare($deadRevoked), 'revoked past grace is hard-deleted');
        self::assertSame(0, $this->countShare($deadExpired), 'expired past grace is hard-deleted');
        self::assertSame(1, $this->countShare($liveRevokedFresh), 'a fresh revoke keeps its tuple slot');
        self::assertSame(1, $this->countShare($liveUnstamped), 'a live share is untouchable');
    }

    public function testSharePruneWritesOneAuditRowPerDeletedRowWithAttribution(): void
    {
        $dead = $this->seedShare(
            revokedDaysAgo: self::PAST_DAYS,
            expiredDaysAgo: null,
            libraryId: $this->libraryId(),
        );
        $survivor = $this->seedShare(
            revokedDaysAgo: self::FRESH_DAYS,
            expiredDaysAgo: null,
            libraryId: $this->libraryId(),
        );

        self::assertSame(1, $this->shares->pruneRetiredShares());

        self::assertSame(1, $this->countAudit('library_share_pruned', $dead));
        self::assertSame(0, $this->countAudit('library_share_pruned', $survivor));

        $row = $this->auditRow('library_share_pruned', $dead);
        self::assertSame($this->ownerId, Narrow::castString($row['user_id']));
        self::assertSame('prune', Narrow::castString($row['action']));
        // Same placement law as the invite pin above: `reason` is a column of
        // its own, not a context_json key.
        self::assertSame('revoked', Narrow::castString($row['reason']), 'the dead grant says how it ended');

        $context = json_decode(
            Narrow::castString($row['context_json']),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($context);
        self::assertSame(
            $this->collaboratorId,
            $context['collaborator_user_id'] ?? null,
            'the grant stays attributable to the party it died for',
        );
        self::assertSame($this->serverId, $context['server_id'] ?? null);
    }

    public function testReshareAfterPruneInsertsCleanlyNoUniqueCollision(): void
    {
        $libraryId = $this->libraryId();
        $first = $this->shares->shareLibrary(
            $this->ownerId,
            $this->collaboratorEmail,
            $this->serverId,
            $libraryId,
            'Retention Movies',
            LibraryShare::PERMISSION_READ,
        );

        $this->shares->revokeShare($this->ownerId, $first->id);
        $this->backdateShare($first->id, self::PAST_DAYS);

        self::assertSame(1, $this->shares->pruneRetiredShares(), 'the revoked tuple is retired');
        self::assertSame(0, $this->countShare($first->id));

        // The acceptance pin: the SAME tuple, re-granted after the prune, must
        // INSERT cleanly — the UNIQUE slot uk_library_share_server_scoped
        // occupied by the dead row is gone, and the reactivate branch has
        // nothing to reactivate.
        $second = $this->shares->shareLibrary(
            $this->ownerId,
            $this->collaboratorEmail,
            $this->serverId,
            $libraryId,
            'Retention Movies',
            LibraryShare::PERMISSION_READ,
        );

        self::assertNotSame($first->id, $second->id, 'the re-share is a fresh row, not a resurrected corpse');
        self::assertSame(1, $this->countShare($second->id));
        self::assertSame(1, $this->countShareRowsOnTuple($libraryId), 'exactly one row occupies the tuple');
        self::assertTrue($second->isActive());
    }

    public function testReshareInsideGraceStillReactivatesTheSameRow(): void
    {
        // The grace window exists so this law survives the sweep: a revoked
        // row inside the window keeps occupying its UNIQUE tuple and a
        // re-grant UPDATE-reactivates it — same id, never a duplicate INSERT.
        $libraryId = $this->libraryId();
        $first = $this->shares->shareLibrary(
            $this->ownerId,
            $this->collaboratorEmail,
            $this->serverId,
            $libraryId,
            'Retention Movies',
            LibraryShare::PERMISSION_READ,
        );

        $this->shares->revokeShare($this->ownerId, $first->id);
        $this->backdateShare($first->id, self::FRESH_DAYS);

        self::assertSame(0, $this->shares->pruneRetiredShares(), 'inside grace the row is not retired');

        $second = $this->shares->shareLibrary(
            $this->ownerId,
            $this->collaboratorEmail,
            $this->serverId,
            $libraryId,
            'Retention Movies',
            LibraryShare::PERMISSION_READ,
        );

        self::assertSame($first->id, $second->id, 'the reactivate path is preserved for in-window history');
        self::assertSame(1, $this->countShareRowsOnTuple($libraryId));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * A fresh library id for one tuple. `library_shares.library_id` is
     * CHAR(36) since migration 065, so the id IS a bare UUID — distinct calls
     * give distinct (owner, collaborator, server, library) tuples.
     */
    private function libraryId(): string
    {
        return Ids::uuidV4();
    }

    /**
     * Create an invite through the production path, then stamp its end
     * columns past/inside the grace window with explicit epoch integers.
     */
    private function seedInvite(?int $revokedDaysAgo, ?int $expiredDaysAgo): string
    {
        $expiresAt = $expiredDaysAgo === null
            ? null
            : time() - $expiredDaysAgo * self::DAY_SECONDS;

        $invite = $this->invites->createInviteLink($this->ownerId, $this->serverId, null, 'read', 1, $expiresAt);

        if ($revokedDaysAgo !== null) {
            $this->invites->revokeInviteLink($this->ownerId, $invite->id);
            $this->backdateInvite($invite->id, 'revoked_at', $revokedDaysAgo);
        }

        return $invite->id;
    }

    /**
     * Create a share through the production grant path, then stamp its end
     * columns past/inside the grace window.
     */
    private function seedShare(?int $revokedDaysAgo, ?int $expiredDaysAgo, string $libraryId): string
    {
        $expiresAt = $expiredDaysAgo === null
            ? null
            : time() - $expiredDaysAgo * self::DAY_SECONDS;

        $share = $this->shares->shareLibrary(
            $this->ownerId,
            $this->collaboratorEmail,
            $this->serverId,
            $libraryId,
            'Retention Movies',
            LibraryShare::PERMISSION_READ,
            $expiresAt,
        );

        if ($revokedDaysAgo !== null) {
            $this->shares->revokeShare($this->ownerId, $share->id);
            $this->backdateShare($share->id, $revokedDaysAgo);
        }

        return $share->id;
    }

    private function backdateInvite(string $id, string $column, int $daysAgo): void
    {
        // INT UNSIGNED epoch columns: the SAME PHP clock the sweep's cutoff
        // uses, so the boundary is exact and clock-skew-free.
        self::assertNotFalse($this->db->query(
            'UPDATE invite_links SET ' . $column . ' = :t WHERE id = :id',
            ['t' => time() - $daysAgo * self::DAY_SECONDS, 'id' => $id],
        ));
    }

    private function backdateShare(string $id, int $daysAgo): void
    {
        self::assertNotFalse($this->db->query(
            'UPDATE library_shares SET revoked_at = :t WHERE id = :id',
            ['t' => time() - $daysAgo * self::DAY_SECONDS, 'id' => $id],
        ));
    }

    private function countInvite(string $id): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM invite_links WHERE id = :id', ['id' => $id]);
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    private function countShare(string $id): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM library_shares WHERE id = :id', ['id' => $id]);
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    private function countShareRowsOnTuple(string $libraryId): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM library_shares'
            . ' WHERE owner_user_id = :owner AND collaborator_user_id = :collab'
            . ' AND server_id = :server AND library_id = :library',
            [
                'owner' => $this->ownerId,
                'collab' => $this->collaboratorId,
                'server' => $this->serverId,
                'library' => $libraryId,
            ],
        );
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    private function countAudit(string $event, string $resource): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM audit_logs WHERE event = :event AND resource = :resource',
            ['event' => $event, 'resource' => $resource],
        );
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditRow(string $event, string $resource): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT user_id, action, reason, context_json FROM audit_logs'
                . ' WHERE event = :event AND resource = :resource',
            ['event' => $event, 'resource' => $resource],
        );
        $rows = Narrow::rows($rows);
        self::assertArrayHasKey(0, $rows, "audit trail row {$event}/{$resource} must exist");

        /** @var array<string, mixed> $row */
        $row = $rows[0];

        return $row;
    }

    private function insertUser(string $username): string
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash)'
            . ' VALUES (:id, :username, :email, :pwd)',
            [
                'id' => $id,
                'username' => $username . '-' . substr($id, 0, 8),
                'email' => $username . '-' . substr($id, 0, 8) . '@example.com',
                'pwd' => password_hash('irrelevant', PASSWORD_ARGON2ID),
            ],
        );

        return $id;
    }

    private function insertServer(string $userId): string
    {
        $id = Ids::uuidV4();
        $now = date('Y-m-d H:i:s');
        $this->db->query(
            'INSERT INTO servers'
            . ' (id, user_id, server_name, version, public_key_jwk, last_seen_at, status,'
            . '  hostname_candidates_json, created_at)'
            . ' VALUES'
            . ' (:id, :user_id, :server_name, :version, :public_key_jwk, :last_seen_at,'
            . '  :status, :hostname_candidates_json, :created_at)',
            [
                'id' => $id,
                'user_id' => $userId,
                'server_name' => 'retention-server',
                'version' => '1.0.0',
                'public_key_jwk' => json_encode([
                    'kty' => 'OKP',
                    'crv' => 'Ed25519',
                    'x' => rtrim(strtr(base64_encode(str_repeat("\x01", 32)), '+/', '-_'), '='),
                ], JSON_THROW_ON_ERROR),
                'last_seen_at' => $now,
                'status' => 'online',
                'hostname_candidates_json' => json_encode(['retention.example.com'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ],
        );

        return $id;
    }
}
