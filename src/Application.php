<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

use Phlix\Hub\Auth\PasswordResetController;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\Env\EnvConfig;
use Channel\Client as ChannelClient;
use Channel\Server as ChannelServer;
use Phlix\Hub\Common\Http\TrustedProxyResolver;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Federation\FederationPushBridge;
use Phlix\Hub\Health\HealthController;
use Phlix\Hub\Relay\ClientRelayWorker;
use Phlix\Hub\Relay\InboundHandshakeGuard;
use Phlix\Hub\Relay\InFlightByteBudget;
use Phlix\Hub\Relay\RelayOriginGate;
use Phlix\Hub\Relay\RelayProxyBridge;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\Runtime\BootPosture;
use Phlix\Hub\Runtime\CoroutineHooks;
use Phlix\Hub\Runtime\TrustedProxyBootAudit;
use Phlix\Hub\SyncPlay\ChannelPendingCommandPusher;
use Phlix\Hub\SyncPlay\PendingCommandPusherInterface;
use Phlix\Hub\SyncPlay\SyncPlayRelayWorker;
use Phlix\Hub\Hub\CookiePolicy;
use Phlix\Hub\Hub\MaintenanceGate;
use Phlix\Hub\Http\Controllers\AdminDashboardController;
use Phlix\Hub\Http\Controllers\AdminOAuthClientController;
use Phlix\Hub\Http\Controllers\AdminUpdatesController;
use Phlix\Hub\Http\Controllers\AdminUserController;
use Phlix\Hub\Http\Controllers\AlexaSkillController;
use Phlix\Hub\Http\Controllers\AuditLogController;
use Phlix\Hub\Http\Controllers\LogController;
use Phlix\Hub\Http\Controllers\AuthController;
use Phlix\Hub\Http\Controllers\ClientMountController;
use Phlix\Hub\Http\Controllers\FederationController;
use Phlix\Hub\Http\Controllers\HubJwksController;
use Phlix\Hub\Http\Controllers\HubRestartController;
use Phlix\Hub\Http\Controllers\HubSettingsController;
use Phlix\Hub\Http\Controllers\InviteLinkController;
use Phlix\Hub\Http\Controllers\LibraryController;
use Phlix\Hub\Http\Controllers\ClientRelayTokenController;
use Phlix\Hub\Http\Controllers\LibraryShareController;
use Phlix\Hub\Http\Controllers\McpController;
use Phlix\Hub\Http\Controllers\McpTokenController;
use Phlix\Hub\Http\Controllers\MeController;
use Phlix\Hub\Http\Controllers\OAuthController;
use Phlix\Hub\Http\Controllers\OAuthUserInfoController;
use Phlix\Hub\Http\Controllers\RelayController;
use Phlix\Hub\Http\Controllers\RequestController;
use Phlix\Hub\Http\Controllers\ServerClaimController;
use Phlix\Hub\Http\Controllers\ServerController;
use Phlix\Hub\Http\Controllers\ServerDetailController;
use Phlix\Hub\Http\Controllers\ServerProxyController;
use Phlix\Hub\Http\Controllers\ServerListController;
use Phlix\Hub\Http\Controllers\ServerManageController;
use Phlix\Hub\Http\Controllers\Stats\MetricsController;
use Phlix\Hub\Http\Controllers\SubdomainController;
use Phlix\Hub\Http\Controllers\ThemesController;
use Phlix\Hub\Http\Controllers\UserPasswordController;
use Phlix\Hub\Http\Controllers\UserQuotaController;
use Phlix\Hub\Http\HeaderPhaseGuard;
use Phlix\Hub\Http\IdleConnectionGuard;
use Phlix\Hub\Http\Middleware\AdminMiddleware;
use Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware;
use Phlix\Hub\Http\Middleware\AuthMiddleware;
use Phlix\Hub\Http\Middleware\EnrollmentJwtMiddleware;
use Phlix\Hub\Http\Middleware\HubProtocolMiddleware;
use Phlix\Hub\Http\Middleware\OAuthResourceMiddleware;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\BodylessResponse;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Http\Router;
use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsFlushService;
use Psr\Container\ContainerInterface;
use ReflectionException;
use ReflectionProperty;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\MySQL\Connection as MySQLConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Timer;
use Workerman\Worker;

/**
 * Phlix Hub main application bootstrap.
 *
 * Wires the HTTP router with the public surface:
 *
 *  - `GET /health`                — service health JSON.
 *  - `GET /`                      — redirect to `/app/servers` (the SSR form
 *    era retired with Smarty; only SPA-shell redirects remain).
 *  - `GET /signup` / `GET /login` — redirect to the matching `/app/…` SPA route.
 *  - `GET /my-servers`            — auth-gated redirect to `/app/servers`
 *    (the protected dashboard is the SPA; only the redirect leg is PHP).
 *  - `GET /app` + `/app/{path}`   — shared Vue SPA shell (no gate).
 *  - `POST /api/v1/auth/register` / `signup` — JSON signup (aliases).
 *  - `POST /api/v1/auth/login`     — JSON login.
 *  - `POST /api/v1/auth/logout`    — JSON logout (CP-011: cookie-sourced legs
 *    gated by the CP-012 Origin guard; no form-era POST /logout exists).
 *  - `POST /api/v1/auth/refresh`   — refresh access token.
 *  - `POST /api/v1/auth/password/forgot` — start self-service recovery (public;
 *    byte-identical ack either way; the raw token has no delivery outlet on the
 *    wire — it lands only in the 0600 hand-off file under the data path, and the
 *    log line carries just its fingerprint — so recovery runs through the
 *    admin reset door until a mail transport exists).
 *  - `POST /api/v1/auth/password/reset`  — spend a reset token, set new secret.
 *  - `GET  /api/v1/me`             — current user JSON (protected).
 *  - `POST /api/v1/me/password`    — self-service password change (protected).
 *
 * The auth routes run WITHOUT AuthMiddleware (a logged-out client must reach
 * them); every OTHER `/api/v1` surface authenticates through it — bearer
 * first, session-cookie fallback (CP-011), with cookie lineage behind the
 * CSRF Origin guard (CP-012).
 *
 * @package Phlix\Hub
 */
final class Application
{
    /**
     * Upper bound for the per-worker static-file stat/realpath memos. The
     * public/ asset set is finite, so this is a defensive cap against a flood
     * of distinct (typically 404) candidate paths growing the memo without
     * limit in a resident Workerman worker (no unbounded static state).
     */
    private const int STATIC_FILE_MEMO_MAX = 4096;

    /**
     * M-HUB-32: `Retry-After` seconds on the maintenance 503. The hub gives
     * no ETA for maintenance mode (it is an admin bool), so this is a policy
     * nudge: 60 s matches the hub's own 60 s timer cadence — long enough that
     * a retrying client cannot hammer the gate during a real deploy, short
     * enough that a mis-toggled maintenance flag resolves within a minute of
     * the flip for every client that obeys the header (RFC 9110 allows
     * Retry-After on 503 precisely as this "try again later" hint).
     */
    private const int MAINTENANCE_RETRY_AFTER_SECONDS = 60;

    /**
     * phlix-hub-once-087 (S-once-030): how many times a maintenance-worker
     * child may attempt its arm (container build + timer start) before it
     * gives up and dies non-zero so Workerman's master re-forks it (and the
     * death is visible: `monitorWorkersForLinux()` only logs children whose
     * wait status is non-zero). Three covers the transient shape — a DB
     * blip or a half-restored /etc during a deploy clears inside seconds —
     * while bounding the worst-case re-fork period at
     * (MAX-1) x RETRY + arm time per child.
     */
    private const int MAINTENANCE_ARM_MAX_ATTEMPTS = 3;

    /**
     * phlix-hub-once-087 (S-once-030): seconds to wait between re-arm
     * attempts inside the one child. A plain blocking sleep is correct
     * here: this child has no event loop yet worth sharing — the arm that
     * failed is the only thing it was going to run.
     */
    private const int MAINTENANCE_ARM_RETRY_SECONDS = 2;

    /**
     * phlix-hub-edge-011 (finding hub-edge-011): first delay of the
     * broker-connect backoff a resident HTTP worker arms when its boot-time
     * connect threw. Doubles from here up to
     * {@see self::BROKER_CONNECT_RETRY_MAX_SECONDS}.
     */
    private const float BROKER_CONNECT_RETRY_BASE_SECONDS = 1.0;

    /**
     * phlix-hub-edge-011: ceiling on that doubling. The re-attempt is
     * unbounded in COUNT and capped in RATE — the worker is resident for days,
     * so a broker that returns after an hour must still be joined and no
     * supervisor can help a child that is otherwise healthy, while a broker
     * that never returns must cost one connect attempt per this many seconds,
     * never a hot loop against a dead port.
     */
    private const float BROKER_CONNECT_RETRY_MAX_SECONDS = 30.0;

    /**
     * Extensions the static-file fast path must NEVER serve (R20-03).
     *
     *  - `php`  — never hand out raw script sources through the static leg;
     *  - `map`  — source maps reconstruct the SPA's original sources (the
     *             committed hub build ships `.js.map` files under
     *             public/assets/app — web-ui/vite.config.ts keeps
     *             `sourcemap: true` so operators can symbolicate stack
     *             traces ON DISK; the count of maps moves every release,
     *             this deny never does);
     *  - `tpl`  — template sources (hub has none today; kept so a future
     *             template drop cannot become an exposure).
     *
     * List is byte-coordinated with phlix-server
     * `src/Server/Workerman/HttpHandler.php::DENIED_STATIC_EXTENSIONS`
     * (85c06de1) so the estate has one deny vocabulary on both HTTP daemons.
     */
    private const array DENIED_STATIC_EXTENSIONS = ['php', 'map', 'tpl'];

    /**
     * M-HUB-30: the hub's GLOBAL inbound HTTP body cap (1 MiB, declared — not
     * the vendor's silent 10 MB default). Enforced twice on purpose:
     * `Http::input()` refuses (own 413) any headers+body over the cap BEFORE
     * parsing, because {@see self::startHttpServer()} pins `maxPackageSize`
     * per accepted connection; and the dispatch boundary re-checks the
     * materialized bytes with a clean hub-shaped `invalid_payload` 413 so the
     * law is hub-owned, testable, and independent of the framing path
     * (chunked bodies included). Every legitimate portal/API payload (claim,
     * share, settings, heartbeat, Alexa directive) is kilobytes — megabyte
     * payloads are probes, and this is the substrate-bound the
     * `McpController` 256 KB self-limit already practices estate-wide.
     */
    public const int MAX_REQUEST_BODY_BYTES = 1048576;

    /**
     * True when a resolved static path must not be served (R20-03).
     *
     * Public + static so the predicate is unit-pinnable — the decision lives
     * inside the Workerman `onMessage` closure otherwise, same venue reason
     * as {@see computeStaticCacheDecision()}.
     */
    public static function isDeniedStaticPath(string $realPath): bool
    {
        return in_array(
            strtolower(pathinfo($realPath, PATHINFO_EXTENSION)),
            self::DENIED_STATIC_EXTENSIONS,
            true,
        );
    }

    private Router $router;

    /**
     * @param ContainerInterface   $container PSR-11 container.
     * @param array<string, mixed> $config    Server config slice (host, port, workers, …).
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly array $config,
    ) {
        $this->router = new Router();
        $this->registerRoutes();
    }

    /**
     * Backing store for {@see self::getRealPathMemo()}: candidate path =>
     * resolved realpath, or false when the path did not exist. Declared as a
     * class property (rather than a function-local static) so the resident
     * bound is inspectable by the unit pin; lives for the worker's life and is
     * capped by the same {@see self::STATIC_FILE_MEMO_MAX} ceiling as the stat
     * memo it feeds (phlix-hub-edge-003).
     *
     * @var array<string, string|false>
     */
    private static array $realPathMemo = [];

    /**
     * Per-worker realpath() memo — avoids repeated syscalls for hot static paths.
     *
     * Hits and misses (false entries) are both cached, so a flood of distinct
     * 404 candidate paths must not grow the map without limit in a resident
     * Workerman worker: the map is bounded by {@see self::STATIC_FILE_MEMO_MAX}
     * with the same clear-on-overflow posture as {@see self::getStaticFileMemo()}
     * — at worst a cleared memo forces a re-resolve of live entries, never an
     * incorrect answer.
     *
     * @param string $path Filesystem path to resolve.
     *
     * @return string|false Resolved real path, or false if not found.
     */
    private static function getRealPathMemo(string $path): string|false
    {
        if (array_key_exists($path, self::$realPathMemo)) {
            return self::$realPathMemo[$path];
        }
        if (count(self::$realPathMemo) >= self::STATIC_FILE_MEMO_MAX) {
            self::$realPathMemo = [];
        }

        return self::$realPathMemo[$path] = realpath($path);
    }

    /**
     * Per-worker stat memo for hot static paths.
     *
     * Resolves and caches realpath + mtime + size (and the is_file decision) so
     * that serving a static asset does not re-issue blocking realpath()/stat()/
     * is_file() syscalls on the event loop for every hit, and so the ETag can be
     * derived without an extra syscall. Reuses {@see self::getRealPathMemo()} for
     * the realpath leg. Returns false for anything that is not a regular file.
     *
     * Deploy-staleness caveat: like the realpath memo, both a negative result and
     * the mtime/size are cached for the worker's lifetime. Replacing an asset
     * in-place without recycling the worker (e.g. `systemctl reload phlix-hub`)
     * will keep serving the stale mtime/size (and thus a stale ETag) until the
     * worker restarts — acceptable for hashed-immutable assets and the finite
     * public/ asset set.
     *
     * @param string $candidate Filesystem path under the public root.
     *
     * @return array{real: string, mtime: int, size: int}|false
     */
    private static function getStaticFileMemo(string $candidate): array|false
    {
        /** @var array<string, array{real: string, mtime: int, size: int}|false> $memo */
        static $memo = [];
        if (array_key_exists($candidate, $memo)) {
            return $memo[$candidate];
        }
        if (count($memo) >= self::STATIC_FILE_MEMO_MAX) {
            // Bound the memo to the finite asset set (clear-on-overflow); at
            // worst this forces a re-resolve of live entries — never incorrect.
            $memo = [];
        }

        $real = self::getRealPathMemo($candidate);
        if ($real === false || !is_file($real)) {
            return $memo[$candidate] = false;
        }
        $stat = @stat($real);
        if ($stat === false) {
            return $memo[$candidate] = false;
        }

        return $memo[$candidate] = [
            'real' => $real,
            'mtime' => $stat['mtime'],
            'size' => $stat['size'],
        ];
    }

    /**
     * Build the canonical HTTP 429 envelope for a {@see RateLimitException}
     * that bubbles out of dispatch: `status(429)` + a `Retry-After` header
     * (seconds until the window resets, never negative) + a JSON body of
     * `{error, code: 'rate_limited'}`. Shared by the central HTTP catch and
     * exercised directly by tests so the proxy/jwks central-mapping path (whose
     * controllers throw rather than map locally) has coverage. HTTP-only — the
     * WS surfaces reject with a close 1013 and never call this.
     *
     * W4 PREP: the frame is composed once in {@see Response::rateLimited()} —
     * the hub-side seam mirroring the server's, byte-identical per A-04/M-16.
     */
    public static function rateLimitResponse(RateLimitException $e): Response
    {
        return Response::rateLimited($e->retryAfterSeconds());
    }

    /**
     * Build the canonical HTTP 503 envelope for maintenance mode
     * (M-HUB-32): same law as {@see rateLimitResponse()} — the body says
     * "come back later", so the headers must say WHEN. Pre-fix the gate sent
     * status + JSON only, leaving well-behaved clients (and the estate's own
     * retry logic) to invent a backoff — right up the retry-storm alley during
     * the exact window the hub asks for calm. Shared by the dispatch gate and
     * exercised directly by tests.
     */
    public static function maintenanceResponse(): Response
    {
        return (new Response())
            ->header('Retry-After', (string) self::MAINTENANCE_RETRY_AFTER_SECONDS)
            ->error(503, 'provider_unavailable', 'This hub is under maintenance. Try again shortly.', [
                // Disambiguation leg (HUB-49): the catalog copy for this code speaks of
                // an authentication provider; the real cause rides in `detail`.
                'detail' => 'Hub maintenance mode (hub.maintenance_mode) is on; '
                    . 'API traffic resumes when an admin switches it off.',
            ]);
    }

    /**
     * M-HUB-30: the hub-owned half of the global body cap — refuses (413,
     * registered `invalid_payload`) any request whose MATERIALIZED body
     * exceeds {@see self::MAX_REQUEST_BODY_BYTES}. Pure so tests drive it
     * directly; the framing half is the per-connection `maxPackageSize` pin
     * in the HTTP worker, which stops over-cap bytes before parse.
     */
    private static function bodyCapViolation(WorkermanRequest $request): ?Response
    {
        if (strlen($request->rawBody()) > self::MAX_REQUEST_BODY_BYTES) {
            return (new Response())
                ->error(413, 'invalid_payload', 'Request body too large');
        }

        return null;
    }

    /**
     * Compute the cache headers + conditional-GET (304) decision for a static
     * asset. Pure and side-effect-free (no I/O) so it is unit-testable.
     *
     * Hashed-immutable assets get a year-long immutable Cache-Control and no
     * validators — the browser never revalidates them. Non-hashed assets get a
     * short max-age plus a strong ETag (mtime+size) and Last-Modified so the
     * browser can revalidate; when a request carries a matching If-None-Match
     * (weak comparison per RFC 7232 §2.3.2) — or, in its absence, an
     * If-Modified-Since not older than the file mtime (§3.3) — the result is
     * 304 Not Modified carrying the validators and NO body (the caller must not
     * attach a file to a 304).
     *
     * @param string      $mime            Resolved Content-Type.
     * @param bool        $isHashedAsset   Path carries a content hash.
     * @param int         $mtime           File modification time (unix seconds).
     * @param int         $size            File size in bytes.
     * @param string|null $ifNoneMatch     Raw If-None-Match request header.
     * @param string|null $ifModifiedSince Raw If-Modified-Since request header.
     * @param bool        $hstsEligible    Attach HSTS (HUB-4; see
     *                                     {@see Response::STRICT_TRANSPORT_SECURITY_VALUE}).
     *
     * @return array{status: int, headers: array<string, string>}
     */
    public static function computeStaticCacheDecision(
        string $mime,
        bool $isHashedAsset,
        int $mtime,
        int $size,
        ?string $ifNoneMatch,
        ?string $ifModifiedSince,
        bool $hstsEligible = false,
    ): array {
        // Baseline security headers on the static path (F3) — this route bypasses
        // the Response builder, so `nosniff` (and frame protection for HTML) is
        // applied here to match `Response::toWorkermanResponse()`.
        $security = ['X-Content-Type-Options' => 'nosniff'];
        if (str_starts_with(strtolower($mime), 'text/html')) {
            $security['X-Frame-Options'] = 'DENY';
            $security['Content-Security-Policy'] = "frame-ancestors 'none'";
        }
        if ($hstsEligible) {
            // HUB-4: HSTS rides the static surface too. The header map here is
            // hub-owned (no caller-supplied headers can collide on this route),
            // so the eligibility limb alone decides.
            $security['Strict-Transport-Security'] = Response::STRICT_TRANSPORT_SECURITY_VALUE;
        }

        if ($isHashedAsset) {
            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => $mime,
                    'Cache-Control' => 'public, max-age=31536000, immutable',
                ] + $security,
            ];
        }

        // Strong validator derived from mtime+size — cheap, stable, and unique
        // enough for a static asset without hashing the file contents.
        $etag = sprintf('"%x-%x"', $mtime, $size);
        $validators = [
            'Cache-Control' => 'public, max-age=86400',
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
        ];

        if (self::isStaticAssetNotModified($etag, $mtime, $ifNoneMatch, $ifModifiedSince)) {
            // 304: validators only, no Content-Type, no body.
            return ['status' => 304, 'headers' => $validators + $security];
        }

        return ['status' => 200, 'headers' => ['Content-Type' => $mime] + $validators + $security];
    }

    /**
     * Evaluate a conditional GET against a non-hashed asset's validators.
     * If-None-Match takes precedence over If-Modified-Since (RFC 7232 §3.3).
     */
    private static function isStaticAssetNotModified(
        string $etag,
        int $mtime,
        ?string $ifNoneMatch,
        ?string $ifModifiedSince,
    ): bool {
        if ($ifNoneMatch !== null && $ifNoneMatch !== '') {
            return self::etagMatches($ifNoneMatch, $etag);
        }
        if ($ifModifiedSince !== null && $ifModifiedSince !== '') {
            $since = strtotime($ifModifiedSince);

            return $since !== false && $mtime <= $since;
        }

        return false;
    }

    /**
     * Weak comparison of an If-None-Match header (which may be `*`, a single
     * entity-tag, or a comma-separated list, any of them weak) against $etag.
     */
    private static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        $ifNoneMatch = trim($ifNoneMatch);
        if ($ifNoneMatch === '*') {
            return true;
        }
        $target = self::stripWeakEtag($etag);
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            if (self::stripWeakEtag(trim($candidate)) === $target) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strip a leading weak indicator (`W/`) from an entity-tag so weak and
     * strong forms of the same tag compare equal.
     */
    private static function stripWeakEtag(string $etag): string
    {
        return str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    }

    /**
     * SH-071 (hub__fedev#1): classify a request path as a content-hashed
     * immutable asset. The legacy `.hex6-12.` branch is retained unchanged —
     * it merely never matched the toolchain that actually ships here. Vite
     * emits mixed-case base64url hashes glued with a DASH before the
     * extension (`Foo-DeZOGC0--DAyU1OvF.js`, `…-6fWv1k7M.woff2`), and the
     * hash segment is 8 chars with an occasional 7-char trim of trailing
     * `-`/`_`. The Vite branch therefore demands a dash followed by an
     * exact 7-to-8 char base64url run terminating the basename. Known
     * boundary (disclosed, never silent): a hand-named file whose FINAL dash
     * segment is exactly 7-8 chars classifies immutable too; the assets/
     * tree is Vite-owned by the SPA-rebuild law, and the misclassification
     * cost is revalidation latency on a name a human would have made longer.
     * S-once-021 (phlix-hub-once-091): Vite hashes imported IMAGES with the
     * same dash-glued tail, so svg/png/jpg/jpeg/gif/webp/avif join the
     * immutable class; the boundary note above applies to image names
     * identically.
     */
    public static function isHashedAssetPath(string $path): bool
    {
        if (preg_match('/\.([a-f0-9]{6,12})\./i', $path) === 1) {
            return true;
        }

        $viteHashedExts = 'js|mjs|css|woff2?|ttf|otf|svg|png|jpe?g|gif|webp|avif';

        return preg_match('/-[A-Za-z0-9_-]{7,8}\.(?:' . $viteHashedExts . ')$/', $path) === 1;
    }

    /**
     * SH-071 (hub__fedev#2): which HTTP methods may take the static-file
     * fast path at all, and with which entity shape. `GET` sends the body,
     * `HEAD` gets the byte-identical headers with an authoritative
     * Content-Length and NO body ({@see BodylessResponse}, S247); every other
     * method returns null and falls through to the router, which answers the
     * hub's uniform 404 envelope — deliberately NOT 405: the hub's documented
     * no-verb-oracle posture (Router) refuses to confirm that a path exists
     * under some other method, and inventing 405 for this one surface would
     * split that law.
     */
    public static function staticFastPathMethodDisposition(string $method): ?string
    {
        return match (strtoupper($method)) {
            'GET' => 'body',
            'HEAD' => 'head',
            default => null,
        };
    }

    /**
     * SH-071 (hub__fedev#3): refuse raw SPA shells on the static fast path.
     * The committed `public/assets/app/index.html` is build metadata — the
     * live shell is `SharedUiController::shell()`, which injects the request
     * CSP nonce and runtime config. Serving the file bytes directly handed
     * out a nonce-less shell (cached for a day, CSP baseline only) at a URL
     * no router route claims. This gate is HUB-ONLY on purpose: the
     * coordinated estate DENIED list (php/map/tpl, server twin 85c06de1)
     * stays byte-identical; the extension law below is a fast-path guard,
     * not an exposure list.
     */
    public static function isStaticHtmlDenial(string $realPath): bool
    {
        return in_array(
            strtolower(pathinfo($realPath, PATHINFO_EXTENSION)),
            ['html', 'htm'],
            true,
        );
    }

    /** HUB-39: extensions worth gzip-ing (text-typed; images/fonts are already packed). */
    public static function isCompressibleStaticExt(string $ext): bool
    {
        return in_array($ext, ['css', 'js', 'mjs', 'json', 'svg', 'txt', 'xml'], true);
    }

    /** HUB-39: true when Accept-Encoding lists gzip (or x-gzip) with a non-zero q. */
    public static function acceptsGzip(?string $acceptEncoding): bool
    {
        if ($acceptEncoding === null || $acceptEncoding === '') {
            return false;
        }
        foreach (explode(',', strtolower($acceptEncoding)) as $part) {
            $bits = array_map('trim', explode(';', $part));
            if ($bits[0] !== 'gzip' && $bits[0] !== 'x-gzip') {
                continue;
            }
            foreach (array_slice($bits, 1) as $param) {
                if (preg_match('/^q=([0-9.]+)$/', $param, $m) === 1 && (float) $m[1] <= 0.0) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * HUB-4.1 (review MINOR-1): HSTS eligibility from the raw
     * `X-Forwarded-Proto` value — extracted from the onMessage closure so
     * the wire contract is unit-pinnable, the same precedent as
     * {@see self::computeStaticCacheDecision()}. The header->bool law is
     * {@see CookiePolicy::isHttpsForwarded()} (first hop only, case
     * folded); the `mixed` narrowing covers the header bag's untyped shape.
     * The companion source pin in ApplicationStaticAssetCacheTest locks the
     * closure to compute eligibility EXCLUSIVELY through this seam and to
     * forward the result to every send site — flipping the wiring to a
     * constant (the "HSTS on plaintext dev" regression) reddens the pin.
     *
     * S-hub-edge-11 (phlix-hub-edge-041): the claim is now gated on peer trust —
     * `x-forwarded-proto` only evidences a browser-visible https scheme when the
     * DIRECT TCP peer is a trusted proxy ({@see TrustedProxyResolver::isTrustedPeer()},
     * default: loopback, matching the HAProxy front). An untrusted peer's proto
     * header is attacker-controlled and can no longer arm HSTS. Passing a null
     * $peerIp keeps the ungated header->bool law for existing callers/tests.
     */
    public static function hstsEligibleFromForwardedProto(mixed $forwardedProto, ?string $peerIp = null): bool
    {
        if ($peerIp !== null && !TrustedProxyResolver::shared()->isTrustedPeer($peerIp)) {
            return false;
        }
        return CookiePolicy::isHttpsForwarded(is_string($forwardedProto) ? $forwardedProto : null);
    }

    /**
     * S-hub-edge-07 (findings hub-edge-009/026): test seam replacing the
     * monotonic latency clock in {@see self::latencyNowSeconds()} with a
     * fake. Null (the default) uses hrtime(). Pins inject a BACK-STEPPING
     * clock to prove the recorded duration can never go negative or absurd.
     *
     * @var (\Closure(): float)|null
     */
    private static ?\Closure $latencyClockForTests = null;

    /**
     * S-hub-edge-07: inject a fake latency clock (callable(): float) or pass
     * null to restore the monotonic hrtime() default. Mirrors the pinnable-
     * seam precedent of {@see self::hstsEligibleFromForwardedProto()} — the
     * onMessage closure is otherwise unreachable from unit tests.
     */
    public static function setLatencyClockForTests(?callable $clock): void
    {
        /** @var (\Closure(): float)|null $latencyClock the seam contract documents a float clock; null restores the default */
        $latencyClock = $clock === null ? null : \Closure::fromCallable($clock);
        self::$latencyClockForTests = $latencyClock;
    }

    /**
     * S-hub-edge-07 (findings hub-edge-009/026): "now" for the request
     * latency pair, in seconds, from the MONOTONIC clock — hrtime()
     * nanoseconds divided out, the estate idiom of ViteAssets and
     * HookDelivery. The onMessage closure samples this at entry and hands
     * the sample to {@see self::latencyElapsedMs()} in its finally block.
     * The two readings are only ever differenced against EACH OTHER — never
     * against a TokenBucket — so the raw since-boot domain is safe here
     * (unlike the sink clock, which must stay epoch-anchored). The old
     * wall-clock pair let an NTP step mid-request record a negative or
     * absurd duration_ms into MetricsRegistry, whose duration_ms_sum adds
     * the value unclamped. The source pin in ConnectionResponseSinkTest
     * locks the closure wiring.
     */
    public static function latencyNowSeconds(): float
    {
        if (self::$latencyClockForTests !== null) {
            return (self::$latencyClockForTests)();
        }

        $nanos = hrtime(true);
        if (! is_int($nanos)) {
            throw new \RuntimeException('hrtime() is unavailable; cannot measure hub request latency.');
        }

        return $nanos / 1_000_000_000;
    }

    /**
     * S-hub-edge-07 (findings hub-edge-009/026): elapsed milliseconds since
     * a {@see self::latencyNowSeconds()} sample, clamped at zero. The clamp
     * is the belt: the monotonic default already prevents negative
     * durations, and max() pins that contract for EVERY clock — an injected
     * or future back-stepping source can never drive a negative value into
     * the metrics buckets.
     */
    public static function latencyElapsedMs(float $startedAtSeconds): float
    {
        return max(0.0, (self::latencyNowSeconds() - $startedAtSeconds) * 1000.0);
    }

    /**
     * HUB-39: gzip bytes for a file, memoized per worker on real path +
     * mtime + size (the ext+encoding tier). Null when the file is below the
     * 1 KiB floor, unreadable, zlib is absent, or gzip would not shrink it.
     *
     * @param array{real: string, mtime: int, size: int} $file
     */
    public static function gzipStaticVariant(array $file): ?string
    {
        /** @var array<string, string|null> $cache */
        static $cache = [];
        if ($file['size'] < 1024 || !function_exists('gzencode')) {
            return null;
        }
        $key = $file['real'] . '|' . $file['mtime'] . '|' . $file['size'];
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        if (count($cache) >= 256) {
            $cache = [];
        }
        $raw = @file_get_contents($file['real']);
        $gz = $raw === false ? false : gzencode($raw, 9);

        return $cache[$key] = ($gz !== false && strlen($gz) < $file['size']) ? $gz : null;
    }

    /**
     * SH-071: build the fast-path reply for an admitted static file — the
     * whole MIME-map + cache-decision + response-shape sequence, extracted
     * from the onMessage closure so the wire contract is unit-pinnable.
     * `$disposition` is one of {@see self::staticFastPathMethodDisposition()}
     * results ('body' | 'head'). GET byte-shape (headers, validators,
     * entity) is unchanged from the pre-SH-071 closure apart from the
     * hashed-detection fix; HEAD is new and bodyless by construction.
     *
     * @param array{real: string, mtime: int, size: int} $file  Memoized stat.
     * @param string      $path             Request path (hash classifier).
     * @param string      $disposition      'body' | 'head'.
     * @param string|null $ifNoneMatch      Raw If-None-Match header.
     * @param string|null $ifModifiedSince  Raw If-Modified-Since header.
     * @param string|null $acceptEncoding   Raw Accept-Encoding header (HUB-39:
     *                                      gzip tier for hashed text assets).
     * @param bool        $hstsEligible     Attach HSTS (HUB-4) to the decision.
     */
    public static function buildStaticFastPathResponse(
        string $disposition,
        string $path,
        array $file,
        ?string $ifNoneMatch,
        ?string $ifModifiedSince,
        ?string $acceptEncoding = null,
        bool $hstsEligible = false,
    ): \Workerman\Protocols\Http\Response {
        $real = $file['real'];
        // Extension-first MIME map — mime_content_type() sniffs content via
        // libmagic and returns text/plain for CSS/JS/JSON/SVG, which makes
        // the browser refuse to apply stylesheets / execute scripts.
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $mimeMap = [
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'mjs' => 'application/javascript; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'html' => 'text/html; charset=utf-8',
            'txt' => 'text/plain; charset=utf-8',
            'xml' => 'application/xml; charset=utf-8',
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            'pdf' => 'application/pdf',
            'wasm' => 'application/wasm',
        ];
        $mime = $mimeMap[$ext] ?? null;
        if ($mime === null && function_exists('mime_content_type')) {
            $detected = mime_content_type($real);
            if (is_string($detected) && $detected !== '') {
                $mime = $detected;
            }
        }
        $mime ??= 'application/octet-stream';
        $decision = self::computeStaticCacheDecision(
            $mime,
            self::isHashedAssetPath($path),
            $file['mtime'],
            $file['size'],
            $ifNoneMatch,
            $ifModifiedSince,
            $hstsEligible,
        );

        if ($decision['status'] === 304) {
            return new \Workerman\Protocols\Http\Response(304, $decision['headers']);
        }

        // HUB-39: hashed (immutable) text-typed assets are compressed in-app
        // behind Accept-Encoding. Hashed bodies never change under a given
        // URL, so the (path+mtime+size)-keyed gzip cache is variant-safe.
        if (self::isHashedAssetPath($path) && self::isCompressibleStaticExt($ext)) {
            $decision['headers']['Vary'] = 'Accept-Encoding';
            $gz = self::acceptsGzip($acceptEncoding) ? self::gzipStaticVariant($file) : null;
            if ($gz !== null) {
                $decision['headers']['Content-Encoding'] = 'gzip';
                if ($disposition === 'head') {
                    return new BodylessResponse(
                        200,
                        $decision['headers'] + ['Content-Length' => (string) strlen($gz)],
                        '',
                    );
                }

                return new \Workerman\Protocols\Http\Response(200, $decision['headers'], $gz);
            }
        }

        if ($disposition === 'head') {
            // RFC 9110 §9.3.2: a HEAD carries the GET's field values minus
            // the entity; BodylessResponse makes our Content-Length the
            // authoritative one instead of Workerman's appended `: 0`.
            return new BodylessResponse(
                200,
                $decision['headers'] + ['Content-Length' => (string) $file['size']],
                '',
            );
        }

        $response = new \Workerman\Protocols\Http\Response(200, $decision['headers']);
        $response->withFile($real);

        return $response;
    }

    /**
     * Register every route the hub exposes today.
     */
    private function registerRoutes(): void
    {
        $health = $this->container->get(HealthController::class);
        if (!$health instanceof HealthController) {
            throw new \RuntimeException('Container returned an unexpected HealthController instance');
        }

        // S312: the payload now carries the MAINTENANCE WORKER's own liveness,
        // and the probe answers 503 when that worker is not completing sweeps.
        // `curl -fsS` (the image's HEALTHCHECK) fails on 503, so a container
        // whose maintenance worker is crash-looping stops reporting `healthy` —
        // which, measured on master, it did not: `docker inspect` said `healthy`
        // and `RestartCount=0` while the worker was re-forked every 60s.
        //
        // S-hub-edge-33: the Request rides into the controller so the payload
        // can split — liveness stays public, detail fields require an admin
        // bearer credential. The 503-on-unhealthy semantics are untouched.
        $this->router->get('/health', static function (Request $request) use ($health): Response {
            $payload = $health($request);

            return (new Response())->json($payload, HealthController::statusCodeFor($payload));
        });

        // The legacy Smarty SSR UI has been retired: the bare root and the old
        // SSR auth pages now redirect to the Vue SPA (which owns its own auth).
        // /signup and /login stay public (no auth gate).
        $this->router->get('/', static fn (Request $r): Response => (new Response())->redirect('/app/servers'));
        $this->router->get(
            '/signup',
            static fn (Request $r): Response => (new Response())->redirect('/app/signup'),
        );
        $this->router->get(
            '/login',
            static fn (Request $r): Response => (new Response())->redirect('/app/login'),
        );

        // Shared Vue 3 SPA shell (Phase C) — no auth gate; SPA handles its own auth.
        /** @var string $publicRoot */
        $publicRoot = is_string($this->config['public_root'] ?? null)
            ? $this->config['public_root']
            : rtrim(dirname(__DIR__) . '/public', DIRECTORY_SEPARATOR);
        // S-edge-028 EXEMPTION from the container guard pattern: this is the
        // one registrar-built controller that stays a direct `new` — its only
        // constructor argument is the scalar public-root path derived from
        // THIS Application's config above, and PHP-DI autowiring cannot supply
        // an untyped scalar (a provider registration would duplicate that
        // fallback logic outside the site that owns it). The instance is
        // built once at registration and captured by the two closures below.
        $sharedUi = new \Phlix\Hub\Http\Controllers\SharedUiController($publicRoot);
        $this->router->get('/app', static fn (Request $r) => $sharedUi->shell($r, []));
        $this->router->get('/app/{path:.*}', static function (Request $r, array $params) use ($sharedUi): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $sharedUi->shell($r, $typedParams);
        });

        // JSON API. `/register` is the canonical signup path used by the shared
        // @phlix/ui SPA (and phlix-server); `/signup` is kept as an alias. The
        // SPA posts auth to `/api/v1/auth/*`; the legacy form-driven SSR POSTs
        // (`POST /signup|/login|/logout`) have been retired with the Smarty UI.
        $auth = $this->resolveAuthController();
        $this->router->post('/api/v1/auth/register', static fn (Request $r): Response => $auth($r));
        $this->router->post('/api/v1/auth/signup', static fn (Request $r): Response => $auth($r));
        $this->router->post('/api/v1/auth/login', static fn (Request $r): Response => $auth($r));
        $this->router->post('/api/v1/auth/logout', static fn (Request $r): Response => $auth($r));
        $this->router->post('/api/v1/auth/refresh', static fn (Request $r): Response => $auth($r));
        // Self-service recovery (finding phlix-hub-once-064): both legs PUBLIC
        // by necessity — the caller has lost their credential; the per-IP
        // login budget is the abuse gate (AuthManager::requestPasswordReset).
        // S-edge-028: the controller now comes through the container guard
        // pattern like every other registrar — PHP-DI autowires it with the
        // container's AuthManager singleton, the same instance the removed
        // explicit get(AuthManager) handed to the constructor.
        $reset = $this->resolvePasswordResetController();
        $this->router->post('/api/v1/auth/password/forgot', static fn (Request $r): Response => $reset->forgot($r));
        $this->router->post('/api/v1/auth/password/reset', static fn (Request $r): Response => $reset->reset($r));

        // Protected pages + API.
        $authMiddleware = $this->resolveAuthMiddleware();

        // Legacy SSR dashboard pages now redirect to the Vue SPA. Review hub
        // Minor 54: these handlers read no identity — they are pure pointers —
        // and the auth gate on them only LOST information: an unauthenticated
        // hit received a bare 302 to /app/login while the real destination
        // (/app/admin/settings, /app/servers/{id}, …) evaporated. They are
        // PUBLIC by design now, matching the `/invite/{token}` pointer which
        // always was: the browser lands on the SPA route it actually asked
        // for, and the SPA's own router guard (pinned @phlix/ui) bounces to
        // /app/login?redirect=<fullPath>, preserving the destination
        // end-to-end. Nothing is exposed by this: every JSON API behind these
        // pages stays auth-gated (the RouteManifest/RegistrarAuthGateTest law
        // mirrors the registrations below and reddens on drift either way).
        $this->router->group('/my-servers', static function (Router $r): void {
            $r->get('', static fn (Request $req): Response => (new Response())->redirect('/app/servers'));
        });

        $this->router->group('/claim-server', static function (Router $r): void {
            // No dedicated claim page — the claim modal lives in the SPA's
            // MyServersPage (/app/servers).
            $r->get('', static fn (Request $req): Response => (new Response())->redirect('/app/servers'));
        });

        // Redirect to Vue SPA.
        $this->router->group('/invite-links', static function (Router $r): void {
            $r->get('', static function (Request $request): Response {
                return (new Response())->redirect('/app/invite-links');
            });
        });

        $this->router->group('/hub-settings', static function (Router $r): void {
            $r->get('', static fn (Request $req): Response => (new Response())->redirect('/app/admin/settings'));
        });

        $this->router->group('/audit-logs', static function (Router $r): void {
            $r->get('', static fn (Request $req): Response => (new Response())->redirect('/app/admin/audit-logs'));
        });

        $this->router->group('/logs', static function (Router $r): void {
            $r->get('', static fn (Request $req): Response => (new Response())->redirect('/app/admin/logs'));
        });

        $this->router->group('/federation', static function (Router $r): void {
            $r->get('', static fn (Request $req): Response => (new Response())->redirect('/app/federation'));
            // Redirect to Vue SPA.
            $r->get('/shares', static function (Request $request): Response {
                return (new Response())->redirect('/app/federation/shares');
            });
        });

        // Redirect to Vue SPA.
        $this->router->group('/servers/{id}', static function (Router $r): void {
            $r->get('', static function (Request $request, array $params): Response {
                /** @var string $id */
                $id = $params['id'];
                // phlix-hub-once-090: Router::decodePathParams() hands every
                // captured segment over PERCENT-DECODED, so a raw concat puts
                // those bytes straight into Location. A CR/LF in a header
                // value makes Workerman's head builder skip the line entirely
                // — the 302 leaves with no Location at all, a dead redirect
                // that looks healthy to everything above the socket — and a
                // decoded space ships a field that is not a URI-reference.
                // Re-encode the one segment this handler composes.
                return (new Response())->redirect('/app/servers/' . rawurlencode($id));
            });
        });

        $me = $this->resolveMeController();
        $themes = $this->resolveThemesController();
        $serverList = $this->resolveServerListController();
        $serverManage = $this->resolveServerManageController();
        $serverDetail = $this->resolveServerDetailController();
        $libraryController = $this->resolveLibraryController();
        $serverProxy = $this->resolveServerProxyController();
        $relayToken = $this->resolveClientRelayTokenController();
        $mcpToken = $this->resolveMcpTokenController();

        // MCP (S62/S63) — the Streamable HTTP transport, inside THIS `:8800`
        // worker, not a sidecar and not a new port. BOTH verbs live on the ONE
        // path the transport defines: `POST` carries client→server JSON-RPC,
        // `GET` opens the server→client SSE stream (S63).
        //
        // Registered with NO route middleware on purpose: an MCP client presents
        // a personal access token, not the hub session JWT/cookie AuthMiddleware
        // understands, so McpController authenticates BOTH verbs itself — the
        // same arrangement RelayController / ClientMountController /
        // SubdomainController already use for the enrollment JWT. The ungated set
        // is pinned by ApplicationRouteCompositionTest, so this is declared
        // rather than accidental, and `GET` is listed there beside `POST`
        // precisely so a reviewer sees that the new verb is ungated too.
        $mcp = $this->resolveMcpController();
        $this->router->post('/mcp', static function (Request $req, array $params) use ($mcp): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $mcp->handle($req, $typedParams);
        });
        $this->router->get('/mcp', static function (Request $req, array $params) use ($mcp): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $mcp->stream($req, $typedParams);
        });

        $this->router->group('/api/v1', function (Router $r) use (
            $auth,
            $me,
            $themes,
            $serverList,
            $serverManage,
            $serverDetail,
            $libraryController,
            $serverProxy,
            $relayToken,
            $mcpToken,
        ): void {
            $r->get('/me', static fn (Request $req): Response => $me($req));
            // `/auth/me` is the path the shared @phlix/ui SPA calls (matches
            // phlix-server); aliased to the same MeController as `/me`.
            $r->get('/auth/me', static fn (Request $req): Response => $me($req));
            // HUB-S48 (owner Gate 8: REGISTER): the theme catalogue the shared
            // @phlix/ui appearance picker fetches. Built-ins only — the hub has
            // no theme-plugin loader; same wire shape as phlix-server's route.
            $r->get('/themes', static fn (Request $req, array $params): Response => $themes->index($req, []));
            // CP-029 / D-1a (hub twin of server 413765b6): the session-family
            // surface. Gated by this group's AuthMiddleware like every other
            // `/api/v1` route — the list's `current` flag and the revoke's
            // ownership gate both read ONLY what the middleware hydrated.
            $r->get('/auth/sessions', static fn (Request $req): Response => $auth->listTokenSessions($req));
            $r->delete(
                '/auth/sessions/{id}',
                static function (Request $req, array $params) use ($auth): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $auth->revokeTokenSession($req, $typedParams);
                },
            );
            $r->get('/me/servers', static fn (Request $req): Response => $serverList($req));
            $r->delete(
                '/me/servers/{id}',
                static function (Request $req, array $params) use ($serverManage): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverManage->deleteServer($req, $typedParams);
                },
            );
            $r->patch(
                '/me/servers/{id}',
                static function (Request $req, array $params) use ($serverManage): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverManage->renameServer($req, $typedParams);
                },
            );
            $r->get(
                '/me/libraries',
                static function (Request $req) use ($libraryController): Response {
                    return $libraryController->listForServer($req);
                },
            );
            $r->get(
                '/me/servers/{id}',
                static function (Request $req, array $params) use ($serverDetail): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverDetail->getServerDetail($req, $typedParams);
                },
            );
            // Mint a per-user, server-scoped, revocable client relay token
            // (Step S2a). Ownership law: unknown OR not-owned ids answer one
            // byte-identical 404 (S-hub-edge-22 — no existence oracle). The
            // plaintext token is returned exactly once. Worker enforcement +
            // dropping the `?token=` query path is the S2b follow-up.
            $r->post(
                '/me/servers/{id}/relay-token',
                static function (Request $req, array $params) use ($relayToken): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $relayToken->mint($req, $typedParams);
                },
            );
            // MCP personal access tokens (S62). Auth-gated by THIS group's
            // AuthMiddleware — a hub session mints and revokes MCP tokens; the
            // MCP tokens themselves are only ever presented to `POST /mcp`, and
            // are useless on this surface (they are not hub session JWTs).
            $r->get(
                '/me/mcp-tokens',
                static function (Request $req, array $params) use ($mcpToken): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $mcpToken->index($req, $typedParams);
                },
            );
            $r->post(
                '/me/mcp-tokens',
                static function (Request $req, array $params) use ($mcpToken): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $mcpToken->create($req, $typedParams);
                },
            );
            $r->delete(
                '/me/mcp-tokens/{id}',
                static function (Request $req, array $params) use ($mcpToken): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $mcpToken->revoke($req, $typedParams);
                },
            );
            // HTTP-over-relay proxy: forward a browser request to a paired
            // media server over the reverse tunnel (owner-gated). The
            // {path:.*} catch-all carries the server-side path + sub-segments.
            $proxyHandler = static function (Request $req, array $params) use ($serverProxy): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $serverProxy->proxy($req, $typedParams);
            };
            $r->get('/servers/{id}/proxy/{path:.*}', $proxyHandler);
            // S247: HEAD is registered so a player can PROBE the direct-play
            // byte stream (`HEAD /media/{id}/stream`) before it opens it — a
            // HEAD that 404s, or that returns a body/a wrong Content-Length,
            // breaks the player rather than erroring. Scope is NOT the GET
            // scope: `ServerProxyController::BROWSE_SCOPE_PATTERNS['HEAD']`
            // carries exactly one anchored entry (the byte stream) and there is
            // no HEAD prefix allowlist at all, so every other HEAD reaches the
            // controller and gets a deliberate 403 `proxy.scope_denied`. The
            // body is suppressed on the buffered reply path via
            // `Response::$headOnly` → `BodylessResponse`.
            $r->head('/servers/{id}/proxy/{path:.*}', $proxyHandler);
            $r->put('/servers/{id}/proxy/{path:.*}', $proxyHandler);
            $r->delete('/servers/{id}/proxy/{path:.*}', $proxyHandler);
            // PATCH is registered but has NO allowlist/pattern entry in
            // ServerProxyController: the media server exposes no PATCH write
            // route, so every PATCH deliberately fails closed with 403
            // `proxy.scope_denied` (registered-but-deny → a clean 403 rather than
            // a bare 404). Add anchored PATCH patterns here + in
            // BROWSE_SCOPE_PATTERNS only if the server ever gains a PATCH write.
            $r->patch('/servers/{id}/proxy/{path:.*}', $proxyHandler);
            // POST is registered so non-allowlisted POSTs still reach the
            // controller and get a deliberate 403 `proxy.scope_denied` (fails
            // closed) rather than a bare 404. The permitted write actions
            // (favorite, rating, like, watched/unwatched, poster, playlist,
            // transcode) are ANCHORED per-action PCREs in
            // ServerProxyController::BROWSE_SCOPE_PATTERNS.
            $r->post('/servers/{id}/proxy/{path:.*}', $proxyHandler);
        }, [$authMiddleware]);

        // Server-claim and server routes.
        $this->registerServerRoutes($authMiddleware);

        // Library sharing routes.
        $this->registerSharingRoutes($authMiddleware);

        // Invite link routes.
        $this->registerInviteLinkRoutes();

        // Hub admin settings routes (admin-only API).
        $this->registerHubSettingsRoutes();

        // Audit log routes (admin-only API).
        $this->registerAuditLogRoutes();

        // Log viewer routes (admin-only API) — list + tail the hub log files.
        $this->registerLogRoutes();

        // Shared admin console log-viewer routes — the @phlix/ui AdminLogsApi
        // calls `/api/v1/admin/logs*`; mirror the `/api/v1/me/logs*` routes
        // onto that path so the shared admin pages work on the hub.
        $this->registerAdminLogRoutes();

        // Shared admin console settings routes — the @phlix/ui AdminSettingsApi
        // calls `/api/v1/admin/settings`; mirror the `/api/v1/me/hub-settings`
        // surface onto that path so the shared admin Settings page works on the
        // hub. Same HubSettingsController, same auth + admin gate.
        $this->registerAdminSettingsRoutes();

        // Phase 10: graceful hub restart — POST /api/v1/admin/restart (SIGUSR2).
        $this->registerAdminRestartRoutes();

        // Core update check (S75 / phlix-docs docs/old/updates.md #48) — read the update status the
        // maintenance worker polls for, and toggle the poll on/off.
        $this->registerAdminUpdatesRoutes();

        // Shared admin console user-management routes — the @phlix/ui
        // AdminUsersApi calls `/api/v1/admin/users*`; this serves that surface
        // (list/get/create/update/delete + set-admin/reset-password, and an
        // always-empty per-user profiles list) so the shared admin Users page
        // works on the hub. Same auth + admin gate.
        $this->registerAdminUserRoutes();

        // OAuth client admin surface (S-hub-once-17) — the `oauth:client:*`
        // CLI trio lifted onto `/api/v1/admin/oauth-clients*` so an operator
        // can onboard a client from the admin console without shell access.
        // Same auth + admin gate as the other admin APIs.
        $this->registerAdminOAuthClientRoutes();

        // Shared admin console dashboard routes — the @phlix/ui
        // AdminHubDashboardApi (HubDashboardPage) calls
        // `/api/v1/admin/dashboard/{summary,activity}`; this serves the
        // hub-scoped headline counters + recent-activity feed aggregated from
        // existing tables. Same auth + admin gate.
        $this->registerAdminDashboardRoutes();

        // Federation management routes.
        $this->registerFederationRoutes();

        // Media request routes.
        $this->registerRequestRoutes();

        // Per-user relay bandwidth quota routes (HB-3.4 G5): self usage +
        // admin set/view of caps.
        $this->registerUserQuotaRoutes();

        // Self-service password change (M-HUB-07): the account owner's own
        // rotation path, auth-gated, next to the other /api/v1/me self
        // surfaces. Distinct from the admin-only reset under
        // registerAdminUserRoutes() (which mints a random secret FOR another
        // user); this one proves the current secret first.
        $this->registerUserPasswordRoutes();

        // Metrics routes (admin-only API, S4).
        $this->registerMetricsRoutes();

        // Alexa custom skill endpoint (S91), gated by S90's signature middleware.
        $this->registerAlexaRoutes();

        // OAuth 2.0 Authorization Server (S92) — shared, not Alexa-specific.
        $this->registerOAuthRoutes();
    }

    /**
     * Register the OAuth 2.0 Authorization Server (S92) and its first protected
     * resource (S286) — exactly four routes.
     *
     * ```
     * GET  /oauth/authorize   AuthMiddleware            renders the consent screen; mints NOTHING
     * POST /oauth/authorize   AuthMiddleware            records the decision; mints the code
     * POST /oauth/token       (no middleware)           exchanges the code / rotates a refresh token
     * GET  /oauth/userinfo    OAuthResourceMiddleware   the linked account's identity
     * ```
     *
     * The first three lines are the Authorization Server; the fourth is the
     * RESOURCE server, and it is the only route in the hub on which an OAuth
     * access token grants anything. Note the fourth gate is a DIFFERENT
     * middleware from the first two — see the block that registers it.
     *
     * Three deliberate decisions are encoded in that table, and each is pinned
     * by the route suites rather than left to this comment:
     *
     *  - **The two `/oauth/authorize` verbs share a gate and split the work.**
     *    Consent is enforced because the GET has no code-minting path at all,
     *    not because it renders a page. Moving the mint into the GET, or
     *    dropping the POST, would leave a route table that still looks correct.
     *  - **`AuthMiddleware`, not `AuthMiddleware` + something.** The path is not
     *    under `/api/`, so an unauthenticated visitor is bounced to
     *    `/app/login` (a 302) rather than handed a JSON 401 — which is what a
     *    human arriving from a third-party app should get. The middleware
     *    authenticates bearer-first with the CP-011 session-cookie fallback
     *    (CP-012 gates only the cookie lineage: this same-site POST from the
     *    SPA passes the Origin guard on its browser headers, so the mint
     *    path is identical for bearer and cookie clients). The consent
     *    form's CSRF defence is the single-use, user-bound consent ticket,
     *    which a cross-origin page cannot read (see
     *    {@see \Phlix\Hub\OAuth\ConsentTicketService}).
     *  - **`/oauth/token` carries NO route middleware, on purpose.** Its caller
     *    is a client, not a hub user; it has no session and must not be bounced
     *    to a login page. It authenticates itself inside the controller with
     *    `client_id` (+ `client_secret` when confidential) and mandatory PKCE.
     *    It is listed in `ApplicationRouteCompositionTest::UNGATED_ROUTES`, so
     *    it is ungated by an explicit decision that a reviewer signed off, not
     *    by an omission.
     */
    private function registerOAuthRoutes(): void
    {
        $oauth          = $this->resolveOAuthController();
        $authMiddleware = $this->resolveAuthMiddleware();

        $this->router->group('/oauth', static function (Router $r) use ($oauth): void {
            $r->get('/authorize', static function (Request $req, array $params) use ($oauth): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $oauth->authorize($req, $typedParams);
            });
            $r->post('/authorize', static function (Request $req, array $params) use ($oauth): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $oauth->consent($req, $typedParams);
            });
        }, [$authMiddleware]);

        // Registered OUTSIDE the group above: the token endpoint must not
        // inherit its AuthMiddleware. A client exchanging a code has no hub
        // session and would be 302'd to /app/login.
        $this->router->post('/oauth/token', static function (Request $req, array $params) use ($oauth): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $oauth->token($req, $typedParams);
        });

        // S286 — the RESOURCE-SERVER surface, and the ONLY route on which an
        // OAuth access token grants anything at all.
        //
        // Its gate is {@see OAuthResourceMiddleware}, NOT AuthMiddleware, and the
        // two are not interchangeable: AuthMiddleware authenticates a hub user
        // holding a session JWT that carries no scopes, so putting it here would
        // serve an unscoped credential on a scoped surface (and would 302 a
        // third-party client to `/app/login`, which no client can follow).
        //
        // The required scope is passed to the middleware at construction and is
        // rejected there if it normalises to nothing, so this route cannot end
        // up gated on an empty allow-list — see that class.
        $userInfo = $this->resolveOAuthUserInfoController();

        $this->router->group('/oauth', static function (Router $r) use ($userInfo): void {
            $r->get('/userinfo', static function (Request $req, array $params) use ($userInfo): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $userInfo->userInfo($req, $typedParams);
            });
        }, [$this->resolveOAuthResourceMiddleware()]);
    }

    private function resolveOAuthController(): OAuthController
    {
        $controller = $this->container->get(OAuthController::class);
        if (!$controller instanceof OAuthController) {
            throw new \RuntimeException('Container returned an unexpected OAuthController instance');
        }
        return $controller;
    }

    private function resolveOAuthUserInfoController(): OAuthUserInfoController
    {
        $controller = $this->container->get(OAuthUserInfoController::class);
        if (!$controller instanceof OAuthUserInfoController) {
            throw new \RuntimeException('Container returned an unexpected OAuthUserInfoController instance');
        }
        return $controller;
    }

    private function resolveOAuthResourceMiddleware(): OAuthResourceMiddleware
    {
        $middleware = $this->container->get(OAuthResourceMiddleware::class);
        if (!$middleware instanceof OAuthResourceMiddleware) {
            throw new \RuntimeException('Container returned an unexpected OAuthResourceMiddleware instance');
        }
        return $middleware;
    }

    /**
     * Register the Alexa custom skill endpoint (S91) — exactly one route.
     *
     * `POST /alexa/skill`, gated by {@see AlexaSignatureMiddleware} and by
     * NOTHING else. That is deliberate on both counts:
     *
     *  - There is no {@see AuthMiddleware}. An Alexa request carries no hub
     *    session: it carries Amazon's detached RSA signature over the raw body,
     *    and a linked-account bearer token inside the JSON. The signature is the
     *    authenticity proof and it is checked by the middleware; the linked
     *    account is resolved inside {@see AlexaSkillController} by
     *    `AlexaAccountLink`, which answers "please link your account" rather than
     *    a 401 when it cannot. Fronting the path with `AuthMiddleware` would
     *    bounce every real Alexa request with a 401 before the signature was
     *    ever examined.
     *  - The signature middleware is NOT optional and is not something the
     *    controller re-checks. It is the only thing standing between this public
     *    path and anyone on the internet, so the route's middleware chain is
     *    pinned by class name in the route suite: a wrapper that replaced it —
     *    even one that called through — would fail that assertion, which is why
     *    S91's rate limiter and rejection auditor live INSIDE the middleware
     *    rather than beside it (the router has no "after" hook).
     */
    private function registerAlexaRoutes(): void
    {
        $alexaSignature = $this->resolveAlexaSignatureMiddleware();
        $skill          = $this->resolveAlexaSkillController();

        // `Router::post()` takes no middleware argument — a group is the only way
        // to attach one, exactly as every other gated route here does it.
        $this->router->group('/alexa/skill', static function (Router $r) use ($skill): void {
            $r->post('', static function (Request $req, array $params) use ($skill): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $skill->handle($req, $typedParams);
            });
        }, [$alexaSignature]);
    }

    private function resolveAlexaSignatureMiddleware(): AlexaSignatureMiddleware
    {
        $middleware = $this->container->get(AlexaSignatureMiddleware::class);
        if (!$middleware instanceof AlexaSignatureMiddleware) {
            throw new \RuntimeException('Container returned an unexpected AlexaSignatureMiddleware instance');
        }
        return $middleware;
    }

    private function resolveAlexaSkillController(): AlexaSkillController
    {
        $controller = $this->container->get(AlexaSkillController::class);
        if (!$controller instanceof AlexaSkillController) {
            throw new \RuntimeException('Container returned an unexpected AlexaSkillController instance');
        }
        return $controller;
    }

    /**
     * Register the media-request routes — both the user surface under
     * `/api/v1/me/requests` and the admin queue under
     * `/api/v1/admin/requests`. Also wires the SSR pages at `/requests`
     * (user) and `/admin/requests` (admin queue).
     */
    private function registerRequestRoutes(): void
    {
        $authMiddleware = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $requestController = $this->resolveRequestController();

        // Redirect to Vue SPA — public pointer (Minor 54 law: identity-free;
        // the SPA guard owns the auth bounce with ?redirect=<fullPath>).
        $this->router->group('/requests', static function (Router $r): void {
            $r->get('', static function (Request $request): Response {
                return (new Response())->redirect('/app/requests');
            });
        });

        // Redirect to Vue SPA. Admin-gated like every other `/admin/*` surface:
        // the page it points at is the admin queue, so a non-admin is refused
        // here (403) rather than bounced into an SPA route they cannot use.
        $this->router->group('/admin/requests', static function (Router $r): void {
            $r->get('', static function (Request $request): Response {
                return (new Response())->redirect('/app/admin/requests');
            });
        }, [$authMiddleware, $adminMiddleware]);

        // User-scoped JSON API.
        $this->router->group('/api/v1/me/requests', static function (Router $r) use ($requestController): void {
            $r->post('', static function (Request $req, array $params) use ($requestController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $requestController->createRequest($req, $typedParams);
            });
            $r->get('', static function (Request $req, array $params) use ($requestController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $requestController->listMyRequests($req, $typedParams);
            });
            $r->get('/{id}', static function (Request $req, array $params) use ($requestController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $requestController->getMyRequest($req, $typedParams);
            });
            $r->delete('/{id}', static function (Request $req, array $params) use ($requestController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $requestController->deleteMyRequest($req, $typedParams);
            });
        }, [$authMiddleware]);

        // Admin queue + actions. Gated by AdminMiddleware in addition to the
        // controller's own requireAdmin() so the group is protected even if a
        // future handler in this group forgets the inline check.
        $this->router->group('/api/v1/admin/requests', static function (Router $r) use ($requestController): void {
            $r->get('', static function (Request $req, array $params) use ($requestController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $requestController->listAdminRequests($req, $typedParams);
            });
            $r->post('/{id}/approve', static function (Request $req, array $params) use ($requestController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $requestController->approveRequest($req, $typedParams);
            });
            $r->post('/{id}/deny', static function (Request $req, array $params) use ($requestController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $requestController->denyRequest($req, $typedParams);
            });
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Register the per-user relay bandwidth quota routes (HB-3.4 G5).
     *
     * Self surface under `/api/v1/me/bandwidth` (auth only — a user reads their
     * OWN usage). Admin surface under `/api/v1/admin/users/{id}/...` gated by
     * {@see AdminMiddleware} in addition to the controller's own requireAdmin()
     * so a non-admin can neither set another user's caps nor read another
     * user's usage (403). This covers both the monthly byte-cap quota
     * (`PUT …/quota`) and the per-user relay throttle (`PUT …/throttle`, S41).
     * These are hub-local admin/self endpoints and are NOT exposed over the
     * relay proxy allowlist.
     */
    private function registerUserQuotaRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveUserQuotaController();

        // Self usage — auth only.
        $this->router->group('/api/v1/me/bandwidth', static function (Router $r) use ($controller): void {
            $r->get('', static fn (Request $req): Response => $controller->viewOwnBandwidth($req));
        }, [$authMiddleware]);

        // Admin set/view — auth + admin (plus the controller's inline requireAdmin).
        $this->router->group('/api/v1/admin/users', static function (Router $r) use ($controller): void {
            $r->get('/{id}/bandwidth', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->viewUserBandwidth($req, $typedParams);
            });
            $r->put('/{id}/quota', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->setUserQuota($req, $typedParams);
            });
            $r->put('/{id}/throttle', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->setUserThrottle($req, $typedParams);
            });
        }, [$authMiddleware, $adminMiddleware]);
    }

    private function resolveUserQuotaController(): UserQuotaController
    {
        $controller = $this->container->get(UserQuotaController::class);
        if (!$controller instanceof UserQuotaController) {
            throw new \RuntimeException('Container returned an unexpected UserQuotaController instance');
        }
        return $controller;
    }

    /**
     * Self-service password change (M-HUB-07).
     *
     * `POST /api/v1/me/password` is registered in the member-auth group ONLY
     * — never the admin group: the whole review finding was that the hub
     * account had no path to rotate its own password (the sole reset lived
     * under `/api/v1/admin/users/{id}/reset-password`, an admin action on
     * other users). {@see \Phlix\Hub\Auth\AuthManager::changePassword()}
     * requires a current-password proof before any write, so the auth gate
     * plus that proof is the complete authorization model here.
     */
    private function registerUserPasswordRoutes(): void
    {
        $authMiddleware = $this->resolveAuthMiddleware();
        $controller     = $this->resolveUserPasswordController();

        $this->router->group('/api/v1/me', static function (Router $r) use ($controller): void {
            $r->post('/password', static fn (Request $req): Response => $controller->changePassword($req));
        }, [$authMiddleware]);
    }

    private function resolveUserPasswordController(): UserPasswordController
    {
        $controller = $this->container->get(UserPasswordController::class);
        if (!$controller instanceof UserPasswordController) {
            throw new \RuntimeException('Container returned an unexpected UserPasswordController instance');
        }
        return $controller;
    }

    private function resolveAdminMiddleware(): AdminMiddleware
    {
        $middleware = $this->container->get(AdminMiddleware::class);
        if (!$middleware instanceof AdminMiddleware) {
            throw new \RuntimeException('Container returned an unexpected AdminMiddleware instance');
        }
        return $middleware;
    }

    private function resolveRequestController(): RequestController
    {
        $controller = $this->container->get(RequestController::class);
        if (!$controller instanceof RequestController) {
            throw new \RuntimeException('Container returned an unexpected RequestController instance');
        }
        return $controller;
    }

    private function resolveAuthController(): AuthController
    {
        $controller = $this->container->get(AuthController::class);
        if (!$controller instanceof AuthController) {
            throw new \RuntimeException('Container returned an unexpected AuthController instance');
        }
        return $controller;
    }

    private function resolvePasswordResetController(): PasswordResetController
    {
        $controller = $this->container->get(PasswordResetController::class);
        if (!$controller instanceof PasswordResetController) {
            throw new \RuntimeException('Container returned an unexpected PasswordResetController instance');
        }
        return $controller;
    }

    private function resolveMeController(): MeController
    {
        $controller = $this->container->get(MeController::class);
        if (!$controller instanceof MeController) {
            throw new \RuntimeException('Container returned an unexpected MeController instance');
        }
        return $controller;
    }

    private function resolveThemesController(): ThemesController
    {
        $controller = $this->container->get(ThemesController::class);
        if (!$controller instanceof ThemesController) {
            throw new \RuntimeException('Container returned an unexpected ThemesController instance');
        }
        return $controller;
    }

    private function resolveServerListController(): ServerListController
    {
        $controller = $this->container->get(ServerListController::class);
        if (!$controller instanceof ServerListController) {
            throw new \RuntimeException('Container returned an unexpected ServerListController instance');
        }
        return $controller;
    }

    private function resolveServerManageController(): ServerManageController
    {
        $controller = $this->container->get(ServerManageController::class);
        if (!$controller instanceof ServerManageController) {
            throw new \RuntimeException('Container returned an unexpected ServerManageController instance');
        }
        return $controller;
    }

    private function resolveServerProxyController(): ServerProxyController
    {
        $controller = $this->container->get(ServerProxyController::class);
        if (!$controller instanceof ServerProxyController) {
            throw new \RuntimeException('Container returned an unexpected ServerProxyController instance');
        }

        return $controller;
    }

    private function resolveClientRelayTokenController(): ClientRelayTokenController
    {
        $controller = $this->container->get(ClientRelayTokenController::class);
        if (!$controller instanceof ClientRelayTokenController) {
            throw new \RuntimeException('Container returned an unexpected ClientRelayTokenController instance');
        }

        return $controller;
    }

    private function resolveMcpController(): McpController
    {
        $controller = $this->container->get(McpController::class);
        if (!$controller instanceof McpController) {
            throw new \RuntimeException('Container returned an unexpected McpController instance');
        }

        return $controller;
    }

    private function resolveMcpTokenController(): McpTokenController
    {
        $controller = $this->container->get(McpTokenController::class);
        if (!$controller instanceof McpTokenController) {
            throw new \RuntimeException('Container returned an unexpected McpTokenController instance');
        }

        return $controller;
    }

    private function resolveServerDetailController(): ServerDetailController
    {
        $controller = $this->container->get(ServerDetailController::class);
        if (!$controller instanceof ServerDetailController) {
            throw new \RuntimeException('Container returned an unexpected ServerDetailController instance');
        }
        return $controller;
    }

    private function resolveAuthMiddleware(): AuthMiddleware
    {
        $middleware = $this->container->get(AuthMiddleware::class);
        if (!$middleware instanceof AuthMiddleware) {
            throw new \RuntimeException('Container returned an unexpected AuthMiddleware instance');
        }
        return $middleware;
    }

    /**
     * Register server-claim and server lifecycle routes.
     */
    private function registerServerRoutes(AuthMiddleware $authMiddleware): void
    {
        $hubProtocol = new HubProtocolMiddleware();
        $enrollmentJwt = $this->resolveEnrollmentJwtMiddleware();
        $serverClaimController = $this->resolveServerClaimController();
        $serverController = $this->resolveServerController();
        $hubJwksController = $this->resolveHubJwksController();
        $relayController = $this->resolveRelayController();
        $subdomainController = $this->resolveSubdomainController();

        // JWKS — public.
        $this->router->get('/.well-known/jwks.json', static fn (Request $req) => $hubJwksController($req));

        // Public server-claim initiation + status polling (server has no
        // JWT yet; the claim id in the path is the unguessable bearer secret).
        $this->router->group('/api/v1', static function (Router $r) use ($serverClaimController): void {
            $r->post(
                '/server-claims/new',
                static fn (Request $req) => $serverClaimController->newClaim($req),
            );
            $r->get(
                '/server-claims/{claimId}',
                static function (Request $req, array $params) use ($serverClaimController): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverClaimController->status($req, $typedParams);
                },
            );
        }, [$hubProtocol]);

        // User-authenticated claim (user pastes claim code).
        $this->router->group('/api/v1', static function (Router $r) use ($serverClaimController): void {
            $r->post(
                '/server-claims/claim',
                static fn (Request $req) => $serverClaimController->claim($req),
            );
        }, [$authMiddleware, $hubProtocol]);

        // Server-authenticated routes.
        $serverGroup = static function (Router $r) use ($serverController): void {
            $r->post(
                '/servers/{id}/heartbeat',
                static function (Request $req, array $params) use ($serverController): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverController->heartbeat($req, $typedParams);
                },
            );
            $r->post(
                '/servers/{id}/renew',
                static function (Request $req, array $params) use ($serverController): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverController->renew($req, $typedParams);
                },
            );
            $r->get(
                '/servers/{id}/info',
                static function (Request $req, array $params) use ($serverController): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverController->info($req, $typedParams);
                },
            );
            $r->delete(
                '/servers/{id}',
                static function (Request $req, array $params) use ($serverController): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $serverController->disconnect($req, $typedParams);
                },
            );
        };

        $this->router->group('/api/v1', $serverGroup, [$enrollmentJwt, $hubProtocol]);

        // Relay tunnel endpoint — server-initiated WSS.
        //
        // ⚠ The `/api/v1` prefix is written out in full here rather than being
        // inherited from a `group()`, matching the style of every other hub
        // route. It is NOT decoration: `phlix-server` addresses this endpoint
        // as `/api/v1/servers/{id}/relay` (its `config/relay.php` `hub_wss_url`
        // default, and `RelayConfig`'s own docblocks), as do this controller's
        // docblock and `phlix-docs`. Registering it bare — as it was from
        // hub commit 19d05b7 until S204 — meant the only URL any caller was
        // ever told to use answered 404 instead of this handler's 501 signpost
        // to the `:8802` WS worker. See HubServerPathContractTest.
        $this->router->post('/api/v1/servers/{id}/relay', static function (
            Request $req,
            array $params,
        ) use ($relayController): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $relayController->handle($req, $typedParams);
        });

        // Client relay mount — client-initiated WSS mirror on the HTTP surface.
        //
        // ⚠ This one is CORRECTLY bare and must stay bare: it mirrors the path
        // that {@see \Phlix\Hub\Relay\ClientRelayWorker} parses on `:8803`
        // (`~^/client/([^/?#]+)/?(?:[?#].*)?$~`), so the HTTP signpost names
        // exactly what the WS worker reads. Adding an `/api/v1` prefix here
        // would make the HTTP mirror disagree with the WS worker. (S204
        // inventory.) M2 (review hub__asphp): the mount itself is DECLARED
        // UNAVAILABLE in this multi-process topology — the HTTP handler steers
        // with `available: false` and the :8803 worker refuses every mount
        // (close 1011); live client→server traffic rides the HTTP relay proxy.
        $clientMountController = $this->resolveClientMountController();
        $this->router->get('/client/{server_id}', static function (
            Request $req,
            array $params,
        ) use ($clientMountController): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $clientMountController->handle($req, $typedParams);
        });

        // Subdomain allocation and revocation.
        //
        // ⚠ The literal path below is duplicated, verbatim, in phlix-server's
        // `src/Hub/SubdomainClient.php` (`claimSubdomain()` and
        // `releaseSubdomain()` both request
        // `"/api/v1/servers/{$this->serverId}/subdomain"`). Keep the two in
        // step — `HubServerPathContractTest` dispatches that exact URL through
        // the real composed router and goes red if either side moves.
        $this->router->post('/api/v1/servers/{id}/subdomain', static function (
            Request $req,
            array $params,
        ) use ($subdomainController): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $subdomainController->allocate($req, $typedParams);
        });

        $this->router->delete('/api/v1/servers/{id}/subdomain', static function (
            Request $req,
            array $params,
        ) use ($subdomainController): Response {
            /** @var array<string, string> $typedParams */
            $typedParams = $params;
            return $subdomainController->revoke($req, $typedParams);
        });
    }

    private function resolveEnrollmentJwtMiddleware(): EnrollmentJwtMiddleware
    {
        $middleware = $this->container->get(EnrollmentJwtMiddleware::class);
        if (!$middleware instanceof EnrollmentJwtMiddleware) {
            throw new \RuntimeException('Container returned an unexpected EnrollmentJwtMiddleware instance');
        }
        return $middleware;
    }

    private function resolveServerClaimController(): ServerClaimController
    {
        $controller = $this->container->get(ServerClaimController::class);
        if (!$controller instanceof ServerClaimController) {
            throw new \RuntimeException('Container returned an unexpected ServerClaimController instance');
        }
        return $controller;
    }

    private function resolveServerController(): ServerController
    {
        $controller = $this->container->get(ServerController::class);
        if (!$controller instanceof ServerController) {
            throw new \RuntimeException('Container returned an unexpected ServerController instance');
        }
        return $controller;
    }

    private function resolveHubJwksController(): HubJwksController
    {
        $controller = $this->container->get(HubJwksController::class);
        if (!$controller instanceof HubJwksController) {
            throw new \RuntimeException('Container returned an unexpected HubJwksController instance');
        }
        return $controller;
    }

    private function resolveRelayController(): RelayController
    {
        $controller = $this->container->get(RelayController::class);
        if (!$controller instanceof RelayController) {
            throw new \RuntimeException('Container returned an unexpected RelayController instance');
        }
        return $controller;
    }

    private function resolveClientMountController(): ClientMountController
    {
        $controller = $this->container->get(ClientMountController::class);
        if (!$controller instanceof ClientMountController) {
            throw new \RuntimeException('Container returned an unexpected ClientMountController instance');
        }
        return $controller;
    }

    private function resolveSubdomainController(): SubdomainController
    {
        $controller = $this->container->get(SubdomainController::class);
        if (!$controller instanceof SubdomainController) {
            throw new \RuntimeException('Container returned an unexpected SubdomainController instance');
        }
        return $controller;
    }

    private function resolveLibraryShareController(): LibraryShareController
    {
        $controller = $this->container->get(LibraryShareController::class);
        if (!$controller instanceof LibraryShareController) {
            throw new \RuntimeException('Container returned an unexpected LibraryShareController instance');
        }
        return $controller;
    }

    private function resolveLibraryController(): LibraryController
    {
        $controller = $this->container->get(LibraryController::class);
        if (!$controller instanceof LibraryController) {
            throw new \RuntimeException('Container returned an unexpected LibraryController instance');
        }
        return $controller;
    }

    private function resolveInviteLinkController(): InviteLinkController
    {
        $controller = $this->container->get(InviteLinkController::class);
        if (!$controller instanceof InviteLinkController) {
            throw new \RuntimeException('Container returned an unexpected InviteLinkController instance');
        }
        return $controller;
    }

    private function resolveHubSettingsController(): HubSettingsController
    {
        $controller = $this->container->get(HubSettingsController::class);
        if (!$controller instanceof HubSettingsController) {
            throw new \RuntimeException('Container returned an unexpected HubSettingsController instance');
        }
        return $controller;
    }

    private function resolveHubRestartController(): HubRestartController
    {
        $controller = $this->container->get(HubRestartController::class);
        if (!$controller instanceof HubRestartController) {
            throw new \RuntimeException('Container returned an unexpected HubRestartController instance');
        }
        return $controller;
    }

    private function resolveAdminUpdatesController(): AdminUpdatesController
    {
        $controller = $this->container->get(AdminUpdatesController::class);
        if (!$controller instanceof AdminUpdatesController) {
            throw new \RuntimeException('Container returned an unexpected AdminUpdatesController instance');
        }
        return $controller;
    }

    private function resolveAuditLogController(): AuditLogController
    {
        $controller = $this->container->get(AuditLogController::class);
        if (!$controller instanceof AuditLogController) {
            throw new \RuntimeException('Container returned an unexpected AuditLogController instance');
        }
        return $controller;
    }

    private function resolveLogController(): LogController
    {
        $controller = $this->container->get(LogController::class);
        if (!$controller instanceof LogController) {
            throw new \RuntimeException('Container returned an unexpected LogController instance');
        }
        return $controller;
    }

    /**
     * Register library sharing routes.
     */
    private function registerSharingRoutes(AuthMiddleware $authMiddleware): void
    {
        $shareController = $this->resolveLibraryShareController();

        // Redirect to Vue SPA — public pointer (Minor 54 law: identity-free;
        // the SPA guard owns the auth bounce with ?redirect=<fullPath>).
        $this->router->group('/shared-with-me', static function (Router $r): void {
            $r->get('', static function (Request $request): Response {
                return (new Response())->redirect('/app/shared-with-me');
            });
        });

        $this->router->group('/manage-shares', static function (Router $r): void {
            $r->get('', static fn (Request $req): Response => (new Response())->redirect('/app/shares'));
        });

        // JSON API for shares.
        $this->router->group('/api/v1/me/shares', static function (Router $r) use ($shareController): void {
            // Registered at BOTH '' and '/'. Router::addRoute builds an anchored
            // `#^{prefix}{path}$#` and Request does no trailing-slash
            // normalisation, so '/' alone serves ONLY `/api/v1/me/shares/` and the
            // slashless form 404s. That was a live production bug:
            // SharedWithMePage.vue called the slashless form and every load 404'd,
            // while its sibling ManageSharesPage.vue happened to call the slashed
            // one and worked. Registering both is additive — no existing caller
            // changes behaviour — and matches the `/api/v1/me/requests` group,
            // which registers '' and has never had this problem.
            $create = static fn (Request $req): Response => $shareController->createShare($req);
            $list   = static fn (Request $req): Response => $shareController->listShares($req);
            $r->post('', $create);
            $r->post('/', $create);
            $r->get('', $list);
            $r->get('/', $list);
            $r->delete('/{id}', static function (Request $req, array $params) use ($shareController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $shareController->deleteShare($req, $typedParams);
            });
            $r->patch('/{id}', static function (Request $req, array $params) use ($shareController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $shareController->updateShare($req, $typedParams);
            });
        }, [$authMiddleware]);
    }

    /**
     * Register invite link routes.
     */
    private function registerInviteLinkRoutes(): void
    {
        $inviteController = $this->resolveInviteLinkController();

        // Redirect to Vue SPA — public route (no auth required).
        $this->router->get('/invite/{token}', static function (Request $request, array $params): Response {
            /** @var string $token */
            $token = $params['token'];
            // phlix-hub-once-090: the token arrives percent-DECODED from the
            // router (see the note on the /servers/{id} pointer) — re-encode
            // it so CR/LF cannot silently drop the Location header and a
            // decoded space cannot ship an invalid field.
            return (new Response())->redirect('/app/invite/' . rawurlencode($token));
        });

        // JSON API for invite links (protected).
        $authMiddleware = $this->resolveAuthMiddleware();
        $this->router->group('/api/v1/me/invite-links', static function (Router $r) use ($inviteController): void {
            // Both '' and '/' — see the note on the /api/v1/me/shares group.
            // InviteLinksPage.vue calls the slashless form for BOTH list and
            // create, so the page could never load and New Invite always failed.
            $create = static fn (Request $req): Response => $inviteController->createInviteLink($req);
            $list   = static fn (Request $req): Response => $inviteController->listInviteLinks($req);
            $r->post('', $create);
            $r->post('/', $create);
            $r->get('', $list);
            $r->get('/', $list);
            $r->delete('/{id}', static function (Request $req, array $params) use ($inviteController): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $inviteController->deleteInviteLink($req, $typedParams);
            });
            $r->post(
                '/{token}/redeem',
                static function (Request $req, array $params) use ($inviteController): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $inviteController->redeem($req, $typedParams);
                },
            );
        }, [$authMiddleware]);
    }

    /**
     * Register hub admin settings routes.
     *
     * `GET /api/v1/me/hub-settings`    — read effective settings (admin-only).
     * `PUT /api/v1/me/hub-settings`  — persist setting overrides (admin-only).
     */
    private function registerHubSettingsRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveHubSettingsController();

        $this->router->group('/api/v1/me', static function (Router $r) use ($controller): void {
            $r->get('/hub-settings', static fn (Request $req): Response => $controller->getSettings($req));
            $r->put('/hub-settings', static fn (Request $req): Response => $controller->putSettings($req));
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Register audit log API routes (admin-only).
     *
     * `GET /api/v1/me/audit-logs` — query audit log entries.
     */
    private function registerAuditLogRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveAuditLogController();

        $this->router->group('/api/v1/me', static function (Router $r) use ($controller): void {
            $r->get('/audit-logs', static fn (Request $req): Response => $controller->index($req));
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Wire the admin log-viewer API (admin-only): list the hub log files, tail
     * one, or tail all of them merged into one chronological stream. Mounted
     * under /api/v1/me alongside /audit-logs and gated by auth + admin.
     *
     * MOUNT LAW (S-hub-edge-23): the /api/v1/me prefix here is a documented
     * me-admin carve-out, NOT a scope signal — AdminMiddleware gates every
     * route exactly like /api/v1/admin/*. The shared @phlix/ui console reaches
     * the same LogController through the canonical /api/v1/admin/logs* mirror
     * (registerAdminLogRoutes()); this original stays mounted for callers that
     * cite the historical path (zero-404 law). Do not relocate either mount:
     * a move must carry openapi.yaml, the RouteManifest golden, and the
     * committed SPA bundle atomically — see docs/admin-mount-carve-out.md.
     */
    private function registerLogRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveLogController();

        $this->router->group('/api/v1/me/logs', static function (Router $r) use ($controller): void {
            $r->get('', static fn (Request $req): Response => $controller->index($req));
            $r->get('/tail-all', static fn (Request $req): Response => $controller->tailAll($req));
            $r->get('/tail', static fn (Request $req): Response => $controller->tail($req));
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Wire the shared-admin-console log-viewer API (admin-only) under
     * `/api/v1/admin/logs`. The redesigned `@phlix/ui` admin pages (and
     * phlix-server) call `/api/v1/admin/logs*`; this mirrors the existing
     * `/api/v1/me/logs*` surface onto that path so the shared `AdminLogsApi`
     * works against the hub. Same {@see LogController}, same auth + admin gate.
     */
    private function registerAdminLogRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveLogController();

        $this->router->group('/api/v1/admin/logs', static function (Router $r) use ($controller): void {
            $r->get('', static fn (Request $req): Response => $controller->index($req));
            $r->get('/tail-all', static fn (Request $req): Response => $controller->tailAll($req));
            $r->get('/tail', static fn (Request $req): Response => $controller->tail($req));
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Wire the shared-admin-console settings API (admin-only) under
     * `/api/v1/admin/settings`. The redesigned `@phlix/ui` admin Settings page
     * (via `AdminSettingsApi`, matching phlix-server) calls
     * `GET/PUT /api/v1/admin/settings`; this mirrors the existing
     * `/api/v1/me/hub-settings` surface onto that path so the shared page works
     * against the hub. Same {@see HubSettingsController}, same auth + admin gate.
     */
    private function registerAdminSettingsRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveHubSettingsController();

        $this->router->group('/api/v1/admin/settings', static function (Router $r) use ($controller): void {
            $r->get('', static fn (Request $req): Response => $controller->getSettings($req));
            $r->put('', static fn (Request $req): Response => $controller->putSettings($req));
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Wire the graceful hub restart endpoint (admin-only) under
     * `POST /api/v1/admin/restart`. Sends SIGUSR2 (graceful reload) to the
     * hub master process via the pid_file (config/server.php:
     * worker.pid_file), mirroring the
     * phlix-server restart surface so the shared @phlix/ui admin Settings page
     * can trigger a hub restart when settings require it.
     */
    private function registerAdminRestartRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveHubRestartController();

        $this->router->group('/api/v1/admin', static function (Router $r) use ($controller): void {
            $r->post('/restart', static fn (Request $req): Response => $controller->restart($req, []));
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Wire the core update-check API (admin-only) under `/api/v1/admin/updates`
     * (S75 / phlix-docs docs/old/updates.md #48).
     *
     * `GET /api/v1/admin/updates/status`   — current + latest version, whether
     * an update is available, the last check time, and the copy-to-clipboard
     * update command.
     * `PUT /api/v1/admin/updates/settings` — persist `updates.check_enabled`.
     *
     * Neither route performs outbound I/O: the marker fetch runs on the
     * maintenance worker ({@see \Phlix\Hub\Hub\Updates\CoreUpdateCheckWorker}),
     * and these read/write persisted state only. There is deliberately no
     * apply/upgrade route — the hub never runs git/composer/systemctl.
     */
    private function registerAdminUpdatesRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveAdminUpdatesController();

        $this->router->group('/api/v1/admin/updates', static function (Router $r) use ($controller): void {
            $r->get('/status', static fn (Request $req): Response => $controller->status($req));
            $r->put('/settings', static fn (Request $req): Response => $controller->updateSettings($req));
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Wire the shared-admin-console user-management API (admin-only) under
     * `/api/v1/admin/users`. The redesigned `@phlix/ui` admin Users page (via
     * `AdminUsersApi`, matching phlix-server) calls this surface; we serve
     * list/get/create/update/delete plus set-admin and reset-password, and a
     * per-user profiles list that is always empty on the hub (no profiles
     * subsystem). Same {@see AdminUserController}, same auth + admin gate as
     * the other admin APIs.
     */
    private function registerAdminUserRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveAdminUserController();

        $this->router->group('/api/v1/admin/users', static function (Router $r) use ($controller): void {
            $r->get('', static fn (Request $req): Response => $controller->list($req));
            $r->post('', static fn (Request $req): Response => $controller->create($req));
            $r->get('/{id}', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->get($req, $typedParams);
            });
            $r->put('/{id}', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->update($req, $typedParams);
            });
            $r->delete('/{id}', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->delete($req, $typedParams);
            });
            $r->post(
                '/{id}/set-admin',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->setAdmin($req, $typedParams);
                },
            );
            $r->post(
                '/{id}/reset-password',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->resetPassword($req, $typedParams);
                },
            );
            $r->get(
                '/{id}/profiles',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->listProfiles($req, $typedParams);
                },
            );
        }, [$authMiddleware, $adminMiddleware]);
    }

    private function resolveAdminUserController(): AdminUserController
    {
        $controller = $this->container->get(AdminUserController::class);
        if (!$controller instanceof AdminUserController) {
            throw new \RuntimeException('Container returned an unexpected AdminUserController instance');
        }
        return $controller;
    }

    /**
     * Wire the OAuth client admin API (admin-only) under
     * `/api/v1/admin/oauth-clients` (S-hub-once-17). The three routes are the
     * `bin/phlix oauth:client:{list,register,disable}` trio lifted onto HTTP —
     * there is deliberately no per-row GET, no update verb (re-registering the
     * same `client_id` IS the update, exactly as in the CLI), and no hard
     * delete (disable is the supported end-of-life). {@see
     * AdminOAuthClientController} documents the secret-once law that is the
     * reason this surface was CLI-only until now.
     *
     * The controller is resolved WITHOUT an explicit `HubServicesProvider`
     * binding: both constructor arguments are required, typed, already-bound
     * services, which is precisely the shape PHP-DI's enabled autowiring
     * handles correctly (the S269 lesson bites OPTIONAL parameters, which
     * `autowire()` skips — this constructor has none). A future optional or
     * scalar parameter must gain an explicit binding in the same commit.
     */
    private function registerAdminOAuthClientRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveAdminOAuthClientController();

        $this->router->group('/api/v1/admin/oauth-clients', static function (Router $r) use ($controller): void {
            $r->get('', static fn (Request $req): Response => $controller->list($req));
            $r->post('', static fn (Request $req): Response => $controller->create($req));
            $r->post(
                '/{id}/disable',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->disable($req, $typedParams);
                },
            );
        }, [$authMiddleware, $adminMiddleware]);
    }

    private function resolveAdminOAuthClientController(): AdminOAuthClientController
    {
        $controller = $this->container->get(AdminOAuthClientController::class);
        if (!$controller instanceof AdminOAuthClientController) {
            throw new \RuntimeException('Container returned an unexpected AdminOAuthClientController instance');
        }
        return $controller;
    }

    /**
     * Wire the shared-admin-console dashboard API (admin-only) under
     * `/api/v1/admin/dashboard`. The redesigned `@phlix/ui` admin
     * `HubDashboardPage` (via `AdminHubDashboardApi`) calls
     * `GET /summary` (hub-scoped headline counters) and
     * `GET /activity?limit=` (recent audit events as the activity feed);
     * {@see AdminDashboardController} aggregates both from existing tables.
     * Same auth + admin gate as the other admin APIs.
     */
    private function registerAdminDashboardRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveAdminDashboardController();

        $this->router->group('/api/v1/admin/dashboard', static function (Router $r) use ($controller): void {
            $r->get('/summary', static fn (Request $req): Response => $controller->summary($req));
            $r->get('/activity', static fn (Request $req): Response => $controller->activity($req));
        }, [$authMiddleware, $adminMiddleware]);
    }

    private function resolveAdminDashboardController(): AdminDashboardController
    {
        $controller = $this->container->get(AdminDashboardController::class);
        if (!$controller instanceof AdminDashboardController) {
            throw new \RuntimeException('Container returned an unexpected AdminDashboardController instance');
        }
        return $controller;
    }

    private function resolveMetricsController(): MetricsController
    {
        $controller = $this->container->get(MetricsController::class);
        if (!$controller instanceof MetricsController) {
            throw new \RuntimeException('Container returned an unexpected MetricsController instance');
        }
        return $controller;
    }

    /**
     * Register federation management REST routes.
     *
     * All routes require authMiddleware + adminMiddleware.
     *
     * MOUNT LAW (S-hub-edge-23): the whole group lives under
     * /api/v1/me/federation as a documented me-admin carve-out — the /me
     * prefix does NOT make these member-scoped; AdminMiddleware gates every
     * route. Deliberately NOT relocated to /api/v1/admin/*: the committed hub
     * SPA bundle (public/assets/app) ships these exact literals compiled in
     * (the vendored @phlix/ui FederationPage / FederationSharesPage fetch
     * them and have no /admin twin), so a move must land atomically with
     * openapi.yaml, the RouteManifest golden, and a bundle rebuild. Law and
     * move preconditions: docs/admin-mount-carve-out.md.
     *
     * Endpoints:
     *  - GET    /api/v1/me/federation/hub-config
     *  - PUT    /api/v1/me/federation/hub-config
     *  - GET    /api/v1/me/federation/peers
     *  - POST   /api/v1/me/federation/peers
     *  - DELETE /api/v1/me/federation/peers/{id}
     *  - PUT    /api/v1/me/federation/peers/{id}/leaf-hub-id
     *  - PUT    /api/v1/me/federation/peers/{id}/relay
     *  - PUT    /api/v1/me/federation/peers/{id}/admin-delegation
     *  - GET    /api/v1/me/federation/library-shares/outgoing
     *  - POST   /api/v1/me/federation/library-shares/outgoing
     *  - DELETE /api/v1/me/federation/library-shares/outgoing/{id}
     *  - GET    /api/v1/me/federation/library-shares/incoming
     *  - POST   /api/v1/me/federation/library-shares/incoming/{id}/accept
     *  - POST   /api/v1/me/federation/library-shares/incoming/{id}/reject
     *  - GET    /api/v1/me/federation/admin-delegations
     *  - POST   /api/v1/me/federation/admin-delegations
     *  - DELETE /api/v1/me/federation/admin-delegations/{id}
     */
    private function registerFederationRoutes(): void
    {
        $authMiddleware = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller = $this->resolveFederationController();

        $this->router->group('/api/v1/me/federation', static function (Router $r) use ($controller): void {
            // Hub config
            $r->get('/hub-config', static fn (Request $req): Response => $controller->getHubConfig($req));
            $r->put('/hub-config', static fn (Request $req): Response => $controller->putHubConfig($req));

            // Peers
            $r->get('/peers', static fn (Request $req): Response => $controller->getPeers($req));
            $r->post('/peers', static fn (Request $req): Response => $controller->createPeer($req));
            $r->delete('/peers/{id}', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->deletePeer($req, $typedParams);
            });
            $r->put(
                '/peers/{id}/leaf-hub-id',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->bindPeerLeafHubId($req, $typedParams);
                },
            );
            $r->put(
                '/peers/{id}/relay',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->toggleRelay($req, $typedParams);
                },
            );
            $r->put(
                '/peers/{id}/admin-delegation',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->toggleAdminDelegation($req, $typedParams);
                },
            );

            // Library shares - outgoing
            $r->get(
                '/library-shares/outgoing',
                static fn (Request $req): Response => $controller->getOutgoingShares($req),
            );
            $r->post(
                '/library-shares/outgoing',
                static fn (Request $req): Response => $controller->createOutgoingShare($req),
            );
            $r->delete(
                '/library-shares/outgoing/{id}',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->revokeOutgoingShare($req, $typedParams);
                },
            );

            // Library shares - incoming
            $r->get(
                '/library-shares/incoming',
                static fn (Request $req): Response => $controller->getIncomingOffers($req),
            );
            $r->post(
                '/library-shares/incoming/{id}/accept',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->acceptIncomingOffer($req, $typedParams);
                },
            );
            $r->post(
                '/library-shares/incoming/{id}/reject',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->rejectIncomingOffer($req, $typedParams);
                },
            );

            // Admin delegations
            $r->get(
                '/admin-delegations',
                static fn (Request $req): Response => $controller->getAdminDelegations($req),
            );
            $r->post(
                '/admin-delegations',
                static fn (Request $req): Response => $controller->createAdminDelegation($req),
            );
            $r->delete(
                '/admin-delegations/{id}',
                static function (Request $req, array $params) use ($controller): Response {
                    /** @var array<string, string> $typedParams */
                    $typedParams = $params;
                    return $controller->deleteAdminDelegation($req, $typedParams);
                },
            );
        }, [$authMiddleware, $adminMiddleware]);
    }

    private function resolveFederationController(): FederationController
    {
        $controller = $this->container->get(FederationController::class);
        if (!$controller instanceof FederationController) {
            throw new \RuntimeException('Container returned an unexpected FederationController instance');
        }
        return $controller;
    }

    /**
     * Wire metrics REST API routes (admin-only) under `/api/v1/admin/metrics/`.
     *
     * `GET /api/v1/admin/metrics/snapshot`   → current metrics snapshot
     * `GET /api/v1/admin/metrics/history`    → historical metrics time-series
     * `GET /api/v1/admin/metrics/connections` → live tunnel connections
     * `GET /api/v1/admin/metrics/routes`     → top routes by request count
     */
    private function registerMetricsRoutes(): void
    {
        $authMiddleware  = $this->resolveAuthMiddleware();
        $adminMiddleware = $this->resolveAdminMiddleware();
        $controller      = $this->resolveMetricsController();

        $this->router->group('/api/v1/admin/metrics', static function (Router $r) use ($controller): void {
            $r->get('/snapshot', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->snapshot($req, $typedParams);
            });
            $r->get('/history', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->history($req, $typedParams);
            });
            $r->get('/connections', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->connections($req, $typedParams);
            });
            $r->get('/routes', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $typedParams */
                $typedParams = $params;
                return $controller->routes($req, $typedParams);
            });
        }, [$authMiddleware, $adminMiddleware]);
    }

    /**
     * Get the underlying router (used by tests and route registration).
     */
    public function getRouter(): Router
    {
        return $this->router;
    }

    /**
     * S-hub-edge-39 (phlix-hub-edge-050): boot the four independent broker
     * integrations of an HTTP worker, each behind its OWN guard.
     *
     * Previously one broad try/catch wrapped all four legs, so a throw in
     * the first (broker connect) silently skipped the other three AND every
     * failure was reported under the single token 'HTTP worker channel init
     * failed' — an operator could not tell which subsystem died. Now each
     * leg attempts independently and logs its own distinct token.
     *
     * The $connect/$subscribe seams exist for the boot-isolation harness
     * (tests/Unit/ApplicationWorkerStartIsolationTest.php): production passes
     * nothing and gets the real ChannelClient calls; tests inject fakes that
     * throw on demand, because the vendor broker only fails synchronously
     * outside a workerman event loop. The $schedule seam (same precedent)
     * arms the phlix-hub-edge-011 backoff tick, so a test can advance a clock
     * no unit run has. The $joined seam is the join-confirmation predicate
     * (r1 major): inside a live loop a failed dial never throws, so "did we
     * join?" is answered by reading the vendor link's status, never by the
     * absence of a throw — a test injects a fake to drive that ladder.
     *
     * Reachability (r1 major): the phlix-hub-edge-011 backoff is armed from
     * BOTH the synchronous catch (the only failure mode outside a loop) AND
     * the vendor's async `Channel\Client::$onClose` signal (the only failure
     * mode INSIDE one — the configuration the hub ships), and a recovery is
     * logged only on a confirmed join via `$onConnect`/the tick's $joined().
     * Degrade/join are state changes, so each logs exactly once no matter how
     * many times the vendor fires the signal during an outage.
     *
     * @param string                                  $channelHost    broker host
     * @param int                                     $channelPort    broker port
     * @param ContainerInterface                      $proxyContainer worker-side service container
     * @param (callable(string, int): void)|null      $connect        seam overriding ChannelClient::connect
     * @param (callable(string, callable): void)|null $subscribe      seam overriding ChannelClient::on
     * @param (callable(float, callable): void)|null  $schedule       seam arming one backoff tick
     * @param (callable(): bool)|null                 $joined         seam confirming the broker join
     */
    private static function bootHttpWorkerChannels(
        string $channelHost,
        int $channelPort,
        ContainerInterface $proxyContainer,
        ?callable $connect = null,
        ?callable $subscribe = null,
        ?callable $schedule = null,
        ?callable $joined = null,
    ): void {
        $connect ??= static function (string $host, int $port): void {
            // r1 major: under the hub's default Swoole loop a failed dial
            // leaves the vendor's `$_remoteConnection` static holding a
            // DESTROYED connection (connect() assigns it after onRemoteClose()
            // nulled it), and every later connect() — the vendor's own retry
            // and our tick alike — no-ops on its
            // `if (self::$_remoteConnection) return;` guard. Reap that poisoned
            // static first, or the re-arm re-dials nothing forever.
            self::reapDeadBrokerLink();
            ChannelClient::connect($host, $port);
            // Deliberately NO noteBrokerConnected() here: inside a live event
            // loop connect() only STARTS the dial and returns WITHOUT throwing
            // (measured against closed ports under both Select and Swoole).
            // The join is confirmed asynchronously — by the vendor's onConnect
            // signal wired below — and latching it here is what made
            // brokerConnected() read TRUE through a whole outage (r1 minor).
        };
        $joined ??= static function (): bool {
            return self::brokerLinkEstablished();
        };
        $subscribe ??= static function (string $event, callable $handler): void {
            // The vendor Channel\Client::on() docblock types its callback
            // as the legacy `callback` pseudo-type, which Psalm resolves
            // to an (undefined) Channel\callback class that neither an
            // array nor a Closure can satisfy. The runtime only does
            // is_callable(), so a first-class callable is correct here.
            /** @psalm-suppress InvalidArgument */
            ChannelClient::on($event, $handler);
        };
        $schedule ??= static function (float $delaySeconds, callable $tick): void {
            // One-shot: the trailing `false` is REQUIRED (house law, cf.
            // Common/Support/WorkermanProcessReloader.php) — the backoff tick
            // re-arms its own successor, so a persistent timer would double
            // the attempt rate on every tick.
            try {
                Timer::add($delaySeconds, $tick, [], false);
            } catch (Throwable $e) {
                // No event loop to arm in (the master's boot path, or a unit
                // run — see tests/Support/WorkermanTimerRuntimeControl.php for
                // which of the two applies and why it must not be guessed).
                // Without a timer the degraded state is permanent again — the
                // exact defect phlix-hub-edge-011 exists to close — so this is
                // reported loud instead of swallowed.
                LoggerFactory::get(LogChannels::RELAY)->error(
                    'Relay proxy: HTTP worker channel broker re-arm could not be scheduled',
                    ['error' => $e->getMessage(), 'delay_seconds' => $delaySeconds],
                );
            }
        };

        // r1 major: "degraded" and "joined" are STATE CHANGES, and the worker
        // must report each exactly once however many signals the outage fires.
        // $degradeState lives in this boot call — one HTTP worker, one broker
        // link, one degraded period at a time — so no process-global flag can
        // leak a stale "already degraded" into the next test or the next boot.
        // It is an object (not a by-reference bool) because both static
        // analysers narrow a by-reference `false` literal to `false` across
        // closure boundaries and then call the recovery branch unreachable;
        // an object property's type is the join of every write, so `->armed`
        // reads as `bool` and the state machine analyses honestly.
        $degradeState = new \stdClass();
        $degradeState->armed = false;

        $confirm = static function (?int $attempts) use ($degradeState, $channelHost, $channelPort): void {
            // Record the confirmed broker join so guarded cross-process
            // publishers (DeregisterHandler tunnel-sever leg) know a real
            // connection exists in this process.
            RelayProxyProtocol::noteBrokerConnected();

            // Psalm analyses each closure body against the property's
            // narrowing OUTSIDE it (literal false from the single
            // initialiser) and so calls this guard redundant: it does not
            // carry the `= true` write the sibling $degrade closure makes.
            // Runtime-wise this is the whole state machine — a join after a
            // degradation IS reachable, and is what logs the recovery.
            /** @psalm-suppress RedundantCondition,TypeDoesNotContainType */
            if (!$degradeState->armed) {
                // Joined without ever having degraded: no state change to log.
                return;
            }

            $degradeState->armed = false;

            LoggerFactory::get(LogChannels::RELAY)->info(
                'Relay proxy: HTTP worker channel broker connect recovered',
                $attempts === null
                    ? ['host' => $channelHost, 'port' => $channelPort]
                    : ['attempts' => $attempts, 'host' => $channelHost, 'port' => $channelPort],
            );
        };

        $degrade = static function (?Throwable $e) use (
            $degradeState,
            $channelHost,
            $channelPort,
            $connect,
            $schedule,
            $joined,
            $confirm,
        ): void {
            // A dead broker must not kill the resident HTTP worker; the three
            // subscription legs below still attempt (degraded: their publishes
            // simply never reach a listener until the re-arm below joins).
            // Same cross-closure narrowing as in $confirm above: psalm cannot
            // see that $confirm's `= false` write can precede this read.
            /** @psalm-suppress RedundantCondition,TypeDoesNotContainType */
            if ($degradeState->armed) {
                // Still degraded: the state has not changed, so no new line and
                // no second chain — the vendor's own 1 s retry fires onClose
                // once per failed dial for the whole outage.
                return;
            }

            $degradeState->armed = true;

            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay proxy: HTTP worker channel broker connect failed',
                // One literal context (the ErrorCodesContractTest opaque-feed
                // census reads the code position's FIRST token, so a ternary
                // here registers as an untraceable new feed): the throw arm
                // keeps its `error`, and the async-close arm says which signal
                // fired. host/port ride both arms so the line names the broker.
                // phlix-hub-edge-011 (finding hub-edge-011): degraded used to be
                // FOREVER. A worker forked while the broker was down never
                // subscribed again, so relay-proxy replies, pending-command
                // pushes and the federation bridge stayed silently dead for the
                // process lifetime while /health kept answering green. The
                // re-arm keeps trying the SAME connect seam, on a capped
                // cadence, until a join is CONFIRMED.
                [
                    'signal' => $e instanceof Throwable ? 'throw' : 'onClose',
                    'error'  => $e instanceof Throwable
                        ? $e->getMessage()
                        : 'channel broker closed the link without a throw',
                    'host'   => $channelHost,
                    'port'   => $channelPort,
                ],
            );

            self::armBrokerConnectBackoff(
                $channelHost,
                $channelPort,
                $connect,
                $schedule,
                1,
                self::BROKER_CONNECT_RETRY_BASE_SECONDS,
                $joined,
                $confirm,
            );
        };

        // r1 major: INSIDE a forked worker with a live event loop a dead broker
        // never throws — the catch below cannot run there, which is why the
        // re-arm used to be unreachable in the configuration the hub actually
        // ships. The vendor reports that failure asynchronously through
        // Channel\Client::$onClose (vendor/workerman/channel/src/Client.php:113
        // wires it, :181-192 emits it) and confirms a join through
        // $onConnect (:198-210) — the same async-truth posture
        // Relay/FederationWorker.php:638-644 already takes at its own connect.
        // Watching those signals is what makes the backoff reachable; the catch
        // stays for the non-loop arm, where the vendor's blocking
        // stream_socket_client branch DOES throw (vendor Client.php:122-128).
        // Vendor properties are typed with the undefined legacy `callback`
        // pseudo-type (FederationWorker precedent).
        /** @psalm-suppress InvalidPropertyAssignmentValue */
        // @phpstan-ignore assign.propertyType
        ChannelClient::$onConnect = static function () use ($confirm): void {
            $confirm(null);
        };
        /** @psalm-suppress InvalidPropertyAssignmentValue */
        // @phpstan-ignore assign.propertyType
        ChannelClient::$onClose = static function () use ($degrade): void {
            $degrade(null);
        };

        try {
            $connect($channelHost, $channelPort);
        } catch (Throwable $e) {
            // The synchronous arm only (see the vendor signals above): outside
            // a workerman event loop the vendor's blocking connect throws, and
            // the re-arm is armed from that throw exactly as before.
            $degrade($e);
        }

        try {
            /** @var mixed $bridge */
            $bridge = $proxyContainer->get(RelayProxyBridge::class);
            if ($bridge instanceof RelayProxyBridge) {
                $subscribe($bridge->replyEvent(), $bridge->onReply(...));
            }
        } catch (Throwable $e) {
            // Degraded state for THIS leg only: "no pending command can be
            // delivered", which the skill already speaks honestly as "you
            // have no Phlix app open".
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay proxy: HTTP worker relay-proxy bridge subscription failed',
                ['error' => $e->getMessage()],
            );
        }

        try {
            // S93: the same broker also carries Alexa's "start this title in
            // an app you already have open" push to the :8804 SyncPlay
            // worker. Subscribe the SINGLETON pusher's unique reply event so
            // the delivered COUNT gets back to the waiting coroutine — a
            // second instance here would subscribe to an event nobody
            // publishes on and every push would time out to 0 delivered.
            /** @var mixed $pendingCommands */
            $pendingCommands = $proxyContainer->get(PendingCommandPusherInterface::class);
            if ($pendingCommands instanceof ChannelPendingCommandPusher) {
                $subscribe($pendingCommands->replyEvent(), $pendingCommands->onReply(...));
            }
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay proxy: HTTP worker pending-command pusher subscription failed',
                ['error' => $e->getMessage()],
            );
        }

        try {
            // Federation cross-process master push: the same broker carries
            // share-offer/revocation/peer-close INTENTS to the :8805 worker
            // that owns the leaf sockets. Subscribe the SINGLETON bridge's
            // unique reply event so the delivered bool reaches the waiting
            // coroutine — a second instance would answer to an event nobody
            // publishes on and every command would time out to false.
            /** @var mixed $federationPush */
            $federationPush = $proxyContainer->get(FederationPushBridge::class);
            if ($federationPush instanceof FederationPushBridge) {
                $subscribe($federationPush->replyEvent(), $federationPush->onReply(...));
            }
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay proxy: HTTP worker federation push subscription failed',
                ['error' => $e->getMessage()],
            );
        }
    }

    /**
     * phlix-hub-edge-011 (finding hub-edge-011): keep a resident HTTP worker
     * trying to join the channel broker until it succeeds.
     *
     * ## Why only the connect leg re-runs
     *
     * The three subscription legs are NOT re-attempted here, and must not be:
     * `Channel\Client::on()` files its handler in a process-static map keyed
     * by event name, and the vendor's own `onRemoteConnect()` re-sends a
     * SUBSCRIBE frame for every event in that map the moment a connection
     * lands. One registration per reply event is therefore exactly what a
     * later join needs, while a second `on()` for the same event would risk a
     * duplicate handler on a singleton bridge. What the process genuinely
     * lacked was a re-dial that survives the vendor's own broken retry:
     * `Channel\Client::onRemoteClose()` (vendor Client.php:181-192) DOES arm a
     * 1 s `Client::connect` retry, but under the hub's default Swoole loop
     * `connect()` re-assigns `$_remoteConnection` AFTER that close nulled it, so
     * the static keeps a destroyed link and every later `connect()` — the
     * vendor's retry and this tick alike — no-ops on its
     * `if (self::$_remoteConnection) return;` guard (measured against closed
     * ports). The production $connect seam reaps that poisoned static first, so
     * the re-dial actually leaves a fresh socket. (r1 minor: the pre-fix text
     * here claimed the bare `AsyncTcpConnection` "carries no reconnect" and that
     * `brokerConnected()` "stayed false" — both were wrong: the vendor DOES
     * retry, and the old immediate latch made the marker read TRUE through a
     * whole outage. The marker is now latched only on a CONFIRMED join.)
     *
     * ## Success is a confirmed join, not a non-throw
     *
     * Inside a live event loop `Channel\Client::connect()` starts the dial and
     * returns WITHOUT throwing even against a dead broker (measured under both
     * Select and Swoole), so the old tick treated "no throw" as a join and would
     * have logged a false recovery. A tick now succeeds only when $joined()
     * confirms the vendor's link is ESTABLISHED; otherwise it stays degraded and
     * arms the next, longer, tick. $onJoin runs the same noteBrokerConnected()
     * bookkeeping a healthy boot runs.
     *
     * ## Posture
     *
     * Capped exponential backoff, unbounded in attempts (see the two
     * BROKER_CONNECT_RETRY_* constants). One log line per STATE CHANGE, never
     * per tick: the failure that opened the degraded period is logged by the
     * caller, and the tick that finally confirms a join logs the recovery
     * carrying `attempts`, so the outage is measurable after the fact. Silent
     * intermediate ticks are deliberate — an operator greps the state change,
     * not a heartbeat.
     *
     * Public + injectable per the {@see self::armMaintenanceWorker()}
     * precedent: production arms a one-shot Workerman Timer, a test advances a
     * fake clock through the ticks.
     *
     * @param string                                   $channelHost broker host
     * @param int                                      $channelPort broker port
     * @param (callable(string, int): void)            $connect     the boot seam's connect callable, so a
     *                                                              re-dial reaps the poisoned static and
     *                                                              leaves a fresh socket
     * @param (callable(float, callable): void)        $schedule    arms $tick after $delaySeconds
     * @param int                                      $attempt     1-based index of the tick being armed
     * @param float                                    $delay       seconds until that tick
     * @param (callable(): bool)|null                  $joined      confirms the broker link is ESTABLISHED
     * @param (callable(int): void)|null               $onJoin      runs the join bookkeeping + recovery log
     */
    public static function armBrokerConnectBackoff(
        string $channelHost,
        int $channelPort,
        callable $connect,
        callable $schedule,
        int $attempt = 1,
        float $delay = self::BROKER_CONNECT_RETRY_BASE_SECONDS,
        ?callable $joined = null,
        ?callable $onJoin = null,
    ): void {
        $joined ??= static fn(): bool => self::brokerLinkEstablished();
        $onJoin ??= static function (int $attempts) use ($channelHost, $channelPort): void {
            RelayProxyProtocol::noteBrokerConnected();
            LoggerFactory::get(LogChannels::RELAY)->info(
                'Relay proxy: HTTP worker channel broker connect recovered',
                ['attempts' => $attempts, 'host' => $channelHost, 'port' => $channelPort],
            );
        };

        $tick = static function () use (
            $channelHost,
            $channelPort,
            $connect,
            $schedule,
            $attempt,
            $delay,
            $joined,
            $onJoin,
        ): void {
            $threw = false;
            try {
                $connect($channelHost, $channelPort);
            } catch (Throwable) {
                // The synchronous arm (outside a loop the vendor's blocking
                // connect throws). Either way the link is not up — fall through
                // to the still-degraded branch below.
                $threw = true;
            }

            if (!$threw && $joined()) {
                // State change: degraded -> joined, and CONFIRMED. The loop
                // ends by simply never arming a successor.
                $onJoin($attempt);

                return;
            }

            // Still degraded: no new line, because the state has not changed —
            // only the next tick, further out.
            self::armBrokerConnectBackoff(
                $channelHost,
                $channelPort,
                $connect,
                $schedule,
                $attempt + 1,
                min($delay * 2.0, self::BROKER_CONNECT_RETRY_MAX_SECONDS),
                $joined,
                $onJoin,
            );
        };

        $schedule($delay, $tick);
    }

    /**
     * r1 major: is the vendor's channel-broker link actually ESTABLISHED in
     * this process?
     *
     * Reads `Channel\Client::$_remoteConnection` (a protected static) and asks
     * its public `getStatus()` — the ONLY join truth the vendor exposes without
     * a throw, since `connect()` returns silently on failure inside a loop.
     * A null/absent link, or a vendor whose property shape changed, reads as
     * "not established" (fail-safe: a tick that cannot confirm stays degraded
     * and re-arms, rather than claiming a false recovery).
     */
    private static function brokerLinkEstablished(): bool
    {
        $conn = self::remoteBrokerConnection();

        return $conn instanceof TcpConnection
            && $conn->getStatus() === TcpConnection::STATUS_ESTABLISHED;
    }

    /**
     * r1 major: clear the vendor's `$_remoteConnection` static when it holds a
     * dead link, so the next `Channel\Client::connect()` re-dials instead of
     * no-opping on its `if (self::$_remoteConnection) return;` guard.
     *
     * Only a link already in a terminal state (CLOSING/CLOSED/ENDING) is reaped
     * — an ESTABLISHED or still-CONNECTING link is left alone. This is the cure
     * for the Swoole-loop poisoning the reviewer measured: the vendor's own 1 s
     * retry is defeated because `connect()` re-assigns the static after
     * `onRemoteClose()` nulled it, so reaping here (before our re-dial) is what
     * lets a backoff tick actually reach a broker that came back.
     */
    private static function reapDeadBrokerLink(): void
    {
        $conn = self::remoteBrokerConnection();
        if (!$conn instanceof TcpConnection) {
            return;
        }

        $status = $conn->getStatus();
        if (
            $status === TcpConnection::STATUS_CLOSED
            || $status === TcpConnection::STATUS_CLOSING
            || $status === TcpConnection::STATUS_ENDING
        ) {
            self::clearRemoteBrokerConnection();
        }
    }

    /**
     * Read the vendor's protected `Channel\Client::$_remoteConnection` static.
     *
     * @return TcpConnection|null the broker link, or null if absent/unreadable
     *                            (a vendor shape change reads as "no link", the
     *                            fail-safe answer for both callers).
     */
    private static function remoteBrokerConnection(): ?TcpConnection
    {
        try {
            $property = new ReflectionProperty(ChannelClient::class, '_remoteConnection');
        } catch (ReflectionException) {
            return null;
        }

        $property->setAccessible(true);
        /** @var mixed $conn */
        $conn = $property->getValue();

        return $conn instanceof TcpConnection ? $conn : null;
    }

    /**
     * Null the vendor's protected `Channel\Client::$_remoteConnection` static.
     */
    private static function clearRemoteBrokerConnection(): void
    {
        try {
            $property = new ReflectionProperty(ChannelClient::class, '_remoteConnection');
        } catch (ReflectionException) {
            return;
        }

        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    /**
     * Boot a Workerman HTTP worker that dispatches each request through
     * the router.
     */
    public function boot(): void
    {
        /** @var mixed $hostRaw */
        $hostRaw = $this->config['host'] ?? '0.0.0.0';
        $host = is_string($hostRaw) ? $hostRaw : '0.0.0.0';
        /** @var mixed $portRaw */
        $portRaw = $this->config['port'] ?? 8800;
        $port = is_int($portRaw) ? $portRaw : (int) (is_numeric($portRaw) ? $portRaw : 8800);
        /** @var mixed $workersRaw */
        $workersRaw = $this->config['workers'] ?? 2;
        $workers = is_int($workersRaw) ? $workersRaw : (int) (is_numeric($workersRaw) ? $workersRaw : 2);

        // Cross-process channel broker coordinates (workerman/channel). HTTP
        // workers publish relay-proxy requests to the relay-ws worker over this
        // broker and receive the responses back.
        $channelHost = '127.0.0.1';
        /** @var mixed $channelPortRaw */
        $channelPortRaw = $this->config['channel_port'] ?? RelayProxyProtocol::DEFAULT_CHANNEL_PORT;
        $channelPort = is_int($channelPortRaw)
            ? $channelPortRaw
            : (int) (is_numeric($channelPortRaw) ? $channelPortRaw : RelayProxyProtocol::DEFAULT_CHANNEL_PORT);

        $worker = new Worker(sprintf('http://%s:%d', $host, $port));
        $worker->count = $workers;
        $worker->name = 'phlix-hub-http';

        // Minor 38: an in-memory rate-limit profile armed on a multi-worker
        // HTTP pool dilutes its budget (max x workers). Documented-as-spec,
        // but said out loud once at boot rather than left as a docblock
        // ambush. The law itself is the pure RateLimiter::multiWorkerNotice().
        $limiterNotice = RateLimiter::multiWorkerNotice($workers);
        if ($limiterNotice !== null) {
            fwrite(STDERR, $limiterNotice . PHP_EOL);
        }

        // S-hub-edge-34 (phlix-hub-edge-043): one consolidated BOOT-POSTURE
        // line beside the limiter notice — the still-open hardening knobs
        // (public binds, plaintext WS surfaces, open signups) folded into a
        // single greppable advisory instead of four per-listener ones. Purely
        // advisory: it enforces nothing and changes nothing; every mandate
        // (the *_require_tls refusals, the secret pre-flight) stays where it
        // was. A fully hardened boot prints no line at all.
        /** @var mixed $authConfigPath */
        $authConfigPath = $this->config['auth_config_path'] ?? null;
        /**
         * @psalm-suppress UnresolvableInclude the path is a jailed config file
         *         resolved at runtime; config/auth.php returns a string-keyed
         *         array (estate precedent: HubSettingsRepository's jailed
         *         config loader carries the same annotation for the same class
         *         of include).
         * @var array<string, mixed> $authConfig
         */
        $authConfig = is_string($authConfigPath) && is_file($authConfigPath)
            ? (array) include $authConfigPath
            : [];
        $postureWarning = BootPosture::warning($this->config, $authConfig);
        if ($postureWarning !== null) {
            fwrite(STDERR, $postureWarning . PHP_EOL);
        }

        // S-tunnel-003 (hub-tunnel-003/021): the four *_require_tls mandates
        // ship TRUE, so an operator who pinned one false made a decision — and
        // the decision speaks exactly once per boot here, in the master
        // process, naming each disabled setting and its exposure. One emission
        // point on purpose: the relay/client-relay/syncplay/federation workers
        // each resolve the same knob, and a per-consumer warning would dilute
        // the one line an operator (or a journald grep) must be able to count.
        $optOutWarning = BootPosture::mandateOptOut($this->config);
        if ($optOutWarning !== null) {
            fwrite(STDERR, $optOutWarning . PHP_EOL);
        }

        // S-tunnel-003 fix wave (review r1 [major]): the federation mandate has
        // TWO ends and only one of them reads a config array. The :8805 listener
        // resolves `federation_require_tls` at the HubServicesProvider::boot() seam;
        // the leaf's own dial (FederationPeerManager::requireTlsForDial()) runs
        // in a child that carries no config array at all (the S-tunnel-08 design)
        // and reads the env. So a file-pinned `false` with no env line — the
        // shape docs/operator-hardening.md §2.1 tells an existing install is
        // "unaffected behaviorally" — armed the dial while the listener went
        // warn-only: a ws:// peer that used to dial threw on upgrade. Publish the
        // RESOLVED file value here, in the master, BEFORE any worker is
        // constructed, so the forked :8805 children inherit it and both ends move
        // together. An explicit HUB_FEDERATION_REQUIRE_TLS still outranks it at
        // read time (the env stays the both-ends knob the runbook's recipe
        // writes); a process that never publishes fails closed to ARMED.
        FederationPeerManager::publishDialMandateFromConfig($this->config);

        // S-tunnel-045 (hub-tunnel-035): one WARN line when TRUSTED_PROXIES
        // covers non-loopback space AND a listener still binds a wildcard
        // address — that stack silently makes every IP-keyed rate-limit
        // bucket spoofable by a directly connected client, because the
        // client's own peer address is itself a "trusted proxy" and its
        // forged X-Forwarded-For chain is believed. Purely advisory and
        // emitted once in the master process beside the BOOT-POSTURE
        // precedent; the resolver law itself is untouched.
        $proxyWarning = TrustedProxyBootAudit::warning(
            TrustedProxyResolver::configuredProxies(),
            $this->config,
        );
        if ($proxyWarning !== null) {
            fwrite(STDERR, $proxyWarning . PHP_EOL);
        }

        // S-once-015 (phlix-hub-once-035): one WARN line per MALFORMED
        // TRUSTED_PROXIES entry. A typo'd CIDR can never match a peer, so it
        // silently trusts nobody and every request through the intended proxy
        // is treated as direct — rate-limit buckets key on the proxy, not the
        // client. Behaviour is unchanged (the entry was already inert); this
        // only names the rejected entry at boot so the operator fixes it now
        // instead of debugging spoof-proof-looking limiters later. Emitted
        // once in the master process beside the TRUSTED-PROXIES width
        // advisory above; the default loopback list is silent.
        $configuredProxies = TrustedProxyResolver::configuredProxies();
        foreach (TrustedProxyResolver::malformedEntryWarnings($configuredProxies) as $entryWarning) {
            fwrite(STDERR, $entryWarning . PHP_EOL);
        }

        /** @var mixed $dbConfigPath */
        $dbConfigPath = $this->config['db_config_path'] ?? null;
        self::checkDbCeiling($workers, $dbConfigPath);

        // M-HUB-30: the hub's global HTTP body cap, pinned ONTO every inbound
        // connection rather than inherited from the vendor default (which this
        // release of Workerman sets to 10 MB via $defaultMaxPackageSize — the
        // public claim endpoints made that the de-facto materialization
        // bound). The protocol refuses (with its own 413) any request whose
        // headers+body exceed the cap BEFORE the body is ever parsed, so the
        // bound lives at the boundary, not inside a handler's memory.
        //
        // S-hub-edge-15 (phlix-hub-edge-017): the cap bounds SIZE; the
        // HeaderPhaseGuard below bounds TIME on the same socket — a client
        // that connects and trickles (or never speaks) used to hold the
        // connection + reassembly buffer indefinitely. The guard composes
        // OVER the cap pin (inner runs first, every connection keeps the
        // declared bound whatever the deadline config parses to) — the WS
        // trio's HOST-3 deadline family, applied to the HTTP front door.
        // S-hub-edge-36 (phlix-hub-edge-054): the header-phase deadline stops
        // at the first complete request; the idle ceiling below is what bounds
        // a connection from then on. Resolved once in the master from the same
        // config block; armed per-child in onWorkerStart (the connection
        // registry it sweeps is per-process).
        $httpIdleCeilingSeconds = IdleConnectionGuard::resolveCeilingSeconds(
            $this->config['http_idle_ceiling_seconds'] ?? null,
        );
        $httpHeaderTimeoutSeconds = HeaderPhaseGuard::resolveTimeoutSeconds(
            $this->config['http_header_timeout_seconds'] ?? null,
        );
        $worker->onConnect = HeaderPhaseGuard::compose(
            static function (TcpConnection $connection): void {
                $connection->maxPackageSize = self::MAX_REQUEST_BODY_BYTES;
            },
            $httpHeaderTimeoutSeconds,
            sprintf('http :%d', $port),
        );

        // S-hub-edge-15 belt: the armed map must not outlive the connection
        // (spl_object_id reuse after destroy could otherwise let a stale slot
        // mask a new connection's deadline bookkeeping). Cancelling an
        // already-released connection is a no-op, so the guard's own
        // close-on-timeout path (which fires this handler via destroy) is
        // safe by identity, never by ordering.
        $worker->onClose = static function (TcpConnection $connection): void {
            HeaderPhaseGuard::cancel($connection);
        };

        // Close DB connections in onWorkerStop (still in coroutine context) so
        // hooked PDO sockets aren't destroyed at RSHUTDOWN outside a coroutine.
        \Phlix\Hub\Common\Database\ConnectionPool::armWorkerStopCleanup($worker);

        // Each HTTP worker joins the channel broker and subscribes to its own
        // unique reply event so relayed responses are delivered back to the
        // coroutine that issued the proxy request.
        $proxyContainer = $this->container;

        // Per-worker metrics collector, resolved inside onWorkerStart and shared
        // into the request hook by reference. The flush timer MUST be armed AND
        // the collector resolved per-worker here — NOT in the master via
        // HubServicesProvider::boot() — or the request hook would feed a
        // different registry instance than the flush timer drains.
        $sharedCollector = null;

        // R14-01/R16-01: the curated coroutine-hook mask is config-resolved, so
        // the closure captures the boot config to re-assert + prove delivery as
        // the FIRST statement of every worker start.
        $bootConfig = $this->config;

        // S-hub-edge-36 (phlix-hub-edge-054): the ceiling value is resolved ONCE
        // in the master (above, beside the header-phase sibling) and armed
        // PER-CHILD in onWorkerStart below — the connection registry the sweep
        // scans is per-process, so a master-side arm would sweep an empty map.
        $worker->onWorkerStart = static function (Worker $httpWorker) use (
            $bootConfig,
            $channelHost,
            $channelPort,
            $proxyContainer,
            $httpIdleCeilingSeconds,
            $port,
            &$sharedCollector,
        ): void {
            // Deliberately OUTSIDE the try below: a HookDeliveryException must
            // escape so the child dies loudly (crash-loop is the designed fail
            // mode for an undelivered SIGSEGV mitigation).
            CoroutineHooks::apply($bootConfig);
            // S-hub-edge-36: arm THIS child's idle-connection sweep, inside
            // the coroutine runtime the line above just installed and alongside
            // the metrics flush timer armed below (same per-worker-timer
            // locality). startSweep() contains its own arm failure — a missing
            // ceiling is a degraded posture, never a dead front door.
            IdleConnectionGuard::startSweep(
                $httpWorker,
                $httpIdleCeilingSeconds,
                sprintf('http :%d', $port),
            );
            // S-hub-edge-39 (phlix-hub-edge-050): the four broker legs used to
            // share ONE broad catch, so a throw in any of them skipped the
            // rest AND every failure reported under the same token. They now
            // boot independently through the guarded seam, each failure
            // logging its OWN distinct token.
            self::bootHttpWorkerChannels($channelHost, $channelPort, $proxyContainer);

            // Resolve this worker's metrics collector + arm its flush timer.
            // Guarded so a metrics failure never breaks the HTTP worker.
            try {
                /** @var mixed $collector */
                $collector = $proxyContainer->get(MetricsCollector::class);
                if ($collector instanceof MetricsCollector && $collector->isEnabled()) {
                    $sharedCollector = $collector;
                    /** @var mixed $flushService */
                    $flushService = $proxyContainer->get(MetricsFlushService::class);
                    if ($flushService instanceof MetricsFlushService) {
                        Timer::add(
                            $flushService->flushIntervalSeconds(),
                            static function () use ($flushService): void {
                                // Best-effort: a transient DB error on a flush tick
                                // must never escape the timer and crash/flood the
                                // worker — log it and let the next tick retry.
                                try {
                                    // $shouldPrune=false: HTTP workers (HUB_WORKERS,
                                    // default 2) flush + evict their own registry
                                    // but must NOT run the shared-table retention
                                    // DELETEs — only the count=1 relay worker
                                    // prunes, so the DELETEs aren't multiplied by
                                    // worker count ([H-W3]).
                                    $flushService->flush(0, time(), false);
                                } catch (Throwable $e) {
                                    LoggerFactory::get(LogChannels::RELAY)->warning(
                                        'Metrics: HTTP worker flush tick failed',
                                        ['error' => $e->getMessage()],
                                    );
                                }
                            },
                        );
                    }
                }
            } catch (Throwable $e) {
                LoggerFactory::get(LogChannels::RELAY)->error('Metrics: HTTP worker flush timer init failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        };

        $router = $this->router;
        $logger = $this->resolveHttpLogger();

        // W5 maintenance-mode gate (`hub.maintenance_mode`). Built once per
        // HTTP worker registration with the boot flag from config/hub.php as
        // its fail-open fallback; the live override is re-read inside the
        // gate with a 1-second per-worker memo. Exempt control paths (auth,
        // hub-settings, restart, /health) keep the off-switch reachable — see
        // MaintenanceGate's class docblock for the full audit. The boot flag
        // is `require`d from its own config file (start.php's $serverConfig
        // is config/server.php only — TunnelManager's factory uses the same
        // precedent for its grace default).
        /** @var array<string, mixed> $hubBootConfig */
        $hubBootConfig = require dirname(__DIR__) . '/config/hub.php';
        $maintenanceGate = new MaintenanceGate(
            ($hubBootConfig['maintenance_mode'] ?? null) === true,
        );

        // Document root for the static-file fast path. Anything under
        // public/ that resolves to an existing non-PHP file is served
        // directly; anything else falls through to the router. The path
        // comes from config (set by start.php) — falls back to <repo>/public.
        /** @var mixed $publicRootRaw */
        $publicRootRaw = $this->config['public_root'] ?? null;
        $publicRoot = is_string($publicRootRaw) && is_dir($publicRootRaw)
            ? rtrim($publicRootRaw, DIRECTORY_SEPARATOR)
            : rtrim(dirname(__DIR__) . '/public', DIRECTORY_SEPARATOR);

        $worker->onMessage = static function (
            TcpConnection $connection,
            WorkermanRequest $request,
        ) use (
            $router,
            $logger,
            $publicRoot,
            $maintenanceGate,
            &$sharedCollector,
        ): void {
            // S-hub-edge-15: a complete request has now landed — release the
            // header-phase deadline BEFORE anything else runs (wire law: the
            // guard is invisible to clients that spoke correctly; body-cap
            // 413s and every later path are the dispatch boundary's own
            // behavior, unaffected by the guard).
            HeaderPhaseGuard::cancel($connection);
            /** @var MetricsCollector|null $collector */
            $collector = $sharedCollector;
            $startTime = $collector !== null ? self::latencyNowSeconds() : 0.0;
            $startBytesRead = $collector !== null ? $connection->bytesRead : 0;
            $startBytesWritten = $collector !== null ? $connection->bytesWritten : 0;
            $status = 200;
            // S-hub-edge-24: the router stashes the registration-time metrics
            // template on the hub Request at dispatch; capture it here so the
            // finally-block recorder never re-scans a matched route's path.
            $recordedRouteTemplate = null;
            // HUB-4: HSTS rides only responses whose browser-visible scheme is
            // https. HAProxy is this hub's only TLS terminator, so the https
            // first-hop limb of the hub's CookiePolicy scheme law is exactly
            // what the browser sees; plaintext dev/localhost ships no HSTS.
            // The computation lives behind a pinnable seam (review MINOR-1).
            $protoPeerIp = $connection->getRemoteIp() ?: '0.0.0.0';
            $hstsEligible = self::hstsEligibleFromForwardedProto($request->header('x-forwarded-proto'), $protoPeerIp);
            try {
                // 1. Static-file fast path. Serve files under public/
                //    directly (CSS, JS, images, fonts). GET and HEAD only —
                //    SH-071: the method gate replaces a path-only guard that
                //    let HEAD receive a body (keep-alive framing desync) and
                //    let POST/PUT/DELETE read files off disk. Refuses
                //    traversal via realpath() prefix check; refuses the
                //    DENIED_STATIC_EXTENSIONS list (raw .php sources and
                //    .js.map source reconstruction, R20-03) and — hub-only
                //    gate — raw .html shells (the live SPA shell is emitted
                //    per-request by SharedUiController::shell() with the
                //    CSP nonce; the build artifact must never answer direct).
                $path = $request->path();
                $fastPathMethod = self::staticFastPathMethodDisposition($request->method());
                if (
                    $fastPathMethod !== null
                    && $path !== ''
                    && $path !== '/'
                    && !str_starts_with($path, '/api/')
                ) {
                    $candidate = $publicRoot . $path;
                    // Memoized realpath + stat (mtime/size) — no per-hit
                    // realpath()/is_file()/stat() syscalls on the loop.
                    $file = self::getStaticFileMemo($candidate);
                    if (
                        $file !== false
                        && str_starts_with($file['real'], $publicRoot . DIRECTORY_SEPARATOR)
                        && !self::isDeniedStaticPath($file['real'])
                        && !self::isStaticHtmlDenial($file['real'])
                    ) {
                        /** @var string|null $ifNoneMatch */
                        $ifNoneMatch = $request->header('if-none-match');
                        /** @var string|null $ifModifiedSince */
                        $ifModifiedSince = $request->header('if-modified-since');
                        /** @var string|null $acceptEncoding */
                        $acceptEncoding = $request->header('accept-encoding');
                        $resp = self::buildStaticFastPathResponse(
                            $fastPathMethod,
                            $path,
                            $file,
                            is_string($ifNoneMatch) ? $ifNoneMatch : null,
                            is_string($ifModifiedSince) ? $ifModifiedSince : null,
                            is_string($acceptEncoding) ? $acceptEncoding : null,
                            $hstsEligible,
                        );
                        $status = $resp->getStatusCode();
                        $connection->send($resp);
                        return;
                    }
                }

                // 1a-bis. M-HUB-30 global body cap on the materialized bytes.
                //     The protocol pin usually refuses earlier (with the
                //     vendor's own 413) — this is the hub-owned, testable
                //     boundary law answering with the hub's error envelope.
                $bodyViolation = self::bodyCapViolation($request);
                if ($bodyViolation !== null) {
                    $status = 413;
                    $connection->send($bodyViolation->toWorkermanResponse($hstsEligible));

                    return;
                }

                // 1b. Maintenance-mode gate (hub.maintenance_mode, W5). Only
                //     API traffic is blocked — the static fast path above has
                //     already served (or missed) non-/api assets, and the SPA
                //     shell must stay reachable so an admin can reach the
                //     settings page. Exempt control paths (/api/v1/auth/*,
                //     hub-settings, admin settings/restart, /health) are
                //     answered by the gate without any store read at all:
                //     the off-switch cannot depend on the round trip it
                //     exists to bypass. Fail-open on settings outage: see
                //     MaintenanceGate docblock for the posture rationale.
                if (str_starts_with($path, '/api/') && $maintenanceGate->shouldBlock($path)) {
                    $status = 503;
                    $connection->send(self::maintenanceResponse()->toWorkermanResponse($hstsEligible));

                    return;
                }

                // 2. Dynamic dispatch via the router.
                //    Pass the connection so Request::remoteIp is the real TCP
                //    peer — the trusted-proxy-aware getTrustedClientIp() needs it
                //    to key the login/jwks rate limiters on the real client IP.
                $hubRequest = Request::fromWorkerman($request, $connection);
                $response = $router->dispatch($hubRequest);
                // S-hub-edge-24: take the template the router stashed at
                // registration time (null when no route matched) — the
                // recorder below never re-scans a matched route's path.
                $recordedRouteTemplate = $hubRequest->routeTemplate;
                $status = $response->statusCode;
                // Captured ONCE: the null-check below and the invocation inside
                // its arm must provably speak of the same producer value.
                $streamProducer = $response->getStreamProducer();
                if ($streamProducer !== null) {
                    // The response is streamed straight to the socket in
                    // fragments (relay pass-through of a large media body) rather
                    // than sent as one buffered blob. The producer owns the whole
                    // on-the-wire response from here.
                    //
                    // A producer can fail AFTER it has already written real
                    // bytes (status line/headers, maybe body) directly to
                    // `$connection` — the outer `catch` below sends a fresh
                    // BUFFERED 500 response, which would land on top of those
                    // bytes and corrupt the wire framing for this connection
                    // (and any request reusing it, if kept-alive). A streaming
                    // producer is therefore expected to contain its own failure
                    // handling (see `RelayProxyBridge::stream()`'s try/catch,
                    // which distinguishes "bytes may already be on the wire" —
                    // force-close via the sink's `abort()` — from "nothing
                    // written yet" — safe to rethrow). This `catch` is a
                    // defense-in-depth backstop UNDERNEATH that: from here
                    // alone we cannot tell which of those two cases a
                    // propagated exception represents, so on ANY exception we
                    // force-close the connection directly rather than risk
                    // sending a second response.
                    //
                    // Net effect: this backstop unconditionally intercepts
                    // every streaming-producer exception before the outer
                    // `catch` ever sees it, so the outer buffered-500 JSON
                    // response is UNREACHABLE for a streaming producer — even
                    // for the "nothing written yet, would have been safe to
                    // send a graceful 500" case. That is an accepted
                    // simplification, not a defect: a raw connection reset and
                    // a 500 response are both "this request/fragment failed"
                    // outcomes to the client either way (hls.js/native-HLS
                    // retries a failed segment fetch the same way for both),
                    // and today's only producer (`RelayProxyBridge::stream()`)
                    // never lets a POST-`head()` exception reach here at all —
                    // this backstop's real job is the (currently unreachable)
                    // case of a future producer that doesn't self-guard. See
                    // `RelayProxyBridge::stream()`'s matching comment and
                    // `quality_worklog.md` D3s round-3 (Finding D).
                    try {
                        $streamProducer($connection);
                    } catch (Throwable $e) {
                        $status = 500;
                        if ($logger !== null) {
                            $logger->error('Unhandled exception in streaming response producer', [
                                'exception' => $e::class,
                                'message' => $e->getMessage(),
                                'file' => $e->getFile(),
                                'line' => $e->getLine(),
                            ]);
                        } else {
                            // Finding hub-once-067: a null channel logger must
                            // not swallow the 500 trace — fall back to the
                            // SAPI error log so the failure stays attributable.
                            error_log(
                                'phlix-hub: Unhandled exception in streaming response producer '
                                . '— no http logger channel: '
                                . $e::class . ': ' . $e->getMessage()
                                . ' in ' . $e->getFile() . ':' . $e->getLine(),
                            );
                        }
                        $connection->close();
                    }
                } else {
                    $connection->send($response->toWorkermanResponse($hstsEligible));
                }
            } catch (RateLimitException $e) {
                // Central 429 mapping for any limiter trip that bubbles out of
                // dispatch BEFORE a streaming producer is set (e.g. the proxy
                // `hit()` throws at the top of `proxy()`, so it lands here — the
                // outer catch — not the streaming-producer backstop above).
                // Controllers that swallow into their own generic paths catch it
                // locally first (AuthController login*, ServerController::heartbeat);
                // this is the backstop for everything else (proxy/jwks/...).
                $status = 429;
                $connection->send(self::rateLimitResponse($e)->toWorkermanResponse($hstsEligible));
            } catch (Throwable $e) {
                $status = 500;
                if ($logger !== null) {
                    $logger->error('Unhandled exception in hub request', [
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ]);
                } else {
                    // Finding hub-once-067: a null channel logger must not
                    // swallow the 500 trace — fall back to the SAPI error log
                    // so the failure stays attributable.
                    error_log(
                        'phlix-hub: Unhandled exception in hub request — no http logger channel: '
                        . $e::class . ': ' . $e->getMessage()
                        . ' in ' . $e->getFile() . ':' . $e->getLine(),
                    );
                }
                // Never echo $e->getMessage() to the client: driver exceptions
                // carry SQL fragments, file paths, and hostnames. The operator
                // detail lives in the log line above; the wire gets a constant.
                $error = (new Response())
                    ->status(500)
                    ->json(['error' => 'Internal Server Error']);
                $connection->send($error->toWorkermanResponse($hstsEligible));
            } finally {
                // Record the request on EVERY path (success, static file, early
                // return, or exception), mirroring the server's HttpHandler.
                if ($collector !== null) {
                    $bytesIn = max(0, $connection->bytesRead - $startBytesRead);
                    $bytesOut = max(0, $connection->bytesWritten - $startBytesWritten);
                    $elapsedMs = self::latencyElapsedMs($startTime);
                    $collector->recordRequest(
                        $request->method(),
                        // S-hub-edge-24: stashed registration-time template when
                        // a route matched; the path heuristic remains only for
                        // static/unmatched replies (routeTemplate stays null).
                        self::metricsRouteTemplate($recordedRouteTemplate, $request->path()),
                        $status,
                        $elapsedMs,
                        $bytesIn,
                        $bytesOut,
                    );
                }
            }
        };

        // Wire up runtime timers for relay services before starting workers
        HubServicesProvider::boot();

        // -----------------------------------------------------------------------------
        // HB-2.6: Config-driven managed maintenance worker for reapers.
        //
        // config/process.php is the single source of truth for the maintenance worker
        // settings (maintenance => enabled/count/poll_seconds). This is identical to
        // how phlix-server handles library-scan and other managed workers. The
        // maintenance worker runs on its own count=1 process with its own DB
        // connection, so reaper DB queries no longer add jitter to tunnel frame
        // processing on the relay worker.
        // -----------------------------------------------------------------------------
        $serverConfig = $this->config;
        try {
            /** @var array<string, array{enabled?: bool, count?: int, poll_seconds?: int}> $processConfig */
            $processConfig = require __DIR__ . '/../config/process.php';
            $settings = $processConfig['maintenance'] ?? null;
            if (is_array($settings) && ($settings['enabled'] ?? false) === true) {
                /** @var int $count */
                $count = $settings['count'] ?? 1;

                $maintenanceWorker = new Worker();
                $maintenanceWorker->count = $count > 0 ? $count : 1;
                $maintenanceWorker->name = 'phlix-hub-maintenance';
                $maintenanceWorker->onWorkerStart = static function (Worker $w) use (
                    $serverConfig
                ): void {
                    // R14-01/R16-01: FIRST statement, outside the best-effort
                    // arm below — an undelivered hook mask must kill this child
                    // loudly, never idle behind 'Maintenance worker failed to
                    // start' (mirrors the server S433 rethrow-before-warning law).
                    CoroutineHooks::apply($serverConfig);
                    // phlix-hub-once-087 (S-once-030): this used to be one
                    // try/catch that warned once and let the child idle forever.
                    // The retry budget and the exit now live behind
                    // {@see self::armMaintenanceWorker()} — bounded in-process
                    // re-arms, then exit(1) so a supervisor can act.
                    self::armMaintenanceWorker(
                        static function () use ($serverConfig): void {
                            // Built inside the fork so the child owns its own DB/HTTP state.
                            $container = \Phlix\Hub\Common\Container\ContainerFactory::create($serverConfig);
                            /** @var \Phlix\Hub\MaintenanceWorker|null $maintenance */
                            $maintenance = $container->get(\Phlix\Hub\MaintenanceWorker::class);
                            if ($maintenance instanceof \Phlix\Hub\MaintenanceWorker) {
                                $maintenance->start($container);
                            }
                        },
                        static function (int $attempt, string $error): void {
                            // phlix-hub-edge-025: the line belongs in the
                            // channel logger this very scope proves
                            // reachable. The old bare warning wrote to
                            // whichever SAPI stderr happened to be attached,
                            // so a reaper outage left no trace in relay.log
                            // for an operator to grep.
                            LoggerFactory::get(LogChannels::RELAY)->warning(
                                'Maintenance worker failed to start: ' . $error,
                                ['attempt' => $attempt],
                            );
                        },
                    );
                };
                \Phlix\Hub\Common\Database\ConnectionPool::armWorkerStopCleanup($maintenanceWorker);
            }
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Maintenance: failed to load process config, skipping maintenance worker',
                ['error' => $e->getMessage()],
            );
        }

        // Start the cross-process channel broker that carries relay-proxy
        // requests/responses between the HTTP workers and the relay-ws worker.
        try {
            new ChannelServer($channelHost, $channelPort);
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error('Relay proxy: failed to start channel broker', [
                'error' => $e->getMessage(),
            ]);
        }

        // Start the relay WebSocket worker for server connections on port 8802.
        /** @var mixed $relayPortRaw */
        $relayPortRaw = $this->config['relay_port'] ?? 8802;
        $relayPort = is_int($relayPortRaw)
            ? $relayPortRaw
            : (int) (is_numeric($relayPortRaw) ? $relayPortRaw : 8802);
        /** @var bool $relayTls */
        $relayTls = $this->config['relay_tls'] ?? false;
        /** @var string|null $relayTlsCert */
        $relayTlsCert = $this->config['relay_tls_cert'] ?? null;
        /** @var string|null $relayTlsKey */
        $relayTlsKey = $this->config['relay_tls_key'] ?? null;
        // M21: listener-side mirror of the server's PHLIX_RELAY_REQUIRE_TLS
        // (config/relay.php require_tls). true + plaintext => start() throws
        // before binding (loud boot failure, never a silent cleartext
        // listener). S-tunnel-003 flipped the shipped default false->true:
        // the mandate is armed unless the operator pins it false (env
        // HUB_RELAY_REQUIRE_TLS=0 or the key false); an absent key resolves
        // the same true the template ships. The opt-out says so once per boot
        // on the dated [phlix-hub] TLS-MANDATE-OPT-OUT line (BootPosture).
        // Resolved through the named pure seam so the absent-key ARMED default
        // is pinned executably (ApplicationTlsMandateSeamsTest) — inlined here,
        // it was mutation-invisible (review r1 [minor]).
        /** @var bool $relayRequireTls */
        $relayRequireTls = self::relayRequireTlsFromConfig($this->config);
        // HOST-3 (H3-3): one shared TCP-accept → WS-upgrade deadline for the
        // governed trio (:8802/:8803/:8804), parsed once at boot by the
        // guard's own boundary parser (env slop → default, `0` → off).
        /** @var mixed $relayConfig */
        $relayConfig = $this->config['relay'] ?? [];
        /** @var mixed $wsHandshakeTimeoutRaw */
        $wsHandshakeTimeoutRaw = is_array($relayConfig) ? ($relayConfig['ws_handshake_timeout_seconds'] ?? null) : null;
        $wsHandshakeTimeoutSeconds = InboundHandshakeGuard::resolveTimeoutSeconds($wsHandshakeTimeoutRaw);
        // S-tunnel-044 (hub-tunnel-034): the pre-auth Origin allowlist for the
        // two governed relay doors (:8802, :8803), parsed once at boot by the
        // gate's own boundary parser — a malformed ENTRY throws here, pre-fork,
        // loudly (same fail-loud law as CorsPolicy). Absent config key → the
        // parser's empty list → refuse every present origin; config/server.php
        // ships the hub-base origin as the default, so the env-less boot
        // behavior is "same-origin browsers work, everything else refused".
        /** @var mixed $relayAllowedOriginsRaw */
        $relayAllowedOriginsRaw = is_array($relayConfig) ? ($relayConfig['allowed_origins'] ?? null) : null;
        $relayOriginGate = RelayOriginGate::fromConfigValue($relayAllowedOriginsRaw);
        // S-tunnel-043 (hub-tunnel-033): per-listener max-connections caps +
        // the one aggregate in-flight byte budget. Read with the same
        // boundary-parse law as the port dials beside them (env slop / absent
        // key → the worker's own shipped default, never a garbage cap). The
        // budget is process-global, so every listener's constructor installs
        // the same value via InFlightByteBudget::setBudgetBytes(); the caps
        // are per-listener and passed as the trailing ctor parameters.
        /** @var mixed $relayMaxConnRaw */
        $relayMaxConnRaw = is_array($relayConfig) ? ($relayConfig['max_connections'] ?? null) : null;
        $relayMaxConnections = is_int($relayMaxConnRaw) && $relayMaxConnRaw > 0
            ? $relayMaxConnRaw
            : RelayWorker::DEFAULT_MAX_CONNECTIONS;
        /** @var mixed $inFlightBudgetRaw */
        $inFlightBudgetRaw = is_array($relayConfig) ? ($relayConfig['inflight_byte_budget'] ?? null) : null;
        $inFlightByteBudget = is_int($inFlightBudgetRaw)
            ? $inFlightBudgetRaw
            : InFlightByteBudget::DEFAULT_BUDGET_BYTES;
        /** @var mixed $clientRelayMaxConnRaw */
        $clientRelayMaxConnRaw = $this->config['client_relay_max_connections'] ?? null;
        $clientRelayMaxConnections = is_int($clientRelayMaxConnRaw) && $clientRelayMaxConnRaw > 0
            ? $clientRelayMaxConnRaw
            : ClientRelayWorker::DEFAULT_MAX_CONNECTIONS;
        /** @var mixed $syncplayMaxConnRaw */
        $syncplayMaxConnRaw = $this->config['syncplay_max_connections'] ?? null;
        $syncplayMaxConnections = is_int($syncplayMaxConnRaw) && $syncplayMaxConnRaw > 0
            ? $syncplayMaxConnRaw
            : SyncPlayRelayWorker::DEFAULT_MAX_CONNECTIONS;
        // SH-064 (hub__secnet#1): the bind-time TLS posture trio + listen host
        // for the two client-facing surfaces. S-tunnel-003 flipped the two
        // mandates' shipped defaults false->true (an absent key resolves the
        // template's true); TLS flags + cert/key still default off, and the
        // bind host defaults 0.0.0.0 — the workers themselves enforce the
        // loud/refused posture at start(), and a pinned-false opt-out says so
        // once per boot on the dated TLS-MANDATE-OPT-OUT line (BootPosture).
        /** @var bool $clientRelayTls */
        $clientRelayTls = (bool) ($this->config['client_relay_tls'] ?? false);
        /** @var string|null $clientRelayTlsCert */
        $clientRelayTlsCert = $this->config['client_relay_tls_cert'] ?? null;
        /** @var string|null $clientRelayTlsKey */
        $clientRelayTlsKey = $this->config['client_relay_tls_key'] ?? null;
        // Named pure seams — see relayRequireTlsFromConfig() for why the
        // resolution is executable rather than inlined (review r1 [minor]).
        /** @var bool $clientRelayRequireTls */
        $clientRelayRequireTls = self::clientRelayRequireTlsFromConfig($this->config);
        /** @var bool $syncplayTls */
        $syncplayTls = (bool) ($this->config['syncplay_tls'] ?? false);
        /** @var string|null $syncplayTlsCert */
        $syncplayTlsCert = $this->config['syncplay_tls_cert'] ?? null;
        /** @var string|null $syncplayTlsKey */
        $syncplayTlsKey = $this->config['syncplay_tls_key'] ?? null;
        /** @var bool $syncplayRequireTls */
        $syncplayRequireTls = self::syncplayRequireTlsFromConfig($this->config);
        // Boundary parse, not a blind cast: env slop falls back to the
        // historical default rather than binding a garbage host.
        /** @var mixed $wsBindHostRaw */
        $wsBindHostRaw = $this->config['ws_bind_host'] ?? '0.0.0.0';
        $wsBindHost = is_string($wsBindHostRaw) && $wsBindHostRaw !== ''
            ? $wsBindHostRaw
            : '0.0.0.0';
        /** @var mixed $relayBindRaw */
        $relayBindRaw = $this->config['relay_bind_host'] ?? null;
        $relayBindHost = is_string($relayBindRaw) && $relayBindRaw !== '' ? $relayBindRaw : '0.0.0.0';
        $relayWorker = new RelayWorker(
            $this->container,
            $relayPort,
            1,
            $channelHost,
            $channelPort,
            $relayTls,
            $relayTlsCert,
            $relayTlsKey,
            $relayRequireTls,
            $wsHandshakeTimeoutSeconds,
            // Listen-host knob (HUB_RELAY_BIND); default 0.0.0.0 = historical literal.
            $relayBindHost,
            // S-tunnel-044: pre-auth Origin gate for the :8802 door.
            originGate: $relayOriginGate,
            // S-tunnel-043: per-listener max-connections cap + the shared
            // aggregate in-flight byte budget (installed process-globally by
            // the ctor).
            maxConnections: $relayMaxConnections,
            inFlightByteBudget: $inFlightByteBudget,
        );
        // R14-01/R16-01: the relay worker's own onWorkerStart is set inside
        // RelayWorker::start() (a file outside this lane), so prepend the
        // curated-hook step here, pre-fork.
        CoroutineHooks::wrap($relayWorker->start(), $this->config);

        // Start the client-facing relay WebSocket worker on port 8803. Remote
        // clients connect here (GET /client/{server_id}) to reach a server
        // through its outbound tunnel.
        /** @var mixed $clientRelayPortRaw */
        $clientRelayPortRaw = $this->config['client_relay_port'] ?? ClientRelayWorker::DEFAULT_PORT;
        $clientRelayPort = is_int($clientRelayPortRaw)
            ? $clientRelayPortRaw
            : (int) (is_numeric($clientRelayPortRaw) ? $clientRelayPortRaw : ClientRelayWorker::DEFAULT_PORT);
        $clientRelayWorker = new ClientRelayWorker(
            $this->container,
            $clientRelayPort,
            1,
            $wsHandshakeTimeoutSeconds,
            // SH-064: named for clarity at the seam (bind host + TLS posture trio).
            bindHost: $wsBindHost,
            useTls: $clientRelayTls,
            tlsCert: $clientRelayTlsCert,
            tlsKey: $clientRelayTlsKey,
            requireTls: $clientRelayRequireTls,
            // S-tunnel-044: pre-auth Origin gate for the :8803 door.
            originGate: $relayOriginGate,
            // S-tunnel-043: per-listener max-connections cap + the shared
            // aggregate in-flight byte budget.
            maxConnections: $clientRelayMaxConnections,
            inFlightByteBudget: $inFlightByteBudget,
        );
        // R14-01/R16-01: prepend the curated-hook step to this worker's
        // class-owned onWorkerStart (same wrap law as the relay worker).
        CoroutineHooks::wrap($clientRelayWorker->start(), $this->config);

        // Start the SyncPlay relay WebSocket worker on port 8804. Remote
        // SyncPlay clients connect here (GET /syncplay/{server_id}) to
        // participate in synchronized playback sessions through the hub.
        /** @var mixed $syncplayPortRaw */
        $syncplayPortRaw = $this->config['syncplay_port'] ?? SyncPlayRelayWorker::DEFAULT_PORT;
        $syncplayPort = is_int($syncplayPortRaw)
            ? $syncplayPortRaw
            : (int) (is_numeric($syncplayPortRaw) ? $syncplayPortRaw : SyncPlayRelayWorker::DEFAULT_PORT);
        // S93: this worker now ALSO joins the channel broker started above and
        // subscribes to PendingCommandProtocol::PUSH_EVENT, so an Alexa utterance
        // handled on an HTTP worker can reach the client sockets that only exist
        // in THIS process. Hence the channel host/port.
        $syncplayWorker = new SyncPlayRelayWorker(
            $syncplayPort,
            1,
            $this->container,
            $channelHost,
            $channelPort,
            // Named: the 6th/7th positions are the inbound byte-budget pair;
            // the deadline rides the trailing parameter (HOST-3 H3-3), and
            // SH-064's bind host + TLS posture trio follow it.
            handshakeTimeoutSeconds: $wsHandshakeTimeoutSeconds,
            bindHost: $wsBindHost,
            useTls: $syncplayTls,
            tlsCert: $syncplayTlsCert,
            tlsKey: $syncplayTlsKey,
            requireTls: $syncplayRequireTls,
            // S-tunnel-043: per-listener max-connections cap + the shared
            // aggregate in-flight byte budget.
            maxConnections: $syncplayMaxConnections,
            inFlightByteBudget: $inFlightByteBudget,
        );
        // R14-01/R16-01: prepend the curated-hook step to this worker's
        // class-owned onWorkerStart (same wrap law as the relay worker).
        CoroutineHooks::wrap($syncplayWorker->start(), $this->config);

        Worker::runAll();
    }

    /**
     * Arm the maintenance worker with a bounded re-try budget; die non-zero
     * when the budget is spent (phlix-hub-once-087, S-once-030).
     *
     * ## The defect this closes
     *
     * The maintenance child's `onWorkerStart` used to catch every arm
     * failure, `trigger_error` ONE warning, and then idle — forever, with
     * the process alive and the reapers dead. Workerman's master only
     * re-forks on a child DEATH, and `monitorWorkersForLinux()` logs a dead
     * child only when its wait status is non-zero, so the one-warning shape
     * left a permanently dead subsystem that neither the master's log, the
     * Workerman monitor, nor a `Restart=on-failure` supervisor could see
     * (the S312 `/health` 503 is the visibility net underneath, not a
     * recovery). "Log and idle so a build failure can't put the worker into
     * a tight re-fork loop" traded a bounded, visible re-fork storm for an
     * unbounded, silent outage.
     *
     * ## The posture now
     *
     * Up to {@see self::MAINTENANCE_ARM_MAX_ATTEMPTS} arms inside the one
     * child, {@see self::MAINTENANCE_ARM_RETRY_SECONDS} apart — transient
     * failures (DB blip, half-restored /etc) clear in-process with no
     * re-fork at all. A spent budget logs the give-up LOUD and exits(1):
     * the master logs `worker[phlix-hub-maintenance:…] exit with status 1`
     * and re-forks, and every re-forked child gets a fresh budget, so
     * recovery is automatic while the failure stays visible in the log.
     *
     * ⚠ On the hub's pinned Swoole loop, Workerman dispatches
     * `onWorkerStart` inside a coroutine (Worker::run()'s
     * `Coroutine::create($callback)` branch), and PHP's `exit()` there
     * THROWS `Swoole\ExitException` instead of terminating the process
     * (measured 2026-12-31, Swoole 6.3.0). Letting that escape would be
     * worse than the defect: Workerman catches it, calls `stopAll(250)`,
     * and the child lands on the graceful `exit(0)` epilogue — invisible
     * again, exactly the S312-mechanism class. The default exit arm
     * therefore mirrors the vendor's own remedy (Worker::stopAll()'s
     * "Ignore Swoole ExitException" block): try the exact-status exit
     * first (it lands on the Select loop and in CLI/tests), and on the
     * Swoole throw, stop the event loop WITHOUT marking STATUS_SHUTDOWN so
     * Workerman's child epilogue itself exits non-zero (250, logged and
     * re-forked) from the main process context. Either loop: the child
     * dies with a non-zero status the master reports.
     *
     * Public + injectable seams per the {@see self::probeDbMaxConnections()}
     * precedent: the boot-time exit stays with the caller, this method
     * decides WHEN, and the tests drive the decision without killing the
     * suite process.
     *
     * @param callable(): void                $arm       Builds the container and starts the worker; throws on failure.
     * @param callable(int, string): void     $onFailure Logs one failed arm: (1-based attempt, error text).
     * @param (callable(int): void)|null      $sleep     Inter-attempt backoff seam; null = blocking sleep.
     * @param (callable(int): void)|null      $exit      Give-up seam; null = the production exit arm above.
     */
    public static function armMaintenanceWorker(
        callable $arm,
        callable $onFailure,
        ?callable $sleep = null,
        ?callable $exit = null,
    ): void {
        $sleep ??= static function (int $seconds): void {
            sleep($seconds);
        };
        $exit ??= static function (int $code): void {
            try {
                exit($code);
                /** @phpstan-ignore-next-line */
            } catch (Throwable) {
                // Swoole loop: exit() THREW Swoole\ExitException instead of
                // terminating (it runs inside a coroutine — see the docblock).
                // The Throwable catch and the ignore above are the vendor's
                // own shape (Worker::stopAll()'s "Ignore Swoole ExitException"
                // block): PHPStan models exit() as never throwing, so the arm
                // reads dead even though it is the LIVE branch on this
                // runtime. Stopping the loop (WITHOUT STATUS_SHUTDOWN) makes
                // Worker::run()'s child epilogue take its `event-loop exited`
                // branch — a real non-zero exit from the main context.
                Worker::$globalEvent?->stop();
            }
        };

        for ($attempt = 1; $attempt <= self::MAINTENANCE_ARM_MAX_ATTEMPTS; $attempt++) {
            try {
                $arm();

                return;
            } catch (Throwable $e) {
                $onFailure($attempt, $e->getMessage());
                if ($attempt < self::MAINTENANCE_ARM_MAX_ATTEMPTS) {
                    $sleep(self::MAINTENANCE_ARM_RETRY_SECONDS);
                }
            }
        }

        // Budget spent. The give-up line is a distinct token from the
        // per-attempt warning so an operator greps the death, not the noise.
        try {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Maintenance worker: arm budget exhausted, exiting for supervisor restart',
                ['attempts' => self::MAINTENANCE_ARM_MAX_ATTEMPTS],
            );
        } catch (Throwable) {
            // The logging substrate may itself be the broken thing; the
            // exit must not depend on it.
        }
        $exit(1);
    }

    /**
     * S-hub-edge-24 (finding hub-edge-029): every scan of the path heuristic
     * below bumps this counter — the observable seam that lets the pin prove
     * matched routes never re-derive their template per request. Test seam
     * per the {@see self::setLatencyClockForTests()} precedent.
     */
    private static int $routeTemplateScanCount = 0;

    /**
     * S-hub-edge-24 (finding hub-edge-029): reads the scan counter.
     */
    public static function routeTemplateScanCount(): int
    {
        return self::$routeTemplateScanCount;
    }

    /**
     * S-hub-edge-24 (finding hub-edge-029): zeroes the scan counter.
     */
    public static function resetRouteTemplateScanCountForTests(): void
    {
        self::$routeTemplateScanCount = 0;
    }

    /**
     * Metrics template for one recorded request (S-hub-edge-24). A matched
     * route carries its registration-time template (Router stashed it on the
     * hub Request), so the hot path is a zero-cost passthrough; the legacy
     * per-request segment scan below remains ONLY as the fallback for static
     * files and unmatched paths, where no route id exists to key on.
     *
     * @param string|null $stashed Template stashed by the router, or null.
     * @param string $path Raw request path (fallback input).
     *
     * @return string Route template with variable segments collapsed.
     */
    private static function metricsRouteTemplate(?string $stashed, string $path): string
    {
        return $stashed ?? self::routeTemplate($path);
    }

    /**
     * Collapse high-cardinality path segments (numeric ids, UUIDs, long tokens
     * mixing letters and digits) to `{id}` so the per-route metrics table stays
     * bounded. Mirrors the server's HttpHandler::routeTemplate().
     *
     * S-hub-edge-24: matched routes NO LONGER flow through this scan — they
     * ride the registration-time template stashed by
     * {@see \Phlix\Hub\Http\Router::routeMetricsTemplate()} via
     * {@see self::metricsRouteTemplate()}. This remains the fallback for
     * unmatched/static paths only.
     *
     * @param string $path Raw request path.
     *
     * @return string Route template with variable segments collapsed.
     */
    private static function routeTemplate(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }

        $segments = explode('/', $path);
        ++self::$routeTemplateScanCount;
        foreach ($segments as $i => $segment) {
            if ($segment !== '' && self::isVariableSegment($segment)) {
                $segments[$i] = '{id}';
            }
        }

        return implode('/', $segments);
    }

    /**
     * Whether a path segment looks like a variable id (numeric, canonical UUID,
     * or a long token mixing letters and digits) rather than a stable path word
     * such as "api", "v1", or "health".
     *
     * @param string $segment Single path segment.
     *
     * @return bool
     */
    private static function isVariableSegment(string $segment): bool
    {
        if (ctype_digit($segment)) {
            return true;
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment) === 1) {
            return true;
        }

        return strlen($segment) >= 8
            && preg_match('/[A-Za-z]/', $segment) === 1
            && preg_match('/\d/', $segment) === 1;
    }

    /**
     * Resolve the HTTP-channel logger if the container can provide it,
     * returning null when it cannot (e.g. in unit tests with a stub
     * container).
     */
    private function resolveHttpLogger(): ?StructuredLogger
    {
        try {
            /** @var mixed $logger */
            $logger = $this->container->get('logger.' . LogChannels::HTTP);
            return $logger instanceof StructuredLogger ? $logger : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Number of connection NAMES each worker pools (mysql / metrics / txn).
     */
    public const DB_POOL_CONNECTION_NAMES = 3;

    /** Pool size when `DB_POOL_SIZE` is unset or not a positive integer. */
    public const DB_POOL_SIZE_DEFAULT = 8;

    /**
     * Connections the boot ceiling check leaves UNCLAIMED by the pool inside
     * MySQL's `max_connections` (admin sessions, replication, whatever else
     * shares the server). Tune with DB_CEILING_RESERVE.
     */
    public const DB_CEILING_RESERVE_DEFAULT = 10;

    /**
     * Worst-case DB connection demand for the boot ceiling check, or null when
     * the pool is disabled (no ceiling applies). Pure: env values are passed in
     * so the arithmetic and the skip arms are unit-testable (HUB-S17).
     *
     * HUB-ENVBOOL host lockstep: the pool-enabled arm reads through the same
     * estate bool grammar ({@see EnvConfig::boolValue}) as the config's
     * `pool_enabled` limb — BEFORE, the two disagreed for two spellings:
     * `DB_POOL_ENABLED=""` booted the pool ON (HUB-2.1 posture: empty means
     * not-configured, default ON) while this check silently SKIPPED the
     * ceiling, and junk spelled the same way. Now unset/empty/junk all plan
     * the check exactly as the host arms the pool; false words skip on both
     * sides. The raw-injection purity seam (HUB-S17) is preserved — this is
     * the server-sanctioned public raw seam, the shape its own
     * RelayTunnelBoot::envDisables() precedent uses.
     *
     * @param int          $workers  Worker processes that pool connections.
     * @param string|false $poolRaw  Raw `DB_POOL_SIZE` (false = unset).
     * @param string|false $poolOn   Raw `DB_POOL_ENABLED` (false = unset; unset/empty/junk
     *                               honor the pool's ON default — the ceiling check APPLIES).
     *
     * @return array{demand: int, pool_size: int}|null
     */
    public static function dbCeilingDemand(int $workers, string|false $poolRaw, string|false $poolOn): ?array
    {
        if (!EnvConfig::boolValue($poolOn, true, 'DB_POOL_ENABLED')) {
            return null;
        }
        $pool = ($poolRaw === false || (int) $poolRaw < 1) ? self::DB_POOL_SIZE_DEFAULT : (int) $poolRaw;

        return [
            'demand' => $workers * self::DB_POOL_CONNECTION_NAMES * $pool,
            'pool_size' => $pool,
        ];
    }

    /**
     * Boot verdict for the worst-case DB pool demand against MySQL's
     * `max_connections` MINUS a reserve (findings edge-005/edge-032: the
     * arithmetic that used to only LOG now gets an admission answer).
     * Pure, HUB-S17 discipline:
     *
     *  - `max <= 0` (probe failed or the config refused to be read) or
     *    `workers < 1`: no action. An unmeasurable ceiling never blocks
     *    boot — /health reachability while MySQL is down is start.php's
     *    deferred-ConnectionPool::init law and this seam keeps it.
     *  - demand within (max - reserve): passthrough.
     *  - demand over budget with a still-positive fit
     *    (`intdiv(budget, workers x 3 names) >= 1`): CLAMP — the pool
     *    shrinks to the measured headroom.
     *  - budget exhausted even by a one-connection pool: REFUSED — the
     *    boot glue exits instead of arming a pool guaranteed to exhaust
     *    the server under concurrency.
     *
     * The equality law moved with the budget: demand == budget fits,
     * demand == max no longer "warns", it clamps.
     *
     * @return array{pool_size: int, demand: int, clamped: bool, refused: bool}
     */
    public static function dbCeilingPlan(int $workers, int $poolSize, int $max, int $reserve): array
    {
        $demand = $workers * self::DB_POOL_CONNECTION_NAMES * $poolSize;
        /** @var array{pool_size: int, demand: int, clamped: bool, refused: bool} $passthrough */
        $passthrough = ['pool_size' => $poolSize, 'demand' => $demand, 'clamped' => false, 'refused' => false];
        if ($max <= 0 || $workers < 1) {
            return $passthrough;
        }

        $budget = $max - max(0, $reserve);
        if ($demand <= $budget) {
            return $passthrough;
        }

        $fit = $budget <= 0 ? 0 : intdiv($budget, $workers * self::DB_POOL_CONNECTION_NAMES);
        if ($fit < 1) {
            /** @var array{pool_size: int, demand: int, clamped: bool, refused: bool} $refused */
            $refused = ['pool_size' => $poolSize, 'demand' => $demand, 'clamped' => false, 'refused' => true];

            return $refused;
        }

        /** @var array{pool_size: int, demand: int, clamped: bool, refused: bool} $clamped */
        $clamped = [
            'pool_size' => $fit,
            'demand' => $workers * self::DB_POOL_CONNECTION_NAMES * $fit,
            'clamped' => true,
            'refused' => false,
        ];

        return $clamped;
    }

    /**
     * Apply {@see dbCeilingPlan}. A clamp binds through the very channel the
     * pool itself reads — `DB_POOL_SIZE`, picked up by each worker's lazy
     * `include` of config/database.php (the master runs the check pre-fork,
     * so the workers inherit the putenv) — and logs a WARNING. A refusal
     * logs an ERROR and returns the verdict; the boot-admission exit stays
     * with {@see checkDbCeiling} so this seam remains testable.
     *
     * @return array{pool_size: int, demand: int, clamped: bool, refused: bool}
     */
    public static function enforceDbCeiling(int $workers, int $poolSize, int $max, int $reserve): array
    {
        $verdict = self::dbCeilingPlan($workers, $poolSize, $max, $reserve);

        if ($verdict['clamped']) {
            putenv('DB_POOL_SIZE=' . (string) $verdict['pool_size']);
            LoggerFactory::get(LogChannels::RELAY)->warning(
                'DB connection ceiling: pool size clamped to fit MySQL max_connections minus reserve',
                [
                    'workers' => $workers,
                    'from_pool_size' => $poolSize,
                    'pool_size' => $verdict['pool_size'],
                    'demand' => $verdict['demand'],
                    'max_connections' => $max,
                    'reserve' => $reserve,
                ],
            );
        } elseif ($verdict['refused']) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'DB connection ceiling: not even a one-connection pool fits'
                . ' MySQL max_connections minus reserve; refusing to boot',
                [
                    'workers' => $workers,
                    'pool_size' => $poolSize,
                    'demand' => $verdict['demand'],
                    'max_connections' => $max,
                    'reserve' => $reserve,
                ],
            );
        }

        return $verdict;
    }

    /**
     * The :8802 relay mandate seam, as a named pure function (S-tunnel-003 fix
     * wave, review r1 [minor]).
     *
     * boot() inlines this same resolution; it stayed mutation-invisible because
     * nothing executes boot() under test (it forks workers — only the container
     * smoke gate reaches it, and that gate pins the plaintext leg on purpose).
     * Reviewer mutation (b) — flipping the absent-key fallback back to `false`
     * — kept the whole suite green. Extracted verbatim so
     * ApplicationTlsMandateSeamsTest can convict it: an ABSENT key is the ARMED
     * shipped default (the S-tunnel-003 flip), an explicit false pins the
     * opt-out, and the (bool) cast semantics are the original expression's.
     *
     * @param array<string, mixed> $config the parsed `config/server.php` return
     */
    public static function relayRequireTlsFromConfig(array $config): bool
    {
        /** @var mixed $mandate */
        $mandate = $config['relay_require_tls'] ?? true;

        return (bool) $mandate;
    }

    /**
     * The :8803 client-relay mandate seam — same law, same shape as
     * {@see self::relayRequireTlsFromConfig()} (SH-064 surface, S-tunnel-003 flip).
     *
     * @param array<string, mixed> $config
     */
    public static function clientRelayRequireTlsFromConfig(array $config): bool
    {
        /** @var mixed $mandate */
        $mandate = $config['client_relay_require_tls'] ?? true;

        return (bool) $mandate;
    }

    /**
     * The :8804 SyncPlay mandate seam — same law, same shape as
     * {@see self::relayRequireTlsFromConfig()} (SH-064 surface, S-tunnel-003 flip).
     *
     * @param array<string, mixed> $config
     */
    public static function syncplayRequireTlsFromConfig(array $config): bool
    {
        /** @var mixed $mandate */
        $mandate = $config['syncplay_require_tls'] ?? true;

        return (bool) $mandate;
    }

    /**
     * Unclaimed-connections headroom subtracted from `max_connections`
     * before the clamp compares demand. Negative spellings floor to 0: an
     * oversized reserve is a legitimate tightening, a negative one would
     * silently enlarge the pool past the ceiling.
     */
    private static function dbCeilingReserve(): int
    {
        return max(0, EnvConfig::integer('DB_CEILING_RESERVE', self::DB_CEILING_RESERVE_DEFAULT));
    }

    /**
     * Read the server's `max_connections` THROUGH the admission-gated config
     * (finding edge-005): including config/database.php runs its credential
     * policy first, so in a prod posture without the opt-in flag the include
     * THROWS here — the probe then reads nothing, dials nothing and answers
     * 0. The boot check can no longer authenticate with the published
     * `phlix_hub` credentials pair, and it opens no handle of its own driver
     * (AGENTS.md: all DB access through the Workerman MySQL connection).
     *
     * `$dial` is the pure-test seam (same shape as {@see dbCeilingDemand}'s
     * raw arguments): it receives exactly the config-derived credentials and
     * answers with the measured ceiling. Any dial failure answers 0 so an
     * unreachable server never blocks boot.
     *
     * @param (callable(array{
     *     host: string, port: int, user: string, password: string, database: string
     * }): int)|null $dial
     */
    public static function probeDbMaxConnections(mixed $dbConfigPath, ?callable $dial = null): int
    {
        if (!is_string($dbConfigPath) || $dbConfigPath === '' || !is_file($dbConfigPath)) {
            return 0;
        }

        try {
            /**
             * @psalm-suppress UnresolvableInclude the path is a jailed config file
             *         resolved at runtime (estate precedent: same annotation on the
             *         database-config include in ConnectionPool::getConnection()).
             * @var mixed $config
             */
            $config = include $dbConfigPath;
        } catch (Throwable) {
            // The credential admission gate refused to be read (or the file
            // is unreadable): zero credentials, zero dials. This is the
            // prod-posture arm the review demanded be pinned.
            return 0;
        }

        if (!is_array($config)) {
            return 0;
        }
        /** @var mixed $mysql */
        $mysql = $config['mysql'] ?? null;
        if (!is_array($mysql)) {
            return 0;
        }

        /** @var mixed $hostRaw */
        $hostRaw = $mysql['host'] ?? null;
        /** @var mixed $portRaw */
        $portRaw = $mysql['port'] ?? null;
        /** @var mixed $userRaw */
        $userRaw = $mysql['user'] ?? null;
        /** @var mixed $passwordRaw */
        $passwordRaw = $mysql['password'] ?? null;
        /** @var mixed $databaseRaw */
        $databaseRaw = $mysql['database'] ?? null;

        $credentials = [
            'host' => is_string($hostRaw) && $hostRaw !== '' ? $hostRaw : '127.0.0.1',
            'port' => is_int($portRaw) && $portRaw > 0 ? $portRaw : 3306,
            'user' => is_string($userRaw) ? $userRaw : '',
            'password' => is_string($passwordRaw) ? $passwordRaw : '',
            'database' => is_string($databaseRaw) ? $databaseRaw : '',
        ];

        try {
            return $dial === null ? self::dialDbMaxConnections($credentials) : $dial($credentials);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * The production dialer: the estate's sanctioned MySQL connection, whose
     * socket honors `default_socket_timeout` — bound to 2 s for the probe
     * (the old arm's MYSQLI_OPT_CONNECT_TIMEOUT, removed together with the
     * extension handle) and restored either way.
     *
     * @param array{host: string, port: int, user: string, password: string, database: string} $credentials
     */
    private static function dialDbMaxConnections(array $credentials): int
    {
        $previousTimeout = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', '2');

        $connection = null;
        try {
            $connection = new MySQLConnection(
                $credentials['host'],
                $credentials['port'],
                $credentials['user'],
                $credentials['password'],
                $credentials['database'],
            );
            /** @var mixed $rows */
            $rows = $connection->query("SHOW VARIABLES LIKE 'max_connections'");
            if (!is_array($rows)) {
                return 0;
            }
            /** @var mixed $row */
            $row = reset($rows);
            if (!is_array($row)) {
                return 0;
            }
            /** @var mixed $value */
            $value = $row['Value'] ?? null;

            return is_numeric($value) ? (int) $value : 0;
        } finally {
            if ($connection !== null) {
                $connection->closeConnection();
            }
            ini_set('default_socket_timeout', is_string($previousTimeout) ? $previousTimeout : '60');
        }
    }

    /**
     * Boot admission for the DB pool ceiling — replaces the warn-only mysqli
     * probe (findings edge-005/edge-032). Demand planning keeps
     * {@see dbCeilingDemand}'s skip arms verbatim; the ceiling is read
     * through the admission-gated config by {@see probeDbMaxConnections};
     * {@see enforceDbCeiling} clamps what it can and refuses what it must.
     * A refusal EXITS: an armed pool that cannot fit under concurrency is a
     * guaranteed connection-exhaustion storm, not a log line worth booting
     * through (same boot-time doctrine as start.php's writable-dir gate).
     */
    private static function checkDbCeiling(int $workers, mixed $dbConfigPath): void
    {
        $plan = self::dbCeilingDemand($workers, getenv('DB_POOL_SIZE'), getenv('DB_POOL_ENABLED'));
        if ($plan === null) {
            return;
        }

        $reserve = self::dbCeilingReserve();
        $max = self::probeDbMaxConnections($dbConfigPath);
        $verdict = self::enforceDbCeiling($workers, $plan['pool_size'], $max, $reserve);
        if (!$verdict['refused']) {
            return;
        }

        fwrite(
            STDERR,
            sprintf(
                'phlix-hub: refusing to boot - worst-case DB pool demand is %d connections '
                . '(%d workers x %d names x pool %d) against MySQL max_connections=%d minus '
                . "reserve=%d; raise max_connections or lower DB_POOL_SIZE / workers.\n",
                $verdict['demand'],
                $workers,
                self::DB_POOL_CONNECTION_NAMES,
                $plan['pool_size'],
                $max,
                $reserve,
            ),
        );
        exit(1);
    }
}
