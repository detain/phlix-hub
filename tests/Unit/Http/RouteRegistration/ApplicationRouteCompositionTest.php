<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\RouteRegistration;

use Phlix\Hub\Http\Router;

/**
 * Run the ONE registrar the hub's constructor actually calls —
 * `Application::registerRoutes()` — and assert the WHOLE production route table
 * it produces.
 *
 * The per-registrar suite ({@see RegistrarRouteTableTest}) invokes each
 * `register*Routes()` method directly, so it stays green if the
 * `$this->registerMetricsRoutes();` line inside `registerRoutes()` is deleted
 * while every metrics endpoint 404s in production. This suite is the one that
 * goes red for that: it drives the real composition and requires the union of
 * every sub-registrar's manifest to be present.
 *
 * It also catches route SHADOWING, which a per-registrar table cannot see: a
 * pattern registered earlier in the combined table can swallow a later route's
 * URL, and `Router::dispatch()` returns on the FIRST match. Each gated route is
 * therefore dispatched against the full table and must still answer its own
 * gate.
 *
 * @package Phlix\Hub\Tests\Unit\Http\RouteRegistration
 */
final class ApplicationRouteCompositionTest extends RouteRegistrationTestCase
{
    /**
     * Routes deliberately registered with NO route middleware.
     *
     * Pinned as an exact set so a new endpoint cannot be added ungated without
     * a test going red. Everything here either needs to be reachable before the
     * caller has a hub session, or authenticates INSIDE its controller:
     *
     *  - `/health`, `/`, `/signup`, `/login`, `/app*` — public surface.
     *  - `POST /api/v1/auth/*` — these MINT the credentials.
     *  - `/.well-known/jwks.json` — public key discovery.
     *  - `GET /invite/{token}` — an invite link must open for a logged-out user.
     *  - `/api/v1/servers/{id}/relay`, `/client/{server_id}`,
     *    `/api/v1/servers/{id}/subdomain` — server-facing;
     *    RelayController/ClientMountController/SubdomainController each
     *    validate an Ed25519 enrollment JWT themselves.
     *  - `POST /mcp` (S62) and `GET /mcp` (S63) — an MCP client presents a
     *    personal access token, which is neither the HS256 session JWT nor the
     *    `phlix_hub_token` cookie AuthMiddleware understands, so McpController
     *    validates the PAT itself (and rate-limits it the way login does)
     *    before touching the JSON-RPC envelope or opening the SSE stream. BOTH
     *    verbs are listed, deliberately: S63 added a second entry point to the
     *    same endpoint, and an ungated verb that nobody had to write down here
     *    is exactly the change this list exists to surface.
     *  - `POST /oauth/token` (S92) — the OAuth token endpoint. Its caller is a
     *    third-party CLIENT, not a hub user: it has no session and no cookie,
     *    so `AuthMiddleware` would 302 it to `/app/login`. `OAuthController`
     *    authenticates it with `client_id` (+ `client_secret` when the client is
     *    confidential) and, for the code grant, a mandatory PKCE `code_verifier`.
     *    Since S-hub-identity-11 the endpoint ALSO carries a failure-counted
     *    OAUTH_TOKEN budget inside the controller (finding phlix-hub-identity-009)
     *    — the route itself stays middleware-free, and
     *    testOAuthTokenRateLimitLawStaysWithTheMiddlewareFreeRoute below pins
     *    both facts together.
     *    ⚠ Note what is NOT on this list: `GET`/`POST /oauth/authorize` ARE
     *    gated by `AuthMiddleware`, because those two are the surface a HUMAN
     *    reaches, and a code may only be minted for an authenticated user. If
     *    either of them ever appears here, the consent screen has become
     *    reachable — and the code mintable — without a session.
     *
     *  - the twelve legacy SSR page pointers (`/my-servers`, `/claim-server`,
     *    `/invite-links`, `/hub-settings`, `/audit-logs`, `/logs`, `/federation`,
     *    `/federation/shares`, `/servers/{id}`, `/requests`, `/shared-with-me`,
     *    `/manage-shares`) — review hub Minor 54 de-gated them: each handler is a
     *    bare 302 into `/app/...` that reads no identity, and keeping the gate on
     *    a pointer only discarded the destination (the challenge answered a bare
     *    `/app/login`). Unauthenticated hits now land on the SPA route, whose own
     *    guard re-bounces to `/app/login?redirect=<full path>`. The data APIs
     *    behind these pages stay gated — this is a pointer-truth change, not an
     *    authorization change.
     *
     * @var list<string>
     */
    private const UNGATED_ROUTES = [
        'DELETE /api/v1/servers/{id}/subdomain',
        'GET /',
        'GET /.well-known/jwks.json',
        'GET /app',
        'GET /app/{path:.*}',
        'GET /audit-logs',
        'GET /claim-server',
        'GET /client/{server_id}',
        'GET /federation',
        'GET /federation/shares',
        'GET /hub-settings',
        'GET /health',
        'GET /invite/{token}',
        'GET /invite-links',
        'GET /login',
        'GET /logs',
        'GET /manage-shares',
        'GET /my-servers',
        'GET /mcp',
        'GET /requests',
        'GET /servers/{id}',
        'GET /shared-with-me',
        'GET /signup',
        'POST /api/v1/auth/login',
        'POST /api/v1/auth/logout',
        'POST /api/v1/auth/password/forgot',
        'POST /api/v1/auth/password/reset',
        'POST /api/v1/auth/refresh',
        'POST /api/v1/auth/register',
        'POST /api/v1/auth/signup',
        'POST /api/v1/servers/{id}/relay',
        'POST /api/v1/servers/{id}/subdomain',
        'POST /mcp',
        'POST /oauth/token',
    ];

    /**
     * The full production table must be exactly the manifest — no route lost,
     * no route added without declaring its gate.
     */
    public function testFullRouteTableIsExactlyTheManifest(): void
    {
        $expected = [];
        foreach (RouteManifest::allRoutes() as $route) {
            $expected[] = RouteManifest::key($route);
        }
        $expected = array_values(array_unique($expected));
        sort($expected);

        $actual = $this->registeredKeys($this->runRegistrar('registerRoutes'));

        self::assertSame(
            $expected,
            $actual,
            sprintf(
                "Application::registerRoutes() no longer produces the pinned route table.\n"
                . "Missing (would 404 in production): [%s]\nUnexpected (undeclared gate): [%s]",
                implode(', ', array_diff($expected, $actual)),
                implode(', ', array_diff($actual, $expected)),
            ),
        );
    }

    /**
     * Every sub-registrar must actually be REACHED from `registerRoutes()`.
     * Deleting a `$this->registerXRoutes();` call leaves the per-registrar
     * suite green; this names the registrar that went missing.
     */
    public function testEverySubRegistrarContributesToTheComposedTable(): void
    {
        $actual = $this->registeredKeys($this->runRegistrar('registerRoutes'));

        foreach (RouteManifest::subRegistrarRoutes() as $registrar => $routes) {
            $missing = [];
            foreach ($routes as $route) {
                if (!in_array(RouteManifest::key($route), $actual, true)) {
                    $missing[] = RouteManifest::key($route);
                }
            }

            self::assertSame(
                [],
                $missing,
                sprintf(
                    'Application::registerRoutes() no longer reaches %s() — missing [%s]',
                    $registrar,
                    implode(', ', $missing),
                ),
            );
        }
    }

    /**
     * No two registrars may claim the same METHOD+path: `Router::addRoute()`
     * keys its table by compiled pattern, so the second registration silently
     * REPLACES the first (handler and middleware alike).
     */
    public function testNoTwoRegistrarsClaimTheSameRoute(): void
    {
        $owners = [];
        foreach (RouteManifest::subRegistrarRoutes() as $registrar => $routes) {
            foreach ($routes as $route) {
                $owners[RouteManifest::key($route)][] = $registrar;
            }
        }
        foreach (RouteManifest::topLevelRoutes() as $route) {
            $owners[RouteManifest::key($route)][] = 'registerRoutes';
        }

        $collisions = [];
        foreach ($owners as $key => $registrars) {
            if (count($registrars) > 1) {
                $collisions[$key] = $registrars;
            }
        }

        self::assertSame(
            [],
            $collisions,
            'two registrars register the same METHOD+path; the later one silently replaces the earlier: '
            . json_encode($collisions, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Gated routes must still answer their own gate when dispatched against the
     * COMBINED table — i.e. no earlier pattern shadows them.
     */
    public function testGatedRoutesAreNotShadowedInTheComposedTable(): void
    {
        $router = $this->runRegistrar('registerRoutes');

        foreach (RouteManifest::allRoutes() as $route) {
            if ($route['gate'] === RouteManifest::GATE_PUBLIC) {
                continue;
            }

            $response = $router->dispatch($this->request($route['method'], $route['url']));

            self::assertNotSame(
                404,
                $response->statusCode,
                RouteManifest::key($route) . ' is missing from the composed route table',
            );

            $expected = match ($route['gate']) {
                RouteManifest::GATE_AUTH_JSON, RouteManifest::GATE_ADMIN, RouteManifest::GATE_ENROLLMENT => 401,
                // S286. Also a 401, and also from a middleware rather than a
                // handler — but a DIFFERENT middleware accepting a DIFFERENT
                // credential. RegistrarAuthGateTest asserts the `invalid_token`
                // code and the RFC 6750 challenge header that tell the two
                // apart; only the status is available here.
                RouteManifest::GATE_OAUTH_RESOURCE => 401,
                RouteManifest::GATE_AUTH_HTML, RouteManifest::GATE_ADMIN_HTML => 302,
                // Two different 400s from two different middleware. The CODE is
                // what distinguishes them, and RegistrarAuthGateTest asserts it;
                // here only the status is available, so both arms share it.
                RouteManifest::GATE_HUB_PROTOCOL, RouteManifest::GATE_ALEXA => 400,
                default => self::fail('unhandled gate: ' . $route['gate']),
            };

            self::assertSame(
                $expected,
                $response->statusCode,
                sprintf(
                    '%s answered %d in the COMPOSED table but its gate (%s) requires %d — '
                    . 'an earlier route pattern is probably shadowing it',
                    RouteManifest::key($route),
                    $response->statusCode,
                    $route['gate'],
                    $expected,
                ),
            );
        }
    }

    /**
     * The set of routes carrying NO route middleware must not grow silently.
     */
    public function testUngatedRoutesAreExactlyTheKnownSet(): void
    {
        $router = $this->runRegistrar('registerRoutes');

        $ungated = [];
        foreach ($router->getRoutes() as $method => $routes) {
            foreach ($routes as $route) {
                if ($route['middleware'] === []) {
                    $ungated[] = $method . ' ' . $route['path'];
                }
            }
        }
        sort($ungated);

        $expected = self::UNGATED_ROUTES;
        sort($expected);

        self::assertSame(
            $expected,
            $ungated,
            "the set of routes registered WITHOUT route middleware changed.\nNewly ungated: ["
            . implode(', ', array_diff($ungated, $expected))
            . "]\nNo longer ungated: ["
            . implode(', ', array_diff($expected, $ungated))
            . ']',
        );
    }

    /**
     * S-hub-identity-11 (finding phlix-hub-identity-009) — BOTH facts about the
     * token endpoint, pinned in the same place the gate set lives:
     *  1. `POST /oauth/token` is STILL middleware-free: the cure deliberately
     *     did NOT bolt a throttle middleware onto the route; the S92 law that
     *     the caller is a client, not a session, stands unchanged;
     *  2. the budget now lives IN the controller: the OAUTH_TOKEN limiter is
     *     consulted before any client authentication work (peek-before-work),
     *     failures-only recording across the client-secret, refresh and code
     *     grant arms, and the container boundary wires the dedicated profile.
     * A regression that moves the gate onto the route (fact 1) or quietly
     * deletes the in-controller budget (fact 2) reddens here.
     */
    public function testOAuthTokenRateLimitLawStaysWithTheMiddlewareFreeRoute(): void
    {
        $router = $this->runRegistrar('registerRoutes');
        $table  = $this->routeMiddlewareByKey($router);

        self::assertArrayHasKey('POST /oauth/token', $table);
        self::assertSame(
            [],
            $table['POST /oauth/token'],
            'POST /oauth/token must stay registered WITHOUT route middleware — the credential budget '
            . 'belongs to the controller (S-hub-identity-11); a middleware here would re-gate the client surface',
        );

        $controllerSource = (string) file_get_contents(
            __DIR__ . '/../../../../src/Http/Controllers/OAuthController.php',
        );
        $budgetPieces = [
            'self::RATE_LIMIT_KEY_PREFIX',
            '$this->checkRateLimit($ipKey, $clientKey)',
            '$this->recordFailedAttempt($ipKey, $clientKey)',
            '$this->recordFailedGrant($response, $ipKey, $clientKey)',
            'RateLimitException',
        ];
        foreach ($budgetPieces as $token) {
            self::assertStringContainsString(
                $token,
                $controllerSource,
                'OAuthController::token() lost the in-controller OAUTH_TOKEN budget piece "' . $token . '" '
                . '(the middleware-free route is NOT middleware-free of a budget — it carries its own)',
            );
        }

        $providerSource = (string) file_get_contents(
            __DIR__ . '/../../../../src/Common/Container/Providers/HubServicesProvider.php',
        );
        self::assertStringContainsString(
            "->parameter('limiter', get(RateLimitProfiles::OAUTH_TOKEN))",
            $providerSource,
            'the container must hand OAuthController the dedicated OAUTH_TOKEN limiter (S-hub-identity-11)',
        );
    }

    /**
     * Review hub Minor 54 (cure behavior): the twelve de-gated legacy SSR
     * pointers must answer an UNAUTHENTICATED GET with a 302 to their SPA
     * destination — the destination the gate used to discard. This is the
     * end-to-end half of the law; the UNGATED_ROUTES const above pins that
     * the middleware was removed, this pins what the caller now actually
     * receives (the SPA route, not `/app/login`). A regression that silently
     * re-gates the family, or repoints a pointer, reddens here.
     */
    public function testPublicPointersLandOnTheirSpaDestinationsWithoutASession(): void
    {
        $router = $this->runRegistrar('registerRoutes');

        $destinations = [
            '/my-servers' => '/app/servers',
            '/claim-server' => '/app/servers',
            '/invite-links' => '/app/invite-links',
            '/hub-settings' => '/app/admin/settings',
            '/audit-logs' => '/app/admin/audit-logs',
            '/logs' => '/app/admin/logs',
            '/federation' => '/app/federation',
            '/federation/shares' => '/app/federation/shares',
            '/servers/srv-42' => '/app/servers/srv-42',
            '/requests' => '/app/requests',
            '/shared-with-me' => '/app/shared-with-me',
            '/manage-shares' => '/app/shares',
        ];

        foreach ($destinations as $path => $destination) {
            $response = $router->dispatch($this->request('GET', $path));

            self::assertSame(302, $response->statusCode, $path . ' must 302 without a session');
            self::assertSame(
                $destination,
                $response->headers['Location'] ?? null,
                $path . ' must point at its SPA destination, not /app/login'
            );
        }
    }

    /**
     * phlix-hub-once-090 — the two legacy pointers that interpolate a path
     * param into their Location (`/servers/{id}`, `/invite/{token}`) must
     * re-encode the segment. Router::decodePathParams() percent-DECODES every
     * captured segment before the handler sees it, so a raw concat puts those
     * bytes straight into the header: a %0d%0a-shaped value makes Workerman's
     * head builder silently DROP the Location line (the 302 leaves with no
     * redirect at all — a dead pointer that looks healthy above the socket),
     * and a decoded space ships a field value that is not a URI-reference.
     * Both shapes are pinned for both sites, and the CR/LF case additionally
     * at the wire: the rendered head must still carry the Location line.
     */
    public function testLegacyParamPointersReEncodeTheInterpolatedSegment(): void
    {
        $router = $this->runRegistrar('registerRoutes');

        // %0d%0a-shaped id / token — decodes to a raw CR+LF prefix.
        $crlfId = $router->dispatch($this->request('GET', '/servers/%0d%0aevil'));
        self::assertSame(302, $crlfId->statusCode);
        self::assertSame(
            '/app/servers/%0D%0Aevil',
            $crlfId->headers['Location'] ?? null,
            'a %0d%0a-shaped id must ship percent-encoded, never as raw CR/LF bytes',
        );

        $crlfToken = $router->dispatch($this->request('GET', '/invite/%0d%0aevil'));
        self::assertSame(302, $crlfToken->statusCode);
        self::assertSame(
            '/app/invite/%0D%0Aevil',
            $crlfToken->headers['Location'] ?? null,
            'a %0d%0a-shaped token must ship percent-encoded too',
        );

        // Space-shaped id / token — %20 decodes to a literal space, which is
        // not a legal field value for a URI-reference; the pointer must
        // round-trip it back to %20.
        $spaceId = $router->dispatch($this->request('GET', '/servers/aa%20bb'));
        self::assertSame(302, $spaceId->statusCode);
        self::assertSame('/app/servers/aa%20bb', $spaceId->headers['Location'] ?? null);

        $spaceToken = $router->dispatch($this->request('GET', '/invite/aa%20bb'));
        self::assertSame(302, $spaceToken->statusCode);
        self::assertSame('/app/invite/aa%20bb', $spaceToken->headers['Location'] ?? null);

        // The dropped-header law at the socket boundary: the vendor head
        // builder skips any header line whose value contains CR or LF, so
        // pre-fix this 302 rendered with NO Location at all. Post-fix the
        // encoded value survives and the line must appear in the head.
        $head = (string) $crlfId->toWorkermanResponse();
        self::assertStringContainsString(
            "Location: /app/servers/%0D%0Aevil\r\n",
            $head,
            'the rendered 302 head must carry the Location line — a raw CRLF value would be silently dropped',
        );

        $tokenHead = (string) $crlfToken->toWorkermanResponse();
        self::assertStringContainsString(
            "Location: /app/invite/%0D%0Aevil\r\n",
            $tokenHead,
            'same law on the invite pointer',
        );
    }

    /**
     * Every admin route in the manifest must be gated by BOTH middleware, in
     * that order — proven structurally as well as by dispatch, so a chain that
     * ran the admin check BEFORE auth (which would 401 for the wrong reason)
     * cannot masquerade as correct.
     */
    public function testAdminRoutesCarryAuthThenAdminMiddleware(): void
    {
        $router = $this->runRegistrar('registerRoutes');
        $table  = $this->routeMiddlewareByKey($router);

        foreach (RouteManifest::allRoutes() as $route) {
            if (
                $route['gate'] !== RouteManifest::GATE_ADMIN
                && $route['gate'] !== RouteManifest::GATE_ADMIN_HTML
            ) {
                continue;
            }
            $key = RouteManifest::key($route);
            self::assertArrayHasKey($key, $table, $key . ' is not in the composed route table');

            self::assertSame(
                [$this->authMiddleware, $this->adminMiddleware],
                $table[$key],
                $key . ' must be gated [AuthMiddleware, AdminMiddleware], in that order',
            );
        }
    }

    /**
     * Auth-only routes must carry exactly the real AuthMiddleware.
     */
    public function testAuthOnlyRoutesCarryTheRealAuthMiddleware(): void
    {
        $router = $this->runRegistrar('registerRoutes');
        $table  = $this->routeMiddlewareByKey($router);

        foreach (RouteManifest::allRoutes() as $route) {
            if (
                $route['gate'] !== RouteManifest::GATE_AUTH_JSON
                && $route['gate'] !== RouteManifest::GATE_AUTH_HTML
            ) {
                continue;
            }
            $key = RouteManifest::key($route);
            self::assertArrayHasKey($key, $table, $key . ' is not in the composed route table');

            self::assertContains(
                $this->authMiddleware,
                $table[$key],
                $key . ' must be gated by the real AuthMiddleware',
            );
        }
    }

    /**
     * `"METHOD path"` → the middleware chain the router holds for it.
     *
     * @return array<string, array<int, callable>>
     */
    private function routeMiddlewareByKey(Router $router): array
    {
        $table = [];
        foreach ($router->getRoutes() as $method => $routes) {
            foreach ($routes as $route) {
                $table[$method . ' ' . $route['path']] = $route['middleware'];
            }
        }

        return $table;
    }
}
