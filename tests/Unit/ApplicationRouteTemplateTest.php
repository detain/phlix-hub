<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Application;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Http\Router;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Workerman\Protocols\Http\Request as WorkermanRequest;

/**
 * Unit tests for {@see Application}'s private route-template collapsing, which
 * keeps the per-route metrics table bounded by folding high-cardinality path
 * segments (numeric ids, UUIDs, long mixed tokens) to `{id}`.
 */
final class ApplicationRouteTemplateTest extends TestCase
{
    private function routeTemplate(string $path): string
    {
        $method = new ReflectionMethod(Application::class, 'routeTemplate');
        $method->setAccessible(true);

        /** @var string $result */
        $result = $method->invoke(null, $path);

        return $result;
    }

    public function testRootAndEmptyPathsMapToSlash(): void
    {
        $this->assertSame('/', $this->routeTemplate('/'));
        $this->assertSame('/', $this->routeTemplate(''));
    }

    public function testStableWordSegmentsArePreserved(): void
    {
        $this->assertSame('/api/v1/health', $this->routeTemplate('/api/v1/health'));
        $this->assertSame('/me/libraries', $this->routeTemplate('/me/libraries'));
    }

    public function testNumericSegmentIsCollapsed(): void
    {
        $this->assertSame('/api/v1/servers/{id}', $this->routeTemplate('/api/v1/servers/42'));
    }

    public function testUuidSegmentIsCollapsed(): void
    {
        $this->assertSame(
            '/api/v1/servers/{id}/detail',
            $this->routeTemplate('/api/v1/servers/550e8400-e29b-41d4-a716-446655440000/detail')
        );
    }

    public function testLongMixedTokenIsCollapsed(): void
    {
        // 8+ chars mixing letters and digits (e.g. a slug/hash) is treated as an id.
        $this->assertSame('/download/{id}', $this->routeTemplate('/download/abc12345xyz'));
    }

    public function testShortMixedTokensArePreserved(): void
    {
        // Under 8 chars — a stable path word even though it mixes letters + digits.
        $this->assertSame('/tv/s01e02', $this->routeTemplate('/tv/s01e02'));
        $this->assertSame('/video/1080p', $this->routeTemplate('/video/1080p'));
    }

    // ---------------------------------------------------------------
    // S-hub-edge-24 (finding hub-edge-029): the per-request scan is gone
    // from the matched path. The template is derived ONCE at route
    // registration (Router::routeMetricsTemplate), stashed on the hub
    // Request by Router::dispatch()/dispatchPreflight(), and the metrics
    // recorder rides the stash — the heuristic remains only as the
    // unmatched/static fallback. The scan counter seam below makes the
    // "zero scans per matched request" law pinnable.
    // ---------------------------------------------------------------

    private function metricsRouteTemplate(?string $stashed, string $path): string
    {
        $method = new ReflectionMethod(Application::class, 'metricsRouteTemplate');
        $method->setAccessible(true);

        /** @var string $result */
        $result = $method->invoke(null, $stashed, $path);

        return $result;
    }

    /**
     * Build the request the way the wire does (repo idiom): raw HTTP bytes →
     * Workerman's parser → {@see Request::fromWorkerman()}.
     */
    private function wireRequest(string $method, string $path): Request
    {
        $raw = $method . ' ' . $path . " HTTP/1.1\r\nHost: hub.example.com\r\n\r\n";

        return Request::fromWorkerman(new WorkermanRequest($raw));
    }

    private function routerWithServerRoute(): Router
    {
        $router = new Router();
        $router->get('/api/v1/servers/{id}', static fn (Request $request): Response => new Response());

        return $router;
    }

    public function testTemplateIsDerivedAtRegistrationAndCarriedByRouteEntry(): void
    {
        $router = $this->routerWithServerRoute();
        $entry = $router->getRoutes()['GET']['#^/api/v1/servers/(?P<id>[^/]+)$#'] ?? null;

        $this->assertIsArray($entry);
        $this->assertSame('/api/v1/servers/{id}', $entry['template']);
    }

    public function testRegexFormPlaceholdersCollapseToTheSameTemplate(): void
    {
        $router = new Router();
        // Custom-regex limb of the pattern grammar ({path:.*} SPA catch-all)
        // must collapse identically — one template per route, not per value.
        $router->get('/servers/{id}/proxy/{path:.*}', static fn (Request $request): Response => new Response());
        $entry = $router->getRoutes()['GET']['#^/servers/(?P<id>[^/]+)/proxy/(?P<path>.*)$#'] ?? null;

        $this->assertIsArray($entry);
        $this->assertSame('/servers/{id}/proxy/{id}', $entry['template']);
    }

    public function testDispatchStashesTheRegisteredTemplateBeforeAnyScan(): void
    {
        $router = $this->routerWithServerRoute();
        $request = $this->wireRequest('GET', '/api/v1/servers/42');

        Application::resetRouteTemplateScanCountForTests();
        $response = $router->dispatch($request);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('/api/v1/servers/{id}', $request->routeTemplate);
        $this->assertSame(
            '/api/v1/servers/{id}',
            $this->metricsRouteTemplate($request->routeTemplate, $request->path)
        );
        $this->assertSame(
            0,
            Application::routeTemplateScanCount(),
            'a matched route must record via the registration-time stash, never via the segment scan'
        );
    }

    public function testRepeatedHitsOnTheSameRouteIdNeverReRunTheScan(): void
    {
        // The finding's exact complaint: repeated hits on ONE route used to
        // re-derive the template on EVERY request. Now registration derives
        // it once and each hit rides the stash — the scan counter is the
        // load-bearing pin that the per-request derivation is gone.
        $router = $this->routerWithServerRoute();
        Application::resetRouteTemplateScanCountForTests();

        foreach (['42', '43', '42', '43'] as $id) {
            $request = $this->wireRequest('GET', '/api/v1/servers/' . $id);
            $router->dispatch($request);
            $this->assertSame(
                '/api/v1/servers/{id}',
                $this->metricsRouteTemplate($request->routeTemplate, $request->path)
            );
        }

        $this->assertSame(0, Application::routeTemplateScanCount());
    }

    public function testMiddlewareShortCircuitStillRecordsOnTheRouteTemplate(): void
    {
        // A 401 raised by middleware must land on the route's template, not
        // the raw high-cardinality path — the stash is published pre-chain.
        $challenge = static function (Request $request): Response {
            $response = new Response();
            $response->statusCode = 401;

            return $response;
        };
        $guardRouter = new Router();
        $guardRouter->group('/api/v1/servers', static function (Router $r): void {
            $r->get('/{id}', static fn (Request $request): Response => new Response());
        }, [$challenge]);

        $request = $this->wireRequest('GET', '/api/v1/servers/42');
        Application::resetRouteTemplateScanCountForTests();
        $response = $guardRouter->dispatch($request);

        $this->assertSame(401, $response->statusCode);
        $this->assertSame('/api/v1/servers/{id}', $request->routeTemplate);
        $this->assertSame(
            '/api/v1/servers/{id}',
            $this->metricsRouteTemplate($request->routeTemplate, $request->path)
        );
        $this->assertSame(0, Application::routeTemplateScanCount());
    }

    public function testPreflightOptionsStashesTheRouteTemplateToo(): void
    {
        $router = $this->routerWithServerRoute();
        $request = $this->wireRequest('OPTIONS', '/api/v1/servers/42');
        Application::resetRouteTemplateScanCountForTests();

        $router->dispatch($request);

        $this->assertSame('/api/v1/servers/{id}', $request->routeTemplate);
    }

    public function testUnmatchedPathFallsBackToTheScanExactlyOnce(): void
    {
        $router = $this->routerWithServerRoute();
        $request = $this->wireRequest('GET', '/nope/12345');
        Application::resetRouteTemplateScanCountForTests();

        $response = $router->dispatch($request);

        $this->assertSame(404, $response->statusCode);
        $this->assertNull($request->routeTemplate, 'no route matched, so nothing is stashed');
        $this->assertSame('/nope/{id}', $this->metricsRouteTemplate($request->routeTemplate, $request->path));
        $this->assertSame(
            1,
            Application::routeTemplateScanCount(),
            'the fallback heuristic runs exactly once per unmatched request (and its pin is load-bearing)'
        );
    }
}
