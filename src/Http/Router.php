<?php

/**
 * Phlix hub component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http;

use BadMethodCallException;
use InvalidArgumentException;

/**
 * Lightweight regex-based HTTP router for `phlix-hub`.
 *
 * Supports `{param}` placeholders, callable handlers,
 * `[ControllerClass, 'method']` array handlers, and grouped routes
 * with shared middleware.
 *
 * CORS: `OPTIONS` preflights are answered by the {@see CorsPolicy} (default-deny,
 * env-configured) AFTER the matched path's route middleware chain has run —
 * an authed path answers nothing pre-auth — and dispatched responses are
 * decorated for allowlisted origins — see {@see self::dispatch()}.
 *
 * @package Phlix\Hub\Http
 */
final class Router
{
    /**
     * @var array<string, array<string, array{
     *     handler: callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string},
     *     middleware: array<int, callable>,
     *     path: string,
     *     template: string
     * }>>
     */
    private array $routes = [];

    /**
     * S-hub-edge-09 (finding hub-edge-011): dispatch used to `preg_match` every
     * registered pattern of the verb on every request (~220 routes, and the
     * OPTIONS preflight scanned the same table once per verb). These indexes
     * narrow each scan to the patterns that CAN match a request's first path
     * segment, holding pattern keys of {@see self::$routes} in that table's
     * insertion order, so first-match semantics are byte-identical to the old
     * unconditional scan.
     *
     * @var array<string, array<string, list<string>>>
     *      HTTP verb => first-segment bucket => pattern keys, registration order
     */
    private array $dispatchBuckets = [];

    /**
     * @var array<string, list<string>>
     *      HTTP verb => pattern keys with no indexable literal first segment
     *      (placeholders or regex metacharacters in the opening segment); these
     *      are scanned for EVERY request of the verb, so no match the old scan
     *      made can ever be lost to bucketing.
     */
    private array $dispatchWildcards = [];

    /**
     * S-hub-edge-09 (finding hub-edge-031): class-string handlers were
     * re-instantiated on every dispatch. The router is built once per resident
     * worker, so caching here resolves each class exactly once per worker —
     * the same lifetime an object handler (`[instance, 'method']`) has always
     * had. Keyed by class-string; stateless-per-request controller contract
     * makes the shared instance safe (all request state arrives via the
     * handler's `$request`/`$params` arguments).
     *
     * @var array<string, object>
     */
    private array $classHandlerInstances = [];

    /** @var array<int, callable> */
    private array $groupMiddleware = [];

    private ?string $groupPrefix = null;

    private CorsPolicy $cors;

    /**
     * @param CorsPolicy|null $corsPolicy cross-origin policy; when omitted it is
     *                                    built from `PHLIX_CORS_ALLOW_ORIGINS`
     *                                    (default-deny). Construction-time reads
     *                                    the env once: resident workers pick the
     *                                    list up at boot, restart to change it.
     */
    public function __construct(?CorsPolicy $corsPolicy = null)
    {
        $this->cors = $corsPolicy ?? CorsPolicy::fromEnvironment();
    }

    /**
     * Register a GET route.
     *
     * @param string                                                   $path    Route path.
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     *
     * @return self
     */
    public function get(string $path, callable|array $handler): self
    {
        return $this->addRoute('GET', $path, $handler);
    }

    /**
     * Register a POST route.
     *
     * @param string                                                   $path    Route path.
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     *
     * @return self
     */
    public function post(string $path, callable|array $handler): self
    {
        return $this->addRoute('POST', $path, $handler);
    }

    /**
     * Register a PUT route.
     *
     * @param string                                                   $path    Route path.
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     *
     * @return self
     */
    public function put(string $path, callable|array $handler): self
    {
        return $this->addRoute('PUT', $path, $handler);
    }

    /**
     * Register a PATCH route.
     *
     * @param string                                                   $path    Route path.
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     *
     * @return self
     */
    public function patch(string $path, callable|array $handler): self
    {
        return $this->addRoute('PATCH', $path, $handler);
    }

    /**
     * Register a DELETE route.
     *
     * @param string                                                   $path    Route path.
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     *
     * @return self
     */
    public function delete(string $path, callable|array $handler): self
    {
        return $this->addRoute('DELETE', $path, $handler);
    }

    /**
     * Register a HEAD route.
     *
     * ⚠ There is deliberately NO implicit HEAD→GET fallback in
     * {@see self::dispatch()}: a HEAD is only served where a handler was
     * registered for it explicitly, because the hub's buffered reply path would
     * otherwise return a BODY on a HEAD and desync a keep-alive client. A
     * handler registered here is responsible for suppressing the body — see
     * {@see Response::$headOnly} / {@see BodylessResponse}.
     *
     * S247: the relay proxy is the first (and so far only) caller — a media
     * player probes the direct-play byte stream with HEAD before it opens it.
     *
     * @param string                                            $path    Route path.
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     *
     * @return self
     */
    public function head(string $path, callable|array $handler): self
    {
        return $this->addRoute('HEAD', $path, $handler);
    }

    /**
     * Internal helper to register a route under a single method.
     *
     * @param string                                                   $method  HTTP method.
     * @param string                                                   $path    Route path.
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     *
     * @return self
     *
     * @throws InvalidArgumentException When the compiled pattern fails PCRE compilation
     *                                  (S-hub-edge-22, finding hub-edge-026), or when an
     *                                  existing pattern is re-registered under a different
     *                                  middleware chain (S-hub-edge-22, finding hub-edge-043).
     *                                  Both are boot errors raised at registration time.
     */
    private function addRoute(string $method, string $path, callable|array $handler): self
    {
        $fullPath = ($this->groupPrefix !== null ? $this->groupPrefix : '') . $path;

        // `{name}` matches one path segment; `{name:regex}` lets a route opt into a
        // custom (possibly multi-segment) pattern, e.g. `{path:.*}` for an SPA shell
        // catch-all that must serve `/app/player/abc` and `/app/media/123`.
        $pattern = preg_replace_callback(
            '/\{([a-zA-Z_]+)(?::([^{}]+))?\}/',
            static function (array $m): string {
                // The optional `:regex` group is non-empty when matched ([^{}]+).
                $inner = isset($m[2]) ? $m[2] : '[^/]+';
                return '(?P<' . $m[1] . '>' . $inner . ')';
            },
            $fullPath
        );
        $pattern = '#^' . ($pattern ?? $fullPath) . '$#';

        // S-hub-edge-22 (finding hub-edge-026): a `{name:regex}` segment PCRE
        // rejects used to survive registration and make preg_match() return
        // FALSE on every dispatch — the route silently never answered, with
        // no boot error and no log. The finished pattern is compile-checked
        // HERE, at registration: a broken pattern is a boot error, not a
        // permanently dead route.
        self::assertPatternCompiles($pattern, $method, $fullPath);

        // S-hub-edge-24 (finding hub-edge-029): the metrics route template is
        // derived ONCE HERE, at registration, instead of re-collapsing every
        // live path through Application::routeTemplate()'s segment scan on
        // each request. Placeholders collapse to `{id}` under exactly the
        // grammar the pattern builder above recognizes, so the registered
        // route id IS the bounded metrics key.
        // S-hub-edge-09: the dispatch index records each pattern key exactly
        // once, in the table's insertion order. Re-registering a pattern that
        // compiles to an existing key overwrites the table VALUE in place (PHP
        // array semantics) and must not touch the index — the scan below reads
        // the current value at the kept position, so the old behavior of the
        // LATER handler winning (at the FIRST position) is preserved.
        // S-hub-edge-22 (finding hub-edge-043) narrows that licence: the
        // overwrite may replace the HANDLER only under a strictly identical,
        // order-sensitive middleware chain. A re-declaration that would strip,
        // add, or reorder the chain — e.g. an ungated re-register of a
        // protected path silently dropping its [Auth,Admin] binding — throws
        // at boot BEFORE the write, leaving the stored entry untouched.
        $isNew = !isset($this->routes[$method][$pattern]);

        if (!$isNew) {
            $existingMiddleware = $this->routes[$method][$pattern]['middleware'];
            if ($existingMiddleware !== $this->groupMiddleware) {
                throw new InvalidArgumentException(sprintf(
                    'Re-registering %s %s with a different middleware chain is refused at boot: '
                    . 'existing [%s], new [%s]. A duplicate registration may replace the handler '
                    . 'only under the identical middleware set.',
                    $method,
                    $fullPath,
                    self::describeMiddlewareChain($existingMiddleware),
                    self::describeMiddlewareChain($this->groupMiddleware)
                ));
            }
        }

        $this->routes[$method][$pattern] = [
            'handler' => $handler,
            'middleware' => $this->groupMiddleware,
            'path' => $fullPath,
            'template' => self::routeMetricsTemplate($fullPath),
        ];

        if ($isNew) {
            $this->indexDispatchPattern($method, $pattern, $fullPath);
        }

        return $this;
    }

    /**
     * Compile-check a finished route pattern at registration (S-hub-edge-22,
     * finding hub-edge-026).
     *
     * `preg_match()` reports a PCRE compile failure as `false` plus a warning,
     * and a dispatched broken pattern simply never matches — so an author
     * typo inside a `{name:regex}` segment used to produce a permanently dead
     * route with no boot error and no log. Probing the pattern at registration
     * turns that into an exception naming the route and carrying the PCRE
     * reason. The probe subject is irrelevant to compilation, so a fixed `/`
     * is used. The warning is captured through a temporary error handler
     * rather than `@` because `preg_last_error_msg()` only says "Internal
     * error" for compile failures — the useful text ("missing terminating ]
     * for character class…") lives in the diagnostic.
     *
     * @param non-empty-string $pattern   finished, delimiter-wrapped pattern
     * @param string           $method    HTTP method, named in the message
     * @param string           $fullPath  registered path, named in the message
     */
    private static function assertPatternCompiles(string $pattern, string $method, string $fullPath): void
    {
        $reason = null;
        set_error_handler(
            static function (int $severity, string $message) use (&$reason): bool {
                $reason = $message;
                return true;
            }
        );
        try {
            $compiled = preg_match($pattern, '/');
        } finally {
            restore_error_handler();
        }

        if ($compiled === false) {
            throw new InvalidArgumentException(sprintf(
                'Route %s %s compiles to a pattern PCRE rejects (%s): %s — broken {name:regex} '
                . 'segments fail at registration, not silently at dispatch.',
                $method,
                $fullPath,
                $pattern,
                $reason ?? preg_last_error_msg()
            ));
        }
    }

    /**
     * Human-readable summary of a middleware chain for the re-registration
     * boot error (S-hub-edge-22, finding hub-edge-043). Objects carry their
     * spl_object_id, so two same-shaped closures with different identities
     * are distinguishable in the message.
     *
     * @param array<int, callable> $chain
     */
    private static function describeMiddlewareChain(array $chain): string
    {
        return implode(', ', array_map(
            static function (callable $middleware): string {
                if (is_object($middleware)) {
                    return get_debug_type($middleware) . '#' . spl_object_id($middleware);
                }

                return is_string($middleware) ? $middleware : get_debug_type($middleware);
            },
            $chain
        ));
    }

    /**
     * Record a newly registered pattern in the dispatch index (S-hub-edge-09).
     *
     * A pattern with no indexable first segment joins the verb's wildcard list
     * AND every bucket that already exists (it can match paths inside any
     * bucket); a new literal bucket seeds itself with the wildcards registered
     * before it. Either way the bucket list is the table's insertion order
     * restricted to patterns that can match a path in that bucket.
     */
    private function indexDispatchPattern(string $method, string $pattern, string $fullPath): void
    {
        $bucket = self::dispatchBucketKey($fullPath);

        if ($bucket === null) {
            $this->dispatchWildcards[$method][] = $pattern;
            foreach (array_keys($this->dispatchBuckets[$method] ?? []) as $bucketName) {
                $this->dispatchBuckets[$method][$bucketName][] = $pattern;
            }

            return;
        }

        if (!isset($this->dispatchBuckets[$method][$bucket])) {
            $this->dispatchBuckets[$method][$bucket] = $this->dispatchWildcards[$method] ?? [];
        }

        $this->dispatchBuckets[$method][$bucket][] = $pattern;
    }

    /**
     * The literal first path segment a route can serve, or null when the route
     * has no fixed first segment to index by (S-hub-edge-09).
     *
     * The bucket key must be EXACTLY what the compiled pattern anchors, or
     * narrowing the scan would drop matches the old full-table scan made. A
     * segment qualifies only when (a) no `{param}` placeholder opens before the
     * first segment boundary — a placeholder can span slashes (`{path:.*}`), so
     * it may match paths of ANY bucket — and (b) every character is
     * `[A-Za-z0-9_-]`, a set with no regex metacharacters, so the pattern can
     * only match that literal text and any matching request must carry the same
     * first segment. Anything looser ('.', ':' an unquoted bracket, a
     * non-slash-prefixed path) is wildcarded: scanned for every request of the
     * verb, which keeps the match table of the old scan intact.
     */
    private static function dispatchBucketKey(string $fullPath): ?string
    {
        if (!str_starts_with($fullPath, '/')) {
            return null;
        }

        $body = substr($fullPath, 1);
        $brace = strpos($body, '{');
        $slash = strpos($body, '/');

        if ($brace !== false && ($slash === false || $brace < $slash)) {
            return null;
        }

        $segment = $slash === false ? $body : substr($body, 0, $slash);

        return preg_match('/^[A-Za-z0-9_-]*$/', $segment) === 1 ? $segment : null;
    }

    /**
     * The incoming request path's first segment (no leading slash), raw wire
     * bytes — routing matches the RAW path exactly as before (decoding stays at
     * the {@see self::decodePathParams()} boundary; an encoded `%2F` must not
     * forge a bucket jump any more than it must not forge a route).
     */
    private static function firstSegmentKey(string $path): string
    {
        $body = str_starts_with($path, '/') ? substr($path, 1) : $path;
        $slash = strpos($body, '/');

        return $slash === false ? $body : substr($body, 0, $slash);
    }

    /**
     * Pattern keys a request path is scanned against: the bucket for its first
     * segment when one is registered, otherwise the verb's wildcard list —
     * which is also the correct fallback for a bucket that has never been
     * created, since bucket-only literals cannot match outside their own first
     * segment (see {@see self::dispatchBucketKey()}).
     *
     * @return list<string>
     */
    private function dispatchCandidates(string $method, string $path): array
    {
        $bucket = $this->dispatchBuckets[$method][self::firstSegmentKey($path)] ?? null;

        return $bucket ?? ($this->dispatchWildcards[$method] ?? []);
    }

    /**
     * Collapse every `{param}` / `{param:regex}` placeholder of a registered
     * route path to `{id}` — the per-route metrics template (S-hub-edge-24).
     *
     * Kept grammar-identical to {@see self::addRoute()}'s placeholder regex
     * so a segment the router treats as a parameter is exactly a segment the
     * template marks variable; stable path words are copied verbatim with no
     * per-value heuristic (the old scan mis-collapsed real ids shorter than
     * 8 chars and leaked high-cardinality names past it — the registered
     * route id is the honest cardinality bound).
     */
    private static function routeMetricsTemplate(string $fullPath): string
    {
        $template = preg_replace(
            '/\{([a-zA-Z_]+)(?::([^{}]+))?\}/',
            '{id}',
            $fullPath
        );

        return $template ?? $fullPath;
    }

    /**
     * Define a route group with shared prefix and optional middleware.
     *
     * The prefix/middleware restore runs in a `finally`, so a throw from inside
     * `$callback` cannot leave this router mid-group. It used to be able to, and
     * the consequence was a security one rather than a cosmetic one: the leaked
     * `groupMiddleware` is copied by {@see self::addRoute()} onto **every** route
     * registered afterwards. The live shape is `Application`'s route loaders —
     * groups such as `/api/v1` carry the auth gate, so one throw inside such a
     * group (a logger, a config read, a container miss) would silently attach
     * that gate to every route registered after it; on the server the incident
     * class was an allowlist middleware refusing every non-LAN caller for the
     * rest of the boot. The exception itself still propagates; only the
     * router's own bookkeeping is made unconditional.
     *
     * @param string             $prefix     Common prefix.
     * @param callable           $callback   Receives `$this`.
     * @param array<int, callable> $middleware Shared middleware.
     *
     * @return self
     */
    public function group(string $prefix, callable $callback, array $middleware = []): self
    {
        $previousPrefix = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;

        $this->groupPrefix = $prefix;
        $this->groupMiddleware = array_merge($this->groupMiddleware, $middleware);

        try {
            $callback($this);
        } finally {
            $this->groupPrefix = $previousPrefix;
            $this->groupMiddleware = $previousMiddleware;
        }

        return $this;
    }

    /**
     * Dispatch a request to the matching route, or 404.
     *
     * CORS preflights (`OPTIONS`) take the {@see self::dispatchPreflight()}
     * path: the router matches the verbs registered for the path, applies the
     * default-deny origin gate, and — since review `hub__crossfe` M9r3 — runs
     * the matched routes' middleware chain BEFORE answering, so an authed
     * endpoint is never elicited by an unauthenticated probe. Every dispatched
     * response (handler result, middleware short-circuit, preflight challenge,
     * and the 404s) then passes through {@see CorsPolicy::decorate()} so the
     * actual cross-origin reply is readable too. Requests with no `Origin`
     * header see byte-identical responses to the pre-CORS router.
     *
     * @param Request $request Incoming request.
     *
     * @return Response Response from the handler or a 404 response.
     */
    public function dispatch(Request $request): Response
    {
        $method = $request->method;
        $path = $request->path;

        if ($method === 'OPTIONS') {
            return $this->dispatchPreflight($request);
        }

        if (!isset($this->routes[$method])) {
            return $this->cors->decorate($request, $this->notFound($request));
        }

        // S-hub-edge-09 (hub-edge-011): scan only the candidates for this
        // request's first segment (in table insertion order) instead of every
        // registered pattern of the verb.
        foreach ($this->dispatchCandidates($method, $path) as $pattern) {
            /** @var non-empty-string $pattern */
            $route = $this->routes[$method][$pattern];
            if (preg_match($pattern, $path, $matches) === 1) {
                /** @var array<string, string> $params */
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                // S435 (ported): percent-decode once, here at the routing
                // boundary — after the match, before anyone downstream sees it.
                $params = $this->decodePathParams($params);
                $request->pathParams = $params;
                // S-hub-edge-24: publish the registration-time template BEFORE
                // the chain runs, so a middleware short-circuit (401/403) is
                // still recorded against its route, not re-derived from the
                // raw high-cardinality path.
                $request->routeTemplate = $route['template'];

                foreach ($route['middleware'] as $middleware) {
                    /** @var mixed $result */
                    $result = $middleware($request);
                    if ($result instanceof Response) {
                        return $this->cors->decorate($request, $result);
                    }
                }

                return $this->cors->decorate($request, $this->callHandler($route['handler'], $request, $params));
            }
        }

        return $this->cors->decorate($request, $this->notFound($request));
    }

    /**
     * Serve an OPTIONS request against the registered verbs for its path.
     *
     * Position law (review `hub__crossfe` M9r3 — cure of the 72707074
     * pre-AUTH oracle): the preflight answer sits BEHIND the matched path's
     * route middleware chain, not in front of it. The first cut short-circuited
     * `OPTIONS` before any middleware ran, so every authed endpoint answered
     * `204` + `Access-Control-Allow-Methods` to a credential-free probe (and
     * the no-`Origin` arm answered to any socket at all) — a pre-auth route-
     * and-verb enumeration surface plus an auth-free flood path. The arms now:
     *
     *  - unknown path → the 404 envelope (byte-identical deny — unchanged);
     *  - `Origin` present but not allowlisted → that same 404, WITHOUT running
     *    the chain (deny-before-work: a disallowed probe neither costs nor
     *    learns from the middleware);
     *  - the chain short-circuits — for authed routes this is the browser's
     *    normal outcome, since preflights carry no `Authorization` by spec and
     *    {@see \Phlix\Hub\Http\Middleware\AuthMiddleware} therefore challenges
     *    exactly as it would for an unauthenticated GET (401 `auth.required`
     *    on `/api/`, login redirect otherwise; per the review's no-oracle
     *    adjudication the challenge discloses nothing beyond GET's own
     *    401-vs-404 existence tell, and the verb list never leaks pre-auth);
     *  - the chain passes — a public route, or a probe that really carries
     *    credentials the middleware accepts — gets the policy's preflight
     *    reply naming the registered verbs.
     *
     * Consequence, stated so nobody rediscovers it as a bug: cross-origin
     * browser access to authed hub REST is closed by construction (a failed
     * preflight blocks the actual request). Same-origin SPA traffic never
     * preflights and is untouched; the desktop clients keep their relay-WS
     * surfaces, which CORS does not govern.
     */
    private function dispatchPreflight(Request $request): Response
    {
        $matched = $this->matchRoutesForPath($request->path);
        if ($matched === []) {
            return $this->cors->decorate($request, $this->notFound($request));
        }

        $origin = $request->getHeader('Origin');
        if ($origin !== null && $origin !== '' && !$this->cors->allowsOrigin($origin)) {
            return $this->cors->decorate($request, $this->notFound($request));
        }

        // Mirror dispatch(): path params land on the request BEFORE its chain
        // runs, so middleware gated on `{param}` segments sees the same shape.
        // ($matched is non-empty here — the [] case returned above.)
        foreach ($matched as $match) {
            $request->pathParams = $match['params'];
            // S-hub-edge-24: same pre-chain stash law as dispatch() — the
            // OPTIONS record lands on its route template, never a re-scan.
            $request->routeTemplate = $match['route']['template'];
            break;
        }

        foreach ($this->chainFor($matched) as $middleware) {
            /** @var mixed $result */
            $result = $middleware($request);
            if ($result instanceof Response) {
                return $this->cors->decorate($request, $result);
            }
        }

        return $this->cors->preflightResponse($request, array_keys($matched));
    }

    /**
     * Collect every route registered for `$path`, first pattern hit per verb,
     * with its captured params (excluding `OPTIONS` itself, which the policy
     * reports separately — and which no hub route ever registers).
     *
     * @return array<string, array{
     *     route: array{middleware: array<int, callable>, path: string, template: string},
     *     params: array<string, string>
     * }>
     *         verb (excluding `OPTIONS`) => matching route + captures
     */
    private function matchRoutesForPath(string $path): array
    {
        $matched = [];
        foreach ($this->routes as $verb => $patterns) {
            if ($verb === 'OPTIONS') {
                continue;
            }
            // S-hub-edge-09: same bucketed candidate scan as dispatch() — the
            // preflight no longer walks every pattern of every verb.
            foreach ($this->dispatchCandidates($verb, $path) as $pattern) {
                /** @var non-empty-string $pattern */
                $route = $patterns[$pattern];
                if (preg_match($pattern, $path, $captures) === 1) {
                    /** @var array<string, string> $params */
                    $params = array_filter($captures, 'is_string', ARRAY_FILTER_USE_KEY);
                    // Same boundary law as dispatch(): these captures are
                    // published onto the request for the preflight chain
                    // (dispatchPreflight copies them into $request->pathParams),
                    // so a gate inspecting `{param}` segments must see the same
                    // decoded shape the eventual dispatched request will.
                    $params = $this->decodePathParams($params);
                    /** @var array{middleware: array<int, callable>, path: string, template: string} $shape */
                    $shape = [
                        'middleware' => $route['middleware'],
                        'path' => $route['path'],
                        'template' => $route['template'],
                    ];
                    $matched[$verb] = ['route' => $shape, 'params' => $params];
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * The middleware a preflight must clear: the deduplicated union of the
     * chains of every verb registered for the path, in first-seen order.
     * Group middleware shared across verbs (the container resolves them as
     * singletons) run once. PHP strict comparison IS the identity test: the
     * same invokable object shared by reference dedupes; distinct instances of
     * the same class are distinct callables and each run (the hub's chains are
     * pure gates, so repeats are cheap and order-stable).
     *
     * @param array<string, array{
     *     route: array{middleware: array<int, callable>, path: string, template: string},
     *     params: array<string, string>
     * }> $matched
     *
     * @return list<callable>
     */
    private function chainFor(array $matched): array
    {
        $chain = [];
        foreach ($matched as $match) {
            foreach ($match['route']['middleware'] as $middleware) {
                if (!in_array($middleware, $chain, true)) {
                    $chain[] = $middleware;
                }
            }
        }

        return $chain;
    }

    /**
     * Invoke a route handler.
     *
     * @param callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string} $handler
     * @param Request                                            $request Request.
     * @param array<string, string>                              $params  Path params.
     *
     * @return Response
     *
     * @throws BadMethodCallException When handler signature is invalid.
     */
    private function callHandler(callable|array $handler, Request $request, array $params): Response
    {
        if (is_array($handler)) {
            /** @var mixed $rawClass */
            $rawClass = $handler[0] ?? null;
            /** @var mixed $rawMethod */
            $rawMethod = $handler[1] ?? null;
            if (!is_string($rawMethod)) {
                throw new BadMethodCallException('Array handler must have a string method name at index 1');
            }
            if (is_string($rawClass)) {
                if (!class_exists($rawClass)) {
                    throw new BadMethodCallException(sprintf('Handler class %s does not exist', $rawClass));
                }
                // S-hub-edge-09 (finding hub-edge-031): resolve the class once
                // per worker instead of re-instantiating it on every request.
                // The router is built once at worker boot, so this cache is
                // worker-scoped; the cached instance is then shared across
                // requests exactly as pre-constructed object handlers always
                // were. A constructor throw happens BEFORE the cache write, so
                // every request still sees the identical failure. The
                // method_exists fail-fast below keeps its original position:
                // first dispatch of a bad method throws exactly as before.
                if (!isset($this->classHandlerInstances[$rawClass])) {
                    /**
                     * @psalm-suppress MixedMethodCall
                     * @var object $instance
                     */
                    $instance = new $rawClass();
                    $this->classHandlerInstances[$rawClass] = $instance;
                }
                /** @var object $instance */
                $instance = $this->classHandlerInstances[$rawClass];
                $classLabel = $rawClass;
            } elseif (is_object($rawClass)) {
                $instance = $rawClass;
                $classLabel = $rawClass::class;
            } else {
                throw new BadMethodCallException('Array handler must have a class-string or object at index 0');
            }
            if (!method_exists($instance, $rawMethod)) {
                throw new BadMethodCallException(
                    sprintf('Handler %s::%s not found', $classLabel, $rawMethod)
                );
            }
            /** @var Response $response */
            $response = $instance->$rawMethod($request, $params);
            return $response;
        }

        /** @var Response $response */
        $response = $handler($request, $params);
        return $response;
    }

    /**
     * Percent-decodes extracted route parameters ONCE, at the routing boundary.
     *
     * Ported from the server's S435 (same shared-router lineage): the wire form
     * of a path segment is percent-encoded (a client asks for
     * `/api/v1/servers/Abbey%20Road`), but handlers consume NAMES — handing the
     * still-encoded segment to a lookup silently 404s every name with a space,
     * accent or unicode character.
     *
     * Decoding happens HERE — after pattern matching, before the handler sees a
     * value — and nowhere else, because:
     *  - routing itself must keep matching the RAW path: decoding earlier would
     *    turn an encoded `%2F` into a segment separator (forging routes) and
     *    would hand upstream traversal guards decoded `..` they never vetted;
     *  - handlers that decoded again after this boundary would double-decode —
     *    a literal `%20` inside a real name (`%2520` on the wire) would collapse
     *    into a space and resolve the WRONG row. One decode, exactly here.
     *
     * Policy decisions, pinned by `RouterPathParamDecodingTest`:
     *  - `rawurldecode()`, NOT `urldecode()`: in a PATH segment `+` is a literal
     *    plus (RFC 3986 sub-delim); `+`-means-space is the legacy
     *    `application/x-www-form-urlencoded` form of QUERY strings only. Using
     *    `urldecode()` here would silently rewrite a name like `Black+Sabbath`.
     *  - Malformed sequences (`%ZZ`, a trailing `%`) are left verbatim:
     *    `rawurldecode()` never throws and never corrupts them, so the handler
     *    receives the closest faithful reading and answers 404 — the honest
     *    outcome for a name nobody can have registered.
     *
     * @param array<string, string> $params Raw captured segments, keyed by placeholder name
     *
     * @return array<string, string> The same params, each value decoded exactly once
     */
    private function decodePathParams(array $params): array
    {
        $decoded = [];
        foreach ($params as $name => $value) {
            $decoded[$name] = rawurldecode($value);
        }
        return $decoded;
    }

    /**
     * 404 response builder — the unified member-facing envelope minted in
     * @phlix/contracts v0.5.5 (R-HUB-W2-C1): the registered machine word
     * `not_found` on `code`, and Router's own human sentence co-mirrored in
     * `error` and `message` (the pinned `extractError` read order is
     * error-then-message, so both keys carry the same sentence). The bare
     * HTTP phrase is off the member channel per the ban list enforced by
     * {@see \Phlix\Hub\Tests\Unit\Http\Controllers\MemberErrorProseTest}.
     * Key order (error, code, message) is the canonical envelope shape,
     * byte-pinned by RouterTest::testUnmatchedRouteEmitsTheUnifiedNotFoundEnvelope.
     *
     * S-hub-once-14 (hub-once-061) adds content negotiation WITHOUT moving
     * that default: the JSON envelope answers every request that does not
     * positively ask for HTML. Only a human-shaped page probe — GET or HEAD,
     * an `Accept` naming `text/html`, and a path outside the `/api` machine
     * namespace — gets the minimal HTML 404 document instead. Fail-closed
     * corollaries (pinned by RouterTest): OPTIONS preflight denials and
     * non-GET verbs keep the byte-identical JSON deny no matter what a
     * hand-crafted probe sends, and `/api` paths keep the envelope even
     * under `Accept: text/html`. Zero new wire codes: the HTML arm carries
     * no code at all (it is not an API surface) and the JSON arm is the
     * untouched registered `not_found` frame.
     *
     * S-once-022 (hub-once-092) gives that human page a route home: one
     * static link to `/app/servers`, the portal's server list. The link is
     * a compile-time literal — the requested path is never interpolated
     * into the body — so the page cannot carry attacker-controlled bytes
     * (pinned by RouterTest: a `<script>` probe in the path stays out of
     * the reply raw and escaped alike). Headers are untouched by this.
     */
    private function notFound(Request $request): Response
    {
        if ($this->wantsHtml404Page($request)) {
            return (new Response())
                ->status(404)
                ->html(
                    '<!DOCTYPE html>'
                    . '<html lang="en">'
                    . '<head>'
                    . '<meta charset="utf-8">'
                    . '<title>404 — Page not found</title>'
                    . '</head>'
                    . '<body>'
                    . '<h1>404 — Page not found</h1>'
                    . '<p>This hub has no page at that address. Check the URL, '
                    . 'or <a href="/app/servers">return to the portal</a>.</p>'
                    . '</body>'
                    . '</html>'
                );
        }

        return (new Response())
            ->error(404, 'not_found', 'The requested resource was not found', [
                'message' => 'The requested resource was not found',
            ]);
    }

    /**
     * True only for a human-shaped page probe (see notFound()): a GET/HEAD
     * whose `Accept` names `text/html`, on a path outside the `/api` machine
     * namespace. Every negative answer falls through to the JSON envelope —
     * the default shape for callers that never asked for HTML.
     */
    private function wantsHtml404Page(Request $request): bool
    {
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return false;
        }

        $accept = $request->getHeader('Accept');
        if ($accept === null || stripos($accept, 'text/html') === false) {
            return false;
        }

        return !str_starts_with($request->path, '/api');
    }

    /**
     * Get all registered routes (test inspection helper).
     *
     * @return array<string, array<string, array{
     *     handler: callable(Request, array<string,string>): Response|array{0: class-string|object, 1: string},
     *     middleware: array<int, callable>,
     *     path: string,
     *     template: string
     * }>>
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }
}
