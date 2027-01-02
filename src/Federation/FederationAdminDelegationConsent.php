<?php

/**
 * Phlix hub component: Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Federation;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Support\Ids;

/**
 * The leaf-side consent door for inbound federation admin delegations
 * (S-tunnel-011).
 *
 * {@see FederationPeerManager::handleAdminDelegation()} decides whether a
 * master's `grant` push becomes a privilege or merely a REQUEST; this class is
 * the only door from the second state to the first. It exists because
 * authentication is not consent: the R17-07 chain proved the frame was signed
 * by the peer this leaf dialed and named a real local user, and then wrote an
 * admin claim anyway. A master that decides this hub should hand user X admin
 * rights has to ask, and a local admin has to say so.
 *
 * Both operations are one-shot by construction. {@see
 * FederationAdminDelegationRequestRepository::claim()} deletes the request row
 * atomically, so exactly one responder can act on a given ask; the loser gets
 * false and mutates NOTHING — including the audit trail, which would otherwise
 * record a decision that never took effect. The observable that makes a
 * double-click or a confirm-racing-a-withdrawal safe is therefore the claim's
 * affected-row count, never a read-then-act guess.
 *
 * Every accepted decision audits the privilege state on BOTH sides of it
 * (`admin_before` / `admin_after`), read from the delegation table around the
 * mutation rather than asserted from the caller's intent. That is what makes
 * the trail answer the only question that distinguishes the interesting cases:
 * confirming an ask the hub already holds changes nothing and says so, and
 * rejecting one changes nothing by design — without the before/after pair the
 * two look identical in the log.
 *
 * @package Phlix\Hub\Federation
 *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
final class FederationAdminDelegationConsent
{
    /** The ask was taken and its effect applied. */
    public const string OUTCOME_APPLIED = 'applied';

    /** Someone else already decided this ask (or the peer withdrew it). */
    public const string OUTCOME_ALREADY_DECIDED = 'already_decided';

    public function __construct(
        private readonly FederationAdminDelegationRequestRepository $requests,
        private readonly FederationAdminDelegationRepository $delegations,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * List the asks this hub has not answered yet.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pending(): array
    {
        return $this->requests->listRequests();
    }

    /**
     * Grant a local admin's consent to one inbound ask: write the privilege.
     *
     * @param string $requestId Request UUID from {@see self::pending()}.
     * @param string $decidedBy Local users.id of the admin who confirmed.
     *
     * @return self::OUTCOME_* One-shot verdict; see the class docblock.
     */
    public function confirm(string $requestId, string $decidedBy): string
    {
        $request = $this->requests->getRequestById($requestId);
        if ($request === null) {
            $this->refuseDecided($requestId, 'confirm', $decidedBy);

            return self::OUTCOME_ALREADY_DECIDED;
        }

        // The claim is the decision boundary — a re-read of the row above is
        // only for the audit context, and it is fine for it to be stale, because
        // nothing below it depends on what it saw.
        if (!$this->requests->claim($requestId)) {
            $this->refuseDecided($requestId, 'confirm', $decidedBy);

            return self::OUTCOME_ALREADY_DECIDED;
        }

        /** @var string $peerId */
        $peerId = is_string($request['peer_id'] ?? null) ? $request['peer_id'] : '';
        /** @var string $userId */
        $userId = is_string($request['user_id'] ?? null) ? $request['user_id'] : '';
        /** @var string $action */
        $action = is_string($request['action'] ?? null) ? $request['action'] : 'grant';

        $before = $this->delegations->isUserAdminOnPeer($peerId, $userId);

        if ($action === 'revoke') {
            // Confirming a withdrawal ask removes the privilege. Under the
            // gate's asymmetry law a revoke never reaches this table (the peer's
            // removal lands immediately), so this arm exists for a row that
            // arrives by some other door — and it must fail SAFE: removing an
            // authority is never the dangerous direction.
            $this->revokeRowsOf($peerId, $userId);
        } else {
            $this->delegations->grant(Ids::uuidV4(), $peerId, $userId);
        }

        $after = $this->delegations->isUserAdminOnPeer($peerId, $userId);

        $this->audit->logAdminDelegationConsent(
            $peerId,
            $userId,
            $action,
            'confirmed',
            $before,
            $after,
            $decidedBy,
        );

        return self::OUTCOME_APPLIED;
    }

    /**
     * Refuse an inbound ask: the privilege table is not touched at all.
     *
     * @param string $requestId Request UUID from {@see self::pending()}.
     * @param string $decidedBy Local users.id of the admin who rejected.
     *
     * @return self::OUTCOME_* One-shot verdict; see the class docblock.
     */
    public function reject(string $requestId, string $decidedBy): string
    {
        $request = $this->requests->getRequestById($requestId);
        if ($request === null) {
            $this->refuseDecided($requestId, 'reject', $decidedBy);

            return self::OUTCOME_ALREADY_DECIDED;
        }

        if (!$this->requests->claim($requestId)) {
            $this->refuseDecided($requestId, 'reject', $decidedBy);

            return self::OUTCOME_ALREADY_DECIDED;
        }

        /** @var string $peerId */
        $peerId = is_string($request['peer_id'] ?? null) ? $request['peer_id'] : '';
        /** @var string $userId */
        $userId = is_string($request['user_id'] ?? null) ? $request['user_id'] : '';
        /** @var string $action */
        $action = is_string($request['action'] ?? null) ? $request['action'] : 'grant';

        // Rejection mutates nothing, so before and after are the same reading by
        // law — and it is still read from the table rather than hardcoded, so a
        // future path that made reject do anything is caught by this pair
        // disagreeing instead of by a reviewer noticing.
        $state = $this->delegations->isUserAdminOnPeer($peerId, $userId);

        $this->audit->logAdminDelegationConsent(
            $peerId,
            $userId,
            $action,
            'rejected',
            $state,
            $state,
            $decidedBy,
        );

        return self::OUTCOME_APPLIED;
    }

    /**
     * Remove every active delegation this peer granted this user (the revoke
     * arm of {@see self::confirm()}).
     *
     * Scoped to the LOCAL peer row id, the same law the frame handler's revoke
     * leg obeys: a delegation from another peer's id-space is not this ask and
     * must not be touched by answering it.
     */
    private function revokeRowsOf(string $peerId, string $userId): void
    {
        foreach ($this->delegations->getActiveDelegationsForUser($userId) as $delegation) {
            /** @var string $delegationId */
            $delegationId = is_string($delegation['id'] ?? null) ? $delegation['id'] : '';
            /** @var string $delegationPeerId */
            $delegationPeerId = is_string($delegation['peer_id'] ?? null) ? $delegation['peer_id'] : '';
            if ($delegationId !== '' && $delegationPeerId === $peerId) {
                $this->delegations->revoke($delegationId);
                $this->audit->logAdminDelegation($peerId, $userId, 'revoke');
                break;
            }
        }
    }

    /**
     * Loud refusal of a decision that arrived for an ask nobody had pending.
     *
     * Audited rather than silent because the honest reading of this outcome is
     * a race or a replay: two admins clicking confirm, or a stale UI posting a
     * verdict for a request the master already withdrew. Zero mutation is the
     * point, so the reason rides the `auth_failure` family the rest of this
     * envelope's refusals use.
     */
    private function refuseDecided(string $requestId, string $verb, string $decidedBy): void
    {
        LoggerFactory::get(LogChannels::RELAY)->warning(
            'FederationAdminDelegationConsent: ' . $verb . ' refused — no pending request',
            ['request_id' => $requestId, 'decided_by' => $decidedBy],
        );
        $this->audit->logFailedAuth('admin_delegation_request_already_decided', [
            'request_id' => $requestId,
            'verb' => $verb,
            'decided_by' => $decidedBy,
        ]);
    }
}
