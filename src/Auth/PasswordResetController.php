<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use InvalidArgumentException;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;

/**
 * Self-service password recovery, Phase 1 (finding phlix-hub-once-064):
 * the public two-leg token flow that closes the "forgot password → ask an
 * admin" gap.
 *
 *  - `POST /api/v1/auth/password/forgot` — body `{email}`. Mints a reset
 *    token for the account when one exists. The response is the SAME
 *    byte-identical `{message}` ack whether or not the address matches a
 *    user — no enumeration oracle (the same posture login collapses to one
 *    message). Phase 1 has no mail transport: the minted secret's only outlet
 *    is the 0600 one-time hand-off file AuthManager writes under the data path
 *    (finding phlix-hub-edge-052), and the auth log line carries just its
 *    SHA-256 fingerprint plus that file's path (finding phlix-hub-once-009) —
 *    nothing on this response ever carries the token, so the admin path
 *    (`POST /api/v1/admin/users/{id}/reset-password`) stays the everyday
 *    recovery door documented in the README FAQ.
 *  - `POST /api/v1/auth/password/reset` — body `{token, password}`. Spends
 *    the token (single-use, TTL) and rotates the secret, then retires the
 *    account's remaining tokens and device sessions.
 *
 * Both legs are PUBLIC by necessity (the caller has lost their credential)
 * and ride the per-IP login budget for exactly that reason — see
 * AuthManager::requestPasswordReset()/completePasswordReset() for who
 * consumes the budget and who does not.
 *
 * Failure mapping (zero new wire codes; every code below is in the
 * contracts vocab, used by the login/signup siblings):
 *
 *  - absent/blank fields   → 400 `auth.missing_credentials`
 *    (AuthController::signupJson shape);
 *  - bad/expired/spent token → 401 `auth.invalid_credentials`
 *    (loginJson frame; one collapsed message, never a token-state oracle);
 *  - weak new secret       → 400 `validation_failed`
 *    (signupJson frame; policy prose is public knowledge from /register);
 *  - login budget spent    → 429 `rate_limited` + `Retry-After`
 *    + the exact-wait `message` sentence (AuthController::rateLimited()).
 *
 * Success on the confirm leg is the same `{message}` JSON shape as the
 * authenticated change (UserPasswordController) — the flow converges on one
 * sentence whatever the entry door was.
 *
 * Lives in the Auth namespace (not Http\Controllers) because it is one of
 * the PasswordReset* deliverable files and its whole vocabulary is the
 * auth surface it fronts; routing registration is Application's job.
 *
 * @package Phlix\Hub\Auth
 */
final class PasswordResetController
{
    /**
     * The one response the forgot leg can ever produce (200). Byte-identical
     * for known and unknown addresses alike — pinned by tests.
     */
    public const string FORGOT_ACK = 'If that account exists, a password reset has been initiated.';

    public function __construct(
        private readonly AuthManager $auth,
    ) {
    }

    /**
     * `POST /api/v1/auth/password/forgot` — start a recovery for an email.
     */
    public function forgot(Request $request): Response
    {
        $email = trim(ControllerRequests::stringField($request, 'email'));
        if ($email === '') {
            return ControllerErrorFrames::errorFrame(
                400,
                'auth.missing_credentials',
                'Email is required',
            );
        }

        try {
            $this->auth->requestPasswordReset(
                $email,
                // Trusted-proxy-aware real client IP — the same key the
                // login limiter buckets on (mirrors changePassword's caller).
                $request->getTrustedClientIp() ?: 'unknown',
            );
        } catch (RateLimitException $e) {
            return self::rateLimited($e);
        }

        // Returned whatever the account situation was: a live token was
        // minted (raw secret never surfaces on the wire — it rides only the
        // 0600 hand-off file, and just its fingerprint the log line), or the
        // unknown address collapsed into the identical ack after burning one
        // login-budget unit.
        return (new Response())->json([
            'message' => self::FORGOT_ACK,
        ]);
    }

    /**
     * `POST /api/v1/auth/password/reset` — spend a token, set the new secret.
     */
    public function reset(Request $request): Response
    {
        $token = trim(ControllerRequests::stringField($request, 'token'));
        // Password is NOT trimmed: a secret's leading/trailing space is part
        // of the secret (same posture as the register/change legs).
        $password = ControllerRequests::stringField($request, 'password');
        if ($token === '' || $password === '') {
            return ControllerErrorFrames::errorFrame(
                400,
                'auth.missing_credentials',
                'Token and password are required',
            );
        }

        try {
            $this->auth->completePasswordReset(
                $token,
                $password,
                $request->getTrustedClientIp() ?: 'unknown',
            );
        } catch (RateLimitException $e) {
            // Precede the failure arms so a budget trip maps to 429 +
            // Retry-After, never a misleading 400/401 (loginJson :153-156).
            return self::rateLimited($e);
        } catch (PasswordResetInvalidException $e) {
            // Distinct type: 401 invalid_credentials, never folded into the
            // policy 400 below (no token-state oracle, no status-code oracle).
            return ControllerErrorFrames::errorFrame(401, 'auth.invalid_credentials', $e->getMessage());
        } catch (InvalidArgumentException $e) {
            return ControllerErrorFrames::errorFrame(400, 'validation_failed', $e->getMessage());
        }

        return (new Response())->json([
            'message' => 'Password updated successfully',
        ]);
    }

    /**
     * Shared 429 envelope — the same frame as AuthController::rateLimited():
     * status + Retry-After + `{error, code}` plus the human `message`
     * sentence (HUB-19). The sentence is composed from the SAME number the
     * header carries via {@see RateLimitException::retryAfterMessage()}, so
     * the Security page can show the exact wait instead of guessing one.
     * Wire-additive: `error`/`code` are unchanged for existing readers.
     */
    private static function rateLimited(RateLimitException $e): Response
    {
        $retryAfter = $e->retryAfterSeconds();

        return Response::rateLimited($retryAfter, [
            'message' => RateLimitException::retryAfterMessage($retryAfter),
        ]);
    }
}
