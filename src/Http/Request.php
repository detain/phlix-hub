<?php

/**
 * Phlix hub component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http;

use JsonException;
use Phlix\Hub\Common\Http\TrustedProxyResolver;
use Phlix\Shared\Support\Json;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;

/**
 * Lightweight HTTP request DTO used by the hub router.
 *
 * Two constructors are exposed:
 *
 * - {@see Request::fromGlobals()} — populated from PHP superglobals,
 *   used by traditional FPM contexts and tests.
 * - {@see Request::fromWorkerman()} — populated from a Workerman
 *   `Workerman\Protocols\Http\Request`, used by the live worker.
 *
 * The shape mirrors `phlix-server`'s `Phlix\Server\Http\Request` so the
 * codebases stay symmetrical.
 *
 * @package Phlix\Hub\Http
 */
final class Request
{
    public string $method = 'GET';

    public string $path = '/';

    public string $queryString = '';

    /** @var array<string, string> */
    public array $headers = [];

    /** @var array<string, mixed> */
    public array $query = [];

    /** @var array<string, mixed> */
    public array $body = [];

    /**
     * The undecoded request body exactly as it arrived.
     *
     * {@see $body} is a lossy view of it: {@see decodeJsonBody()} returns `[]`
     * for a payload that is empty, malformed, or a JSON ARRAY rather than an
     * object, and drops non-string keys. Three very different inputs therefore
     * collapse to the same `[]`, which is fine for form-shaped controllers and
     * useless for a JSON-RPC endpoint that must answer "parse error" and
     * "invalid request" differently
     * ({@see \Phlix\Hub\Http\Controllers\McpController}).
     *
     * Always a string: `''` when no body was sent, and `''` for a request built
     * by hand (tests, sub-requests) rather than from the wire.
     */
    public string $rawBody = '';

    /** @var array<string, mixed> */
    public array $files = [];

    public string $remoteIp = '0.0.0.0';

    public int $remotePort = 0;

    public string $protocol = 'HTTP/1.1';

    public ?string $bearerToken = null;

    public ?string $userId = null;

    /**
     * Hydrated user row (sans password_hash) populated by
     * {@see \Phlix\Hub\Http\Middleware\AuthMiddleware}. Null until the
     * middleware runs.
     *
     * @var array<string, mixed>|null
     */
    public ?array $user = null;

    /**
     * Decoded JWT claims populated by
     * {@see \Phlix\Hub\Http\Middleware\AuthMiddleware}. Null until the
     * middleware runs.
     */
    public ?\Phlix\Shared\Auth\JwtClaims $claims = null;

    /**
     * CP-029 / D-1a session-family id of the credential that authenticated
     * this request, populated ONLY by {@see \Phlix\Hub\Http\Middleware\AuthMiddleware}
     * from a signature-validated `sid` claim. Never from request input — a
     * client header/cookie/body cannot put a value here; the read seam runs
     * after verification and writes the trimmed claim or leaves null. Null
     * means "authenticated without a family" (pre-055 token) or "not
     * authenticated by the session path" (OAuth bearer, enrollment JWT).
     */
    public ?string $tokenSessionId = null;

    /**
     * The OAuth 2.0 grant a `phlix-oat-…` access token resolved to, populated by
     * {@see \Phlix\Hub\Http\Middleware\OAuthResourceMiddleware} (S286). Null on
     * every request that did not authenticate with an OAuth access token —
     * including every session-JWT request, which carries no scopes at all.
     *
     * ⚠ A controller behind that middleware must read its capabilities from
     * HERE and never from {@see $claims}: the two credentials mean different
     * things, and a controller that fell back to the session claims when the
     * grant was null would serve an unscoped credential on a scoped surface.
     */
    public ?\Phlix\Hub\OAuth\OAuthGrant $oauthGrant = null;

    /** @var array<string, string> */
    public array $pathParams = [];

    /**
     * Metrics route template derived ONCE at route registration
     * ({@see \Phlix\Hub\Http\Router::routeMetricsTemplate()}) and stashed by
     * {@see \Phlix\Hub\Http\Router::dispatch()} / dispatchPreflight() BEFORE
     * the middleware chain runs, so even a short-circuit reply (401/403)
     * records against its route (S-hub-edge-24, finding hub-edge-029 — the
     * per-request segment scan is gone from the matched path). Null when no
     * route matched: the metrics recorder then falls back to its path
     * heuristic for unmatched/static requests.
     */
    public ?string $routeTemplate = null;

    /**
     * Server UUID set by {@see \Phlix\Hub\Http\Middleware\EnrollmentJwtMiddleware}
     * when a server-facing route with enrollment JWT auth is dispatched.
     */
    public ?string $serverId = null;

    /**
     * Creates a request from PHP global variables.
     *
     * @return self Populated request.
     *
     */
    public static function fromGlobals(): self
    {
        $request = new self();

        $request->method = self::stringFromServer('REQUEST_METHOD', 'GET');
        $uri = self::stringFromServer('REQUEST_URI', '/');
        $parsedPath = parse_url($uri, PHP_URL_PATH);
        $request->path = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
        $parsedQuery = parse_url($uri, PHP_URL_QUERY);
        $request->queryString = is_string($parsedQuery) ? $parsedQuery : '';

        $request->headers = self::parseHeadersFromServer();
        /** @var array<string, mixed> $query */
        $query = $_GET;
        $request->query = $query;
        /** @var array<string, mixed> $files */
        $files = $_FILES;
        $request->files = $files;

        $input = file_get_contents('php://input');
        $request->rawBody = $input !== false ? $input : '';
        $request->body = self::decodeJsonBody($request->rawBody);

        $request->remoteIp = self::stringFromServer('REMOTE_ADDR', '0.0.0.0');
        $portValue = $_SERVER['REMOTE_PORT'] ?? 0;
        $request->remotePort = is_numeric($portValue) ? (int) $portValue : 0;
        $request->protocol = self::stringFromServer('SERVER_PROTOCOL', 'HTTP/1.1');
        $request->bearerToken = $request->extractBearerToken();

        return $request;
    }

    /**
     * Read a string value from `$_SERVER`, falling back to `$default`.
     */
    private static function stringFromServer(string $key, string $default): string
    {
        if (!isset($_SERVER[$key])) {
            return $default;
        }
        $value = $_SERVER[$key];
        return is_string($value) ? $value : $default;
    }

    /**
     * Creates a request from a Workerman HTTP request.
     *
     * Optionally accepts the {@see TcpConnection} so `remoteIp` / `remotePort`
     * are populated from the direct TCP peer — the live worker passes it so the
     * trusted-proxy-aware {@see getTrustedClientIp()} resolution has a real peer
     * address to reason about (without it, `remoteIp` stays the `'0.0.0.0'`
     * default and every IP-keyed rate limiter collapses into one bucket).
     *
     * @param WorkermanRequest      $wr   Workerman's HTTP request abstraction.
     * @param TcpConnection|null    $conn The connection the request arrived on,
     *                                    or null (e.g. tests / detached parsing).
     *
     * @return self Populated request.
     *
     */
    public static function fromWorkerman(WorkermanRequest $wr, ?TcpConnection $conn = null): self
    {
        $request = new self();
        $request->method = $wr->method();
        $request->path = $wr->path();
        $queryString = parse_url($wr->uri(), PHP_URL_QUERY);
        $request->queryString = is_string($queryString) ? $queryString : '';

        $request->headers = self::collectHeadersFromWorkerman($wr);
        $request->query = self::collectArrayFromWorkerman($wr->get());
        $request->files = self::collectArrayFromWorkerman($wr->file());

        $rawBody = $wr->rawBody();
        $request->rawBody = $rawBody;
        $contentType = $request->getHeader('Content-Type') ?? '';
        if (str_contains($contentType, 'application/json')) {
            $request->body = self::decodeJsonBody($rawBody);
        } else {
            $request->body = self::collectArrayFromWorkerman($wr->post());
        }

        $request->remoteIp = $conn?->getRemoteIp() ?? '0.0.0.0';
        $request->remotePort = $conn?->getRemotePort() ?? 0;
        $request->bearerToken = $request->extractBearerToken();

        return $request;
    }

    /**
     * Parse HTTP headers from `$_SERVER`.
     *
     * @return array<string, string>
     */
    private static function parseHeadersFromServer(): array
    {
        $headers = [];
        /** @var mixed $value */
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $header = strtoupper(str_replace('_', '-', substr($key, 5)));
                $headers[$header] = $value;
            }
        }
        /** @var mixed $contentType */
        $contentType = $_SERVER['CONTENT_TYPE'] ?? null;
        if (is_string($contentType)) {
            $headers['CONTENT-TYPE'] = $contentType;
        }
        /** @var mixed $contentLength */
        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (is_string($contentLength)) {
            $headers['CONTENT-LENGTH'] = $contentLength;
        }
        return $headers;
    }

    /**
     * Coerce Workerman `header()` output into a `string`-keyed string map.
     *
     * S-edge-021 (phlix-hub-edge-039): underscore spellings are normalized to
     * dash form at ingress, mirroring {@see parseHeadersFromServer()}, so the
     * bag is uniformly SCREAMING-KEBAB-CASE from BOTH ingresses. Without the
     * dash normalization a raw wire header like `X_Forwarded_For` keyed the
     * bag with its underscore and slipped past every dash-form name
     * comparison — the proxy's forwarded-header strip
     * ({@see \Phlix\Hub\Http\Controllers\ServerProxyController::buildForwardHeaders()}
     * and its `x-forwarded-` prefix scan) and the {@see getHeader()} lookups
     * alike — smuggling a client-supplied trust marker into the relay set.
     *
     * @return array<string, string>
     */
    private static function collectHeadersFromWorkerman(WorkermanRequest $wr): array
    {
        $headers = [];
        $rawHeaders = $wr->header();
        if (!is_array($rawHeaders)) {
            return $headers;
        }
        /**
         * @var mixed $value
         */
        foreach ($rawHeaders as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $headers[strtoupper(str_replace('_', '-', $key))] = $value;
            }
        }
        return $headers;
    }

    /**
     * Coerce a Workerman accessor return value into a `string`-keyed
     * mixed map. Non-array inputs collapse to an empty array.
     *
     * @param mixed $raw The raw Workerman accessor return.
     *
     * @return array<string, mixed>
     */
    private static function collectArrayFromWorkerman(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        /**
         * @var mixed $value
         * @psalm-suppress MixedAssignment
         */
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Decode a JSON request body to an array, returning an empty array when
     * the payload is empty or malformed (the shared inbound seam
     * {@see Json::decodeInbound()} null arm mapped onto the existing empty
     * contract). Nesting beyond the seam's named inbound-depth ceiling is a
     * structural failure, not a typo: that rethrown JsonException escapes this
     * method on purpose and is answered by the HTTP dispatch barrier
     * (Application onMessage) with a logged 500 instead of a silently
     * emptied body.
     *
     * @param string $raw Raw body bytes.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException When nesting exceeds the inbound-depth ceiling.
     */
    private static function decodeJsonBody(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        /** @var mixed $decoded */
        $decoded = Json::decodeInbound($raw);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        /**
         * @var mixed $value
         * @psalm-suppress MixedAssignment
         */
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Get a header by name (case-insensitive).
     *
     * The bag is keyed SCREAMING-KEBAB-CASE at ingress: both
     * {@see collectHeadersFromWorkerman()} and {@see parseHeadersFromServer()}
     * uppercase every key and normalize underscores to dashes, so uppercasing
     * the query name and reading the
     * hashmap directly is the whole of case-insensitivity (S-hub-edge-10 —
     * formerly a `strcasecmp` linear scan over the bag).
     *
     * @param string $name Header name, any case.
     *
     * @return string|null Header value or null when missing.
     */
    public function getHeader(string $name): ?string
    {
        return $this->headers[strtoupper($name)] ?? null;
    }

    /**
     * Read one cookie value from the request's `Cookie` header.
     *
     * Parsed per RFC 6265 §5.4 (semicolon-separated `name=value` pairs, the
     * response side rawurlencode()-s values so the read side urldecode()-s
     * them). Returns null when the pair is absent or the value is empty —
     * callers treat "no cookie" and "empty cookie" identically. Deliberately
     * UNTRUSTED input like every other client header: a presented cookie is
     * only ever a credential CANDIDATE and must pass the same JWT validation
     * a bearer token would.
     */
    public function getCookie(string $name): ?string
    {
        $header = $this->getHeader('Cookie');
        if ($header === null || $header === '') {
            return null;
        }

        foreach (explode(';', $header) as $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;
            }
            if (trim(substr($pair, 0, $eq)) !== $name) {
                continue;
            }
            $value = rawurldecode(trim(substr($pair, $eq + 1)));

            return $value === '' ? null : $value;
        }

        return null;
    }

    /**
     * Resolve the REAL client IP for security-sensitive keys (rate limiting) in a
     * trusted-proxy-aware way (mirrors the server's SV-4.15 fix).
     *
     * Delegates to {@see TrustedProxyResolver}, which walks `X-Forwarded-For`
     * RIGHT-TO-LEFT past trusted-proxy hops (default: loopback, matching the
     * shipped HAProxy front) and returns the first untrusted address — so a
     * forged leftmost XFF value can no longer mint a fresh rate-limit bucket, and
     * the loopback proxy peer no longer collapses every client into one bucket.
     * The returned value is always a validated IP (≤45 chars).
     *
     * @param TrustedProxyResolver|null $resolver Optional resolver (inject a
     *        configured one in tests); defaults to the memoized per-worker
     *        {@see TrustedProxyResolver::shared()} (S-hub-edge-11).
     *
     * @return string The trusted client IP.
     */
    public function getTrustedClientIp(?TrustedProxyResolver $resolver = null): string
    {
        $resolver ??= TrustedProxyResolver::shared();
        return $resolver->resolve(
            $this->remoteIp,
            $this->getHeader('X-Forwarded-For'),
            $this->getHeader('X-Real-IP'),
        );
    }

    /**
     * The `X-Forwarded-Proto` value ONLY when the direct TCP peer is a trusted
     * proxy (S-hub-edge-11 / phlix-hub-edge-041). An untrusted peer's proto
     * header is attacker-controlled — the TLS-termination evidence it claims
     * (HSTS, cookie-Secure posture) must not ride on it — so any header it
     * sends is treated as absent: null means "no evidence of https".
     *
     * @param TrustedProxyResolver|null $resolver Optional resolver, defaulting
     *        to the memoized per-worker {@see TrustedProxyResolver::shared()}.
     */
    public function getTrustedForwardedProto(?TrustedProxyResolver $resolver = null): ?string
    {
        $resolver ??= TrustedProxyResolver::shared();
        if (!$resolver->isTrustedPeer($this->remoteIp)) {
            return null;
        }
        $proto = $this->getHeader('X-Forwarded-Proto');
        return is_string($proto) && trim($proto) !== '' ? $proto : null;
    }

    /**
     * Extract the Bearer token from the Authorization header.
     *
     * S-edge-021 (phlix-hub-edge-023): the pattern is anchored to the START of
     * the header value with a mandatory whitespace run after the scheme, so a
     * token that merely ENDS in the letters `bearer` (or any case variant, per
     * the `i` flag) — `NotBearer xyz`, `…bearer secret` — can no longer be
     * mistaken for a bearer credential and have its tail extracted as a token.
     * The capture is a single non-whitespace run (`\S+`) flanked only by
     * optional surrounding whitespace, matching RFC 6750's grammar; a value
     * with interior whitespace after the scheme is malformed and yields null.
     */
    private function extractBearerToken(): ?string
    {
        $auth = $this->getHeader('Authorization') ?? '';
        if (preg_match('/^Bearer\s+(\S+)\s*$/i', $auth, $matches)) {
            return $matches[1];
        }
        return null;
    }
}
