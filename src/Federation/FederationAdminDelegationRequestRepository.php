<?php

/**
 * Phlix hub component: Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Federation;

use Phlix\Shared\Database\UpsertSyntax;
use Workerman\MySQL\Connection;

/**
 * Repository for inbound federation admin-delegation REQUESTS (S-tunnel-011).
 *
 * The leaf-side consent store: a master hub's `admin_delegation` push over a
 * verified channel is an *authentic request*, not a granted privilege. Until a
 * local admin acts on it, the payload lives here as one row of
 * `federation_admin_delegation_requests` and NOTHING is written to
 * `federation_admin_delegations` — the table whose rows answer authorization
 * questions through {@see FederationAdminDelegationRepository::isUserAdminOnPeer()}.
 * Splitting the two is deliberate: a pending request cannot be mistaken for a
 * privilege by a reader that was never taught about a pending state (migration
 * 080 carries the full reasoning).
 *
 * There is no `status` column, and that is the design rather than an omission:
 * a "confirmed" flag next to a live delegation would be the same fact stored
 * twice, and the copy that goes stale first is the one that misleads. So a
 * decision CONSUMES the row — {@see self::claim()} is an atomic
 * DELETE-by-id — and every row that exists is an unanswered ask. The claim's
 * affected-row count is the single-winner signal when two admins respond to the
 * same request at once, which is the same race M-HUB-29 pinned for incoming
 * share offers; the durable record of who decided, when, and what the privilege
 * state was before and after rides the `audit_logs` trail.
 *
 * @package Phlix\Hub\Federation
 *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class FederationAdminDelegationRequestRepository
{
    public function __construct(
        private readonly Connection $db,
    ) {
    }

    /**
     * Record (or refresh) an inbound delegation request as an unanswered ask.
     *
     * Keyed by (peer_id, user_id) — the pair the master's push is about — so a
     * re-push refreshes the ask instead of stacking a second one. The
     * ON DUPLICATE clause updates the payload column (`action`, the master's
     * latest word) only: M-5's convergence law, restated for this table.
     *
     * @param string $id     Request UUID (minted by the caller).
     * @param string $peerId LOCAL federation_peers.id of the pushing peer.
     * @param string $userId Local users.id the delegation names.
     * @param string $action 'grant' or 'revoke' — the requested effect.
     *
     * @return void
     */
    public function recordRequest(string $id, string $peerId, string $userId, string $action): void
    {
        $this->db->query(
            UpsertSyntax::adapt('INSERT INTO federation_admin_delegation_requests
             (id, peer_id, user_id, action)
             VALUES (:id, :peer_id, :user_id, :action)
             AS new_row
             ON DUPLICATE KEY UPDATE action = new_row.action'),
            [
                'id' => $id,
                'peer_id' => $peerId,
                'user_id' => $userId,
                'action' => $action,
            ],
        );
    }

    /**
     * Fetch one request by id (null once it has been decided, or dropped).
     *
     * @param string $id Request UUID.
     *
     * @return array<string, mixed>|null Request row or null.
     */
    public function getRequestById(string $id): ?array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, peer_id, user_id, action, requested_at'
             . ' FROM federation_admin_delegation_requests WHERE id = :id LIMIT 1',
            ['id' => $id],
        );

        return $rows[0] ?? null;
    }

    /**
     * List every request still awaiting a local decision, oldest first.
     *
     * Bounded by what a peer can push: one row per (peer, user) pair, and a
     * decided or withdrawn ask leaves this result set by losing its row.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRequests(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, peer_id, user_id, action, requested_at'
             . ' FROM federation_admin_delegation_requests ORDER BY requested_at ASC',
        );

        return $rows;
    }

    /**
     * Consume a request so exactly one responder can act on it.
     *
     * The atomic decision boundary. Two admins confirming the same id at once
     * (or a confirm racing a master withdrawal) settle on ONE winner: the
     * loser's DELETE matches zero rows and it therefore learns, from the return
     * value rather than from a read it could lose a race against, that it must
     * mutate nothing.
     *
     * @param string $id Request UUID.
     *
     * @return bool True when THIS call took the row; false when there was
     *              nothing left to decide.
     */
    public function claim(string $id): bool
    {
        // workerman's Connection::query() returns the PDOStatement rowCount (an
        // int) for DELETE — the same read DeregisterHandler::handle() and
        // InviteLinkHandler::redeem() decide a single-winner race from.
        /** @var mixed $affected */
        $affected = $this->db->query(
            'DELETE FROM federation_admin_delegation_requests WHERE id = :id',
            ['id' => $id],
        );

        return (is_numeric($affected) ? (int) $affected : 0) === 1;
    }

    /**
     * Drop every request a peer holds about one local user.
     *
     * The revocation half of the M-5 law: a withdrawn delegation is no longer an
     * ask anyone should answer, so the row goes rather than degrading into a
     * status the enum has no member for. It also carries away a request a local
     * admin had already decided to confirm but not yet acted on — leaving it
     * standing would let a stale 'grant' be applied after the master withdrew
     * it, which is the one way this hub could grant a privilege no peer asked
     * for.
     *
     * Scoped by the LOCAL peer row id, never a wire id, exactly as every other
     * write in this family is stamped.
     *
     * @param string $peerId LOCAL federation_peers.id of the pushing peer.
     * @param string $userId Local users.id the delegation named.
     *
     * @return int Number of request rows removed (0 when there were none).
     */
    public function dropRequestsFor(string $peerId, string $userId): int
    {
        /** @var mixed $affected */
        $affected = $this->db->query(
            'DELETE FROM federation_admin_delegation_requests
             WHERE peer_id = :peer_id AND user_id = :user_id',
            [
                'peer_id' => $peerId,
                'user_id' => $userId,
            ],
        );

        return is_numeric($affected) ? (int) $affected : 0;
    }
}
