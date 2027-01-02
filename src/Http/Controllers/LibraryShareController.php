<?php

/**
 * Phlix hub component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Controllers;

use InvalidArgumentException;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Hub\LibraryShare;
use Phlix\Hub\Hub\LibrarySharingHandler;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\QuotaFrames;
use Phlix\Hub\Http\Response;

/**
 * API controller for library sharing endpoints.
 *
 * Every failure here is shown to a signed-in member in the portal, so every
 * envelope goes through {@see ControllerErrorFrames::memberError()} — human sentence in
 * `error`, registered machine code in `code`, `message` mirroring `error`.
 *
 * Share-create carries one law beyond the envelope family (S-edge-010,
 * findings phlix-hub-edge-010/-041): every refusal that could only have been
 * reached by LOOKING UP the submitted collaborator — absent account, the
 * self-grant hub-tunnel-040 fold, a server the caller does not hold, and any
 * handler-thrown 400 — answers ONE constant frame, 400 `invalid_request`
 * 'Request cannot be completed'. Before this fold the 404 `user_not_found`
 * arm told a member whether an email was registered, which is an account
 * enumeration oracle behind nothing but a login. The fold answers 400 rather
 * than 404 because ONE frame has to cover three different subjects at once —
 * an absent email, a server the caller does not hold, and a malformed
 * permission — and a 404 would assert about the request something the hub
 * has not established (the M-HUB-27 uniform-404 law hides one object's
 * existence; this arm must hide three, so it asserts none). The wire frame
 * is a CONTRACT CHANGE — clients that keyed on `user_not_found` here must
 * fall back to the sentence; that breaking is the fix. The probe is
 * additionally bounded by the DB-backed `client_share_create` budget keyed
 * userId+IP ({@see self::assertCreateBudget()}); the durable grant refusals
 * (`quota.exceeded`, `share_exists`) keep their discriminated frames — they
 * are statements about the CALLER's server, never about the submitted email.
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class LibraryShareController
{
    /**
     * The single share-create refusal sentence (S-edge-010). Constant by
     * construction: nothing from the handler — not an exception message, not
     * a driver error — may reach the wire on the folded arms (the edge-041
     * echo this step retires alongside the oracle).
     */
    public const string REFUSAL_SENTENCE = 'Request cannot be completed';

    /**
     * @param LibrarySharingHandler   $handler       Library sharing handler.
     * @param RateLimiterInterface|null $createLimiter CLIENT_SHARE_CREATE profile
     *        limiter (S-edge-010 email-enumeration budget, DB-backed and
     *        keyed userId+IP); null (hand-wired unit venue, unbooted pool)
     *        disables the budget — the pre-cure behavior. The container can
     *        never ship the null: PHP-DI skips defaulted constructor
     *        parameters, so the wiring is pinned at the DEFINITION level by
     *        {@see \Phlix\Hub\Tests\Unit\Http\Controllers\LibraryShareControllerTest::testCreateLimiterIsWiredToTheShareCreateProfile()}
     *        (the RequestCreateLimiterWiringTest precedent, kept inside this
     *        file so the step adds no test file to the duration-cache
     *        inventory).
     */
    public function __construct(
        private readonly LibrarySharingHandler $handler,
        private readonly ?RateLimiterInterface $createLimiter = null,
    ) {
    }

    /**
     * `POST /api/v1/me/shares` — create a new library share.
     */
    public function createShare(Request $request): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::memberError(401, 'auth.required', 'Sign in to share your libraries');
        }

        $body = $request->body;
        if ($body === []) {
            return ControllerErrorFrames::memberError(400, 'invalid_body', 'A request body is required');
        }

        /** @var mixed $email */
        $email = $body['collaborator_email'] ?? null;
        /** @var mixed $serverId */
        $serverId = $body['server_id'] ?? null;
        /** @var mixed $libraryId */
        $libraryId = $body['library_id'] ?? null;
        /** @var mixed $libraryName */
        $libraryName = $body['library_name'] ?? '';
        /** @var mixed $permission */
        $permission = $body['permission'] ?? LibraryShare::PERMISSION_READ;

        if (!is_string($email) || $email === '') {
            return ControllerErrorFrames::memberError(
                400,
                'missing_collaborator_email',
                'Enter the email address of the person you want to share with',
            );
        }

        if (!is_string($serverId) || $serverId === '') {
            return ControllerErrorFrames::memberError(
                400,
                'missing_server_id',
                'Select which server the library lives on',
            );
        }

        if (!is_string($libraryId) || $libraryId === '') {
            return ControllerErrorFrames::memberError(400, 'missing_library_id', 'Select which library to share');
        }

        if (!is_string($libraryName) || $libraryName === '') {
            return ControllerErrorFrames::memberError(400, 'missing_library_name', 'Give the shared library a name');
        }

        // S-edge-010: the budget is spent BEFORE the handler, so a probe that
        // never gets to the collaborator lookup still costs a bucket, and a
        // tripped bucket answers the central 429 without touching the DB at
        // all. Thrown outside the try/catch below: a limiter trip must never
        // fold into the constant refusal frame.
        $this->assertCreateBudget($request, $userId);

        try {
            $share = $this->handler->shareLibrary(
                ownerId: $userId,
                collaboratorEmail: $email,
                serverId: $serverId,
                libraryId: $libraryId,
                libraryName: $libraryName,
                permission: is_string($permission) ? $permission : LibraryShare::PERMISSION_READ,
            );

            return (new Response())->status(201)->json($share->toPayload());
        } catch (InvalidArgumentException $e) {
            $code = $e->getCode();
            // W5 share quota: discriminated by message before the generic 409
            // (share_exists) arm — both carry code 409.
            if ($e->getMessage() === 'SERVER_SHARE_CAP_REACHED') {
                // M-HUB-35: same discriminator law as the claim-cap frame —
                // which cap, and when it changes (removing a collaborator,
                // not the clock).
                return ControllerErrorFrames::memberError(
                    409,
                    'quota.exceeded',
                    QuotaFrames::COLLABORATORS_TEXT,
                    QuotaFrames::discriminator(QuotaFrames::KIND_COLLABORATORS, QuotaFrames::RESET_ON_RELEASE),
                );
            }
            // S-edge-010 (findings phlix-hub-edge-010/-041): the existence-
            // dependent arms fold into ONE constant frame.
            //   404 — absent collaborator, and the self-grant hub-tunnel-040
            //         fold (both throw the handler's single 'User not found');
            //   403 — a server the caller does not hold, unknown OR
            //         foreign-owned (the handler's single S-hub-edge-22 arm;
            //         the old `server.not_found` 404 fold told the same
            //         existence story this step exists to shut);
            //   400 — the handler's invalid-permission arm.
            // Every one of them is reachable only after the collaborator was
            // resolved, so any frame that DISCRIMINATES between them (or that
            // echoes the exception message, the edge-041 shape retired here)
            // is an email oracle. `user_not_found` and `not_server_owner`
            // stay registered in the contracts vocabulary and are no longer
            // emitted on this surface; the handler still distinguishes the
            // states internally. The durable refusals (quota, share_exists)
            // are statements about the caller's server and keep their
            // discriminated frames.
            if ($code === 404 || $code === 403 || $code === 400) {
                return ControllerErrorFrames::memberError(400, 'invalid_request', self::REFUSAL_SENTENCE);
            }
            if ($code === 409) {
                return ControllerErrorFrames::memberError(
                    409,
                    'share_exists',
                    'This library is already shared with that user',
                );
            }
            return ControllerErrorFrames::memberError(500, 'unknown_error', ControllerErrorFrames::GENERIC_PROBLEM);
        }
    }

    /**
     * `GET /api/v1/me/shares` — list outgoing and incoming shares.
     */
    public function listShares(Request $request): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::memberError(401, 'auth.required', 'Sign in to see your shares');
        }

        $outgoing = $this->handler->getSharesForOwner($userId);
        $incoming = $this->handler->getSharedWithMe($userId);

        return (new Response())->json([
            'outgoing' => array_map(fn (LibraryShare $s) => $s->toPayload(), $outgoing),
            'incoming' => array_map(fn ($dto) => $dto->toPayload(), $incoming),
        ]);
    }

    /**
     * `DELETE /api/v1/me/shares/{id}` — revoke a share.
     *
     * @param array<string, string> $params Route parameters including `id`.
     */
    public function deleteShare(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::memberError(401, 'auth.required', 'Sign in to remove a share');
        }

        $shareId = $params['id'] ?? '';
        if ($shareId === '') {
            return ControllerErrorFrames::memberError(400, 'missing_share_id', 'Select the share you want to remove');
        }

        try {
            $this->handler->revokeShare($userId, $shareId);
            return (new Response())->status(204);
        } catch (InvalidArgumentException $e) {
            $code = $e->getCode();
            // S-hub-edge-22 fix1: a foreign-owned share (handler 403) and an
            // unknown share (handler 404) answer ONE byte-identical frame — no
            // existence oracle (M-HUB-27 law; see createShare). Internally the
            // handler still distinguishes them; `not_share_owner` stays registered.
            if ($code === 404 || $code === 403) {
                return ControllerErrorFrames::memberError(404, 'share_not_found', 'That share no longer exists');
            }
            return ControllerErrorFrames::memberError(500, 'unknown_error', ControllerErrorFrames::GENERIC_PROBLEM);
        }
    }

    /**
     * `PATCH /api/v1/me/shares/{id}` — update share permission.
     *
     * @param array<string, string> $params Route parameters including `id`.
     */
    public function updateShare(Request $request, array $params): Response
    {
        $userId = ControllerRequests::authenticatedUserId($request);
        if ($userId === null) {
            return ControllerErrorFrames::memberError(401, 'auth.required', 'Sign in to update a share');
        }

        $shareId = $params['id'] ?? '';
        if ($shareId === '') {
            return ControllerErrorFrames::memberError(400, 'missing_share_id', 'Select the share you want to change');
        }

        $body = $request->body;
        if ($body === []) {
            return ControllerErrorFrames::memberError(400, 'invalid_body', 'A request body is required');
        }

        /** @var mixed $permission */
        $permission = $body['permission'] ?? null;
        if (!is_string($permission)) {
            return ControllerErrorFrames::memberError(
                400,
                'missing_permission',
                'Choose a permission level for this share',
            );
        }

        try {
            $this->handler->updateSharePermission($userId, $shareId, $permission);
            $updatedShare = $this->handler->getShareById($shareId);
            return (new Response())->json($updatedShare?->toPayload() ?? []);
        } catch (InvalidArgumentException $e) {
            $code = $e->getCode();
            // S-hub-edge-22 fix1: same one-frame law as deleteShare (see there).
            if ($code === 404 || $code === 403) {
                return ControllerErrorFrames::memberError(404, 'share_not_found', 'That share no longer exists');
            }
            if ($code === 400) {
                // S-edge-010 (finding phlix-hub-edge-041): constant message.
                // The handler validates the permission BEFORE any lookup on
                // this surface, so the arm carries no oracle — but passing
                // `$e->getMessage()` to the wire was one future throw-message
                // away from an internals disclosure, which is the shape this
                // step retires. `invalid_permission` stays the registered
                // code; the sentence is the same one the absent-value guard
                // above already speaks.
                return ControllerErrorFrames::memberError(
                    400,
                    'invalid_permission',
                    'Choose a permission level for this share',
                );
            }
            return ControllerErrorFrames::memberError(500, 'unknown_error', ControllerErrorFrames::GENERIC_PROBLEM);
        }
    }

    /**
     * Consume one unit of this member's share-create probe budget
     * (S-edge-010, finding phlix-hub-edge-010).
     *
     * Keyed on the COMPOSITE the seat names — `client_share_create:<userId>:
     * <trusted client ip>` — through the DB-backed
     * {@see \Phlix\Hub\Common\RateLimit\DbRateLimiter} profile registered as
     * {@see \Phlix\Hub\Common\RateLimit\RateLimitProfiles::CLIENT_SHARE_CREATE},
     * so the budget is ONE counter across every HTTP worker (the fold makes
     * the refusals silent; this makes them expensive to collect, which is
     * what an enumeration is). The IP half is resolved through
     * {@see Request::getTrustedClientIp()} — the raw peer under the managed
     * install is the HAProxy loopback, so keying on it would collapse every
     * household into one bucket (the sibling-limiter law).
     *
     * Honest limit of the composite: a botnet that rotates source addresses
     * refills its per-(user,ip) budget, and the seat names this one key —
     * the two-leg account+fingerprint pattern LOGIN documents
     * ({@see \Phlix\Hub\Common\RateLimit\RateLimitProfiles::LOGIN_ACCOUNT_KEY_PREFIX})
     * is the deliberate follow-up, not this step's claim. What the composite
     * does bound is a single member's grind from a single exit, and every
     * probe's DB cost.
     *
     * A null limiter (hand-wired unit venue) behaves exactly pre-cure by
     * documented choice. The trip throws the central {@see RateLimitException}
     * — mapped to the canonical 429 by {@see \Phlix\Hub\Application}, whose
     * envelope the route already documents; no new wire code.
     */
    private function assertCreateBudget(Request $request, string $userId): void
    {
        if ($this->createLimiter === null) {
            return;
        }

        $ip = $request->getTrustedClientIp() ?: 'unknown';

        $state = $this->createLimiter->hit('client_share_create:' . $userId . ':' . $ip);
        if (!$state->limited) {
            return;
        }

        throw new RateLimitException(
            resetAt: $state->resetAt,
            remaining: 0,
        );
    }
}
