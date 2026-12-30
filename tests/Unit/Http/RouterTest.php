<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http;

use BadMethodCallException;
use InvalidArgumentException;
use Phlix\Hub\Http\CorsPolicy;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Http\Router;
use Phlix\Hub\Tests\Support\Http\RouterClassHandlerProbe;
use Phlix\Hub\Tests\Support\Http\RouterClassHandlerProbeTwin;
use Phlix\Hub\Tests\Unit\Http\RouteRegistration\RouteManifest;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see Router} path matching — focused on the `{name}` single-segment
 * vs `{name:regex}` (multi-segment) placeholder support that lets the SPA shell serve
 * deep links like `/app/player/abc` (phlix_ui_missing.md #5).
 */
final class RouterTest extends TestCase
{
    private function request(string $method, string $path): Request
    {
        $r = new Request();
        $r->method = $method;
        $r->path = $path;
        return $r;
    }

    public function testSingleSegmentParamDoesNotMatchAcrossSlashes(): void
    {
        $router = new Router();
        $router->get(
            '/api/v1/servers/{id}',
            static fn (Request $r, array $p): Response => (new Response())->status(200)->json($p)
        );

        $hit = $router->dispatch($this->request('GET', '/api/v1/servers/abc'));
        self::assertSame(200, $hit->statusCode);

        // a second segment must NOT be swallowed by the single-segment {id}
        $miss = $router->dispatch($this->request('GET', '/api/v1/servers/abc/extra'));
        self::assertSame(404, $miss->statusCode);
    }

    public function testGreedyParamMatchesMultipleSegments(): void
    {
        $captured = null;
        $router = new Router();
        $router->get('/app/{path:.*}', static function (Request $r, array $p) use (&$captured): Response {
            $captured = $p['path'] ?? null;
            return (new Response())->status(200)->json(['ok' => true]);
        });

        foreach (['/app/browse', '/app/player/abc', '/app/media/123'] as $path) {
            $res = $router->dispatch($this->request('GET', $path));
            self::assertSame(200, $res->statusCode, "deep link {$path} should serve the shell");
        }
        self::assertSame('media/123', $captured); // last dispatch captured the full tail
    }

    public function testGreedyParamCapturesTheFullTail(): void
    {
        $captured = null;
        $router = new Router();
        $router->get('/app/{path:.*}', static function (Request $r, array $p) use (&$captured): Response {
            $captured = $p['path'] ?? null;
            return (new Response())->status(200)->json(['ok' => true]);
        });

        $router->dispatch($this->request('GET', '/app/player/abc'));
        self::assertSame('player/abc', $captured);
    }

    // --- POST route tests ---

    public function testPostRouteIsRegistered(): void
    {
        $router = new Router();
        $router->post('/api/v1/servers', static function (Request $r, array $p): Response {
            return (new Response())->status(201)->json(['created' => true]);
        });

        $res = $router->dispatch($this->request('POST', '/api/v1/servers'));
        self::assertSame(201, $res->statusCode);
    }

    public function testPostRouteDoesNotMatchGet(): void
    {
        $router = new Router();
        $router->post('/api/v1/servers', static fn (Request $r, array $p): Response => (new Response())->status(201));

        $res = $router->dispatch($this->request('GET', '/api/v1/servers'));
        self::assertSame(404, $res->statusCode);
    }

    // --- PUT route tests ---

    public function testPutRouteIsRegistered(): void
    {
        $router = new Router();
        $router->put(
            '/api/v1/servers/{id}',
            static fn (Request $r, array $p): Response => (new Response())->status(200)->json($p)
        );

        $res = $router->dispatch($this->request('PUT', '/api/v1/servers/123'));
        self::assertSame(200, $res->statusCode);
    }

    // --- PATCH route tests ---

    public function testPatchRouteIsRegistered(): void
    {
        $router = new Router();
        $router->patch(
            '/api/v1/servers/{id}',
            static fn (Request $r, array $p): Response => (new Response())->status(200)->json($p)
        );

        $res = $router->dispatch($this->request('PATCH', '/api/v1/servers/456'));
        self::assertSame(200, $res->statusCode);
    }

    // --- DELETE route tests ---

    public function testDeleteRouteIsRegistered(): void
    {
        $router = new Router();
        $router->delete(
            '/api/v1/servers/{id}',
            static fn (Request $r, array $p): Response => (new Response())->status(204)
        );

        $res = $router->dispatch($this->request('DELETE', '/api/v1/servers/789'));
        self::assertSame(204, $res->statusCode);
    }

    // --- group() tests ---

    public function testGroupAppliesPrefixToChildRoutes(): void
    {
        $router = new Router();
        $router->group('/api/v1', static function (Router $r): void {
            $r->get('/servers', static fn (Request $r, array $p): Response => (new Response())->status(200));
        });

        $res = $router->dispatch($this->request('GET', '/api/v1/servers'));
        self::assertSame(200, $res->statusCode);
    }

    public function testGroupAppliesMiddlewareToChildRoutes(): void
    {
        $middlewareState = new class {
            public bool $called = false;
        };
        $router = new Router();
        $router->group(
            '/api/v1',
            static function (Router $r): void {
                $r->get('/servers', static fn (Request $r, array $p): Response => (new Response())->status(200));
            },
            [static function (Request $req) use ($middlewareState): ?Response {
                $middlewareState->called = true;
                return null;
            }]
        );

        $router->dispatch($this->request('GET', '/api/v1/servers'));
        self::assertTrue($middlewareState->called);
    }

    public function testGroupRestoresPrefixAfterCallback(): void
    {
        $router = new Router();
        $router->group('/first', static function (Router $r): void {
            $r->get('/path', static fn (Request $r, array $p): Response => (new Response())->status(200));
        });
        // After group, prefix should be restored - this route should be at root
        $router->get('/other', static fn (Request $r, array $p): Response => (new Response())->status(200));

        self::assertSame(200, $router->dispatch($this->request('GET', '/other'))->statusCode);
        self::assertSame(200, $router->dispatch($this->request('GET', '/first/path'))->statusCode);
    }

    // --- getRoutes() tests ---

    public function testGetRoutesReturnsRegisteredRoutes(): void
    {
        $router = new Router();
        $router->get('/path1', static fn (Request $r, array $p): Response => (new Response()));
        $router->post('/path2', static fn (Request $r, array $p): Response => (new Response()));

        $routes = $router->getRoutes();
        self::assertArrayHasKey('GET', $routes);
        self::assertArrayHasKey('POST', $routes);
    }

    // --- Method not allowed tests ---

    public function testDispatchReturns404WhenMethodHasNoRoutes(): void
    {
        $router = new Router();
        $router->get('/path', static fn (Request $r, array $p): Response => (new Response()));

        $res = $router->dispatch($this->request('POST', '/path'));
        self::assertSame(404, $res->statusCode);
    }

    /**
     * R-HUB-W2-C1 law-pin: the router's unmatched-route fallback speaks the
     * unified member-facing 404 envelope minted in @phlix/contracts v0.5.5 —
     * the registered machine word `not_found` in `code`, and ONE human
     * sentence co-mirrored in `error` and `message` (the pinned `extractError`
     * read order is error-then-message, so both keys must carry the same
     * sentence). The bare HTTP phrase `Not Found` is on the member-channel ban
     * list (\Phlix\Hub\Tests\Unit\Http\Controllers\MemberErrorProseTest); the
     * sentence here is Router's own shipped wording, kept verbatim.
     * `assertSame` on the decoded body pins the key ORDER (error, code,
     * message) as well as the values — the canonical envelope shape.
     */
    public function testUnmatchedRouteEmitsTheUnifiedNotFoundEnvelope(): void
    {
        $router = new Router();
        $router->get('/path', static fn (Request $r, array $p): Response => (new Response())->status(200));

        $miss = $router->dispatch($this->request('GET', '/never/registered'));
        self::assertSame(404, $miss->statusCode);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $miss->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [
                'error' => 'The requested resource was not found',
                'code' => 'not_found',
                'message' => 'The requested resource was not found',
            ],
            $decoded,
            'router 404 must carry the unified error/code/message envelope (R-HUB-W2-C1)',
        );
    }

    // --- S-hub-once-14 (hub-once-061): 404 content negotiation ---

    /**
     * Build a request carrying an explicit `Accept` header. The plain
     * request() helper deliberately sets NO headers — that posture is what
     * pins the JSON default for callers that never ask for HTML.
     */
    private function requestWithAccept(string $method, string $path, string $accept): Request
    {
        $r = $this->request($method, $path);
        $r->headers['ACCEPT'] = $accept;
        return $r;
    }

    public function testHtmlAcceptOnPagePathEmitsMinimalHtml404Document(): void
    {
        $router = new Router();
        $router->get('/path', static fn (Request $r, array $p): Response => (new Response())->status(200));

        $miss = $router->dispatch(
            $this->requestWithAccept(
                'GET',
                '/serverss',
                'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'
            )
        );

        self::assertSame(404, $miss->statusCode);
        self::assertSame('text/html; charset=utf-8', $miss->headers['Content-Type'] ?? null);

        $body = (string) $miss->body;
        self::assertStringContainsString('<!DOCTYPE html>', $body);
        self::assertStringContainsString('<title>404', $body);
        self::assertStringNotContainsString('not_found', $body, 'the machine code never rides the human page');
    }

    /**
     * S-once-022 (hub-once-092): the human 404 page carries a route home —
     * a static link to the portal's server list — and nothing else. The
     * link is a compile-time literal, so the requested path never rides the
     * body: a script-shaped probe stays out raw AND escaped, and the
     * response headers are exactly the ones the pre-link page sent.
     */
    public function testHtml404PageLinksToThePortalAndNeverInterpolatesThePath(): void
    {
        $router = new Router();
        $router->get('/path', static fn (Request $r, array $p): Response => (new Response())->status(200));

        $probe = '/never-registered/<script>alert(1)</script>';
        $miss = $router->dispatch($this->requestWithAccept('GET', $probe, 'text/html'));

        self::assertSame(404, $miss->statusCode);
        self::assertSame('text/html; charset=utf-8', $miss->headers['Content-Type'] ?? null);

        $body = (string) $miss->body;
        self::assertStringContainsString('<a href="/app/servers">return to the portal</a>', $body);
        self::assertStringNotContainsString('<script>', $body, 'no path bytes ride the 404 page raw');
        self::assertStringNotContainsString('alert(1)', $body, 'nor any fragment of them');
        self::assertStringNotContainsString(
            htmlspecialchars($probe, ENT_QUOTES),
            $body,
            'nor an escaped form of them — the body is a fixed literal'
        );
    }

    public function testHtmlAcceptOnApiPathKeepsTheJsonEnvelope(): void
    {
        $router = new Router();

        $miss = $router->dispatch($this->requestWithAccept('GET', '/api/v1/typo', 'text/html'));
        self::assertSame(404, $miss->statusCode);
        self::assertSame('application/json', $miss->headers['Content-Type'] ?? null);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $miss->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [
                'error' => 'The requested resource was not found',
                'code' => 'not_found',
                'message' => 'The requested resource was not found',
            ],
            $decoded,
            'the /api machine surface keeps the envelope even under Accept: text/html',
        );
    }

    public function testNonGetVerbWithHtmlAcceptStillGetsJsonEnvelope(): void
    {
        $router = new Router();

        // Fail-closed method gate: only GET/HEAD probes can reach the HTML
        // arm; a hand-crafted POST (or any write verb) is machine-shaped.
        $miss = $router->dispatch($this->requestWithAccept('POST', '/serverss', 'text/html'));
        self::assertSame(404, $miss->statusCode);
        self::assertSame('application/json', $miss->headers['Content-Type'] ?? null);
    }

    public function testPreflightDenialUnderHtmlAcceptStaysTheJsonDenyFrame(): void
    {
        $router = new Router();

        // The OPTIONS arms answer through the same notFound(); the method
        // gate keeps their documented byte-identical JSON denial absolute,
        // whatever a probe puts in Accept.
        $miss = $router->dispatch($this->requestWithAccept('OPTIONS', '/never/registered', 'text/html'));
        self::assertSame(404, $miss->statusCode);
        self::assertSame('application/json', $miss->headers['Content-Type'] ?? null);
    }

    // --- Middleware returning response early ---

    public function testGroupMiddlewareCanReturnEarlyResponse(): void
    {
        $router = new Router();
        $earlyResponse = (new Response())->status(401);
        $router->group(
            '/api',
            static function (Router $r): void {
                $r->get('/protected', static fn (Request $r, array $p): Response => (new Response())->status(200));
            },
            [static function (Request $req) use ($earlyResponse): Response {
                return $earlyResponse;
            }]
        );

        $res = $router->dispatch($this->request('GET', '/api/protected'));
        self::assertSame(401, $res->statusCode);
    }

    // --- Multiple params in path ---

    public function testMultipleParamsInPath(): void
    {
        $capturedState = new class {
            /** @var array<array-key, mixed> */
            public array $params = [];
        };
        $router = new Router();
        $router->get('/api/v1/{resource}/{id}', static function (Request $r, array $p) use ($capturedState): Response {
            $capturedState->params = $p;
            return (new Response())->status(200)->json($p);
        });

        $res = $router->dispatch($this->request('GET', '/api/v1/servers/123'));
        self::assertSame(200, $res->statusCode);
        self::assertSame('servers', $capturedState->params['resource']);
        self::assertSame('123', $capturedState->params['id']);
    }

    // --- Path params are passed to handler ---

    public function testPathParamsArePassedToHandler(): void
    {
        $receivedParams = null;
        $router = new Router();
        $router->get('/servers/{id}/details/{detail}', static function (
            Request $r,
            array $p,
        ) use (&$receivedParams): Response {
            $receivedParams = $p;
            return (new Response())->status(200)->json($p);
        });

        $router->dispatch($this->request('GET', '/servers/abc/details/def'));
        self::assertSame(['id' => 'abc', 'detail' => 'def'], $receivedParams);
    }

    // --- Group bookkeeping survives a throw (HUB-3.1 port of server SEC law) ---

    /**
     * A throw from inside a `group()` callback must not leak that group's
     * middleware onto routes registered AFTERWARDS.
     *
     * ## Why this is a security test and not a tidiness test
     *
     * `addRoute()` copies `$this->groupMiddleware` onto every route it creates, so a
     * leaked group middleware is silently attached to every later registration. The
     * live shape is `Application`'s route loaders — groups such as `/api/v1` carry
     * the auth gate, so one throw inside such a group (a logger, a config read, a
     * container miss) silently attaches that gate to every route registered
     * afterwards. The server's incident class was an allowlist middleware refusing
     * every non-LAN caller on later routes; the hub inherits the same defect from
     * the same shared lineage. `group()` restores its bookkeeping in a `finally`
     * for exactly that reason.
     *
     * DISCRIMINATING: this test is the pin for that `finally`. Replace the
     * `try/finally` with a plain post-callback restore and `/after` carries the
     * throwing group's middleware under the leaked `/boom` prefix, so the
     * registration assertions and the dispatch assertions below go red.
     */
    public function testAThrowInsideAGroupDoesNotLeakItsMiddlewareOntoLaterRoutes(): void
    {
        $ok = static fn (Request $r): Response => (new Response())->status(200)->json(['ok' => true]);
        $outerGate = static fn (Request $r): ?Response => null;
        // Stands in for an allowlist gate: if it leaks, later routes 403.
        $leakyGate = static fn (Request $r): Response => (new Response())->status(403)->json(['error' => 'nope']);

        $router = new Router();
        $router->group('/outer', static function (Router $r) use ($ok): void {
            $r->get('/a', $ok);
        }, [$outerGate]);

        $threw = false;
        try {
            $router->group('/boom', static function (Router $r) use ($ok): void {
                $r->get('/x', $ok);
                throw new \RuntimeException('registration blew up');
            }, [$leakyGate]);
        } catch (\RuntimeException $e) {
            $threw = true;
            self::assertSame('registration blew up', $e->getMessage());
        }
        self::assertTrue($threw, 'the exception itself must still propagate to the caller');

        $router->get('/after', $ok);

        // Hub routes are keyed by the COMPILED pattern (server keys by path).
        $routes = $router->getRoutes();

        // The PREFIX must be restored too, or the later route is registered at an
        // entirely different path (asserted first so the failure names that cause).
        self::assertArrayHasKey(
            '#^/after$#',
            $routes['GET'],
            'a route registered after a throwing group must not inherit its PREFIX either',
        );
        self::assertArrayNotHasKey('#^/boom/after$#', $routes['GET']);
        self::assertSame(
            [],
            $routes['GET']['#^/after$#']['middleware'],
            'a route registered after a throwing group must carry NO group middleware',
        );
        // Control: the non-throwing group's own route still has its middleware, so
        // this cannot pass by the router simply losing middleware everywhere.
        self::assertCount(1, $routes['GET']['#^/outer/a$#']['middleware']);

        // The consequence, asserted end to end: the later route is not gated.
        self::assertSame(200, $router->dispatch($this->request('GET', '/after'))->statusCode);
        self::assertSame(200, $router->dispatch($this->request('GET', '/outer/a'))->statusCode);
        // And the leaky middleware really would have produced a 403 had it leaked.
        self::assertSame(403, $router->dispatch($this->request('GET', '/boom/x'))->statusCode);
    }

    /**
     * NESTED case: the restore puts back the PREVIOUS prefix and middleware, not
     * empty ones — including when the nested group throws.
     *
     * Both halves matter. Restoring to empty would silently drop the OUTER group's
     * gate from every sibling route registered after a nested group, which is the
     * same class of defect as the leak, in the opposite direction: routes that were
     * meant to be gated would stop being gated.
     *
     * DISCRIMINATING: dropping the `finally` makes `/inner-boom` leak, so `/c` is
     * registered under the wrong prefix (`/inner-boom/c`) with two middleware
     * instead of one, and all three assertions on it fail.
     */
    public function testANestedGroupRestoresThePreviousPrefixAndMiddlewareNotEmptyOnes(): void
    {
        $ok = static fn (Request $r): Response => (new Response())->status(200)->json(['ok' => true]);
        $outerGate = static fn (Request $r): ?Response => null;
        $innerGate = static fn (Request $r): ?Response => null;

        $router = new Router();
        $router->group('/outer', static function (Router $r) use ($ok, $innerGate): void {
            $r->get('/a', $ok);

            // A nested group that completes normally.
            $r->group('/inner', static function (Router $n) use ($ok): void {
                $n->get('/b', $ok);
            }, [$innerGate]);

            // A nested group that blows up mid-registration.
            try {
                $r->group('/inner-boom', static function (Router $n): void {
                    throw new \RuntimeException('nested registration blew up');
                }, [$innerGate]);
            } catch (\RuntimeException) {
                // swallowed on purpose: the point is what the router looks like now
            }

            // Registered back at the OUTER level, after both nested groups.
            $r->get('/c', $ok);
        }, [$outerGate]);

        $routes = $router->getRoutes();

        self::assertArrayHasKey('#^/outer/a$#', $routes['GET']);
        self::assertCount(1, $routes['GET']['#^/outer/a$#']['middleware']);

        // Nested groups OVERWRITE the prefix rather than concatenating it — a
        // pre-existing quirk, asserted so this test documents the real behaviour
        // instead of an assumed one.
        self::assertArrayHasKey('#^/inner/b$#', $routes['GET']);
        self::assertCount(2, $routes['GET']['#^/inner/b$#']['middleware'], 'outer + inner');

        // THE POINT: after a nested group — throwing or not — the outer prefix and
        // the outer middleware are both back, and neither has been cleared.
        self::assertArrayHasKey(
            '#^/outer/c$#',
            $routes['GET'],
            'the outer prefix must be restored after a nested group throws, not left leaked',
        );
        self::assertCount(
            1,
            $routes['GET']['#^/outer/c$#']['middleware'],
            'the OUTER middleware must be restored — not cleared to [], and not left with the inner one',
        );
        self::assertSame($outerGate, $routes['GET']['#^/outer/c$#']['middleware'][0]);
    }

    // --- S-hub-edge-09 (findings hub-edge-011 / hub-edge-031) ---

    public function testBucketedScanKeepsFirstRegisteredPatternWinningOnOverlap(): void
    {
        $router = new Router();
        // Both live in bucket `api`; the greedy wildcard is registered FIRST,
        // so the registration-order scan (old and new alike) must let it win.
        $router->get(
            '/api/{x:.*}',
            static fn (Request $r, array $p): Response => (new Response())->status(200)->json($p)
        );
        $router->get('/api/v1/y', static fn (): Response => (new Response())->status(418));

        $hit = $router->dispatch($this->request('GET', '/api/v1/y'));
        self::assertSame(200, $hit->statusCode);
        $decoded = json_decode((string) $hit->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('v1/y', $decoded['x']);
    }

    public function testWildcardBeforeBucketLiteralWinsAndOrderReversesWithRegistration(): void
    {
        // Wildcard `/{a}/y` registered BEFORE the literal `/x/y`: the wildcard
        // pattern is seeded in front, so it answers — as the old full-table
        // scan answered.
        $first = new Router();
        $first->get('/{a}/y', static fn (Request $r, array $p): Response => (new Response())->status(200)->json($p));
        $first->get('/x/y', static fn (): Response => (new Response())->status(418));
        $hit = $first->dispatch($this->request('GET', '/x/y'));
        self::assertSame(200, $hit->statusCode, 'wildcard registered first keeps its first-match win');
        $decoded = json_decode((string) $hit->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('x', $decoded['a']);

        // Reversed registration: bucket `/x/y` existed first, so the later
        // wildcard is APPENDED after it — the literal keeps winning.
        $second = new Router();
        $second->get('/x/y', static fn (Request $r, array $p): Response => (new Response())
            ->status(200)->json(['literal' => true]));
        $second->get('/{a}/y', static fn (): Response => (new Response())->status(418));
        $hit = $second->dispatch($this->request('GET', '/x/y'));
        self::assertSame(200, $hit->statusCode, 'literal registered first keeps its first-match win');
        $decoded = json_decode((string) $hit->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(true, $decoded['literal']);
    }

    public function testMetacharacterFirstSegmentIsNeverStrandedByBucketing(): void
    {
        // '.' is a regex metacharacter and the pattern builder does not quote
        // literals, so `/a.b` genuinely matches `/aXb` — exactly what the old
        // scan answered. Such a route cannot be bucketed (its match set leaks
        // outside its own first segment), so it must land on the always-scanned
        // wildcard arm.
        $router = new Router();
        $router->get('/a.b', static fn (): Response => (new Response())->status(200)->json(['metachar' => true]));

        $hit = $router->dispatch($this->request('GET', '/aXb'));
        self::assertSame(200, $hit->statusCode, 'a bucket key must never drop a metacharacter match');
        $miss = $router->dispatch($this->request('GET', '/ab'));
        self::assertSame(404, $miss->statusCode);
    }

    public function testReRegisteringAPatternTakesTheNewHandlerAndKeepsTableOrder(): void
    {
        $router = new Router();
        $router->get('/dup', static fn (): Response => (new Response())->status(200)->json(['who' => 'first']));
        $router->get('/other', static fn (): Response => (new Response())->status(200)->json(['who' => 'between']));
        $router->get('/dup', static fn (): Response => (new Response())->status(200)->json(['who' => 'again']));

        $dupResponse = $router->dispatch($this->request('GET', '/dup'));
        $decoded = json_decode((string) $dupResponse->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('again', $decoded['who'], 'the LATER handler wins…');

        $routeKeys = array_keys($router->getRoutes()['GET']);
        self::assertSame(
            ['#^/dup$#', '#^/other$#'],
            $routeKeys,
            '…at the ORIGINAL position — the index keeps insertion order',
        );
    }

    public function testOptionsPreflightFindsVerbsAcrossBucketsAndWildcards(): void
    {
        $router = new Router(new CorsPolicy(['app://-']));
        $router->get('/{w}/tail', static fn (): Response => (new Response())->status(200));
        $router->put('/a/tail', static fn (): Response => (new Response())->status(200));

        $preflight = $this->request('OPTIONS', '/a/tail');
        $preflight->headers['Origin'] = 'app://-';
        $response = $router->dispatch($preflight);
        self::assertSame(204, $response->statusCode);
        self::assertSame('GET, OPTIONS, PUT', $response->headers['Access-Control-Allow-Methods']);
    }

    public function testClassStringHandlerIsResolvedOncePerRouter(): void
    {
        RouterClassHandlerProbe::reset();

        $router = new Router();
        $router->get('/probe/{a}', [RouterClassHandlerProbe::class, 'handle']);
        $router->post('/probe/{a}', [RouterClassHandlerProbe::class, 'handle']);

        $requests = [['GET', '/probe/x'], ['GET', '/probe/y'], ['POST', '/probe/z']];
        foreach ($requests as [$method, $path]) {
            self::assertSame(200, $router->dispatch($this->request($method, $path))->statusCode);
        }

        self::assertSame(1, RouterClassHandlerProbe::$constructions, 'one instance for every route and request');
        self::assertCount(3, RouterClassHandlerProbe::$seenIds);
        $uniqueIds = array_values(array_unique(RouterClassHandlerProbe::$seenIds));
        self::assertSame([RouterClassHandlerProbe::$seenIds[0]], $uniqueIds);

        // The cache is per router instance — and the hub builds exactly one
        // router per resident worker, which is what "once per worker" means.
        $other = new Router();
        $other->get('/probe/{a}', [RouterClassHandlerProbe::class, 'handle']);
        self::assertSame(200, $other->dispatch($this->request('GET', '/probe/w'))->statusCode);
        self::assertSame(2, RouterClassHandlerProbe::$constructions);
    }

    public function testClassStringHandlerKeepsItsFailFastExceptions(): void
    {
        RouterClassHandlerProbe::reset();
        $router = new Router();
        $router->get('/bad-method', [RouterClassHandlerProbe::class, 'noSuchMethod']);

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Handler ' . RouterClassHandlerProbe::class . '::noSuchMethod not found');
        $router->dispatch($this->request('GET', '/bad-method'));
    }

    /**
     * Law pin (S-hub-edge-09 r1 / MAJOR-1): the class-string instance cache is
     * keyed by the CLASS STRING, never by the method name. Two DIFFERENT handler
     * classes that share ONE public method name (`handle`) on two routes must
     * resolve to two distinct instances and each answer with its own class
     * label. A method-name cache key would hand the second route the first
     * class's cached instance — the wrong handler — and pass every single-class
     * test, so this is the arm the mutation matrix had no teeth against.
     */
    public function testClassStringHandlerCacheIsKeyedByClassNotMethodName(): void
    {
        RouterClassHandlerProbe::reset();
        RouterClassHandlerProbeTwin::reset();

        $router = new Router();
        $router->get('/first/{a}', [RouterClassHandlerProbe::class, 'handle']);
        $router->get('/second/{b}', [RouterClassHandlerProbeTwin::class, 'handle']);

        $hitOne = $router->dispatch($this->request('GET', '/first/one'));
        $hitTwo = $router->dispatch($this->request('GET', '/second/two'));

        self::assertSame(200, $hitOne->statusCode);
        self::assertSame(200, $hitTwo->statusCode);

        $bodyOne = json_decode((string) $hitOne->body, true, 512, JSON_THROW_ON_ERROR);
        $bodyTwo = json_decode((string) $hitTwo->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($bodyOne);
        self::assertIsArray($bodyTwo);
        self::assertSame(
            RouterClassHandlerProbe::class,
            $bodyOne['label'],
            'the first route answers from its own class',
        );
        self::assertSame(
            RouterClassHandlerProbeTwin::class,
            $bodyTwo['label'],
            'the second route must NOT be served by the first class — a '
            . 'method-name cache key would collide both on `handle`',
        );

        self::assertSame(1, RouterClassHandlerProbe::$constructions);
        self::assertSame(1, RouterClassHandlerProbeTwin::$constructions);
        self::assertNotSame(
            RouterClassHandlerProbe::$seenIds[0],
            RouterClassHandlerProbeTwin::$seenIds[0],
            'two class-string handlers, even sharing a method name, are two instances',
        );
    }

    /**
     * Law pin (S-hub-edge-09 r1 / MINOR-1): a wildcard registered AFTER a bucket
     * already exists is APPENDED into that live bucket (indexDispatchPattern's
     * foreach over existing buckets), so a request whose first segment selects
     * that bucket still reaches the wildcard. Without the append arm the bucket
     * is present-but-missing-the-wildcard, dispatchCandidates has no fallback,
     * and the request 404s where the legacy full-table scan matched.
     */
    public function testWildcardRegisteredAfterABucketLandsInThatBucket(): void
    {
        $router = new Router();
        // Literal first: creates bucket `x` (seeded with no wildcards).
        $router->get('/x/y', static fn (): Response => (new Response())->status(200)->json(['literal' => true]));
        // Wildcard AFTER the bucket exists — must be appended into bucket `x`.
        $router->get('/{a}/z', static fn (Request $r, array $p): Response => (new Response())->status(200)->json($p));

        // First segment `x` selects the live bucket; only the appended wildcard
        // can match `/x/z` there.
        $hit = $router->dispatch($this->request('GET', '/x/z'));
        self::assertSame(200, $hit->statusCode, 'late wildcard must reach the already-created bucket');
        $decoded = json_decode((string) $hit->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('x', $decoded['a']);
    }

    public function testBucketedDispatchMatchesTheLegacyFullTableScanAcrossTheRouteCorpus(): void
    {
        // Characterization pin (acceptance clause: "identical match outcomes
        // pinned by a characterization diff on the registered table"): replay
        // the hub's real route surface (the S174 golden manifest) plus
        // adversarial shapes onto ONE router, then require the new bucketed
        // scan to return, for every probe path, exactly what the OLD
        // unconditional full-table scan returned.
        $router = new Router();
        $marker = static function (string $path): callable {
            return static fn (): Response => (new Response())->status(200)->json(['matched' => $path]);
        };

        $extras = [
            ['GET', '/{wild}'],
            ['GET', '/a.m'],
            ['GET', '/x/{y:.*}/z'],
            ['POST', '/x/{y:.*}/z'],
            ['PUT', '/dup'],
            ['GET', '/dup'],
            ['GET', '/dup'], // re-registration of an existing key
            ['DELETE', 'relative/path'],
            ['GET', '/{p:.*}/q/r'],
            ['GET', '/weird+seg/t'],
        ];
        foreach ($extras as [$method, $path]) {
            $this->registerRoute($router, $method, $path, $marker($path));
        }

        foreach (RouteManifest::allRoutes() as $entry) {
            /** @var array{method: string, path: string, url: string, gate: string} $entry */
            $this->registerRoute($router, $entry['method'], $entry['path'], $marker($entry['path']));
        }

        // Belt (r1/MINOR-1): a wildcard registered AFTER the whole manifest —
        // every real bucket already exists — must be appended into each of them;
        // the `?/late-z` probes below select existing buckets where this route is
        // the only possible match, so dropping the append arm diverges here too.
        $this->registerRoute($router, 'GET', '/{lateWildcard}/late-z', $marker('/{lateWildcard}/late-z'));

        $table = $router->getRoutes();

        $probes = [
            '/', '', '/zz-unknown/1/2', '/HEALTH', '/aXm',
            '/weird%2Bseg/t', '/x/', '/x/a/b/z', '/dup/extra', '/q/r',
            '/x/late-z', '/api/late-z', '/app/late-z',
        ];
        foreach (RouteManifest::allRoutes() as $entry) {
            $probes[] = $entry['url'];
            $probes[] = $entry['path'] . '/extra';
            $url = $entry['url'];
            $slash = strlen($url) > 2 ? strpos($url, '/', 2) : false;
            $probes[] = $slash === false ? $url : substr($url, 0, $slash);
            $probes[] = preg_replace('/\{[a-zA-Z_]+(?::[^{}]+)?\}/', 'seg-1', $entry['path']) ?? $entry['path'];
            $probes[] = preg_replace('/\{[a-zA-Z_]+(?::[^{}]+)?\}/', 'deep/one/two', $entry['path']) ?? $entry['path'];
        }

        foreach (array_keys($table) as $method) {
            foreach ($probes as $path) {
                $expected = self::legacyMatchedPath($table, $method, $path);

                $response = $router->dispatch($this->request($method, $path));
                $actual = null;
                if ($response->statusCode === 200) {
                    $decoded = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);
                    self::assertIsArray($decoded);
                    $actual = $decoded['matched'];
                }

                self::assertSame(
                    $expected,
                    $actual,
                    "bucketed dispatch diverged from the legacy scan for {$method} {$path}",
                );
            }
        }
    }

    /**
     * Reference oracle for the characterization test: the OLD dispatch loop —
     * walk every registered pattern of the verb in table insertion order,
     * first `preg_match` hit wins. Returns the matched route's registered path
     * template, or null for a 404.
     *
     * @param array<string, array<string, array{
     *     handler: callable|array{0: class-string|object, 1: string},
     *     middleware: array<int, callable>,
     *     path: string,
     *     template: string
     * }>> $table
     */
    private static function legacyMatchedPath(array $table, string $method, string $path): ?string
    {
        if (!isset($table[$method])) {
            return null;
        }

        foreach ($table[$method] as $pattern => $route) {
            if (preg_match((string) $pattern, $path) === 1) {
                return $route['path'];
            }
        }

        return null;
    }

    /**
     * Law pin (S-hub-edge-22, finding hub-edge-026): a route pattern PCRE
     * rejects must die AT REGISTRATION, not live on as a permanently dead
     * route. Pre-fix, `{name:[unclosed}` compiled to a broken pattern that
     * `preg_match()` answered FALSE to on every dispatch — the route silently
     * never answered, with no boot error and no log.
     *
     * BOOT-TIME, NOT DISPATCH-TIME: the `self::fail()` sits INSIDE the try,
     * around the registration call itself. If the compile check were deferred
     * to dispatch, `$router->get(...)` would return normally, the fail() line
     * would run, and this test is red even though a later request "fails".
     * The empty route table after the caught throw is the second half of that
     * pin: a boot error leaves nothing in the dispatch table to fail later.
     *
     * DISCRIMINATING (red-first, /tmp/px-d30edg22-S-edge-022/redfirst.log):
     * against pre-fix src this test is red at the fail() line — registration
     * happily returns and the broken route is stored.
     */
    public function testAPatternThatFailsPcreCompilationThrowsAtRegistration(): void
    {
        $ok = static fn (): Response => (new Response())->status(200);

        $router = new Router();
        $caught = null;
        try {
            $router->get('/bad/{name:[unclosed}', $ok);
            self::fail('addRoute() must throw on a pattern PCRE rejects, at registration');
        } catch (InvalidArgumentException $e) {
            $caught = $e->getMessage();
        }

        self::assertStringContainsString('compiles to a pattern PCRE rejects', $caught);
        self::assertStringContainsString('/bad/{name:[unclosed}', $caught, 'the message must name the offending route');
        self::assertStringContainsString('missing terminating ]', $caught, 'the PCRE reason must ride the message');

        // The boot error happened BEFORE any table write: there is no dead
        // route left in the table, and dispatching the router cannot be the
        // place this pattern first shows up as broken.
        self::assertSame([], $router->getRoutes()['GET'] ?? []);
        self::assertSame(404, $router->dispatch($this->request('GET', '/bad/anything'))->statusCode);
    }

    /**
     * Second compile-reject shape (unbalanced group, not a character class):
     * the check probes the FINISHED pattern, so any PCRE failure — whatever
     * its reason — must throw at registration. Pinned separately so mutating
     * the check to special-case one PCRE error text goes red on the other.
     */
    public function testAnUnbalancedGroupPatternAlsoThrowsAtRegistration(): void
    {
        $ok = static fn (): Response => (new Response())->status(200);

        $router = new Router();
        $caught = null;
        try {
            $router->post('/oops/{p:(unclosed}', $ok);
            self::fail('addRoute() must throw on any pattern PCRE rejects, at registration');
        } catch (InvalidArgumentException $e) {
            $caught = $e->getMessage();
        }

        self::assertStringContainsString('compiles to a pattern PCRE rejects', $caught);
        self::assertStringContainsString('/oops/{p:(unclosed}', $caught);
        self::assertSame([], $router->getRoutes()['POST'] ?? []);
    }

    /**
     * Law pin (S-hub-edge-22, finding hub-edge-043): re-registering a pattern
     * whose middleware chain DIFFERS convicts at boot. The pre-fix router
     * overwrote the stored entry wholesale — an ungated re-declaration of a
     * protected path silently stripped its gate with zero signal.
     *
     * The refusal must be BEFORE the write, so the test also pins the stored
     * entry after the caught throw: chain intact (same gate instance), first
     * handler still the one that answers, gate still runs.
     *
     * DISCRIMINATING (red-first): against pre-fix src the second registration
     * silently replaces [gate] with [] and this test is red at the fail() line.
     */
    public function testReRegisteringWithADifferentMiddlewareSetThrowsAndKeepsTheStoredEntry(): void
    {
        $gateState = new class {
            public int $hits = 0;
        };
        $gate = static function (Request $r) use ($gateState): ?Response {
            $gateState->hits++;
            return null;
        };

        $router = new Router();
        $router->group(
            '/api',
            static function (Router $r): void {
                $r->get('/dup', static fn (): Response => (new Response())->status(200)->json(['who' => 'first']));
            },
            [$gate]
        );

        // The exact incident class from the finding: a later, UNGATED
        // re-declaration of the same path.
        $stripped = static fn (): Response => (new Response())->status(200)->json(['who' => 'stripped']);
        $caught = null;
        try {
            $router->get('/api/dup', $stripped);
            self::fail('re-registering with a different middleware set must throw at boot');
        } catch (InvalidArgumentException $e) {
            $caught = $e->getMessage();
        }

        self::assertStringContainsString('different middleware chain', $caught);
        self::assertStringContainsString('refused at boot', $caught);

        // The refusal happened BEFORE the write: the stored chain is intact...
        $stored = $router->getRoutes()['GET']['#^/api/dup$#'];
        self::assertSame([$gate], $stored['middleware'], 'the gate must still be bound');
        // ...and the FIRST handler still answers, gate included — the stripped
        // replacement never entered the table.
        $res = $router->dispatch($this->request('GET', '/api/dup'));
        $decoded = json_decode((string) $res->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('first', $decoded['who'], 'the rejected re-registration must not replace the handler');
        self::assertSame(1, $gateState->hits, 'the gate still runs on the protected path');
    }

    /**
     * Both-ways arm (S-hub-edge-22): reordering the SAME middleware objects is
     * a different chain — gate order is security semantics (auth-before-log is
     * not log-before-auth), so it convicts too. Pinned separately from the
     * add/remove arm so a mutation that only compares array COUNTS goes red.
     */
    public function testReRegisteringWithTheSameMiddlewareReorderedThrows(): void
    {
        $g1 = static fn (Request $r): ?Response => null;
        $g2 = static fn (Request $r): ?Response => null;

        $router = new Router();
        $router->group(
            '/api',
            static function (Router $r): void {
                $r->get('/order', static fn (): Response => (new Response())->status(200));
            },
            [$g1, $g2]
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('different middleware chain');
        $router->group(
            '/api',
            static function (Router $r): void {
                $r->get('/order', static fn (): Response => (new Response())->status(204));
            },
            [$g2, $g1]
        );
    }

    /**
     * THE REGRESSION RISK OF THIS CHANGE, pinned explicitly: an IDENTICAL
     * middleware set must keep the documented S-hub-edge-09 behavior — the
     * LATER handler wins, at the FIRST position, index untouched. If the new
     * conflict check over-fits (e.g. rejects every re-registration), this is
     * the test that says so.
     *
     * Green before AND after the fix by design: it pins preserved behavior,
     * not the new throw. (The pre-fix red-first evidence lives on the
     * convicting arms; see redfirst.log.)
     */
    public function testReRegisteringWithTheIdenticalMiddlewareSetKeepsLaterHandlerWins(): void
    {
        $gateState = new class {
            public int $hits = 0;
        };
        $gate = static function (Request $r) use ($gateState): ?Response {
            $gateState->hits++;
            return null;
        };

        $router = new Router();
        $router->group(
            '/api',
            static function (Router $r): void {
                $r->get('/dup', static fn (): Response => (new Response())->status(200)->json(['who' => 'first']));
            },
            [$gate]
        );
        $router->get('/between', static fn (): Response => (new Response())->status(200));
        // Same path, same verb, SAME gate instance — the identical set.
        $router->group(
            '/api',
            static function (Router $r): void {
                $r->get('/dup', static fn (): Response => (new Response())->status(200)->json(['who' => 'again']));
            },
            [$gate]
        );

        $res = $router->dispatch($this->request('GET', '/api/dup'));
        $decoded = json_decode((string) $res->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('again', $decoded['who'], 'identical-set re-registration keeps the LATER handler winning');
        self::assertSame(1, $gateState->hits, 'the shared gate still runs once');

        // And it still sits at its ORIGINAL index position (S-hub-edge-09 law,
        // restated here under the new check): the bucket list order is the
        // table's insertion order, untouched by the in-place overwrite.
        $routeKeys = array_keys($router->getRoutes()['GET']);
        self::assertSame(['#^/api/dup$#', '#^/between$#'], $routeKeys);
        self::assertSame([$gate], $router->getRoutes()['GET']['#^/api/dup$#']['middleware']);
    }

    /**
     * Register under an arbitrary verb (the characterization router replays the
     * full manifest, which spans GET/POST/PUT/PATCH/DELETE/HEAD).
     *
     * @param callable|array{0: class-string|object, 1: string} $handler
     */
    private function registerRoute(Router $router, string $method, string $path, callable|array $handler): void
    {
        match ($method) {
            'GET' => $router->get($path, $handler),
            'POST' => $router->post($path, $handler),
            'PUT' => $router->put($path, $handler),
            'PATCH' => $router->patch($path, $handler),
            'DELETE' => $router->delete($path, $handler),
            'HEAD' => $router->head($path, $handler),
            default => $this->fail("no verb helper for {$method}"),
        };
    }
}
