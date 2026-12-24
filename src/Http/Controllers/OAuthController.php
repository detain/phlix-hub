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
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Http\ControllerRequests;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\OAuth\AuthorizationCodeService;
use Phlix\Hub\OAuth\ConsentScreen;
use Phlix\Hub\OAuth\ConsentTicketService;
use Phlix\Hub\OAuth\OAuthClient;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthError;
use Phlix\Hub\OAuth\OAuthScopes;
use Phlix\Hub\OAuth\OAuthTokenService;
use Phlix\Hub\OAuth\PendingAuthorization;
use Phlix\Hub\OAuth\Pkce;

use function base64_decode;
use function explode;
use function hash_equals;
use function http_build_query;
use function in_array;
use function str_contains;
use function str_starts_with;
use function substr;
use function urldecode;

/**
 * The hub's OAuth 2.0 Authorization Server endpoints (S92).
 *
 * Three operations, and the split between them is the security model:
 *
 * | Route                   | Gate           | Mints a code? |
 * |-------------------------|----------------|---------------|
 * | `GET  /oauth/authorize` | AuthMiddleware | **No**        |
 * | `POST /oauth/authorize` | AuthMiddleware | Yes           |
 * | `POST /oauth/token`     | none (own budget) | No           |
 *
 * ## Consent is enforced, not merely displayed
 *
 * There is no call to {@see AuthorizationCodeService::mint()} anywhere in
 * {@see authorize()}. The GET validates the request, stores it as a
 * {@see PendingAuthorization}, and renders a form. The only way to a code is
 * {@see consent()}, which requires a single-use ticket that exists only because
 * a consent screen was rendered, and which is bound to the user id that
 * rendered it. A client that skips the screen — or scripts the redirect and
 * never shows it to anyone — receives no code, because there is no code-minting
 * path it can reach.
 *
 * ## What is deliberately stricter than RFC 6749
 *
 *  - **PKCE `S256` is required, not offered.** `code_challenge` and
 *    `code_challenge_method=S256` are mandatory on every authorization request,
 *    for confidential clients as well as public ones, and `code_verifier` is
 *    mandatory on every code exchange. RFC 7636 §4.4 says an absent method
 *    defaults to `plain`; here an absent method is a refusal. See {@see Pkce}.
 *  - **`redirect_uri` is mandatory and matched whole.** The RFC lets a server
 *    fall back to a client's single registered URI when the parameter is
 *    omitted; that makes "which URI did the user's code go to?" depend on how
 *    many rows a client happens to have. It is always explicit here, and always
 *    compared with {@see OAuthClient::allowsRedirectUri()}, which is exact.
 *  - **`scope` is mandatory.** There is no default grant. S261 in this very
 *    repository shipped the other shape — an MCP token minted with no `scopes`
 *    field received the WRITE scope — and a defaulting Authorization Server
 *    makes that failure silent and third-party-triggerable.
 *
 * ## Where errors go
 *
 * Two failures must NEVER redirect: an unknown/disabled `client_id`, and a
 * `redirect_uri` that is not registered. Redirecting either would turn this
 * endpoint into an open redirect and, in the second case, deliver diagnostics
 * to a destination the real client never registered. Both render a terminal
 * HTML page instead. Every LATER failure has, by definition, already proven the
 * destination is one the client registered, so it redirects with `error=` and
 * the client's `state`, which is what a client can actually handle.
 *
 * @package Phlix\Hub\Http\Controllers
 * @since   S92 (shared OAuth 2.0 Authorization Server)
 */
final class OAuthController
{
    /** The only `response_type` this server implements. */
    public const string RESPONSE_TYPE_CODE = 'code';

    /** Authorization Code grant. */
    public const string GRANT_AUTHORIZATION_CODE = 'authorization_code';

    /** Refresh Token grant. */
    public const string GRANT_REFRESH_TOKEN = 'refresh_token';

    /** Path the consent form posts back to. */
    public const string AUTHORIZE_PATH = '/oauth/authorize';

    /**
     * Bucket-key prefix for the token endpoint's failure budget
     * (S-hub-identity-11, finding phlix-hub-identity-009). The IP leg is this
     * prefix + the trusted client ip (`?: 'unknown'`, the sibling-limiter
     * law); the account leg is
     * {@see RateLimitProfiles::OAUTH_ACCOUNT_KEY_PREFIX} + the fingerprint of
     * the SUBMITTED client id. Posture, budget and reasoning:
     * {@see RateLimitProfiles::OAUTH_TOKEN}; key shapes:
     * {@see checkRateLimit()}.
     */
    private const string RATE_LIMIT_KEY_PREFIX = 'oauth:token:';

    /**
     * ⚠ The logger is INJECTED, not fetched from {@see LoggerFactory} inside the
     * constructor. A static factory call there needs the application's logger
     * configuration to have been loaded, which makes the controller impossible
     * to construct in a test — and a controller that cannot be constructed is a
     * controller whose decision tree is never exercised by anything except
     * production.
     *
     * @param OAuthClientRegistry      $clients Client registry.
     * @param ConsentTicketService     $tickets Consent ticket store.
     * @param AuthorizationCodeService $codes   Authorization code store.
     * @param OAuthTokenService        $tokens  Access/refresh token store.
     * @param AuditLogger              $audit   Audit trail for grants and refusals.
     * @param StructuredLogger         $log     Auth-channel log for operator-only detail.
     * @param ?RateLimiterInterface    $limiter Token-endpoint failure budget —
     *                                          container id
     *                                          {@see RateLimitProfiles::OAUTH_TOKEN}.
     *                                          The container ALWAYS supplies it
     *                                          (pinned by
     *                                          OAuthTokenRateLimitWiringTest);
     *                                          the nullable seam exists only so
     *                                          hand-constructed harnesses keep
     *                                          compiling — unset, the endpoint
     *                                          behaves exactly as it did
     *                                          pre-cure, never worse.
     */
    public function __construct(
        private readonly OAuthClientRegistry $clients,
        private readonly ConsentTicketService $tickets,
        private readonly AuthorizationCodeService $codes,
        private readonly OAuthTokenService $tokens,
        private readonly AuditLogger $audit,
        private readonly StructuredLogger $log,
        private readonly UserRepository $users,
        private readonly ?RateLimiterInterface $limiter = null,
    ) {
    }

    /**
     * `GET /oauth/authorize` — validate the request and render the consent
     * screen. Mints nothing.
     *
     * @param Request               $request Incoming request (already authenticated
     *                                       by `AuthMiddleware`).
     * @param array<string, string> $params  Path parameters (unused).
     */
    public function authorize(Request $request, array $params = []): Response
    {
        unset($params);

        $userId = $request->userId;
        if ($userId === null || $userId === '') {
            // Unreachable behind AuthMiddleware, but a controller that trusts a
            // middleware it does not itself install is one route-table edit away
            // from being an open endpoint.
            return $this->errorPage(401, 'Sign-in required', 'You must be signed in to authorise an application.');
        }

        $query       = $request->query;
        $clientId    = ControllerRequests::stringOrEmpty($query, 'client_id');
        $redirectUri = ControllerRequests::stringOrEmpty($query, 'redirect_uri');

        // ---- Non-redirectable failures -------------------------------------
        $client = $this->clients->find($clientId);
        if ($client === null) {
            $this->refuse('oauth.authorize.unknown_client', ['client_id' => $clientId]);

            return $this->errorPage(
                400,
                'Unknown application',
                'The application that sent you here is not registered with this Phlix hub.',
            );
        }

        if (!$client->allowsRedirectUri($redirectUri)) {
            $this->refuse('oauth.authorize.redirect_uri_mismatch', [
                'client_id'    => $clientId,
                'redirect_uri' => $redirectUri,
            ]);

            return $this->errorPage(
                400,
                'Invalid redirect address',
                'The application asked to be sent back to an address it has not registered.',
            );
        }

        // ---- Redirectable failures -----------------------------------------
        $state = ControllerRequests::optionalString($query, 'state');

        $responseType = ControllerRequests::stringOrEmpty($query, 'response_type');
        if (!hash_equals(self::RESPONSE_TYPE_CODE, $responseType)) {
            return $this->redirectError(
                $redirectUri,
                OAuthError::UNSUPPORTED_RESPONSE_TYPE,
                'Only response_type=code is supported.',
                $state,
            );
        }

        $method = ControllerRequests::stringOrEmpty($query, 'code_challenge_method');
        if (!Pkce::isSupportedMethod($method)) {
            // Covers BOTH an explicit `plain` and an absent parameter. RFC 7636
            // would default the absent case to `plain`; this server does not.
            return $this->redirectError(
                $redirectUri,
                OAuthError::INVALID_REQUEST,
                'code_challenge_method must be S256; "' . Pkce::METHOD_PLAIN . '" and omission are both refused.',
                $state,
            );
        }

        $challenge = ControllerRequests::stringOrEmpty($query, 'code_challenge');
        if (!Pkce::isValidChallenge($challenge)) {
            return $this->redirectError(
                $redirectUri,
                OAuthError::INVALID_REQUEST,
                'code_challenge must be a 43-character base64url SHA-256 digest.',
                $state,
            );
        }

        $requested = OAuthScopes::parse(ControllerRequests::stringOrEmpty($query, 'scope'));
        if ($requested === []) {
            // No default grant: "nothing recognised" is a refusal, never
            // "give it the usual".
            return $this->redirectError(
                $redirectUri,
                OAuthError::INVALID_SCOPE,
                'scope is required and must name at least one supported scope.',
                $state,
            );
        }

        if (!$client->permits($requested)) {
            return $this->redirectError(
                $redirectUri,
                OAuthError::INVALID_SCOPE,
                'This application is not registered for one or more of the scopes it requested.',
                $state,
            );
        }

        $issued = $this->tickets->issue(
            new PendingAuthorization($userId, $client->clientId, $redirectUri, $requested, $state, $challenge),
        );

        return $this->secure(
            (new Response())->html(
                ConsentScreen::render($client, $requested, $issued['ticket'], self::AUTHORIZE_PATH),
            ),
        );
    }

    /**
     * `POST /oauth/authorize` — record the user's decision and, on approval,
     * mint the authorization code.
     *
     * @param Request               $request Incoming request.
     * @param array<string, string> $params  Path parameters (unused).
     */
    public function consent(Request $request, array $params = []): Response
    {
        unset($params);

        $userId = $request->userId;
        if ($userId === null || $userId === '') {
            return $this->errorPage(401, 'Sign-in required', 'You must be signed in to authorise an application.');
        }

        $ticket = ControllerRequests::stringOrEmpty($request->body, ConsentScreen::FIELD_TICKET);
        if ($ticket === '') {
            $this->refuse('oauth.consent.no_ticket', ['user_id' => $userId]);

            return $this->errorPage(
                400,
                'Nothing to authorise',
                'This page was submitted without a valid authorisation request. Start again from the application.',
            );
        }

        $pending = $this->tickets->consume($ticket);
        if ($pending === null) {
            // Unknown, expired, or already used. All three are the same refusal:
            // distinguishing them would tell a holder of a stolen ticket whether
            // it was ever real.
            $this->refuse('oauth.consent.ticket_rejected', ['user_id' => $userId]);

            return $this->errorPage(
                400,
                'This request has expired',
                'The authorisation request was already used or has timed out. Start again from the application.',
            );
        }

        if (!hash_equals($pending->userId, $userId)) {
            // The ticket was minted in somebody else's session. Refuse rather
            // than silently re-attributing the grant to whoever submitted it.
            $this->refuse('oauth.consent.user_mismatch', [
                'user_id'   => $userId,
                'client_id' => $pending->clientId,
            ]);

            return $this->errorPage(
                403,
                'Signed in as someone else',
                'This authorisation request belongs to a different Phlix account.',
            );
        }

        // Re-validate against the registry rather than trusting the stored row
        // alone: the client may have been disabled, or its registered redirect
        // URIs changed, between the screen being rendered and Allow being
        // pressed. The stored redirect URI is re-checked against the CURRENT
        // registration for the same reason.
        $client = $this->clients->find($pending->clientId);
        if ($client === null || !$client->allowsRedirectUri($pending->redirectUri)) {
            $this->refuse('oauth.consent.client_no_longer_valid', ['client_id' => $pending->clientId]);

            return $this->errorPage(
                400,
                'Application unavailable',
                'This application can no longer be authorised on this hub.',
            );
        }

        $decision = ControllerRequests::stringOrEmpty($request->body, ConsentScreen::FIELD_DECISION);
        if (!hash_equals(ConsentScreen::DECISION_ALLOW, $decision)) {
            // Anything that is not exactly "allow" — including "deny", a blank
            // field, and a value invented by a client — is a refusal.
            return $this->redirectError(
                $pending->redirectUri,
                OAuthError::ACCESS_DENIED,
                'The user declined the request.',
                $pending->state,
            );
        }

        if (!$client->permits($pending->scopes)) {
            // The client's ceiling may have been narrowed while the screen was
            // open. Granting what the user saw would exceed the current
            // registration.
            return $this->redirectError(
                $pending->redirectUri,
                OAuthError::INVALID_SCOPE,
                'This application is no longer registered for the scopes shown.',
                $pending->state,
            );
        }

        $code = $this->codes->mint(
            $client->clientId,
            $userId,
            $pending->redirectUri,
            $pending->scopes,
            $pending->codeChallenge,
        );

        $this->audit->logAdminAction($userId, 'oauth.authorization_granted', $client->clientId, [
            'scopes'  => OAuthScopes::toStorage($pending->scopes),
            'code_id' => $code['id'],
        ]);

        $redirectParams = ['code' => $code['code']];
        if ($pending->state !== null) {
            $redirectParams['state'] = $pending->state;
        }

        return $this->secure(
            (new Response())->redirect(self::appendQuery($pending->redirectUri, $redirectParams), 302),
        );
    }

    /**
     * `POST /oauth/token` — exchange an authorization code, or rotate a refresh
     * token, for tokens.
     *
     * Ungated by route middleware: the caller is a CLIENT, not a hub user, and
     * authenticates itself here with `client_id` (+ `client_secret` when
     * confidential) plus, for the code grant, proof of the PKCE verifier. The
     * middleware-free law stays literally true — what guards this surface is
     * the in-controller OAUTH_TOKEN budget below, so adding a limiter never
     * moved the route into a gated group (ApplicationRouteCompositionTest
     * pins the ungated registration and this budget in the same file).
     *
     * The budget (finding phlix-hub-identity-009, S-hub-identity-11): before
     * this existed every attempt cost a client-registry read and, on failure,
     * an audit row — a write amplifier on the only credential surface that
     * needs no hub account at all. Now each attempt first PEEKS the
     * failure-counted {@see RateLimitProfiles::OAUTH_TOKEN} budget on two legs
     * (per-IP and per-submitted-client-id, the S-hub-identity-01 login shape);
     * a refused attempt is FREE — no registry read, no code or token
     * consumption, no audit write. Only FAILED attempts spend budget: a
     * healthy client's routine rotation never touches it, and a success never
     * CLEARS a spent window either (the laundering law). A spent window is
     * answered with the hub's standard `rate_limited` 429 envelope —
     * `Retry-After` plus the human sentence — the same machine shape
     * login/MCP/signup use for operational refusals, deliberately not the
     * RFC 6749 `{error, error_description}` token-error shape: a throttle is
     * not an OAuth protocol error. Requests that never reach an
     * authentication check (an unsupported `grant_type` answers with a cheap
     * 400 that does no DB work) spend nothing — the McpController
     * credential-less law that a flood may not mint buckets through the
     * counting path.
     *
     * @param Request               $request Incoming request.
     * @param array<string, string> $params  Path parameters (unused).
     */
    public function token(Request $request, array $params = []): Response
    {
        unset($params);

        $body      = $request->body;
        $grantType = ControllerRequests::stringOrEmpty($body, 'grant_type');

        // Peek BEFORE any work: inside a spent window the registry is not
        // queried at all, which is the whole point of the guard.
        $ipKey     = self::RATE_LIMIT_KEY_PREFIX . (($ip = $request->getTrustedClientIp()) !== '' ? $ip : 'unknown');
        $clientKey = self::accountRateLimitKey($this->submittedClientId($request));
        try {
            $this->checkRateLimit($ipKey, $clientKey);
        } catch (RateLimitException $e) {
            return self::rateLimited($e);
        }

        $client = $this->authenticateClient($request);
        if ($client === null) {
            $this->recordFailedAttempt($ipKey, $clientKey);

            return $this->tokenError(
                401,
                OAuthError::INVALID_CLIENT,
                'Client authentication failed.',
            );
        }

        if (hash_equals(self::GRANT_AUTHORIZATION_CODE, $grantType)) {
            $response = $this->exchangeAuthorizationCode($request, $client);
            $this->recordFailedGrant($response, $ipKey, $clientKey);

            return $response;
        }

        if (hash_equals(self::GRANT_REFRESH_TOKEN, $grantType)) {
            $response = $this->exchangeRefreshToken($request, $client);
            $this->recordFailedGrant($response, $ipKey, $clientKey);

            return $response;
        }

        return $this->tokenError(
            400,
            OAuthError::UNSUPPORTED_GRANT_TYPE,
            'Supported grant types are authorization_code and refresh_token.',
        );
    }

    /**
     * Peek the two OAUTH_TOKEN bucket legs and refuse when either window is
     * spent.
     *
     * Both legs throw the SAME exception, so both refusals share one
     * envelope — a client-leg refusal leaks nothing about whether the
     * submitted id is registered (no enumeration oracle; the identical posture
     * to the login two-leg budget).
     *
     * @param string $ipKey     The per-IP bucket key (never empty).
     * @param string $clientKey The per-submitted-client bucket key, or '' when
     *                          no client id was submitted.
     *
     * @throws RateLimitException When either leg's window is spent.
     */
    private function checkRateLimit(string $ipKey, string $clientKey): void
    {
        $limiter = $this->limiter;
        if ($limiter === null) {
            return;
        }

        foreach ([$ipKey, $clientKey] as $key) {
            if ($key === '') {
                continue;
            }

            $state = $limiter->peek($key);
            if ($state->limited) {
                throw new RateLimitException(resetAt: $state->resetAt, remaining: 0);
            }
        }
    }

    /**
     * The client-shaped leg of the OAUTH_TOKEN budget: the prefix plus the
     * fingerprint of the SUBMITTED client id, or '' when nothing was
     * submitted.
     *
     * Exactly the shape {@see RateLimitProfiles::OAUTH_ACCOUNT_KEY_PREFIX}
     * documents — unknown ids collapse (a grind against a nonexistent id
     * spends that fingerprint's own bucket, so guessing wrong never mints a
     * fresh one), and the bucket is keyed by data the attacker submits, never
     * by anything the server has to look up.
     */
    private static function accountRateLimitKey(string $clientId): string
    {
        return $clientId === ''
            ? ''
            : RateLimitProfiles::OAUTH_ACCOUNT_KEY_PREFIX . AuditLogger::identifierFingerprint($clientId);
    }

    /**
     * The `client_id` this request PRESENTS, before any validation — the same
     * extraction {@see authenticateClient()} performs, so the bucket being
     * charged is exactly the identity the credential check is about to be
     * made against (basic auth first, then the body field).
     */
    private function submittedClientId(Request $request): string
    {
        $basic = self::basicCredentials($request);

        return $basic['id'] ?? ControllerRequests::stringOrEmpty($request->body, 'client_id');
    }

    /**
     * Count one failed attempt against both legs.
     *
     * Failures ONLY: routine successful traffic — the legitimate refresh
     * rotation of healthy clients — must never spend this budget (the
     * login/MCP law). A success never RESETS either: a spent window surviving
     * the attacker's own success is the S-hub-identity-01 laundering law.
     */
    private function recordFailedAttempt(string $ipKey, string $clientKey): void
    {
        $limiter = $this->limiter;
        if ($limiter === null) {
            return;
        }

        $limiter->hit($ipKey);
        if ($clientKey !== '') {
            $limiter->hit($clientKey);
        }
    }

    /**
     * Count a failed grant exchange (any 4xx the grant paths return) against
     * the same budget — those attempts already spent the registry read,
     * consumed or burned the code/token, and wrote the audit row. A 2xx
     * spends nothing.
     *
     * @param Response $response  The grant path's response.
     * @param string   $ipKey     The per-IP bucket key.
     * @param string   $clientKey The per-submitted-client bucket key, or ''.
     */
    private function recordFailedGrant(Response $response, string $ipKey, string $clientKey): void
    {
        if ($response->statusCode < 400) {
            return;
        }

        $this->recordFailedAttempt($ipKey, $clientKey);
    }

    /**
     * Map the throttle refusal onto the hub's standard 429 frame — the same
     * shape {@see \Phlix\Hub\Http\Controllers\AuthController} uses: a throttle
     * in front of a live client is a human sentence and a `Retry-After`, not
     * a bare machine frame; wire-ADDITIVE.
     */
    private static function rateLimited(RateLimitException $e): Response
    {
        $retryAfter = $e->retryAfterSeconds();

        return Response::rateLimited($retryAfter, [
            'message' => RateLimitException::retryAfterMessage($retryAfter),
        ]);
    }

    /**
     * The Authorization Code grant.
     *
     * Order matters: the code is CONSUMED before its bindings are checked, so a
     * failed exchange still burns it. RFC 6749 §4.1.2 requires a code be single
     * use and says the server SHOULD revoke tokens issued from a replayed one;
     * a code that survived a failed PKCE check would be a code an attacker
     * could keep guessing against.
     *
     * @param Request     $request Token request.
     * @param OAuthClient $client  Already-authenticated client.
     */
    private function exchangeAuthorizationCode(Request $request, OAuthClient $client): Response
    {
        $body        = $request->body;
        $verifier    = ControllerRequests::stringOrEmpty($body, 'code_verifier');
        $rawCode     = ControllerRequests::stringOrEmpty($body, 'code');
        $redirectUri = ControllerRequests::stringOrEmpty($body, 'redirect_uri');

        if ($verifier === '') {
            // A missing verifier is refused outright. It is NOT read as "this
            // client is not using PKCE" — that reading is exactly how an
            // attacker holding a stolen code opts out of the control.
            $this->refuse('oauth.token.missing_code_verifier', ['client_id' => $client->clientId]);

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'code_verifier is required.');
        }

        $grant = $this->codes->consume($rawCode);
        if ($grant === null) {
            $replayed = $this->codes->replayedCodeId($rawCode);
            if ($replayed !== null) {
                // A genuine replay: cut every token that descended from the
                // first, successful redemption.
                $revoked = $this->tokens->revokeForCode($replayed);
                $this->refuse('oauth.token.code_replayed', [
                    'client_id'      => $client->clientId,
                    'code_id'        => $replayed,
                    'tokens_revoked' => $revoked,
                ]);
            } else {
                $this->refuse('oauth.token.code_unusable', ['client_id' => $client->clientId]);
            }

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The authorization code is not valid.');
        }

        if (!hash_equals($grant->clientId, $client->clientId)) {
            // The code belongs to a different client. It has just been burned,
            // which is correct: the legitimate client must start over rather
            // than race an impostor for it.
            $this->refuse('oauth.token.code_client_mismatch', [
                'client_id' => $client->clientId,
                'code_id'   => $grant->id,
            ]);

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The authorization code is not valid.');
        }

        if (!hash_equals($grant->redirectUri, $redirectUri)) {
            $this->refuse('oauth.token.redirect_uri_mismatch', [
                'client_id' => $client->clientId,
                'code_id'   => $grant->id,
            ]);

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The authorization code is not valid.');
        }

        if (!Pkce::verify($verifier, $grant->codeChallenge)) {
            $this->refuse('oauth.token.pkce_failed', [
                'client_id' => $client->clientId,
                'code_id'   => $grant->id,
            ]);

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The authorization code is not valid.');
        }

        // Last gate before minting (S-hub-identity-028, finding
        // hub-identity-031): the account behind this code must still EXIST —
        // the same liveness arm S-hub-identity-03b put on the refresh
        // rotation, whose absence here left the two grant arms asymmetric.
        // The delete path revokes grants inside the same transaction, so a
        // live code whose user row is gone means the teardown never landed —
        // raw SQL removal, a restore from before the teardown commits, or a
        // future deletion surface that skipped the seam. Minting here would
        // hand a ghost identity brand-new credentials; the row probe refuses,
        // and the audit names it. The code was consumed at the top of this
        // method, so this refusal leaves it BURNED: a liveness failure is a
        // failed exchange, not a cancelled one, and the
        // consume-before-bindings law holds. (The client-authenticated token
        // endpoint has no user-session middleware, so nothing else on this
        // path checks the user table.)
        if (!$this->users->userExists($grant->userId)) {
            $this->refuse('oauth.token.code_user_gone', [
                'client_id' => $client->clientId,
                'code_id'   => $grant->id,
            ]);

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The authorization code is not valid.');
        }

        // The scopes come from the CODE — i.e. from what the user was shown and
        // approved — and never from this request.
        $issued = $this->tokens->issue($grant->clientId, $grant->userId, $grant->scopes, $grant->id);

        $this->audit->logAdminAction($grant->userId, 'oauth.token_issued', $client->clientId, [
            'grant_type' => self::GRANT_AUTHORIZATION_CODE,
            'scopes'     => $issued['scope'],
        ]);

        return $this->secure((new Response())->json($issued, 200));
    }

    /**
     * The Refresh Token grant, with rotation.
     *
     * A rotated token re-presented inside the shared grace window
     * ({@see OAuthTokenService::refreshReuseWithinGrace()}) is answered as the
     * benign race it most likely is — the JWT ladder's arm (g), S-hub-identity-10 —
     * and a head is re-issued onto the same lineage instead of cutting the
     * family, but only while the lineage still holds a live head: a
     * revocation that came from a deliberate cut never rotates on (the JWT
     * arm's (d) kill-immunity, enforced by the grace arm's liveness gate).
     * Beyond the window, a burned token coming back still triggers the
     * OAuth 2.0 Security BCP §4.14.2 lineage revocation unchanged.
     *
     * @param Request     $request Token request.
     * @param OAuthClient $client  Already-authenticated client.
     */
    private function exchangeRefreshToken(Request $request, OAuthClient $client): Response
    {
        $presented = ControllerRequests::stringOrEmpty($request->body, 'refresh_token');

        $grant = $this->tokens->consumeRefresh($presented);

        $withinGrace = false;
        if ($grant === null) {
            // JWT arm (g) parity: the atomic UPDATE above already settled who
            // WON this token; a loser presenting it moments after its own
            // rotation lost the response, not the lineage. Read the grant
            // without consuming anything and re-issue.
            $grant       = $this->tokens->refreshReuseWithinGrace($presented);
            $withinGrace = $grant !== null;
        }

        if ($grant === null) {
            $lineage = $this->tokens->revokedLineageFor($presented);
            if ($lineage !== null) {
                // An already-rotated refresh token has come back OUTSIDE the
                // grace window above. Either the client is persistently
                // replaying an old token or somebody else has a copy; both
                // warrant cutting the whole family rather than guessing which.
                $revoked = $this->tokens->revokeForCode($lineage);
                $this->refuse('oauth.token.refresh_replayed', [
                    'client_id'      => $client->clientId,
                    'code_id'        => $lineage,
                    'tokens_revoked' => $revoked,
                ]);
            } else {
                $this->refuse('oauth.token.refresh_unusable', ['client_id' => $client->clientId]);
            }

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The refresh token is not valid.');
        }

        if (!hash_equals($grant->clientId, $client->clientId)) {
            $this->refuse('oauth.token.refresh_client_mismatch', ['client_id' => $client->clientId]);

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The refresh token is not valid.');
        }

        // A client may narrow its grant on refresh (RFC 6749 §6) but never
        // widen it. An explicit `scope` that is not a subset is a refusal, not a
        // silent narrowing — a client that thinks it holds a capability it does
        // not is worse off than one that got an error.
        $scopes  = $grant->scopes;
        $wanted  = ControllerRequests::stringOrEmpty($request->body, 'scope');
        if ($wanted !== '') {
            $narrowed = OAuthScopes::parse($wanted);
            if ($narrowed === [] || !self::isSubset($narrowed, $grant->scopes)) {
                return $this->tokenError(
                    400,
                    OAuthError::INVALID_SCOPE,
                    'A refresh may narrow the granted scopes but not widen them.',
                );
            }
            $scopes = $narrowed;
        }

        if (!$client->permits($scopes)) {
            // The client's registration was narrowed since the grant was made.
            return $this->tokenError(
                400,
                OAuthError::INVALID_SCOPE,
                'This application is no longer registered for the scopes on this grant.',
            );
        }

        // Last gate before re-minting (S-hub-identity-03b): the account
        // behind this refresh chain must still EXIST. The delete path
        // revokes grants inside the same transaction, so a live grant whose
        // user row is gone means the teardown never landed — raw SQL
        // removal, a restore from before the teardown commits, or a future
        // deletion surface that skipped the seam. Rotating here would hand
        // a ghost identity fresh credentials; the row probe refuses, and
        // the audit names it. (The client-authenticated token endpoint has
        // no user-session middleware, so nothing else on this path checks
        // the user table.)
        if (!$this->users->userExists($grant->userId)) {
            $this->refuse('oauth.token.refresh_user_gone', [
                'client_id' => $client->clientId,
                'code_id'   => $grant->codeId,
            ]);

            return $this->tokenError(400, OAuthError::INVALID_GRANT, 'The refresh token is not valid.');
        }

        $issued = $this->tokens->issue($grant->clientId, $grant->userId, $scopes, $grant->codeId);

        if ($withinGrace) {
            // Every grace re-issue is visible in the audit: a legitimate race
            // produces one entry, a client replaying old tokens in a loop
            // produces a trail — which is exactly the fingerprint the beyond-
            // grace cut is reserved for. It rides AFTER the mint it attests —
            // the oauth.token_issued convention above: a failed issue() must
            // not leave a success-audit claiming a re-issue that never
            // happened.
            $this->audit->logAdminAction($grant->userId, 'oauth.token_refresh_race_reissued', $client->clientId, [
                'grant_type' => self::GRANT_REFRESH_TOKEN,
                'code_id'    => $grant->codeId,
            ]);
        }

        return $this->secure((new Response())->json($issued, 200));
    }

    /**
     * Authenticate the calling client.
     *
     * A confidential client MUST present a matching secret, by HTTP Basic
     * (RFC 6749 §2.3.1's preferred form) or in the request body. A public
     * client presents only its `client_id` — its assurance comes from PKCE,
     * which is mandatory here for both kinds.
     *
     * Returns null for every failure, so the caller emits one `invalid_client`
     * that cannot be used to enumerate which client ids exist.
     *
     * @param Request $request Token request.
     */
    private function authenticateClient(Request $request): ?OAuthClient
    {
        $basic = self::basicCredentials($request);

        $clientId = $basic['id'] ?? ControllerRequests::stringOrEmpty($request->body, 'client_id');
        $secret   = $basic['secret'] ?? ControllerRequests::stringOrEmpty($request->body, 'client_secret');

        $client = $this->clients->find($clientId);
        if ($client === null) {
            $this->refuse('oauth.token.unknown_client', ['client_id' => $clientId]);

            return null;
        }

        if ($client->requiresSecret() && !$client->verifySecret($secret)) {
            $this->refuse('oauth.token.bad_client_secret', ['client_id' => $clientId]);

            return null;
        }

        return $client;
    }

    /**
     * Decode an `Authorization: Basic` header into client credentials.
     *
     * RFC 6749 §2.3.1: the `client_id:client_secret` pair is percent-encoded
     * per Appendix B.3 (the `application/x-www-form-urlencoded` rules) before
     * base64, so BOTH parts must be url-decoded before lookup and
     * verification. Without the decode, a client whose id or secret contains
     * `:` or `%` (arriving as `%3A`/`%25`) can never authenticate. Every
     * secret `oauth:client:register` mints is lowercase hex, which contains no
     * escape characters — url-decode is the identity there, so the raw path
     * stays byte-unchanged.
     *
     * @param Request $request Token request.
     *
     * @return array{id?: string, secret?: string} Empty when the header is
     *         absent or unusable.
     */
    private static function basicCredentials(Request $request): array
    {
        // Each guard is its own `if` rather than one `||` chain: Psalm does not
        // narrow `?string` / `string|false` through a short-circuited `||`, so
        // the combined form leaves `substr()` and `explode()` reading a value
        // the analyser still believes may be null or false.
        $header = $request->getHeader('Authorization');
        if ($header === null) {
            return [];
        }
        if (!str_starts_with($header, 'Basic ')) {
            return [];
        }

        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded === false) {
            return [];
        }
        if (!str_contains($decoded, ':')) {
            return [];
        }

        $parts = explode(':', $decoded, 2);
        if (!isset($parts[0], $parts[1]) || $parts[0] === '') {
            return [];
        }

        return ['id' => urldecode($parts[0]), 'secret' => urldecode($parts[1])];
    }

    /**
     * Whether every member of `$subset` appears in `$superset`.
     *
     * An empty `$subset` returns FALSE. "Requested nothing recognised" must not
     * read as "requested nothing forbidden" — the vacuous-true reading is the
     * fail-open one, and a `foreach` with no guard falls into it.
     *
     * @param list<string> $subset   Candidate narrower set.
     * @param list<string> $superset The grant's current scopes.
     */
    private static function isSubset(array $subset, array $superset): bool
    {
        if ($subset === []) {
            return false;
        }

        foreach ($subset as $scope) {
            if (!in_array($scope, $superset, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Append query parameters to a URI that may already carry some.
     *
     * @param string                $uri    Base URI (already proven registered).
     * @param array<string, string> $params Parameters to append.
     */
    private static function appendQuery(string $uri, array $params): string
    {
        $separator = str_contains($uri, '?') ? '&' : '?';

        return $uri . $separator . http_build_query($params);
    }

    /**
     * Redirect back to the client with an RFC 6749 §4.1.2.1 error.
     *
     * Only ever called with a `$redirectUri` that has already been proven to be
     * one the client registered.
     *
     * @param string      $redirectUri Registered redirect URI.
     * @param string      $error       An {@see OAuthError} constant.
     * @param string      $description Human-readable, non-diagnostic detail.
     * @param string|null $state       Client `state`, echoed verbatim.
     */
    private function redirectError(string $redirectUri, string $error, string $description, ?string $state): Response
    {
        $this->refuse('oauth.authorize.' . $error, ['redirect_uri' => $redirectUri]);

        $params = ['error' => $error, 'error_description' => $description];
        if ($state !== null) {
            $params['state'] = $state;
        }

        return $this->secure((new Response())->redirect(self::appendQuery($redirectUri, $params), 302));
    }

    /**
     * A terminal HTML failure that must not redirect.
     *
     * @param int    $status  HTTP status.
     * @param string $heading Short title.
     * @param string $detail  One-sentence explanation.
     */
    private function errorPage(int $status, string $heading, string $detail): Response
    {
        return $this->secure((new Response())->html(ConsentScreen::error($heading, $detail), $status));
    }

    /**
     * An RFC 6749 §5.2 token-endpoint error body.
     *
     * @param int    $status      HTTP status (401 for `invalid_client`, else 400).
     * @param string $error       An {@see OAuthError} constant.
     * @param string $description Human-readable, non-diagnostic detail.
     */
    private function tokenError(int $status, string $error, string $description): Response
    {
        $response = (new Response())->json(
            ['error' => $error, 'error_description' => $description],
            $status,
        );

        if ($error === OAuthError::INVALID_CLIENT) {
            $response = $response->header('WWW-Authenticate', 'Basic realm="phlix-hub"');
        }

        return $this->secure($response);
    }

    /**
     * Apply the headers every response from this controller carries.
     *
     * `no-store` because responses here contain (or lead to) credentials, and a
     * cached authorization code or token is one a later visitor to the same
     * browser could replay. The framing headers keep the consent screen out of
     * an `<iframe>`, which is how a user is made to click "Allow" on something
     * they cannot see.
     *
     * @param Response $response Response to harden.
     */
    private function secure(Response $response): Response
    {
        return $response
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache')
            ->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "frame-ancestors 'none'");
    }

    /**
     * Record a refusal to the audit trail and the auth log.
     *
     * @param string               $reason  Stable machine-readable reason slug.
     * @param array<string, mixed> $context Structured detail for operators only.
     */
    private function refuse(string $reason, array $context): void
    {
        $this->log->warning($reason, $context);
        $this->audit->logFailedAuth($reason, $context);
    }
}
