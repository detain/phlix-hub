<?php

/**
 * Phlix hub component: Updates.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub\Updates;

use Phlix\Shared\Updates\VersionMarkerFetcherInterface;
use Throwable;
use Workerman\Http\Client;

/**
 * The production {@see VersionMarkerFetcherInterface}: a `workerman/http-client`
 * GET driven entirely by the worker's event loop (S75).
 *
 * ## Why this shape
 *
 * `Client::get($url, $success, $error)` with BOTH callbacks supplied never
 * enters `Client::request()`'s coroutine branch (`!isset($options['success'])
 * && Coroutine::isCoroutine()` — vendor `Client.php:78`). The request is
 * queued, the socket is driven by the Workerman event loop, and the callback
 * fires later on that same loop. So:
 *
 *  - nothing blocks the worker (no `file_get_contents`, no blocking cURL);
 *  - there is NO `inCoroutine()` fork, therefore no arm of this class that
 *    production takes and the test suite cannot;
 *  - the caller never waits on a `Swoole\Coroutine\Channel`, which would be a
 *    hard error outside a coroutine.
 *
 * The {@see Client} is created LAZILY on first fetch and then reused: its
 * constructor builds a connection pool, and one pooled client per hub process
 * is bounded (it is not a per-request object, so it is not a resident-memory
 * leak).
 *
 * ## Fastly fallback
 *
 * `raw.githubusercontent.com` is served from GitHub's Fastly anycast POPs. On
 * the operator host observed 2026-11-05 a read against one POP
 * (185.199.111.133:443) times out: the TCP connection completes but no bytes
 * return within the socket timeout. Workerman's `AsyncTcpConnection`/
 * `ConnectionPool` dials ONLY the first `getaddrinfo` answer, so a single dead
 * POP poisons every fetch regardless of the other three addresses — the marker
 * leg is unrecoverable from that host by retry alone.
 *
 * So a FAILED fetch of a raw-github marker re-issues ONCE against
 * `api.github.com` (`/repos/{owner}/{repo}/contents/{path}?ref={ref}` with
 * `Accept: application/vnd.github.raw`), which lives on GitHub's own
 * `140.82.x` infrastructure — NOT Fastly — and is therefore reachable on the
 * exact path where the raw host is not. The raw-accept response is the bare
 * file bytes, so {@see MAX_BODY_BYTES} and the downstream `MARKER_PATTERN` are
 * unaffected. There is no ladder: one fallback leg, and its failure completes
 * with both messages combined. The ref is taken from the primary URL, so a
 * dev-channel (master) marker stays a master marker.
 *
 * ## Address-family fallback (S-tunnel-046, finding hub-tunnel-031)
 *
 * The Fastly story above is a HOST fallback. The same dead-POP symptom has a
 * narrower shape the host fallback cannot cure: the host is fine, but its
 * FIRST getaddrinfo answer is a black hole (a dead IPv6 route/POP while the A
 * record answers) — and `AsyncTcpConnection`/`ConnectionPool` dial ONLY that
 * first answer, so every fetch dies on every retry. The federation leaf dial
 * ({@see \Phlix\Hub\Federation\FederationPeerManager}, same finding, shared
 * shape) rotates families under a mandate-pinned TLS posture; this fetcher
 * gets the same cure at its own level: when a wired address resolver returns
 * more than one candidate for the URL's host, a transport error re-issues the
 * SAME request against the next candidate pinned as a literal, with the
 * original hostname preserved for TLS identity (`ssl.peer_name` on the
 * rotation client, and the request's Host header) — so a family fallback can
 * never silently downgrade or mis-verify a mandated-TLS fetch (the
 * tunnel-003 security shape). Rotation is BOUNDED: at most
 * {@see MAX_FAMILY_LEGS} pinned legs per URL; exhaustion falls through to the
 * pre-existing host fallback / completion path unchanged. With no resolver
 * wired (every pre-cure construction site) the behavior is byte-for-byte the
 * historical one: first answer only, one host fallback leg.
 *
 * @package Phlix\Hub\Hub\Updates
 * @since   S75 (core update check)
 */
final class AsyncVersionMarkerFetcher implements VersionMarkerFetcherInterface
{
    /**
     * Hard cap on a marker body, in bytes.
     *
     * A `VERSION` file is a handful of bytes; anything larger is a captive
     * portal, an error page, or a redirect body, and must not be parsed or
     * persisted. Applied before {@see CoreUpdateCheckService} ever sees it.
     */
    public const MAX_BODY_BYTES = 256;

    /**
     * Matches a raw-github marker URL and captures its parts.
     *
     * `owner`, `repo` and `ref` never contain a slash on GitHub's raw host;
     * `path` may (e.g. `scripts/install.sh`), so the path group is greedy and
     * the preceding three are bounded by a slash. Scheme `https` and host
     * `raw.githubusercontent.com` are pinned exactly: anything else (an
     * operator mirror, a plain-URL override) fails this match and gets NO
     * fallback leg.
     */
    private const RAW_GITHUB_URL = '#^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/([^/]+)/(.+)$#';

    /**
     * `Accept` value that makes `api.github.com` return the bare file bytes
     * instead of the JSON content envelope, so the fallback body is
     * byte-for-byte what the raw leg would have returned.
     */
    private const GITHUB_RAW_ACCEPT = 'application/vnd.github.raw';

    /**
     * Strict TLS context merged over the vendor pool's default (which is
     * `verify_peer=false`, `verify_peer_name=false`, `allow_self_signed=true`;
     * `ConnectionPool::create()` array_merge()s `options['context']` over it).
     * Same strict-verify law as the federation peer client (HUB-11).
     */
    private const STRICT_TLS_CONTEXT = [
        'ssl' => [
            'verify_peer'       => true,
            'verify_peer_name'  => true,
            'allow_self_signed' => false,
            'SNI_enabled'       => true,
        ],
    ];

    /**
     * S-tunnel-046: hard bound on pinned-address family legs ONE marker URL
     * may dial before the fetch falls through to the pre-existing completion
     * path (host fallback / combined error). The cure exists because the
     * vendored pool dials ONLY the first getaddrinfo answer; the bound
     * exists so a host whose EVERY family is dead cannot spin forever.
     */
    public const MAX_FAMILY_LEGS = 4;

    /**
     * Lazily-created shared HTTP client (one per process) serving the
     * unpinned leg 0. S-tunnel-046 fix r1: this field must NEVER be read as
     * "a client was injected" — fetch() materialises it before any leg
     * runs, so every real dial leaves it non-null.
     */
    private ?Client $client = null;

    /**
     * S-tunnel-046 fix r1: the client injected through the constructor (test
     * doubles), kept SEPARATE from {@see $client} so the rotation path can
     * tell "observable double under test" from "shared production client".
     * The two were conflated, which made the peer_name-pinned rotation
     * client dead code on every real dial.
     */
    private readonly ?Client $injectedClient;

    /**
     * S-tunnel-046: rotation clients keyed by the ORIGINAL hostname — each
     * carries the same strict TLS context PLUS `ssl.peer_name` pinned to
     * that host, because a leg dialed by literal address must still verify
     * the certificate against the configured host (the tunnel-003 posture
     * law, restated for the family fallback: rotating the ADDRESS never
     * changes the TLS IDENTITY). Only a constructor-injected client (tests)
     * replaces them — it serves as the rotation client too, so every leg
     * stays observable on the double. The lazily-materialised shared client
     * never does: it carries no peer_name, and substituting it for a
     * rotation leg mis-verifies the certificate against the fallback IP
     * (r1 major).
     *
     * @var array<string, Client>
     */
    private array $rotationClients = [];

    /**
     * S-tunnel-046: the address-family resolver seam in stored form.
     *
     * @var (\Closure(string): mixed)|null
     */
    private readonly ?\Closure $addressResolver;

    /**
     * @param int               $timeoutSeconds   Socket timeout handed to the client.
     * @param Client|null       $client           Pre-built client (tests inject a double).
     * @param (callable(string): list<string>)|null $addressResolver
     *        S-tunnel-046 seam over the resolver the family fallback dials
     *        through: given a URL HOST, it returns the address candidates in
     *        try order (IPv6 bare, no brackets). Null (every pre-cure site)
     *        keeps the historical first-answer-only dial. Production wires
     *        the shared federation dial resolver (HubServicesProvider).
     */
    public function __construct(
        private readonly int $timeoutSeconds = 10,
        ?Client $client = null,
        ?callable $addressResolver = null,
    ) {
        $this->injectedClient = $client;
        $this->addressResolver = $addressResolver === null
            ? null
            : \Closure::fromCallable($addressResolver);
    }

    /**
     * Issue the non-blocking GET, with one Fastly fallback leg on failure.
     *
     * Every failure mode — a synchronous throw from `parseAddress()`, a
     * transport error, an oversized body — is funnelled into `$onDone`'s error
     * argument, so a caller can rely on exactly one invocation and never has to
     * catch. A throw escaping here would land inside a Workerman timer callback
     * and take the worker's tick with it.
     *
     * A transport error on a raw-github marker re-issues once against
     * `api.github.com` (see the class docblock); the fallback runs through the
     * SAME `$complete`, so the single-shot `$done` latch still bounds the
     * caller to exactly one completion no matter how many legs fire.
     *
     * @param string                                  $url    Absolute http(s) URL of the marker.
     * @param callable(string|null, string|null):void $onDone Completion callback: (body, error).
     *
     * @return void
     */
    #[\Override]
    public function fetch(string $url, callable $onDone): void
    {
        $done = false;
        /** @param string|null $body */
        $complete = static function (?string $body, ?string $error) use (&$done, $onDone): void {
            if ($done) {
                return;
            }
            $done = true;
            $onDone($body, $error);
        };

        try {
            $client = $this->injectedClient ?? ($this->client ??= new Client([
                'timeout' => $this->timeoutSeconds,
                'context' => self::STRICT_TLS_CONTEXT,
            ]));
            $this->requestMarker($client, $url, $complete);
        } catch (Throwable $e) {
            $complete(null, $e->getMessage());
        }
    }

    /**
     * Issue one marker GET. On a transport error whose URL is the raw-github
     * shape, re-issue once against `api.github.com`; any other error completes
     * naming the FIRST leg's failure. A synchronous throw from the fallback
     * leg is folded into the
     * combined error rather than escaping the primary's callback.
     *
     * @param Client                                       $client   The (possibly double) HTTP client.
     * @param string                                       $url      Primary marker URL.
     * @param callable(string|null, string|null):void       $complete Single-shot completion latch.
     */
    private function requestMarker(Client $client, string $url, callable $complete): void
    {
        // S-tunnel-046: the address-family legs this URL may rotate through,
        // in try order AFTER the unpinned first-answer dial. Empty (no
        // resolver, an IP-literal host, a resolver miss) keeps the
        // historical single-shot primary leg byte-for-byte.
        $families = $this->familyRotationAddresses($url);
        $this->requestMarkerLeg($client, $url, $complete, $families, 0, null);
    }

    /**
     * One primary leg of the family rotation (S-tunnel-046).
     *
     * Leg 0 is the historical unpinned dial (the vendor resolves and takes
     * its own first getaddrinfo answer). Legs 1..N pin candidate address k
     * as a URI literal — dialed through a rotation client whose ssl context
     * keeps `peer_name` at the ORIGINAL host, and a Host header carrying
     * the original authority — so the fallback changes the ADDRESS the TCP
     * dial targets, never the TLS identity it verifies (tunnel-003 law).
     * When the rotation is exhausted, the pre-existing api.github.com HOST
     * fallback takes over exactly as before; the combined error names the
     * FIRST leg's failure, the symptom the operator would have seen.
     *
     * @param Client                                        $client
     * @param string                                        $url
     * @param callable(string|null, string|null):void       $complete
     * @param list<string>                                  $families
     * @param int                                           $leg      0 = unpinned, k = families[k-1]
     * @param string|null                                   $firstError
     */
    private function requestMarkerLeg(
        Client $client,
        string $url,
        callable $complete,
        array $families,
        int $leg,
        ?string $firstError,
    ): void {
        $host    = parse_url($url, PHP_URL_HOST);
        $address = $leg > 0 ? ($families[$leg - 1] ?? null) : null;

        if ($address !== null && is_string($host)) {
            $legClient = $this->rotationClient($host);
            $legUrl    = self::pinUrlHost($url, $host, $address);
            $headers   = ['Host' => self::originalAuthority($url, $host)];
        } else {
            $legClient = $client;
            $legUrl    = $url;
            $headers   = [];
        }

        // `request()` rather than `get()`: supplying BOTH callbacks is what
        // keeps Client::request() out of its coroutine-suspending branch
        // (vendor Client.php:78), and the options array carries them
        // without relying on `get()`'s `@param null` signature.
        $legClient->request($legUrl, [
            'method'  => 'GET',
            'headers' => $headers,
            'success' => static function (mixed $response) use ($complete): void {
                // Destructured rather than spread: an argument-unpack against
                // a Closure-typed variable is opaque to static analysis (the
                // parameter list is not related to the unpacked list), so the
                // pair is bound to typed locals and passed positionally.
                [$body, $error] = self::readBody($response);
                $complete($body, $error);
            },
            'error'   => function (mixed $exception) use (
                $client,
                $url,
                $complete,
                $families,
                $leg,
                $firstError,
            ): void {
                $message = self::describe($exception);
                $carried = $firstError ?? $message;

                // Rotate to the next family while one remains (bounded).
                if ($leg < count($families)) {
                    $this->requestMarkerLeg($client, $url, $complete, $families, $leg + 1, $carried);
                    return;
                }

                $fallback = self::apiContentsFallback($url);
                if ($fallback === null) {
                    // Report the FIRST leg's failure, not the last
                    // rotation's: on a mirror URL with a black-holed first
                    // family, the operator's symptom is that first error
                    // (r1 info). With no rotation $carried === $message, so
                    // the historical single-leg shape is unchanged.
                    $complete(null, $carried);
                    return;
                }

                $this->requestFallback($client, $fallback, $carried, $complete);
            },
        ]);
    }

    /**
     * S-tunnel-046: candidate addresses for the URL's host, EXCLUDING the
     * first answer (leg 0 already dials it unpinned), bounded to
     * {@see MAX_FAMILY_LEGS} total legs including leg 0. Fail-quiet: a
     * missing resolver, a non-hostname URL, an IP-literal host, a throw or
     * noise from the resolver all answer [] — the historical single-leg
     * behavior.
     *
     * @return list<string>
     */
    private function familyRotationAddresses(string $url): array
    {
        $resolver = $this->addressResolver;
        if ($resolver === null) {
            return [];
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        try {
            /** @var mixed $raw */
            $raw = $resolver($host);
        } catch (Throwable) {
            return [];
        }

        if (!is_array($raw)) {
            return [];
        }

        $candidates = [];
        /** @var mixed $address — narrowed by the guard below. */
        foreach ($raw as $address) {
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $candidates[] = $address;
            }
        }

        // Leg 0 is the unpinned first-answer dial; candidates[0] models the
        // same address, so rotation starts at candidates[1]. The cap counts
        // leg 0 too: at most MAX_FAMILY_LEGS legs per URL.
        return array_slice($candidates, 1, self::MAX_FAMILY_LEGS - 1);
    }

    /**
     * The rotation client for one original hostname: strict TLS context with
     * `peer_name` pinned to the REAL host, so a literal-address dial still
     * verifies the certificate against the configured identity. Only a
     * constructor-injected client (a test double) serves instead, keeping
     * every leg observable on the double — the shared leg-0 client must
     * NOT, because it carries no peer_name and a leg dialed by literal
     * address would then verify the certificate against the fallback IP.
     * (r1 major: fetch() materialises the shared client before any leg
     * runs, so an `!== null` test on it short-circuited this cure out of
     * every real dial.)
     */
    private function rotationClient(string $host): Client
    {
        $injected = $this->injectedClient;
        if ($injected !== null) {
            return $injected;
        }

        return $this->rotationClients[$host] ??= new Client([
            'timeout' => $this->timeoutSeconds,
            'context' => [
                'ssl' => self::STRICT_TLS_CONTEXT['ssl'] + ['peer_name' => $host],
            ],
        ]);
    }

    /**
     * Swap the host component of a marker URL for a pinned literal (IPv6
     * bracketed per URI grammar); the scheme, port and path ride verbatim.
     */
    private static function pinUrlHost(string $url, string $host, string $address): string
    {
        $pinned = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? '[' . $address . ']'
            : $address;

        $needle = '://' . $host;
        $pos    = strpos($url, $needle);
        if ($pos === false) {
            return $url;
        }

        return substr($url, 0, $pos + 3) . $pinned . substr($url, $pos + strlen($needle));
    }

    /**
     * The original authority (host[:port]) a pinned leg must still present
     * in its Host header — virtual hosting and any server-side identity law
     * keep seeing the configured hostname, not the fallback address.
     */
    private static function originalAuthority(string $url, string $host): string
    {
        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $host . ':' . $port : $host;
    }

    /**
     * The single `api.github.com` fallback leg. A success here is a clean
     * status; an error (transport OR a synchronous throw) completes with both
     * legs' messages combined so the operator sees the primary timeout that
     * triggered the fallback and the reason the backup host also failed.
     *
     * @param Client                                       $client       The (possibly double) HTTP client.
     * @param string                                       $fallbackUrl  Derived api.github.com contents URL.
     * @param string                                       $primaryError  Primary leg's error message.
     * @param callable(string|null, string|null):void       $complete    Single-shot completion latch.
     */
    private function requestFallback(
        Client $client,
        string $fallbackUrl,
        string $primaryError,
        callable $complete,
    ): void {
        $onFallbackError = static function (mixed $exception) use ($complete, $primaryError): void {
            $complete(null, $primaryError . ' (fallback: ' . self::describe($exception) . ')');
        };

        try {
            $client->request($fallbackUrl, [
                'method'  => 'GET',
                'headers' => ['Accept' => self::GITHUB_RAW_ACCEPT],
                'success' => static function (mixed $response) use ($complete): void {
                    [$body, $error] = self::readBody($response);
                    $complete($body, $error);
                },
                'error'   => $onFallbackError,
            ]);
        } catch (Throwable $e) {
            $onFallbackError($e);
        }
    }

    /**
     * Derive the `api.github.com` contents URL for a raw-github marker URL, or
     * null when the URL is not that shape. The ref is carried verbatim from
     * the primary URL so the fallback reads the same branch/tag.
     *
     * @param string $url Primary marker URL.
     *
     * @return string|null The fallback URL, or null if not a raw-github URL.
     */
    private static function apiContentsFallback(string $url): ?string
    {
        if (preg_match(self::RAW_GITHUB_URL, $url, $m) !== 1) {
            return null;
        }

        [$owner, $repo, $ref, $path] = [$m[1], $m[2], $m[3], $m[4]];

        return 'https://api.github.com/repos/' . $owner . '/' . $repo
            . '/contents/' . $path . '?ref=' . $ref;
    }

    /**
     * Normalise a PSR-7-ish response into `[body, error]`.
     *
     * @param mixed $response Whatever the client handed the success callback.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function readBody(mixed $response): array
    {
        if (!is_object($response) || !method_exists($response, 'getBody')) {
            return [null, 'update check: unexpected response object'];
        }

        try {
            /** @var mixed $stream */
            $stream = $response->getBody();
            $body   = is_scalar($stream) || (is_object($stream) && method_exists($stream, '__toString'))
                ? (string) $stream
                : '';
        } catch (Throwable $e) {
            return [null, $e->getMessage()];
        }

        if (strlen($body) > self::MAX_BODY_BYTES) {
            return [null, 'update check: version marker exceeds ' . self::MAX_BODY_BYTES . ' bytes'];
        }

        return [$body, null];
    }

    /**
     * Human-readable description of whatever the error callback received.
     *
     * @param mixed $exception Throwable, string, or anything else.
     */
    private static function describe(mixed $exception): string
    {
        if ($exception instanceof Throwable) {
            return $exception->getMessage();
        }
        if (is_string($exception) && $exception !== '') {
            return $exception;
        }

        return 'update check: version marker fetch failed';
    }
}
