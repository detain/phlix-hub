<?php

/**
 * Phlix hub component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http;

/**
 * The wire vocabulary of the `quota.exceeded` 409/429 family (M-HUB-35).
 *
 * One registered contract code (frozen by the contracts SSOT — this class
 * adds ZERO codes) covers structurally different caps. Without a
 * discriminator a client cannot tell "your account is full" (needs
 * un-enrolling or an admin bump) from "this server is full of collaborators"
 * (needs removing a member) from "you used this month's bandwidth" (needs
 * waiting) — and, critically, none of them knows WHEN the answer changes.
 *
 * The cure is additive body keys on every quota frame:
 *
 *  - `quota_kind`:  which cap answered — `server_count`, `collaborators`,
 *    `bandwidth`, `requests`, `mcp_tokens`.
 *  - `quota_reset`: the cap's reset semantics — `on_release` (nothing decays
 *    on a timer; the refusal flips when a slot is freed) or `period` (the
 *    calendar window rolls; the frame already carries the instant in
 *    `Retry-After`/`retry_at` where derivable).
 *
 * The copy register of the human leg is law (review Minor 59): a cap the
 * READER owns — their account, their month, their pending requests — speaks
 * second person ('You have reached your…'); a cap of the SERVER object
 * keeps an explicit subject ('This server has…'), because the collaborators
 * leg also answers the redeem path (InviteLinkController::redeem), whose
 * reader is an invited member who never filled the roster — a 'your' there
 * would mis-assign the remedy (freeing capacity is the owner's act). No leg
 * carries a terminal period (M58 API-message law).
 *
 * @package Phlix\Hub\Http
 */
final class QuotaFrames
{
    /** Enrolled-servers-per-account cap (POST /server-claims/claim). */
    public const KIND_SERVER_COUNT = 'server_count';

    /** Collaborators-per-server cap (share create + invite redeem). */
    public const KIND_COLLABORATORS = 'collaborators';

    /** Per-user bandwidth/streams cap (relay proxy refusals). */
    public const KIND_BANDWIDTH = 'bandwidth';

    /**
     * Per-user pending media-request cap (POST /api/v1/me/requests, M-HUB-23).
     * Additive discriminator value on the ALREADY-registered `quota.exceeded`
     * code — the frozen error-code registry is untouched, same law as above.
     */
    public const KIND_REQUESTS = 'requests';

    /**
     * Per-user standing MCP PAT ceiling (POST /api/v1/me/mcp-tokens,
     * S-hub-identity-04). Additive discriminator value on the
     * ALREADY-registered `quota.exceeded` code — the frozen error-code
     * registry is untouched, same law as above.
     */
    public const KIND_MCP_TOKENS = 'mcp_tokens';

    /** The refusal clears when a slot is released — there is no epoch. */
    public const RESET_ON_RELEASE = 'on_release';

    /** The refusal clears when the measurement window rolls. */
    public const RESET_PERIOD = 'period';

    /**
     * The additive discriminator pair for a quota.exceeded frame.
     *
     * Rides `Response::error()`'s `$extra` (merged after `error`/`code`),
     * so existing consumers that read only `{error, code, message}` are
     * untouched — additive wire, no contract change.
     *
     * @return array{quota_kind: string, quota_reset: string}
     */
    public static function discriminator(string $kind, string $reset): array
    {
        return ['quota_kind' => $kind, 'quota_reset' => $reset];
    }

    /**
     * Human copy of the account-server-cap refusal (claim ceremony) — a
     * member-caused cap (their account, their slots): second person, the
     * same register as the concurrent-streams and bandwidth refusals.
     */
    public const SERVER_COUNT_TEXT = 'You have reached your maximum number of servers';

    /**
     * Human copy of the per-server collaborator cap refusal — an
     * object-caused cap: the explicit subject stands by the Minor 59
     * ruling, as the redeem path hands this frame to blameless invitees.
     */
    public const COLLABORATORS_TEXT = 'This server has reached its collaborator limit';

    /**
     * Human copy of the per-user pending-request cap refusal (M-HUB-23).
     * The family's only cap text that omitted its reset path (review
     * hub__copywriter): RequestManager rows leave 'pending' exactly when an
     * admin approves or rejects them (approveRequest()/rejectRequest() —
     * there is no expiry leg), so the clause says precisely that, in the
     * second-person register Minor 59 ratified for account-owned caps, and
     * still without a terminal period (M58).
     */
    public const REQUESTS_TEXT = 'You have too many pending requests — an admin approval or rejection frees a slot';

    /**
     * Human copy of the per-user standing-MCP-token ceiling refusal
     * (S-hub-identity-04). The reader owns the cap (their tokens, their
     * mint), so it speaks second person; the remedy clause names the
     * release, because unlike the relay family this ceiling REFUSES rather
     * than evicting — a silent eviction would kill a running agent holding
     * an older PAT, so the user chooses which credential frees a slot.
     * No terminal period (M58).
     */
    public const MCP_TOKENS_TEXT = 'You have reached your limit of active MCP tokens — revoking one frees a slot';

    private function __construct()
    {
    }
}
