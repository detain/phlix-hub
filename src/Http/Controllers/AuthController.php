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
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\SignupsDisabledException;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Hub\CookiePolicy;
use Phlix\Hub\Http\ControllerErrorFrames;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Middleware\CsrfOriginGuard;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Shared\Events\Auth\UserLoggedOut;

/**
 * HTTP handlers for the JSON auth endpoints under `/api/v1/auth/*`
 * (register/signup, login, logout, refresh). The legacy form-driven SSR
 * routes (`POST /signup|/login|/logout`) have been retired with the Smarty
 * UI — the Vue SPA posts to these JSON endpoints.
 *
 * CP-011 (COOKIE-DESIGN.md §4.2, owner ruling CD-8a hub parity): the hub's
 * deleted cookie half is RE-INTRODUCED on a policy seam. signup/login/refresh
 * DUAL-EMIT for browser-class requests on a §2.4-eligible scheme — the
 * body-token envelope stays byte-identical and the `phlix_hub_token` /
 * `phlix_hub_refresh` HttpOnly pair rides as an ADDITIVE Set-Cookie; logout
 * clears both names; device-class requests (X-Phlix-Device-Type marker,
 * foreign/webview Origin, or no browser signal at all) keep today's
 * bearer-only wire byte-for-byte and NEVER receive a Set-Cookie. Every
 * issuance decision consults the ONE {@see CookiePolicy} seam — there is no
 * second minter in this repo (guarded by CookiePolicyWiringGuardTest).
 * CP-012 (COOKIE-DESIGN §2.5/§4.2) completes the pair: the two routes here
 * that accept cookie as a CREDENTIAL source — refresh and logout — run
 * WITHOUT AuthMiddleware, so each applies the {@see CsrfOriginGuard} to its
 * own cookie-SOURCED arm (body token present = body lineage = ungated, the
 * precedence CP-011 shipped; cookie sole-source = cookie lineage = gated)
 * BEFORE any rotation or revocation side effect. Login/signup are the §5
 * issuance exemption — a fresh response fixes nothing — and stay ungated.
 *
 * Every failure frame carries the machine-readable `code` field on the
 * contract-registered vocabulary (`auth.missing_credentials`,
 * `auth.invalid_credentials`, `auth.invalid_token`, `auth.signups_disabled`,
 * `validation_failed`, `rate_limited`) via {@see Response::error()}, while
 * the pre-existing human text is kept in both `error` and the legacy
 * `message` key so no current reader loses its string.
 *
 * Decision: this class is invokable as a dispatcher-style controller —
 * it inspects {@see Request::$method} and {@see Request::$path} so the
 * existing {@see \Phlix\Hub\Http\Router} signature stays minimal. Future
 * phases that need finer-grained route → method dispatch can split this
 * into per-action invokables.
 *
 * @package Phlix\Hub\Http\Controllers
 */
final class AuthController
{
    /**
     * The ONE user-visible sentence every signup domain rejection answers
     * with (S-hub-edge-21): deliberately carries no field name, no reason,
     * and no hint about which submitted identity collided — those details
     * exist only in the auth-channel log line the catch arm writes.
     */
    public const SIGNUP_REJECTED_MESSAGE =
        'The submitted registration could not be completed. Please check the details and try again.';

    /** The one auth-cookie policy seam (see class docblock). */
    private CookiePolicy $cookiePolicy;

    /**
     * @param AuthManager       $auth           Orchestrator.
     * @param CookiePolicy|null $cookiePolicy   Auth-cookie policy; null builds
     *        a default one whose settings arrive through the canonical
     *        HubSettingsResolvers live-read idiom (unit tests and the
     *        degraded no-pool boot then behave exactly like every pre-cookie
     *        release: enabled-default, env-only insecure). Wired in
     *        HttpServicesProvider; the same singleton serves attach, classify
     *        and clear so the three can never disagree.
     */
    public function __construct(
        private readonly AuthManager $auth,
        ?CookiePolicy $cookiePolicy = null,
    ) {
        $this->cookiePolicy = $cookiePolicy ?? new CookiePolicy();
    }

    /**
     * Router entry point. Dispatches to the matching action based on
     * `$request->method` + `$request->path`.
     */
    public function __invoke(Request $request): Response
    {
        return match ([$request->method, $request->path]) {
            // `/register` is the canonical JSON signup path used by the shared
            // @phlix/ui SPA (and phlix-server); `/signup` is kept as an alias.
            ['POST', '/api/v1/auth/register'] => $this->signupJson($request),
            ['POST', '/api/v1/auth/signup'] => $this->signupJson($request),
            ['POST', '/api/v1/auth/login']  => $this->loginJson($request),
            ['POST', '/api/v1/auth/logout'] => $this->logoutJson($request),
            ['POST', '/api/v1/auth/refresh']=> $this->refreshJson($request),
            // R-HUB-W2-C1: the second prose-only 404 the contracts v0.5.5
            // mint registered `not_found` for — now speaks the unified
            // member-facing envelope (machine word in `code`, one sentence
            // co-mirrored in error/message), companion of Router::notFound().
            default => ControllerErrorFrames::errorFrame(404, 'not_found', 'The requested resource was not found'),
        };
    }

    /**
     * JSON signup endpoint. Body: `{username, email, password}`.
     *
     * Failure mapping: absent fields → 400 `auth.missing_credentials`;
     * registrations closed → 403 `auth.signups_disabled`; over the signup
     * budget → 429 `rate_limited`; everything the domain rejected (length,
     * format, already-taken) → 400 `validation_failed` carrying the constant
     * {@see self::SIGNUP_REJECTED_MESSAGE} copy — the specific reason rides
     * log-side on the auth channel only, never on the wire (S-hub-edge-21:
     * a taken username and a taken email must be byte-indistinguishable to
     * the caller, closing the account-enumeration oracle).
     */
    public function signupJson(Request $request): Response
    {
        $username = ControllerRequests::stringField($request, 'username');
        $email = ControllerRequests::stringField($request, 'email');
        $password = ControllerRequests::stringField($request, 'password');
        if ($username === '' || $email === '' || $password === '') {
            return ControllerErrorFrames::errorFrame(
                400,
                'auth.missing_credentials',
                'username, email and password are required',
            );
        }

        try {
            $result = $this->auth->register(
                $username,
                $email,
                $password,
                // Trusted-proxy-aware real client IP — the signup limiter
                // buckets on it exactly like the login limiter does (never
                // the raw HAProxy loopback peer).
                $request->getTrustedClientIp() ?: 'unknown',
            );
            $response = self::tokenResponse($result, 201);
            if ($this->classifyRequest($request) === CookiePolicy::MODE_COOKIE) {
                $this->attachAuthCookies($response, $result);
            }

            return $response;
        } catch (SignupsDisabledException $e) {
            return ControllerErrorFrames::errorFrame(403, 'auth.signups_disabled', $e->getMessage());
        } catch (RateLimitException $e) {
            // Before InvalidArgumentException: a budget trip is 429, not 400.
            return self::rateLimited($e);
        } catch (InvalidArgumentException $e) {
            // S-hub-edge-21 (phlix-hub-edge-024): the signup domain rejects a
            // request for several reasons and two of them (taken username,
            // taken email) identify an EXISTING account. Echoing the specific
            // prose let a prober turn any signup failure into an enumeration
            // oracle. The reason is kept log-side on the auth channel — the
            // wire answer is one constant frame for every domain rejection,
            // so taken-username vs taken-email vs any other rejection are
            // byte-identical to the caller.
            LoggerFactory::get(LogChannels::AUTH)->warning('Signup rejected', [
                'reason'   => $e->getMessage(),
                'username' => $username,
            ]);

            return ControllerErrorFrames::errorFrame(400, 'validation_failed', self::SIGNUP_REJECTED_MESSAGE);
        }
    }

    /**
     * JSON login endpoint. Body: `{username|email, password}`.
     *
     * Failure mapping: absent fields → 400 `auth.missing_credentials`;
     * over the login budget → 429 `rate_limited`; credentials that simply do
     * not match (unknown account, wrong password — indistinguishable by
     * design) → 401 `auth.invalid_credentials`.
     */
    public function loginJson(Request $request): Response
    {
        $identifier = ControllerRequests::stringField($request, 'username');
        if ($identifier === '') {
            $identifier = ControllerRequests::stringField($request, 'email');
        }
        $password = ControllerRequests::stringField($request, 'password');
        if ($identifier === '' || $password === '') {
            return ControllerErrorFrames::errorFrame(
                400,
                'auth.missing_credentials',
                'username (or email) and password are required',
            );
        }

        try {
            $result = $this->auth->login(
                $identifier,
                $password,
                // Trusted-proxy-aware real client IP — NOT the raw peer, which is
                // the HAProxy loopback address for every login and would collapse
                // the limiter into one global bucket (mirrors SV-4.15).
                $request->getTrustedClientIp() ?: 'unknown',
                self::deviceId($request),
            );
            $response = self::tokenResponse($result, 200);
            if ($this->classifyRequest($request) === CookiePolicy::MODE_COOKIE) {
                $this->attachAuthCookies($response, $result);
            }

            return $response;
        } catch (RateLimitException $e) {
            // Precede the InvalidArgumentException 401 so a limiter trip maps
            // to 429 + Retry-After rather than a misleading 401.
            return self::rateLimited($e);
        } catch (InvalidArgumentException $e) {
            return ControllerErrorFrames::errorFrame(401, 'auth.invalid_credentials', $e->getMessage());
        }
    }

    /**
     * F-17: the signup/login/refresh success arms all assemble the same
     * six-key token envelope; only the status differs. One builder owns the
     * key order — the cookie-custody leg is per-call-site policy and stays
     * with the caller.
     *
     * @param array<string, mixed> $result
     */
    private static function tokenResponse(array $result, int $status): Response
    {
        return (new Response())->json([
            'access_token'  => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'token_type'    => $result['token_type'],
            'expires_in'    => $result['expires_in'],
            'user'          => $result['user'],
            'claims'        => $result['claims'],
        ], $status);
    }

    /**
     * Build the shared 429 rate-limit envelope. The status, the `Retry-After`
     * header and the machine `code: 'rate_limited'` match the central mapping
     * in {@see \Phlix\Hub\Application::rateLimitResponse()}; on top of that
     * pair this local frame also carries the human `message` sentence, which
     * is this class's own house law ({@see ControllerErrorFrames::errorFrame()}
     * sentences every
     * code, and the test-suite header names it) — an auth throttle in front
     * of a person must never be a bare machine frame. Wire-ADDITIVE against
     * the central `{error, code}` shape: legacy readers are untouched, no
     * new code. Kept local so auth trips never fall through to the generic
     * 401/400/500 paths above.
     */
    private static function rateLimited(RateLimitException $e): Response
    {
        $retryAfter = $e->retryAfterSeconds();

        return Response::rateLimited($retryAfter, [
            'message' => RateLimitException::retryAfterMessage($retryAfter),
        ]);
    }

    /**
     * JSON logout endpoint. Answers 204 No Content on every accepted arm
     * (body bytes: none — the status is the entire contract; the clear rides
     * as additive Set-Cookie headers). CP-012 adds the ONE refusal this
     * endpoint can now give: a cookie-SOURCED logout whose Origin does not
     * name this host answers the shared 403 `csrf.invalid_origin` frame
     * BEFORE any revocation — a rejected cross-site logout is not a logout,
     * so neither the `jti` revoke nor the jar clear runs behind it.
     *
     * The auth routes run WITHOUT {@see AuthMiddleware} (a logged-out client
     * must be able to call it), so `$request->userId` is normally empty here —
     * the refresh JWT in the body is what identifies the lineage being cut.
     * CP-011: when the body carries no token, the `phlix_hub_refresh` cookie
     * is the SECOND lineage source (a cookie-mode SPA stops sending the body
     * token; the holder of the JWT is the owner either way — the same
     * validation gates both). When the caller presents one,
     * {@see AuthManager::logout()} validates it, revokes its `jti` AND kills
     * the session family the token names (identity-002: the logged-out
     * device's access JWTs stop authenticating at once, its sibling refresh
     * tokens stop rotating, and a within-grace replay cannot mint a fresh
     * pair behind the logout), then uses
     * the signed `sub` for the audit trail; this finally makes the spec's
     * "invalidates the refresh token" promise true for cookie clients too.
     * Both cookie names are cleared on every ACCEPTED logout, NOT gated by the
     * master switch (§4.2 re-introduction law; {@see self::clearAuthCookies()}
     * carries the rationale).
     */
    public function logoutJson(Request $request): Response
    {
        $userId = $request->userId ?? '';
        [$refreshToken, $fromCookie] = self::resolveRefreshToken($request);

        // CP-012: gate the cookie lineage BEFORE any revocation or jar clear.
        // A body-presented token is body lineage (CP-011 precedence) and is
        // never touched; a credential-less request carries no lineage to
        // defend and keeps its idempotent clear. The guard frame is not a
        // logout — no revocation strikes, no Set-Cookie ride.
        if ($fromCookie) {
            $rejected = CsrfOriginGuard::enforce($request);
            if ($rejected !== null) {
                return $rejected;
            }
        }

        if ($userId !== '' || $refreshToken !== '') {
            $this->auth->logout(
                $userId,
                $request->getTrustedClientIp() ?: 'unknown',
                UserLoggedOut::REASON_EXPLICIT,
                $refreshToken,
            );
        }
        $response = (new Response())->status(204);

        return $this->clearAuthCookies($response);
    }

    /**
     * JSON refresh endpoint. Body: `{refresh_token}` takes PRECEDENCE; when
     * the body carries none, the `phlix_hub_refresh` cookie is consulted
     * (CP-011 dual-carrier law, the hub twin of the server's /auth/refresh —
     * body precedence keeps every legacy bearer client byte-identical).
     * On success the rotated pair dual-emits under the same classifyRequest
     * policy as login: cookie-class responses carry the fresh HttpOnly pair,
     * device-class responses carry NONE (the pre-CP-011 hub never attached
     * cookies at all; the ui/mobile refresh flows stay byte-ident).
     *
     * Failure mapping: absent token (body AND cookie) → 400
     * `auth.missing_credentials`; a COOKIE-sourced token whose Origin does
     * not name this host → the CP-012 403 `csrf.invalid_origin` frame before
     * the rotation runs (body-sourced callers are never guarded — CP-011
     * precedence); a token that fails any of the three refresh gates
     * (cryptographic, revoked, user-gone) → 401 `auth.invalid_token`,
     * deliberately not distinguishing which gate fired.
     */
    public function refreshJson(Request $request): Response
    {
        [$token, $fromCookie] = self::resolveRefreshToken($request);
        if ($token === '') {
            return ControllerErrorFrames::errorFrame(400, 'auth.missing_credentials', 'refresh_token is required');
        }

        // CP-012: cookie-sourced rotation is the one lineage the Origin guard
        // owns here (body token = body lineage, CP-011 precedence, ungated).
        // The guard runs BEFORE auth->refresh() so a refusal can never burn,
        // rotate or re-issue anything — the 403 frame carries no Set-Cookie.
        if ($fromCookie) {
            $rejected = CsrfOriginGuard::enforce($request);
            if ($rejected !== null) {
                return $rejected;
            }
        }

        try {
            $result = $this->auth->refresh($token);
            $response = self::tokenResponse($result, 200);
            if ($this->classifyRequest($request) === CookiePolicy::MODE_COOKIE) {
                $this->attachAuthCookies($response, $result);
            }

            return $response;
        } catch (InvalidArgumentException $e) {
            return ControllerErrorFrames::errorFrame(401, 'auth.invalid_token', $e->getMessage());
        }
    }

    /**
     * GET /api/v1/auth/sessions — the caller's live device families
     * (CP-029 / D-1a, hub twin of the server's list endpoint).
     *
     * Rows come straight from {@see AuthManager::listTokenSessions()} (the
     * store's newest-activity-first order is the published order); the
     * `current` flag is computed HERE from {@see Request::$tokenSessionId} —
     * the family that authenticated THIS request — because only the HTTP
     * layer knows which family is "me right now". A request authenticated by
     * a pre-055 (claim-less) credential simply has no current row; an
     * unwired store answers the honest empty list, never an error.
     */
    public function listTokenSessions(Request $request): Response
    {
        $sessions = $this->auth->listTokenSessions($request->userId ?? '');
        $currentSessionId = $request->tokenSessionId ?? '';

        foreach ($sessions as $index => $session) {
            $sessions[$index]['current'] = $currentSessionId !== ''
                && $session['id'] === $currentSessionId;
        }

        return (new Response())->json(['sessions' => $sessions], 200);
    }

    /**
     * DELETE /api/v1/auth/sessions/{id} — end exactly ONE of the caller's
     * device families (per-device sign-out; the family's tokens stop passing
     * every auth seam within the current request, nothing else is touched).
     *
     * Foreign and unknown ids answer the SAME frame — one 404, never a 403
     * ownership oracle ({@see AuthManager::revokeTokenSession()} carries that
     * gate before anything is written). Revoking an OWNED family that is
     * already revoked is an idempotent 204 (the server twin's semantics).
     * The 404 reuses the contract-registered `not_found` word — zero new
     * wire codes; no cookie clears here: the family's own credential dies on
     * its next request, which is the whole capability.
     *
     * @param array<string, mixed> $params route path params (the `{id}` segment)
     */
    public function revokeTokenSession(Request $request, array $params = []): Response
    {
        /** @var mixed $rawId — route params are an untyped string map at this boundary */
        $rawId = $params['id'] ?? '';
        $sessionId = is_string($rawId) ? $rawId : '';
        $revoked = $this->auth->revokeTokenSession($request->userId ?? '', $sessionId);

        if (!$revoked) {
            return ControllerErrorFrames::errorFrame(404, 'not_found', 'Session not found');
        }

        return (new Response())->status(204);
    }

    /**
     * CP-011/CP-012 shared credential resolver for the two auth legs that
     * accept cookies: the body `refresh_token` takes PRECEDENCE (a presented
     * artifact is body lineage — every legacy native wire stays ungated),
     * and only the cookie as SOLE source marks the request cookie-lineage
     * (the second return flag) — the lineage the Origin guard owns.
     *
     * @return array{0: string, 1: bool} [token, sourced-from-cookie]
     */
    private static function resolveRefreshToken(Request $request): array
    {
        $body = ControllerRequests::stringField($request, 'refresh_token');
        if ($body !== '') {
            return [$body, false];
        }

        $cookie = $request->getCookie(CookiePolicy::REFRESH_COOKIE) ?? '';

        return [$cookie, $cookie !== ''];
    }

    /**
     * CP-011 (COOKIE-DESIGN §2.1/§2.4 + shared schema 2683579): the
     * per-request custody classification deciding whether Set-Cookie may ride
     * this response at all. MODE_COOKIE only when ALL of: the request is
     * browser-class (§2.1: no device marker, and either a same-site http(s)
     * Origin or `Sec-Fetch-Site: same-origin` — the hub has no form-era limb,
     * its SSR UI is gone), the `auth.cookie.enabled` master switch is not
     * false, and the §2.4 scheme law holds (https per the first
     * X-Forwarded-Proto hop (trusted-proxy-gated per S-hub-edge-11: an
     * untrusted peer's proto header is treated as absent), localhost Host,
     * or the explicit insecure
     * override — which also drops the Secure attribute downstream, so there
     * is never a cookie flagged `Secure` that a plain-HTTP browser would
     * silently discard). Side-effect-free and per-request: resident workers
     * must never carry a custody decision from one client to the next.
     *
     * @see CookiePolicy for the primitive decisions (pure over header values).
     */
    private function classifyRequest(Request $request): string
    {
        $mode = $this->cookiePolicy->custodyMode(
            $request->getHeader('X-Phlix-Device-Type'),
            $request->getHeader('Origin'),
            $request->getHeader('Host'),
            $request->getHeader('Sec-Fetch-Site'),
        );

        if ($mode !== CookiePolicy::MODE_COOKIE) {
            return CookiePolicy::MODE_BEARER;
        }

        if (!$this->cookiePolicy->cookieModeEnabled()) {
            return CookiePolicy::MODE_BEARER;
        }

        $forwardedProto = $request->getTrustedForwardedProto();
        $hostHeader = $request->getHeader('Host');
        if (!$this->cookiePolicy->schemeEligible($forwardedProto, $hostHeader)) {
            return CookiePolicy::MODE_BEARER;
        }

        return CookiePolicy::MODE_COOKIE;
    }

    /**
     * Queue the access + refresh auth cookies onto a response.
     *
     * Single source of truth for the hub auth-cookie attributes: HttpOnly so
     * XSS can't read them, SameSite=Lax so top-level navigations still carry
     * them, Secure per the policy (never a silent downgrade). The access
     * cookie expires alongside its JWT (`expires_in` from the auth payload —
     * the same {@see AuthManager} that minted it backs the fallback), the
     * refresh cookie's lifetime is `authManager->refreshTtl()`; the two
     * cannot drift from their tokens' `exp` when the TTL settings move.
     * Empty token values are skipped.
     *
     * The `auth.cookie.enabled` master switch is honoured AT THIS CHOKE
     * POINT as well as in classifyRequest (belt: any future caller that
     * reaches attach without the classification still cannot mint a cookie
     * while the switch is off — §7 rollback law, "never sets auth cookies at
     * all, on any path"). Classification (who may reach this method at all)
     * lives in {@see self::classifyRequest()}.
     *
     * @param array<string, mixed> $authResponse The AuthManager shape
     *        (access_token, refresh_token, expires_in, ...).
     */
    private function attachAuthCookies(Response $response, array $authResponse): void
    {
        if (!$this->cookiePolicy->cookieModeEnabled()) {
            return;
        }

        /** @var mixed $accessRaw — intentional: array<string,mixed> read, narrowed below. */
        $accessRaw = $authResponse['access_token'] ?? null;
        /** @var mixed $refreshRaw */
        $refreshRaw = $authResponse['refresh_token'] ?? null;
        /** @var mixed $expiresRaw */
        $expiresRaw = $authResponse['expires_in'] ?? null;

        $access = is_string($accessRaw) ? $accessRaw : '';
        $refresh = is_string($refreshRaw) ? $refreshRaw : '';
        $expiresIn = is_int($expiresRaw) ? $expiresRaw : $this->auth->accessTtl();

        $secure = $this->cookiePolicy->cookiesSecure();

        if ($access !== '') {
            $response->cookie(
                CookiePolicy::SESSION_COOKIE,
                $access,
                maxAge: $expiresIn,
                secure: $secure,
                httpOnly: true,
                sameSite: 'Lax',
            );
        }
        if ($refresh !== '') {
            $response->cookie(
                CookiePolicy::REFRESH_COOKIE,
                $refresh,
                maxAge: $this->auth->refreshTtl(),
                secure: $secure,
                httpOnly: true,
                sameSite: 'Lax',
            );
        }
    }

    /**
     * Expire both auth cookies on the response (Max-Age=0, empty value).
     *
     * Deliberately NOT gated by the master switch: clearing is REVOCATION
     * HYGIENE, not credential issuance — a jar must die on logout even when
     * the operator switched issuance off in between (the server's shipped
     * form-logout clear is the same unconditional shape). Attributes match
     * the issuance shape (HttpOnly, Path=/, SameSite=Lax, Secure per the
     * policy's current reading) so browsers treat the clear as the same
     * cookie-name/domain/path tuple it stored, instead of leaving a mismatched
     * sibling row alive.
     */
    private function clearAuthCookies(Response $response): Response
    {
        $secure = $this->cookiePolicy->cookiesSecure();

        return $response
            ->cookie(
                CookiePolicy::SESSION_COOKIE,
                '',
                maxAge: 0,
                secure: $secure,
                httpOnly: true,
                sameSite: 'Lax',
            )
            ->cookie(
                CookiePolicy::REFRESH_COOKIE,
                '',
                maxAge: 0,
                secure: $secure,
                httpOnly: true,
                sameSite: 'Lax',
            );
    }

    /**
     * Resolve the opaque device/session identifier for a login. Prefers an
     * explicit `device_id` body field; falls back to the client IP so the
     * audit log still carries a stable per-client marker when the client
     * does not supply one. Distinct from the rate-limit key, which is always
     * the real client IP.
     */
    private static function deviceId(Request $request): string
    {
        $deviceId = ControllerRequests::stringField($request, 'device_id');
        if ($deviceId !== '') {
            return $deviceId;
        }
        return $request->getTrustedClientIp() ?: 'unknown';
    }
}
