<?php

/**
 * Phlix Hub component: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\RouteRegistration;

use Phlix\Hub\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;

use function sprintf;

/**
 * S-hub-once-17 — the admin OAuth-client trio sits behind the REAL auth+admin
 * chain, and the refusal bodies are pinned to their EXACT bytes.
 *
 * {@see RegistrarAuthGateTest} already drives every manifest route for status
 * codes; what this suite adds is the envelope law the finding turns on: an
 * admin-only surface must refuse with the SAME bytes as every other admin route
 * ({@code {"error":"Unauthorized","code":"auth.required"}} /
 * {@code {"error":"Forbidden","code":"auth.not_admin"}}) — no bespoke shape, no
 * leaked detail. A future "helpful" tweak to these frames (naming the required
 * role, echoing the client id) is exactly the drift this pin convicts, because
 * the clients of this estate parse those bytes.
 *
 * The router under test is the one the PRODUCTION registrar built — the same
 * machinery the rest of the S174 family uses, so a deleted route line or a
 * dropped middleware entry fails here rather than shipping.
 *
 * @package Phlix\Hub\Tests\Unit\Http\RouteRegistration
 */
final class AdminOAuthClientRoutesTest extends RouteRegistrationTestCase
{
    private const REGISTRAR = 'registerAdminOAuthClientRoutes';

    private const UNAUTHORIZED_BYTES = '{"error":"Unauthorized","code":"auth.required"}';

    private const FORBIDDEN_BYTES = '{"error":"Forbidden","code":"auth.not_admin"}';

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function routeProvider(): iterable
    {
        yield 'list' => ['GET', '/api/v1/admin/oauth-clients'];
        yield 'register' => ['POST', '/api/v1/admin/oauth-clients'];
        yield 'disable' => ['POST', '/api/v1/admin/oauth-clients/c-1/disable'];
    }

    /**
     * Every admin OAuth-client route is registered in the production registrar —
     * dispatching anonymously must NOT 404 (the S174 deleted-line failure mode).
     */
    #[DataProvider('routeProvider')]
    public function testEveryRouteIsRegisteredAndGated(string $method, string $url): void
    {
        $router = $this->runRegistrar(self::REGISTRAR);

        $response = $this->dispatchExpectingRegistered(
            $router,
            $this->request($method, $url),
            sprintf('%s %s vanished from the production registrar', $method, $url),
        );
        self::assertSame(401, $response->statusCode);
    }

    /**
     * Anonymous callers get the byte-identical auth.required frame — the same
     * envelope AdminMiddleware's siblings answer with, asserted to the BYTE.
     */
    #[DataProvider('routeProvider')]
    public function testAnonymousCallersGetTheByteIdenticalUnauthorizedEnvelope(string $method, string $url): void
    {
        $router = $this->runRegistrar(self::REGISTRAR);

        $response = $router->dispatch($this->request($method, $url));
        self::assertSame(401, $response->statusCode);
        self::assertSame(self::UNAUTHORIZED_BYTES, (string) $response->body);
    }

    /**
     * Authenticated non-admins get the byte-identical auth.not_admin frame,
     * proved through the REAL AdminMiddleware (the stub repository reports every
     * id as existing and none as admin, exactly like the S174 machinery).
     */
    #[DataProvider('routeProvider')]
    public function testNonAdminGetTheByteIdenticalForbiddenEnvelope(string $method, string $url): void
    {
        $router = $this->runRegistrar(self::REGISTRAR);

        $response = $router->dispatch($this->request($method, $url, 'u-not-admin'));
        self::assertSame(403, $response->statusCode);
        self::assertSame(self::FORBIDDEN_BYTES, (string) $response->body);
    }

    /**
     * The registrar resolves the gate pair it claims: both middlewares must be
     * the same instances the shell holds (belt for any future refactor that
     * swaps in a permissive chain).
     */
    public function testTheRegistrarResolvesTheAuthAndAdminMiddlewares(): void
    {
        $router = $this->runRegistrar(self::REGISTRAR);

        // Dispatching ANY registered route anonymously proves the middleware
        // objects actually installed are the ones refusing 401 — a different
        // (reflection-built, uninitialised) AuthMiddleware could not produce the
        // byte-identical frame asserted above.
        $response = $router->dispatch($this->request('GET', '/api/v1/admin/oauth-clients'));
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(401, $response->statusCode);
        self::assertSame(self::UNAUTHORIZED_BYTES, (string) $response->body);

        // Route presence census: exactly the three documented verbs.
        $keys = $this->registeredKeys($router);
        self::assertSame([
            'GET /api/v1/admin/oauth-clients',
            'POST /api/v1/admin/oauth-clients',
            'POST /api/v1/admin/oauth-clients/{id}/disable',
        ], $keys);
    }

    public function testTheAdminGateRefusesBeforeTheControllerIsEverConstructed(): void
    {
        // The stub container hands the registrar a constructor-less controller;
        // if a non-admin request ever reached a handler it would Error on the
        // uninitialised readonly properties. A clean 403 therefore proves the
        // gate short-circuited — the middleware chain, not the handler, owns the
        // refusal.
        $router = $this->runRegistrar(self::REGISTRAR);

        $response = $router->dispatch($this->request('POST', '/api/v1/admin/oauth-clients', 'u-not-admin'));
        self::assertSame(403, $response->statusCode);
        self::assertSame(self::FORBIDDEN_BYTES, (string) $response->body);
    }
}
