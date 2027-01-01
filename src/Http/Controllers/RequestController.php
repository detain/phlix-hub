<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\QuotaFrames;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Requests\PendingDuplicateException;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Requests\RequestNotification;
use Phlix\Hub\Requests\RequestTransitionResult;

use function mb_strlen;

/**
 * REST API for the Jellyseerr-class request UI on the hub.
 *
 * User endpoints (mounted behind {@see \Phlix\Hub\Http\Middleware\AuthMiddleware}):
 *  - `POST   /api/v1/me/requests`     {@see self::createRequest()}
 *  - `GET    /api/v1/me/requests`     {@see self::listMyRequests()}
 *  - `GET    /api/v1/me/requests/{id}` {@see self::getMyRequest()}
 *  - `DELETE /api/v1/me/requests/{id}` {@see self::deleteMyRequest()}
 *
 * Admin endpoints (mounted behind `AuthMiddleware` + admin gate):
 *  - `GET    /api/v1/admin/requests`              {@see self::listAdminRequests()}
 *  - `POST   /api/v1/admin/requests/{id}/approve` {@see self::approveRequest()}
 *  - `POST   /api/v1/admin/requests/{id}/deny`    {@see self::denyRequest()}
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class RequestController
{
    /**
     * Truth of the storage column this surface writes: `poster_url` is
     * VARCHAR(500) over utf8mb4 (migrations/011:17), and InnoDB VARCHAR
     * counts CHARACTERS, not bytes — so the cap is measured with
     * `mb_strlen`, the established hub measurement law
     * ({@see \Phlix\Hub\Hub\HeartbeatHandler}'s "not bytes" note). An
     * over-column value would otherwise truncate or hard-error at the DB
     * depending on sql_mode strictness (finding phlix-hub-edge-045); it is
     * refused at admission instead.
     */
    private const MAX_POSTER_URL_CHARS = 500;

    /**
     * Scheme allowlist for the stored poster URL. Clients render this value
     * as an image URL, so only the two web schemes are loadable; the
     * allowlist — not filter_var()'s shape check — is what refuses the
     * `data://host/path` spelling of data: URLs (filter_var admits it,
     * pinned red-first) and other non-renderable transports. Same posture as
     * the federation dial-admission sibling
     * ({@see FederationController::ALLOWED_URL_SCHEMES}), narrowed to the
     * image-render set.
     *
     * @var list<string>
     */
    private const ALLOWED_POSTER_URL_SCHEMES = ['http', 'https'];

    /**
     * @param RequestManager          $manager       Request lifecycle manager.
     * @param RequestNotification     $notification  Notification side-channel.
     * @param UserRepository          $users         Used for admin gating.
     * @param AuditLogger             $audit         Audit logger for admin actions.
     * @param RateLimiterInterface|null $createLimiter CLIENT_REQUEST_CREATE profile
         *                                             (M-HUB-23 per-member create budget);
     *                                             null venue behaves pre-cure.
     */
    public function __construct(
        private readonly RequestManager $manager,
        private readonly RequestNotification $notification,
        private readonly UserRepository $users,
        private readonly AuditLogger $audit,
        private readonly ?RateLimiterInterface $createLimiter = null,
    ) {
    }

    /**
     * `POST /api/v1/me/requests` — create a new media request for the current user.
     *
     * @param array<string, string> $params Path params (unused).
     */
    public function createRequest(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }

        $body = $request->body;

        /** @var mixed $typeRaw */
        $typeRaw = $body['type'] ?? null;
        /** @var mixed $tmdbIdRaw */
        $tmdbIdRaw = $body['tmdb_id'] ?? null;
        /** @var mixed $titleRaw */
        $titleRaw = $body['title'] ?? null;
        /** @var mixed $posterRaw */
        $posterRaw = $body['poster_url'] ?? null;
        /** @var mixed $seasonRaw */
        $seasonRaw = $body['season'] ?? null;
        /** @var mixed $episodeRaw */
        $episodeRaw = $body['episode'] ?? null;

        if (!is_string($typeRaw) || !in_array($typeRaw, ['movie', 'series'], true)) {
            return (new Response())->error(400, 'invalid_type', 'Bad Request', [
                'message' => 'Request type must be "movie" or "series"',
            ]);
        }

        $tmdbId = is_numeric($tmdbIdRaw) ? (int) $tmdbIdRaw : 0;
        if ($tmdbId <= 0) {
            return (new Response())->error(400, 'invalid_tmdb_id', 'Bad Request', [
                'message' => 'TMDB ID must be a positive integer',
            ]);
        }

        if (!is_string($titleRaw) || $titleRaw === '') {
            return (new Response())->error(400, 'missing_title', 'Bad Request', [
                'message' => 'Title is required',
            ]);
        }

        // S-hub-edge-36 (finding phlix-hub-edge-045): poster_url admission —
        // shape, scheme and the VARCHAR(500) column budget are enforced HERE,
        // before the create budget is spent or any queue read happens (the
        // M-HUB-23 cheap-check-first ordering), so an abusive value costs
        // nothing beyond the refusal. The frame rides the already-registered
        // `invalid_url` code — zero new wire codes; the message names the
        // full admission law so every refusing arm is explained truthfully.
        // Non-string poster values keep the pre-existing null coercion: they
        // never reach the column and cannot truncate (pinned).
        if (is_string($posterRaw) && !self::isAdmissiblePosterUrl($posterRaw)) {
            return (new Response())->error(400, 'invalid_url', 'Bad Request', [
                'message' => sprintf(
                    'poster_url must be a valid http(s) URL of at most %d characters',
                    self::MAX_POSTER_URL_CHARS,
                ),
            ]);
        }

        $posterUrl = is_string($posterRaw) ? $posterRaw : null;
        $season = is_numeric($seasonRaw) ? (int) $seasonRaw : null;
        $episode = is_numeric($episodeRaw) ? (int) $episodeRaw : null;

        // M-HUB-23: the per-member create budget is spent BEFORE any queue
        // read — over-budget traffic must not cost the DB the dedup probe or
        // the cap COUNT. RateLimitException escapes to the central 429 +
        // Retry-After mapping (Application::rateLimitResponse() law), the
        // same posture as the relay-token mint budget (M-HUB-22).
        $this->assertCreateBudget($userId);

        // M-HUB-23: dedup — a pending request for this exact target already
        // exists; echo it back (200, the status openapi declares for this
        // operation) with no new row and no second admin notification. 201
        // would claim a creation that did not happen.
        $duplicate = $this->manager->findPendingDuplicate($userId, $typeRaw, $tmdbId, $season, $episode);
        if ($duplicate !== null) {
            return (new Response())->status(200)->json([
                'request' => $duplicate,
                'message' => 'Request already pending.',
            ]);
        }

        // M-HUB-23: standing pending cap. The refusal rides the ALREADY
        // REGISTERED `quota.exceeded` code plus its additive discriminator
        // pair (QuotaFrames law, M-HUB-35) — kind `requests`, reset
        // `on_release` (the block clears when the admin works the queue).
        if ($this->manager->countPendingForUser($userId) >= RequestManager::MAX_PENDING_REQUESTS_PER_USER) {
            return (new Response())->error(409, 'quota.exceeded', QuotaFrames::REQUESTS_TEXT, [
                'message' => QuotaFrames::REQUESTS_TEXT,
                ...QuotaFrames::discriminator(QuotaFrames::KIND_REQUESTS, QuotaFrames::RESET_ON_RELEASE),
            ]);
        }

        try {
            $result = $this->manager->createRequest(
                $userId,
                $typeRaw,
                $tmdbId,
                $titleRaw,
                $posterUrl,
                $season,
                $episode,
            );
        } catch (PendingDuplicateException $race) {
            // S-edge-030: the advisory probe above found no twin, but the
            // database's pending-dedup UNIQUE (migration 078) caught one
            // mid-INSERT — a concurrent submit of this exact target won the
            // race and its row is the one carried here. Nothing was created
            // and no second row exists, so the answer is byte-identical to
            // the probe-hit echo above: 200 with the winner, no notify-
            // submitted (that frame already went to the winner's submitter),
            // and never a 201 claiming a creation that did not happen.
            return (new Response())->status(200)->json([
                'request' => $race->request,
                'message' => 'Request already pending.',
            ]);
        }

        $this->notification->notifySubmitted($userId, $titleRaw, $result['id'] ?? '');

        return (new Response())->status(201)->json([
            'request' => $result,
            'message' => 'Request created successfully',
        ]);
    }

    /**
     * `GET /api/v1/me/requests` — list the current user's requests.
     *
     * Supports `?status=pending|available` to filter. EVERY arm is scoped to
     * the authenticated member (S-hub-edge-04): the `available` arm once
     * dialed the unscoped queue, leaking every other member's fulfilled
     * titles — it now passes the user id, the same posture as `pending`.
     *
     * `?page=` (0-based) and `?limit=` (clamped to 1..200) select the window
     * (S-edge-031); both are echoed back so the envelope states which page it
     * is holding. A page that comes back with `count === limit` is not the
     * end of the list — ask for the next one.
     *
     * @param array<string, string> $params Path params (unused).
     */
    public function listMyRequests(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }

        /** @var mixed $statusRaw */
        $statusRaw = $request->query['status'] ?? null;
        $status = is_string($statusRaw) ? $statusRaw : null;

        $page  = RequestManager::clampListPage(self::intQuery($request, 'page'));
        $limit = RequestManager::clampListLimit(self::intQuery($request, 'limit'));

        $requests = match ($status) {
            'pending'   => $this->manager->listPendingRequests($userId, $page, $limit),
            'available' => $this->manager->listAvailableRequests($userId, $page, $limit),
            default     => $this->manager->listUserRequests($userId, $page, $limit),
        };

        return (new Response())->json([
            'requests' => $requests,
            'count'    => count($requests),
            'page'     => $page,
            'limit'    => $limit,
        ]);
    }

    /**
     * `GET /api/v1/me/requests/{id}` — look up one of the current user's requests.
     *
     * Unknown id and foreign-owned id answer with the SAME byte-identical
     * 404 `request_not_found` frame (S-hub-edge-22, finding
     * phlix-hub-edge-025): a distinguishable `not_request_owner` 403 made
     * the surface an existence oracle over request UUIDs. The code stays
     * registered in the contracts vocabulary; it is simply no longer
     * emitted here (admin surfaces with a known owner keep their 4xx).
     *
     * @param array<string, string> $params Path params; expects `id`.
     */
    public function getMyRequest(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }

        $requestId = $params['id'] ?? '';
        if ($requestId === '') {
            return (new Response())->error(400, 'missing_request_id', 'Bad Request');
        }

        $result = $this->manager->getRequestById($requestId);
        if ($result === null || $result['user_id'] !== $userId) {
            return (new Response())->error(404, 'request_not_found', 'Not Found');
        }

        return (new Response())->json(['request' => $result]);
    }

    /**
     * `DELETE /api/v1/me/requests/{id}` — delete one of the current user's requests.
     *
     * Same byte-identical-404 law as GET above (S-hub-edge-22): a foreign
     * row is indistinguishable from a missing one, and no delete happens.
     *
     * @param array<string, string> $params Path params; expects `id`.
     */
    public function deleteMyRequest(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }

        $requestId = $params['id'] ?? '';
        if ($requestId === '') {
            return (new Response())->error(400, 'missing_request_id', 'Bad Request');
        }

        $existing = $this->manager->getRequestById($requestId);
        if ($existing === null || $existing['user_id'] !== $userId) {
            return (new Response())->error(404, 'request_not_found', 'Not Found');
        }

        $this->manager->deleteRequest($requestId);
        return (new Response())->status(204);
    }

    /**
     * `GET /api/v1/admin/requests` — admin queue. Defaults to pending-only.
     *
     * Supports `?status=pending|approved|available|rejected|all`.
     * Every arm here is the ADMIN view and stays deliberately unscoped
     * (S-hub-edge-04): the admin works the whole queue; the member-facing
     * scope lives only on the `/me` routes.
     *
     * `?page=` (0-based) and `?limit=` (clamped to 1..200) are the window
     * (S-edge-031) and are echoed in the envelope. The `all` arm used to be a
     * full-table read on every click; it now cannot exceed the page ceiling.
     *
     * @param array<string, string> $params Path params (unused).
     */
    public function listAdminRequests(Request $request, array $params): Response
    {
        $forbid = $this->requireAdmin($request);
        if ($forbid !== null) {
            return $forbid;
        }

        /** @var mixed $statusRaw */
        $statusRaw = $request->query['status'] ?? 'pending';
        $status = is_string($statusRaw) ? $statusRaw : 'pending';

        $page  = RequestManager::clampListPage(self::intQuery($request, 'page'));
        $limit = RequestManager::clampListLimit(self::intQuery($request, 'limit'));

        // Honour the advertised filter set: unknown values fall back to the
        // documented default (pending), every other value is executed truthfully
        // by the manager's whitelisted status lister.
        $requests = match ($status) {
            'pending'   => $this->manager->listPendingRequests(null, $page, $limit),
            'available' => $this->manager->listAvailableRequests(null, $page, $limit),
            'approved', 'rejected', 'all' => $this->manager->listRequestsByStatus($status, $page, $limit),
            default     => $this->manager->listPendingRequests(null, $page, $limit),
        };

        return (new Response())->json([
            'requests' => $requests,
            'count'    => count($requests),
            'page'     => $page,
            'limit'    => $limit,
        ]);
    }

    /**
     * `POST /api/v1/admin/requests/{id}/approve` — admin approves a request.
     * Triggers the Sonarr/Radarr add via the underlying manager.
     *
     * @param array<string, string> $params Path params; expects `id`.
     */
    public function approveRequest(Request $request, array $params): Response
    {
        $forbid = $this->requireAdmin($request);
        if ($forbid !== null) {
            return $forbid;
        }

        $requestId = $params['id'] ?? '';
        if ($requestId === '') {
            return (new Response())->error(400, 'missing_request_id', 'Bad Request');
        }

        $existing = $this->manager->getRequestById($requestId);
        if ($existing === null) {
            return (new Response())->error(404, 'request_not_found', 'Not Found');
        }

        $outcome = $this->manager->approveRequest($requestId);
        if ($outcome !== RequestTransitionResult::Applied) {
            // Review hub__webux #1 (SH-075): the arms were one conflated 500
            // blaming the *arr backend for every false. Now each world speaks
            // for itself on a truthful status, riding ONLY the registered
            // codes (the @phlix/contracts registry is frozen — ErrorCodes-
            // ContractTest law — so the conflict reuses approve_failed with
            // the human sentence on error/message per the MemberErrorProse
            // shape; the 500 survives for the genuine backend refusal, where
            // the Radarr/Sonarr blame is finally true).
            return match ($outcome) {
                RequestTransitionResult::NotPending => (new Response())->error(
                    409,
                    'approve_failed',
                    'This request was already approved or denied',
                    ['message' => 'This request was already approved or denied'],
                ),
                RequestTransitionResult::NotFound => (new Response())->error(404, 'request_not_found', 'Not Found'),
                default => (new Response())->error(
                    500,
                    'approve_failed',
                    'Internal Server Error',
                    ['message' => 'Failed to approve the request. Check the Radarr/Sonarr configuration'],
                ),
            };
        }

        $this->audit->logAdminAction(
            $request->userId ?? '',
            'request.approve',
            $requestId,
            ['target_user_id' => $existing['user_id']],
        );
        $this->notification->notifyApproved($existing['user_id'], $existing['title'], $requestId);

        return (new Response())->json([
            'message'    => 'Request approved successfully.',
            'request_id' => $requestId,
        ]);
    }

    /**
     * `POST /api/v1/admin/requests/{id}/deny` — admin denies a request.
     *
     * @param array<string, string> $params Path params; expects `id`.
     */
    public function denyRequest(Request $request, array $params): Response
    {
        $forbid = $this->requireAdmin($request);
        if ($forbid !== null) {
            return $forbid;
        }

        $requestId = $params['id'] ?? '';
        if ($requestId === '') {
            return (new Response())->error(400, 'missing_request_id', 'Bad Request');
        }

        $existing = $this->manager->getRequestById($requestId);
        if ($existing === null) {
            return (new Response())->error(404, 'request_not_found', 'Not Found');
        }

        $body = $request->body;
        /** @var mixed $reasonRaw */
        $reasonRaw = $body['reason'] ?? '';
        $reason = is_string($reasonRaw) ? $reasonRaw : '';

        $outcome = $this->manager->rejectRequest($requestId, $reason);
        if ($outcome !== RequestTransitionResult::Applied) {
            // Review hub__webux #1 (SH-075), deny half — "worse" because the
            // frame carried no human sentence at all while the pinned client
            // renders `error` first. The conditional UPDATE is the whole
            // operation, so losing it is a state conflict, never a server
            // crash: 409 with the sentence on BOTH fields (the Failed arm
            // below is structurally unreachable for deny — rejectRequest
            // documents that it never returns it — kept as the fail-loud
            // default so a future side-effect limb cannot silently 409).
            return match ($outcome) {
                RequestTransitionResult::NotPending => (new Response())->error(
                    409,
                    'deny_failed',
                    'This request was already approved or denied',
                    ['message' => 'This request was already approved or denied'],
                ),
                RequestTransitionResult::NotFound => (new Response())->error(404, 'request_not_found', 'Not Found'),
                default => (new Response())->error(
                    500,
                    'deny_failed',
                    'Failed to deny the request. Try again',
                    ['message' => 'Failed to deny the request. Try again'],
                ),
            };
        }

        $this->audit->logAdminAction(
            $request->userId ?? '',
            'request.deny',
            $requestId,
            ['target_user_id' => $existing['user_id'], 'reason' => $reason],
        );
        $this->notification->notifyRejected($existing['user_id'], $existing['title'], $reason, $requestId);

        return (new Response())->json([
            'message'    => 'Request denied successfully.',
            'request_id' => $requestId,
        ]);
    }

    /**
     * Verify the caller is an admin; return a 403 Response when not.
     */
    private function requireAdmin(Request $request): ?Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::unauthorized();
        }
        $admin = $this->users->findAdminById($userId);
        if ($admin === null) {
            $this->audit->logPermissionDenied($userId, 'admin.requests', $request->method);
            return (new Response())->error(403, 'admin_required', 'Forbidden');
        }
        return null;
    }

    /**
     * Read one query parameter as an int, or null when it is absent or not
     * numeric (S-edge-031).
     *
     * Null — not zero — is the "not supplied" answer: 0 is a legitimate page
     * index, so a coercion of a junk value to 0 would silently re-read the
     * first page for a caller who mistyped `?page=`. The callers hand what
     * comes back to the manager's clamps, which treat null as the default.
     */
    private static function intQuery(Request $request, string $key): ?int
    {
        /** @var mixed $raw */
        $raw = $request->query[$key] ?? null;

        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * The S-hub-edge-36 poster_url admission law, arms in check order:
     *  1. character cap ({@see self::MAX_POSTER_URL_CHARS} — column truth,
     *     migrations/011:17) — cheapest arm first, so megabyte probes are
     *     convicted before any parsing happens;
     *  2. URL shape (filter_var — refuses bare prose and the single-slash
     *     `data:` spelling; raw non-ASCII also dies here, which is why the
     *     length arm only ever sees ASCII-clean measurements in practice);
     *  3. scheme allowlist ({@see self::ALLOWED_POSTER_URL_SCHEMES}) — the
     *     arm that convicts `data://…`, `ftp://…` and friends, which ARE
     *     shape-valid URLs but not renderable image sources.
     * Case is normalised for MATCHING only (an `HTTPS://` URL admits and is
     * stored VERBATIM — admission never mutates the value). A parse_url
     * failure or missing scheme denies from this defensive arm even though
     * both are unreachable past filter_var, mirroring the sibling's posture.
     */
    private static function isAdmissiblePosterUrl(string $url): bool
    {
        if (mb_strlen($url, 'UTF-8') > self::MAX_POSTER_URL_CHARS) {
            return false;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            return false;
        }

        return in_array(strtolower($scheme), self::ALLOWED_POSTER_URL_SCHEMES, true);
    }


    /**
     * The M-HUB-23 create budget: {@see \Phlix\Hub\Common\RateLimit\RateLimitProfiles::CLIENT_REQUEST_CREATE},
     * keyed on the AUTHENTICATED MEMBER (`client_request_create:<userId>`) —
     * user-keyed for the same reasons as the relay-token mint precedent
     * ({@see \Phlix\Hub\Http\Controllers\ClientRelayTokenController}): the
     * abuse vector is one attributable member pumping admin-queue rows.
     * A null limiter (hand-wired unit venue) behaves exactly pre-cure by
     * documented choice; the audit fires exactly once at the boundary
     * transition (`count === limit`), never on every over-budget request.
     */
    private function assertCreateBudget(string $userId): void
    {
        if ($this->createLimiter === null) {
            return;
        }

        $state = $this->createLimiter->hit('client_request_create:' . $userId);
        if (!$state->limited) {
            return;
        }

        if ($state->count === $state->limit) {
            $this->audit->logFailedAuth('request_create_rate_limited', ['user_id' => $userId]);
        }

        throw new RateLimitException(
            resetAt: $state->resetAt,
            remaining: 0,
        );
    }
}
