<?php

/**
 * Phlix hub component: Middleware.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http\Middleware;

use JsonException;
use Phlix\Hub\Alexa\AlexaRejectionAuditorInterface;
use Phlix\Hub\Alexa\AsyncCertChainFetcherInterface;
use Phlix\Hub\Alexa\CertChainFetcherInterface;
use Phlix\Hub\Alexa\ChainVerification;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Shared\Support\Json;

/**
 * Amazon Alexa request-signature verification — the security gate for the whole
 * Alexa integration (S90).
 *
 * Every Alexa skill request arrives at a public HTTPS endpoint that anybody on
 * the internet can POST to. Amazon's *only* proof that a body really came from
 * Amazon is a detached RSA signature over the raw request bytes, made with a
 * certificate published under Amazon's own S3 cert host. This middleware is that
 * proof check. Nothing downstream — intent dispatch (S91), account linking
 * (S92), playback push (S93) — has any authentication of its own, so a
 * spoofable check here defeats every layer above it.
 *
 * ## The algorithm, in the order this class runs it
 *
 *  1. Both headers must be present and the body must be non-empty.
 *  2. **Validate `SignatureCertChainUrl` BEFORE fetching it.** See
 *     {@see rejectCertChainUrl()}.
 *  3. Fetch the chain — async on the loop, cached; a cold cache defers.
 *  4. Split the PEM chain, check the leaf is currently valid, check its SAN, and
 *     verify the chain anchors to a trusted root.
 *  5. Verify the signature over the **raw** body bytes.
 *  6. Read the timestamp out of the body and reject anything more than
 *     {@see MAX_TIMESTAMP_SKEW_SECONDS} seconds away from now.
 *
 * ## Why the timestamp check is LAST, not first
 *
 * Amazon's own guidance puts the (cheap) timestamp check early as a DoS
 * shortcut. This class deliberately puts it last, for a verification reason:
 * a "stale timestamp is rejected" test that runs before any crypto proves
 * nothing about the crypto — it passes identically against a middleware whose
 * signature check is deleted. Ordering it last means
 * `testStaleTimestampIsRejectedAfterAValidSignature()` can only reach its
 * assertion by having *passed* the URL check, the chain verification, the SAN
 * check and the signature check first. That is the anti-vacuity proof for the
 * whole suite. The DoS concern it trades away is covered by the chain cache
 * (step 3 does no network I/O on the common path) and belongs, properly, to the
 * route's rate limiter in S91.
 *
 * ## Why the raw body, and only the raw body
 *
 * {@see openssl_verify()} is given `$request->rawBody` — the exact bytes off the
 * wire. Verifying a re-encoded body would accept any payload that is merely
 * *semantically* equal to the signed one: reorder the keys, change the unicode
 * escaping, add whitespace, and decoding then re-encoding the bytes produces a
 * different byte string that would still be "the same request". Step 6 then
 * parses those same already-verified bytes, so the timestamp that is checked is
 * provably the timestamp that Amazon signed.
 *
 * ## Runtime cost: this runs inside a resident worker
 *
 * The cert-chain fetch is network I/O on a Workerman/Swoole worker. It is kept
 * off the worker's blocking path entirely (S-hub-edge-20, curing
 * phlix-hub-edge-022): when the fetcher is async-capable
 * ({@see AsyncCertChainFetcherInterface} — production's
 * {@see \Phlix\Hub\Alexa\CurlCertChainFetcher}, workerman/http-client over the
 * event loop), a cold-cache challenge does NOT wait on the socket. It DEFERS:
 * the caller gets the already-shipped retry frame — a 429 with a bounded,
 * jittered `Retry-After`, the same challenge-answer shape as the S91 limiter
 * posture below — while the fetch completes on a later tick and populates the
 * cache for the retry. While a URL's fetch is in flight it never launches a
 * second one, and no more than {@see CACHE_CAPACITY} fetches may be in flight
 * per worker. A fetcher that only implements the sync contract keeps the old
 * bounded-inline behavior OUTSIDE a coroutine — the legacy path is pinned, not
 * privileged — and inside a live coroutine it is REFUSED outright
 * (S-identity-019, curing hub-identity-022): a blocking syscall on a Swoole
 * worker freezes every coroutine on the process for the fetch's whole timeout
 * window, so the sync leg must never be asked to wait there. The challenge is
 * answered on the existing `ALEXA_CERT_FETCH_FAILED` arm and the wiring fault
 * behind it is logged ONCE per worker — see
 * {@see refuseSyncFetchInCoroutine()}.
 *
 * Mitigations still load-bearing:
 *
 *  - the fetch is bounded by {@see \Phlix\Hub\Alexa\CurlCertChainFetcher}'s
 *    explicit connect AND transfer timeouts (sync leg) and the client's socket
 *    deadline (async leg);
 *  - a *verified* chain is cached per URL in this (singleton) instance, so the
 *    common path does no network I/O at all.
 *
 * The cache is bounded at {@see CACHE_CAPACITY} entries with oldest-first
 * eviction, because the cert URL is attacker-supplied: without a cap, a caller
 * could mint unlimited distinct `/echo.api/…` URLs and grow a resident worker's
 * memory without bound. Only SUCCESSFUL verifications are cached — a failure is
 * never cached, so a transient S3 outage cannot pin a rejection. Cache
 * lifetimes are jittered DOWNWARD ({@see $cacheJitterSeconds}): a worker trusts
 * a chain for at most the configured TTL, and spread expiry instants keep a
 * fleet of workers that cached the same chain from stampeding S3 on the same
 * tick.
 *
 * ## The rate limiter and the auditor live INSIDE the gate (S91)
 *
 * `Phlix\Hub\Http\Router` middleware is BEFORE-only — a middleware returns
 * `?Response` and there is no "after" hook — so an observer of THIS middleware's
 * rejection cannot be a second middleware. A wrapper would have to REPLACE this
 * class on the route's middleware list, and the route suite pins that list by
 * exact class name precisely so the signature gate cannot be swapped out
 * unnoticed. Both S90 deferrals therefore land here:
 *
 *  - **The limiter runs FIRST**, before the `try` and before any verification, so
 *    a flood cannot amplify into one `audit_logs` INSERT per malicious request.
 *    It is keyed `alexa:<trusted client ip>` via
 *    {@see Request::getTrustedClientIp()}, which walks `X-Forwarded-For`
 *    right-to-left past `TRUSTED_PROXIES` hops. Keying on `remoteIp` instead
 *    would bucket the HAProxy front and collapse every caller on earth into one
 *    window.
 *  - **A spent window returns a 429 {@see Response} directly and MUST NOT
 *    throw.** A `RateLimitException` here would be caught by the fail-closed
 *    `catch (\Throwable)` below and silently relabelled as a 400
 *    `ALEXA_VERIFICATION_ERROR` — the caller would never learn to back off.
 *  - **Every rejection is audited** by {@see reject()} through the injected
 *    {@see AlexaRejectionAuditorInterface}.
 *
 * ## Fails closed, everywhere
 *
 * {@see __invoke()} has exactly one `return null` (the allow), reached only by
 * falling off the end of the happy path. Every other exit returns a 400. The
 * whole body is wrapped in `catch (\Throwable)` which also returns a 400, so an
 * unexpected `ValueError` out of ext/openssl cannot become an allow either.
 *
 * @package Phlix\Hub\Http\Middleware
 */
final class AlexaSignatureMiddleware
{
    /**
     * Amazon's documented cert host. Compared with {@see strcasecmp()} for
     * EXACT equality — never `str_contains()`/`str_ends_with()`. A suffix test
     * would accept `evil-s3.amazonaws.com` and `s3.amazonaws.com.evil.test`;
     * this program has already shipped that bug shape once
     * (`/api/v1/media/most-watched2` matching `/api/v1/media/most-watched`).
     */
    public const CERT_HOST = 's3.amazonaws.com';

    /** Amazon's documented cert path prefix (case-sensitive, per Amazon). */
    public const CERT_PATH_PREFIX = '/echo.api/';

    /** The only port Amazon's cert host may be addressed on. */
    public const CERT_PORT = 443;

    /**
     * The DNS SAN entry Amazon's Alexa signing leaf must carry. Matched entry by
     * entry against the parsed `subjectAltName`, never as a substring of the
     * whole extension blob — `DNS:echo-api.amazon.com.evil.test` contains
     * `echo-api.amazon.com`.
     */
    public const ECHO_SAN = 'echo-api.amazon.com';

    /** Amazon's documented replay window, in seconds. */
    public const MAX_TIMESTAMP_SKEW_SECONDS = 150;

    /**
     * The SHA-256 signature header. The legacy `Signature` header is SHA-1 and
     * is deliberately NOT accepted: honouring it would let a caller downgrade
     * the whole gate to a broken hash by choosing which header to send.
     */
    public const SIGNATURE_HEADER = 'Signature-256';

    /** The header carrying the (attacker-supplied) cert chain URL. */
    public const CERT_CHAIN_URL_HEADER = 'SignatureCertChainUrl';

    /** Largest number of verified chains held per worker process. */
    public const CACHE_CAPACITY = 8;

    /** Upper bound on how long a verified chain is reused, in seconds. */
    public const CACHE_TTL_SECONDS = 3600;

    /**
     * Random seconds SUBTRACTED from each cache lifetime (≤). Jitter is
     * downward-only: a worker never trusts a chain for longer than the
     * configured TTL, and spread expiry instants keep every worker that cached
     * the same chain from re-fetching on one tick. 60 against a 3600 TTL is
     * <2 % extra fetch load, a full minute of de-synchronisation.
     */
    public const DEFAULT_CACHE_JITTER_SECONDS = 60;

    /**
     * Base `Retry-After` for a cold-cache async challenge: the transport's 5 s
     * socket deadline plus a second of grace, so a retry arrives after the
     * fetch could have settled. Jittered up to
     * {@see DEFER_RETRY_AFTER_JITTER_SECONDS} so a storm against one cold URL
     * does not retry in lockstep.
     */
    public const DEFER_RETRY_AFTER_SECONDS = 6;

    /** Extra random seconds on a deferral's `Retry-After` (retry-storm spread). */
    public const DEFER_RETRY_AFTER_JITTER_SECONDS = 2;

    /**
     * Prefix of the rate-limit bucket key (S91). The remainder is the TRUSTED
     * client IP, so the surface has its own namespace inside a limiter store that
     * other surfaces may share.
     */
    public const RATE_LIMIT_KEY_PREFIX = 'alexa:';

    /**
     * Ceiling on the number of characters of an UNVERIFIED `request.requestId`
     * that reaches the audit row.
     *
     * The id is read out of a body whose signature has just been REJECTED, so it
     * is attacker-controlled. It is parameterised into the INSERT and never
     * concatenated, so it is not an injection sink; the cap exists because an
     * unbounded field would let a caller write a megabyte per rejection into
     * `audit_logs.context_json`.
     */
    public const MAX_AUDITED_REQUEST_ID_CHARS = 128;

    /**
     * S-identity-017 (finding hub-identity-020): hub-private audit reason
     * token for an over-nested body — nesting beyond the shared inbound-depth
     * ceiling ({@see Json::MAX_INBOUND_DEPTH}). The seam RETHROWS that class
     * instead of collapsing it into the malformed-input null, and this gate
     * answers it on the EXISTING registered arm (the contracts error registry
     * is FROZEN in-lane — SH-050's precedent), with this token in the
     * log/audit-only detail so an operator can tell a hostile-deep document
     * apart from an honest typo. Promoting it to a shared enum case is
     * owner-gated (identity-015's `refresh_legacy_sid_missing` stayed a
     * hub-side private const the same way).
     */
    private const string AUDIT_REASON_OVER_NESTED_BODY = 'alexa_body_over_nested';

    /**
     * Legacy SCREAMING rejection literal → registered dotted wire code.
     *
     * The registry ({@see https://github.com/detain/phlix-contracts contracts
     * v0.5.1, `alexa` domain}) sanctions flipping this surface's code channel
     * from the `ALEXA_*` literals to the dotted `alexa.*` forward form, and
     * parking each legacy literal byte-identical in the `error` TEXT field for
     * clients that still string-match it — the same dual-placement shape the
     * enrollment gates took in the #318 emit-wave ({@see
     * \Phlix\Hub\Http\Controllers\ServerClaimController::claim()}).
     *
     * Keys are every `ALEXA_*` literal this class and {@see
     * \Phlix\Hub\Alexa\ChainVerification} can hand to {@see reject()}; an
     * unmapped code throws (fail-fast) and is still refused, because the throw
     * lands in {@see __invoke()}'s fail-closed `catch`. The pair set, its
     * dotted-membership in the registry fixture, and the source-literal⊆keys
     * anti-drift invariant are pinned by
     * {@see \Phlix\Hub\Tests\Unit\Http\Middleware\AlexaRejectionCodeMapLawTest}
     * — the wire-law scan cannot see this channel because {@see reject()}
     * receives the code through a variable.
     *
     * Log and audit rows deliberately keep the SCREAMING form: it is the
     * operator vocabulary and the historical audit record's value space.
     *
     * @var array<string, string>
     */
    public const REJECTION_CODE_MAP = [
        'ALEXA_VERIFICATION_ERROR' => 'alexa.verification_error',
        'ALEXA_MISSING_CERT_CHAIN_URL' => 'alexa.missing_cert_chain_url',
        'ALEXA_MISSING_SIGNATURE_HEADER' => 'alexa.missing_signature_header',
        'ALEXA_EMPTY_BODY' => 'alexa.empty_body',
        'ALEXA_CERT_URL_REJECTED' => 'alexa.cert_url_rejected',
        'ALEXA_CERT_FETCH_FAILED' => 'alexa.cert_fetch_failed',
        'ALEXA_CERT_CHAIN_MALFORMED' => 'alexa.cert_chain_malformed',
        'ALEXA_SIGNATURE_INVALID' => 'alexa.signature_invalid',
        'ALEXA_CERT_EXPIRED' => 'alexa.cert_expired',
        'ALEXA_CERT_SAN_MISMATCH' => 'alexa.cert_san_mismatch',
        'ALEXA_CERT_CHAIN_UNTRUSTED' => 'alexa.cert_chain_untrusted',
        'ALEXA_TIMESTAMP_MALFORMED' => 'alexa.timestamp_malformed',
        'ALEXA_TIMESTAMP_MISSING' => 'alexa.timestamp_missing',
        'ALEXA_TIMESTAMP_STALE' => 'alexa.timestamp_stale',
    ];

    /**
     * Verified chains, keyed by the validated cert URL, in insertion order so
     * `array_key_first()` names the eviction victim.
     *
     * @var array<string, array{publicKeyPem: string, validUntil: int}>
     */
    private array $verifiedChains = [];

    /**
     * Cert URLs with an async fetch IN FLIGHT, keyed by URL. While a fetch for
     * a URL is outstanding, further challenges for it DEFER (429 + jittered
     * `Retry-After`) without starting a second one — collapse — and no more
     * than {@see CACHE_CAPACITY} fetches may be outstanding at once, so an
     * attacker varying the URL cannot pile unbounded sockets onto the worker.
     * A completion callback (or a throwing `startFetch`) clears the entry.
     *
     * @var array<string, true>
     */
    private array $pendingFetches = [];

    /**
     * S-identity-019 (hub-identity-022): whether the sync-fetch-under-coroutine
     * wiring fault has been shouted about yet. The middleware is a per-worker
     * singleton (pinned by `AlexaSignatureMiddlewareWiringTest`), so this is
     * once per worker: the REFUSAL repeats on every request, the error log does
     * not.
     */
    private bool $syncFetchRefusalLogged = false;

    /**
     * ⚠ The two S91 parameters are inserted BEFORE the optional ones. Appending
     * them after `$caBundlePaths` would make a REQUIRED parameter follow an
     * OPTIONAL one, which PHP 8.3 deprecates.
     *
     * @param CertChainFetcherInterface     $fetcher     Bounded chain fetcher.
     * @param StructuredLogger              $logger      Rejections are logged here.
     * @param RateLimiterInterface          $rateLimiter Per-worker IP-keyed limiter
     *        for this surface ({@see \Phlix\Hub\Common\RateLimit\RateLimitProfiles::ALEXA}).
     *        Hit on EVERY request, before verification.
     * @param AlexaRejectionAuditorInterface $auditor    Records each rejection to
     *        `audit_logs` + the log channel. Runs AFTER the limiter, so a flood is
     *        not a write amplifier.
     * @param list<string>                  $caBundlePaths CA files/dirs trusted as
     *        chain anchors. Production passes `[]`, which means "the system
     *        trust store"; tests pass their own generated root so the chain
     *        verification can be exercised without Amazon's private key.
     * @param int                           $cacheTtlSeconds How long a verified
     *        chain may be reused. Lowering it only costs fetches; it can never
     *        weaken a verdict, because every cache hit is re-checked against the
     *        leaf's own `notAfter` as well.
     * @param string|null $applicationId The skill's `amzn1.ask.skill.*` id this
     *        hub belongs to (config `alexa_application_id` / env
     *        HUB_ALEXA_APPLICATION_ID, SH-050). A verified request whose envelope
     *        carries ANY OTHER application id — or none — is rejected: the
     *        signature only proves the request came from Amazon, not that it was
     *        addressed to THIS skill, so any developer linking their own skill to
     *        this endpoint's URL could otherwise drive it. Null means
     *        unconfigured; {@see $unconfiguredIsRejection} decides the verdict.
     * @param bool $unconfiguredIsRejection Production posture for a null
     *        {@see $applicationId}: reject (what the container wires outside
     *        dev/test) rather than skip. The middleware's own default is false so
     *        every pre-existing construction keeps exact behaviour — the
     *        provider, not the default, carries the fail-closed law.
     * @param int $cacheJitterSeconds Random seconds SUBTRACTED from each cached
     *        chain's reuse window (S-hub-edge-20, "keep cache + jitter"): TTL
     *        minus `random_int(0, min(ttl, jitter))`. Downward-only, so the TTL
     *        stays an upper bound on trust; the point is de-synchronising expiry
     *        instants across workers. 0 disables jitter (deterministic tests).
     */
    public function __construct(
        private readonly CertChainFetcherInterface $fetcher,
        private readonly StructuredLogger $logger,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly AlexaRejectionAuditorInterface $auditor,
        private readonly array $caBundlePaths = [],
        private readonly int $cacheTtlSeconds = self::CACHE_TTL_SECONDS,
        private readonly ?string $applicationId = null,
        private readonly bool $unconfiguredIsRejection = false,
        private readonly int $cacheJitterSeconds = self::DEFAULT_CACHE_JITTER_SECONDS,
    ) {
    }

    /**
     * Run the gate. Returns null to continue routing, a 429 when the caller's
     * window is spent, or a 400 {@see Response} to short-circuit.
     *
     * The limiter is deliberately OUTSIDE the `try`: see the class docblock —
     * a throw here would be caught below and demoted to a 400.
     */
    public function __invoke(Request $request): ?Response
    {
        $state = $this->rateLimiter->hit(
            self::RATE_LIMIT_KEY_PREFIX . $request->getTrustedClientIp(),
        );
        if ($state->limited) {
            return Response::rateLimited($state->retryAfter(time()));
        }

        try {
            return $this->verify($request);
        } catch (\Throwable $e) {
            // Fail closed. An unexpected throw is a rejection, never an allow.
            return $this->reject($request, 'ALEXA_VERIFICATION_ERROR', $e->getMessage());
        }
    }

    /**
     * The verification pipeline. Split out of {@see __invoke()} so the
     * fail-closed `catch` wraps EVERY branch below, including the ones that call
     * into ext/openssl.
     */
    private function verify(Request $request): ?Response
    {
        $certChainUrl = $request->getHeader(self::CERT_CHAIN_URL_HEADER);
        if ($certChainUrl === null || $certChainUrl === '') {
            return $this->reject($request, 'ALEXA_MISSING_CERT_CHAIN_URL');
        }

        $signatureHeader = $request->getHeader(self::SIGNATURE_HEADER);
        if ($signatureHeader === null || $signatureHeader === '') {
            return $this->reject($request, 'ALEXA_MISSING_SIGNATURE_HEADER');
        }

        $rawBody = $request->rawBody;
        if ($rawBody === '') {
            return $this->reject($request, 'ALEXA_EMPTY_BODY');
        }

        // (2) SSRF gate — runs BEFORE the fetcher is ever touched.
        $urlProblem = $this->rejectCertChainUrl($certChainUrl);
        if ($urlProblem !== null) {
            return $this->reject($request, 'ALEXA_CERT_URL_REJECTED', $urlProblem);
        }

        // (3)+(4) Cached, verified leaf public key. A null is the async
        // deferral signal (S-hub-edge-20): the chain is being fetched on the
        // event loop, so the challenge is answered with the ALREADY-SHIPPED
        // retry frame — a 429 + jittered `Retry-After`, the same semantics the
        // limiter below uses — instead of blocking the worker on the socket.
        // It is deliberately NOT a reject(): it is not a security verdict, no
        // new wire literal is minted, and nothing is audited (the limiter does
        // not audit either).
        $verification = $this->cachedVerification($certChainUrl);
        if ($verification === null) {
            return Response::rateLimited($this->deferRetryAfterSeconds());
        }
        if (!$verification->isVerified()) {
            return $this->reject($request, $verification->errorCode(), $verification->detail());
        }

        // (5) Signature over the RAW bytes.
        $signature = base64_decode($signatureHeader, true);
        if ($signature === false || $signature === '') {
            return $this->reject($request, 'ALEXA_SIGNATURE_INVALID', 'signature is not base64');
        }

        $publicKey = openssl_pkey_get_public($verification->publicKeyPem());
        if ($publicKey === false) {
            return $this->reject($request, 'ALEXA_CERT_CHAIN_MALFORMED', 'leaf public key unreadable');
        }

        if (openssl_verify($rawBody, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            return $this->reject($request, 'ALEXA_SIGNATURE_INVALID', 'body signature did not verify');
        }

        // (6) Replay window, read from the bytes just verified.
        $timestampProblem = $this->rejectTimestamp($request, $rawBody);
        if ($timestampProblem !== null) {
            return $timestampProblem;
        }

        // (7) SH-050: skill identity, from the same verified bytes. Last arm,
        // because everything it reads has only just become trustworthy.
        return $this->rejectApplicationId($request, $rawBody);
    }

    /**
     * Validate the caller-supplied cert chain URL against Amazon's documented
     * rules. Returns a human-readable reason to reject, or null to accept.
     *
     * This is an SSRF sink: whatever survives this method is a URL the hub's own
     * worker will then request. The checks, in Amazon's documented order plus
     * three hardening rules of our own:
     *
     * | rule                       | rejects                                    |
     * | -------------------------- | ------------------------------------------ |
     * | scheme is https            | `http://`, `file://`, `gopher://`          |
     * | host EXACTLY the cert host | `evil-s3.amazonaws.com`, `s3.amazonaws.com.evil.test` |
     * | explicit port is 443       | `https://s3.amazonaws.com:8443/echo.api/x` |
     * | no userinfo (ours)         | `https://evil@s3.amazonaws.com/echo.api/x` |
     * | no query/fragment (ours)   | cache-busting cert-URL variants            |
     * | path already CANONICAL (ours) | `/echo.api/../evil`, `//echo.api/x`,
     *                                `/echo.api/./x`, `/evil/../echo.api/x`   |
     * | no percent-encoding (ours) | `/echo.api/%2e%2e/evil`                    |
     * | path starts with prefix    | `/other/echo-api-cert.pem`                 |
     *
     * The canonical-form rule is stated as "the path must ALREADY equal its
     * normalised form", not "normalise it and then prefix-check". Both catch
     * `/echo.api/../evil`, but only the former also catches `//echo.api/x`,
     * whose normalised form *does* start with the prefix while the bytes sent to
     * S3 name a different object. Requiring canonicality means there is exactly
     * one spelling of any acceptable URL, so the cache key and the fetched
     * object cannot disagree.
     *
     * @return string|null Reason to reject, or null when the URL is acceptable.
     */
    private function rejectCertChainUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return 'unparseable url';
        }

        $scheme = $parts['scheme'] ?? null;
        if (!is_string($scheme) || strcasecmp($scheme, 'https') !== 0) {
            return 'scheme is not https';
        }

        $host = $parts['host'] ?? null;
        if (!is_string($host) || strcasecmp($host, self::CERT_HOST) !== 0) {
            return 'host is not ' . self::CERT_HOST;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'url carries userinfo';
        }

        $port = $parts['port'] ?? null;
        if ($port !== null && $port !== self::CERT_PORT) {
            return 'explicit port is not ' . self::CERT_PORT;
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            return 'url carries a query string or fragment';
        }

        $path = $parts['path'] ?? null;
        if (!is_string($path) || $path === '') {
            return 'url has no path';
        }

        if (str_contains($path, '%')) {
            return 'path is percent-encoded';
        }

        if (str_contains($path, '\\')) {
            return 'path contains a backslash';
        }

        if ($path !== self::canonicalisePath($path)) {
            return 'path is not in canonical form';
        }

        if (!str_starts_with($path, self::CERT_PATH_PREFIX)) {
            return 'path does not start with ' . self::CERT_PATH_PREFIX;
        }

        return null;
    }

    /**
     * Resolve a URL path's `.` / `..` / empty segments.
     *
     * Used only for the equality test in {@see rejectCertChainUrl()} — the
     * result is never fetched, so a path that needed normalising is rejected
     * rather than silently rewritten.
     */
    private static function canonicalisePath(string $path): string
    {
        $resolved = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($resolved);
                continue;
            }
            $resolved[] = $segment;
        }

        return '/' . implode('/', $resolved);
    }

    /**
     * Return the verification result for `$url`, fetching and verifying the
     * chain on a cache miss.
     *
     * `null` means DEFERRED: with an async-capable fetcher the chain is in
     * flight on the event loop and the caller must answer the challenge with
     * the retry frame rather than wait for I/O. A REJECTED result (non-null,
     * not verified) remains a definitive security verdict and still produces
     * the 400 path.
     *
     * Since S-identity-019 the sync leg is refused outright while a Swoole
     * coroutine is live — see {@see refuseSyncFetchInCoroutine()} — so a
     * sync-only fetcher can no longer stall the whole worker on a cold cache.
     */
    private function cachedVerification(string $url): ?ChainVerification
    {
        $now = time();

        $cached = $this->verifiedChains[$url] ?? null;
        if ($cached !== null) {
            if ($cached['validUntil'] > $now) {
                return ChainVerification::verified($cached['publicKeyPem'], $cached['validUntil']);
            }
            // Expired entry: drop it and re-verify from scratch rather than
            // extending trust in a leaf that may since have been rotated.
            unset($this->verifiedChains[$url]);
        }

        $fetcher = $this->fetcher;
        if ($fetcher instanceof AsyncCertChainFetcherInterface) {
            // Production leg: never wait on the socket (S-hub-edge-20).
            return $this->asyncVerification($fetcher, $url, $now);
        }

        // S-identity-019 (hub-identity-022): a sync-only fetcher must never be
        // asked to wait INSIDE a live coroutine. The hub's HTTP workers run on
        // the Swoole event loop, and a plain https fetch there is a blocking
        // syscall that freezes EVERY coroutine on the process for the fetch's
        // whole timeout window — the exact whole-worker stall S-hub-edge-20
        // moved the production fetch off the request path to prevent. Refuse
        // on the already-registered ALEXA_CERT_FETCH_FAILED arm instead.
        if (self::coroutineContextLive()) {
            return $this->refuseSyncFetchInCoroutine();
        }

        $pem = $fetcher->fetch($url);
        if ($pem === null) {
            return ChainVerification::rejected('ALEXA_CERT_FETCH_FAILED', 'chain could not be retrieved');
        }

        $verified = $this->verifyChain($pem, $now);
        if (!$verified->isVerified()) {
            return $verified;
        }

        $this->storeVerified($url, $verified);

        return $verified;
    }

    /**
     * Is a Swoole coroutine live in this process right now?
     *
     * True only inside a running coroutine (`getCid() > 0`): under plain
     * PHPUnit, CLI scripts and a non-Swoole event loop this answers false, so
     * the pinned legacy sync behaviour keeps running wherever a blocking call
     * stalls nothing but its own process.
     *
     * @psalm-suppress RedundantCondition,TypeDoesNotContainType
     *   ext-swoole's reflected `getCid()` return type is `int`, so Psalm (which
     *   loads swoole in CI) treats the `is_int()` guard as redundant — but
     *   PHPStan runs WITHOUT swoole, sees the call as `mixed`, and REQUIRES the
     *   guard to narrow it. Same split-toolchain trap as
     *   {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection::currentCoroutineId()}.
     */
    private static function coroutineContextLive(): bool
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            return false;
        }

        $cid = \Swoole\Coroutine::getCid();

        return is_int($cid) && $cid > 0;
    }

    /**
     * S-identity-019 (hub-identity-022): the sync-fetch branch under a live
     * coroutine is a WIRING fault, and this method renders its verdict.
     *
     * The refusal reuses {@see ALEXA_CERT_FETCH_FAILED} — an already-registered
     * wire code, so the contracts registry gains nothing, the fail-closed 400 +
     * audit path is the existing one, and no caller can mistake the refusal for
     * an allow. The blocking call is never made.
     *
     * The fault is logged at `error` exactly ONCE per worker (this class is a
     * per-worker singleton): a future provider edit that swaps in a sync-only
     * fetcher then fails LOUD at boot through the provider's own guard, and if
     * anything bypasses that guard the middleware refuses every affected
     * request and shouts about it once — the stall cannot recur silently.
     */
    private function refuseSyncFetchInCoroutine(): ChainVerification
    {
        if (!$this->syncFetchRefusalLogged) {
            $this->syncFetchRefusalLogged = true;
            $this->logger->error(
                'Alexa cert-chain fetcher is sync-only but a coroutine context is live; '
                . 'refusing the blocking fetch on every request (S-identity-019)',
                ['fetcher' => get_class($this->fetcher)],
            );
        }

        return ChainVerification::rejected(
            'ALEXA_CERT_FETCH_FAILED',
            'sync-only cert fetcher refused under a coroutine context',
        );
    }

    /**
     * Cold-cache verification against an async-capable fetcher.
     *
     * Returns the verification result when the fetch completed inline — the
     * documented seam every test double uses, and the shape a non-looping
     * context can produce, including an immediate failure — and `null` (defer)
     * when the fetch is still in flight at the moment the request is answered,
     * which is the normal production case for a real network round-trip.
     * Either way the worker performed ZERO blocking I/O to find out.
     *
     * Collapse and cap, per the `$pendingFetches` docblock: a URL already in
     * flight never starts a second fetch, and a full pending set defers new
     * URLs without fetching them. Deferral is NOT audited and mints no wire
     * literal — it reuses the limiter's already-shipped 429 frame.
     *
     * A `startFetch()` that THROWS breaks its exactly-once contract, so the
     * pending slot is cleared before the exception propagates to
     * {@see __invoke()}'s fail-closed catch: a broken fetcher can neither strand
     * the URL in permanent deferral nor hide behind a stale pending entry.
     */
    private function asyncVerification(
        AsyncCertChainFetcherInterface $fetcher,
        string $url,
        int $now,
    ): ?ChainVerification {
        if (isset($this->pendingFetches[$url]) || count($this->pendingFetches) >= self::CACHE_CAPACITY) {
            return null;
        }

        $settled = null;
        $completed = false;

        $onComplete = function (?string $pem) use ($url, $now, &$settled, &$completed): void {
            // Single-shot by contract, but the pending-slot clear is guarded by
            // isset so a (contract-breaking) second completion cannot corrupt
            // a fresher entry that replaced this one.
            if (isset($this->pendingFetches[$url])) {
                unset($this->pendingFetches[$url]);
            }
            $completed = true;

            if ($pem === null) {
                $settled = ChainVerification::rejected(
                    'ALEXA_CERT_FETCH_FAILED',
                    'chain could not be retrieved',
                );

                return;
            }

            $verified = $this->verifyChain($pem, $now);
            if ($verified->isVerified()) {
                $this->storeVerified($url, $verified);
            }
            $settled = $verified;
        };

        $this->pendingFetches[$url] = true;
        try {
            $fetcher->startFetch($url, $onComplete);
        } catch (\Throwable $e) {
            unset($this->pendingFetches[$url]);
            throw $e;
        }

        return $completed ? $settled : null;
    }

    /**
     * Store a verified chain, enforcing the cache law: an insertion into a full
     * cache evicts the oldest entry first, and only SUCCESSFUL verifications
     * ever reach this method — a failure is never cached, so a transient S3
     * outage cannot pin a rejection.
     */
    private function storeVerified(string $url, ChainVerification $verified): void
    {
        while (count($this->verifiedChains) >= self::CACHE_CAPACITY) {
            $oldest = array_key_first($this->verifiedChains);
            if ($oldest === null) {
                break;
            }
            unset($this->verifiedChains[$oldest]);
        }

        $this->verifiedChains[$url] = [
            'publicKeyPem' => $verified->publicKeyPem(),
            'validUntil' => $verified->validUntil(),
        ];
    }

    /**
     * End of the cache window for a chain verified at `$now`: TTL minus jitter.
     *
     * The jitter is SUBTRACTED, never added — every worker keeps trusting a
     * verified leaf for AT MOST the configured TTL (existing cache law intact),
     * while the random component spreads re-fetch instants across workers and
     * ticks so a shared chain does not expire everywhere at once.
     */
    private function cacheWindowEnd(int $now): int
    {
        if ($this->cacheJitterSeconds <= 0 || $this->cacheTtlSeconds <= 0) {
            return $now + $this->cacheTtlSeconds;
        }

        $jitter = random_int(0, min($this->cacheTtlSeconds, $this->cacheJitterSeconds));

        return $now + max(0, $this->cacheTtlSeconds - $jitter);
    }

    /**
     * `Retry-After` for a deferred cold-cache challenge: bounded by the
     * transport's own deadline plus jitter to spread retry storms.
     */
    private function deferRetryAfterSeconds(): int
    {
        return self::DEFER_RETRY_AFTER_SECONDS
            + random_int(0, self::DEFER_RETRY_AFTER_JITTER_SECONDS);
    }

    /**
     * Verify a fetched PEM chain: leaf currently valid, leaf SAN carries
     * Amazon's Echo name, and the chain anchors to a trusted root.
     *
     * "A chain that merely parses is not a verified chain" — so the anchoring is
     * done by {@see openssl_x509_checkpurpose()}, which walks leaf → supplied
     * intermediates → configured trust store and fails if the walk does not end
     * at a root the host actually trusts. Passing the intermediates as
     * *untrusted* material is what makes them usable as path-building hints
     * without making them trust anchors: a caller cannot bless its own leaf by
     * appending a self-signed CA to the chain it serves.
     *
     * @param string $pem Raw fetched chain.
     * @param int    $now Unix time to judge validity at.
     */
    private function verifyChain(string $pem, int $now): ChainVerification
    {
        $chain = self::splitPemChain($pem);
        if ($chain === []) {
            return ChainVerification::rejected('ALEXA_CERT_CHAIN_MALFORMED', 'no PEM certificate blocks found');
        }

        $leaf = $chain[0];
        $parsed = openssl_x509_parse($leaf);
        if (!is_array($parsed)) {
            return ChainVerification::rejected('ALEXA_CERT_CHAIN_MALFORMED', 'leaf certificate did not parse');
        }

        $validFrom = $parsed['validFrom_time_t'] ?? null;
        $validTo = $parsed['validTo_time_t'] ?? null;
        if (!is_int($validFrom) || !is_int($validTo)) {
            return ChainVerification::rejected(
                'ALEXA_CERT_CHAIN_MALFORMED',
                'leaf certificate has no validity window',
            );
        }
        if ($now < $validFrom || $now > $validTo) {
            return ChainVerification::rejected(
                'ALEXA_CERT_EXPIRED',
                'leaf certificate is not valid at this time',
            );
        }

        if (!self::leafHasEchoSan($parsed)) {
            return ChainVerification::rejected(
                'ALEXA_CERT_SAN_MISMATCH',
                'leaf SAN does not carry ' . self::ECHO_SAN,
            );
        }

        if (!$this->chainAnchorsToTrustedRoot($leaf, array_slice($chain, 1))) {
            return ChainVerification::rejected(
                'ALEXA_CERT_CHAIN_UNTRUSTED',
                'chain does not anchor to a trusted root',
            );
        }

        $publicKey = openssl_pkey_get_public($leaf);
        if ($publicKey === false) {
            return ChainVerification::rejected('ALEXA_CERT_CHAIN_MALFORMED', 'leaf public key unreadable');
        }

        $exported = openssl_pkey_get_details($publicKey);
        if (!is_array($exported) || !isset($exported['key']) || !is_string($exported['key'])) {
            return ChainVerification::rejected(
                'ALEXA_CERT_CHAIN_MALFORMED',
                'leaf public key could not be exported',
            );
        }

        return ChainVerification::verified($exported['key'], min($validTo, $this->cacheWindowEnd($now)));
    }

    /**
     * Split a PEM bundle into its certificate blocks, leaf first.
     *
     * The character class is deliberately restricted to base64 and whitespace
     * rather than `.*?` with `/s`, so arbitrary bytes cannot ride along inside a
     * block that ext/openssl might read differently from this regex.
     *
     * @return list<string>
     */
    private static function splitPemChain(string $pem): array
    {
        $pattern = '/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/';
        $count = preg_match_all($pattern, $pem, $matches);
        if (!is_int($count) || $count < 1) {
            return [];
        }

        return $matches[0];
    }

    /**
     * Does the parsed leaf carry Amazon's Echo DNS SAN?
     *
     * Each `subjectAltName` entry is split off and compared for EXACT equality
     * (case-insensitively, as DNS names are). Comparing against the whole
     * extension string with `str_contains()` would accept a certificate whose
     * SAN is `DNS:echo-api.amazon.com.attacker.test`.
     *
     * @param array<array-key, mixed> $parsed Output of {@see openssl_x509_parse()}.
     */
    private static function leafHasEchoSan(array $parsed): bool
    {
        $extensions = $parsed['extensions'] ?? null;
        if (!is_array($extensions)) {
            return false;
        }

        $san = $extensions['subjectAltName'] ?? null;
        if (!is_string($san) || $san === '') {
            return false;
        }

        foreach (explode(',', $san) as $entry) {
            $entry = trim($entry);
            if (!str_starts_with($entry, 'DNS:')) {
                continue;
            }
            if (strcasecmp(substr($entry, 4), self::ECHO_SAN) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify that `$leaf` chains to a trusted root, using `$intermediates` as
     * untrusted path-building material.
     *
     * ext/openssl only accepts untrusted certificates as a FILE, so the
     * intermediates are written to a private temp file for the duration of the
     * call and unlinked in a `finally`. This happens on a cache MISS only.
     *
     * @param string       $leaf          Leaf certificate PEM.
     * @param list<string> $intermediates Remaining chain PEMs.
     */
    private function chainAnchorsToTrustedRoot(string $leaf, array $intermediates): bool
    {
        $untrustedFile = null;

        try {
            if ($intermediates !== []) {
                $candidate = tempnam(sys_get_temp_dir(), 'phlix-alexa-chain-');
                if ($candidate === false) {
                    return false;
                }
                $untrustedFile = $candidate;
                if (file_put_contents($untrustedFile, implode("\n", $intermediates) . "\n") === false) {
                    return false;
                }
            }

            return openssl_x509_checkpurpose(
                $leaf,
                X509_PURPOSE_ANY,
                $this->caBundlePaths,
                $untrustedFile,
            ) === true;
        } finally {
            if ($untrustedFile !== null) {
                @unlink($untrustedFile);
            }
        }
    }

    /**
     * Enforce the replay window against the timestamp inside the
     * already-signature-verified body.
     *
     * A missing or malformed timestamp REJECTS — it is never skipped. Skipping
     * would mean a request that simply omits `request.timestamp` bypasses the
     * replay window entirely, which is the whole point of the check.
     *
     * Timestamps are matched against a strict ISO-8601 pattern before being
     * handed to {@see \DateTimeImmutable}, because that constructor is a
     * *relative* date parser too: `new DateTimeImmutable('')` and
     * `new DateTimeImmutable('now')` both succeed and both evaluate to the
     * current time, so an unvalidated string is a free pass through this check.
     *
     * Skew is compared with {@see abs()}: a timestamp far in the FUTURE is
     * rejected as well, since otherwise a captured request could be replayed
     * indefinitely by dating it forward.
     *
     * S-identity-017: the body is read through the shared depth-capped
     * {@see Json::decodeInbound()} seam. Malformed bytes keep the seam's
     * documented null arm and the existing MALFORMED verdict verbatim; depth
     * exhaustion is the structural class and is refused on the same
     * registered arm with the hub-private {@see AUDIT_REASON_OVER_NESTED_BODY}
     * token in the log/audit detail — logged, and tellable apart from a typo,
     * never a silent null collapse.
     *
     * @return Response|null A 400 to reject, or null to allow the request through.
     */
    private function rejectTimestamp(Request $request, string $verifiedRawBody): ?Response
    {
        try {
            /** @var mixed $decoded */
            $decoded = Json::decodeInbound($verifiedRawBody, Json::MAX_INBOUND_DEPTH);
        } catch (JsonException) {
            // Depth exhaustion, not a syntax error: refuse on the existing
            // registered arm (SH-050 shape — the client-visible literal is
            // byte-identical to every other malformed-body answer) with the
            // named reason in the log/audit-only detail.
            return $this->reject(
                $request,
                'ALEXA_TIMESTAMP_MALFORMED',
                self::AUDIT_REASON_OVER_NESTED_BODY . ': body nesting exceeds the inbound JSON depth ceiling',
            );
        }
        if (!is_array($decoded)) {
            return $this->reject($request, 'ALEXA_TIMESTAMP_MALFORMED', 'body is not a JSON object');
        }

        $envelope = $decoded['request'] ?? null;
        if (!is_array($envelope)) {
            return $this->reject($request, 'ALEXA_TIMESTAMP_MISSING', 'body has no request object');
        }

        $timestamp = $envelope['timestamp'] ?? null;
        if (!is_string($timestamp) || $timestamp === '') {
            return $this->reject($request, 'ALEXA_TIMESTAMP_MISSING', 'request.timestamp is absent');
        }

        $iso8601 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/';
        if (preg_match($iso8601, $timestamp) !== 1) {
            return $this->reject($request, 'ALEXA_TIMESTAMP_MALFORMED', 'request.timestamp is not ISO-8601');
        }

        try {
            $when = new \DateTimeImmutable($timestamp);
        } catch (\Throwable) {
            return $this->reject($request, 'ALEXA_TIMESTAMP_MALFORMED', 'request.timestamp is not a real instant');
        }

        if (abs(time() - $when->getTimestamp()) > self::MAX_TIMESTAMP_SKEW_SECONDS) {
            return $this->reject(
                $request,
                'ALEXA_TIMESTAMP_STALE',
                'request.timestamp is outside the replay window',
            );
        }

        // The single allow. Everything above this line returns a Response.
        return null;
    }

    /**
     * SH-050: the signature proves the request came from AMAZON; it does not
     * prove it was addressed to THIS skill.
     *
     * Every skill on the whole Echo platform can be pointed at any HTTPS
     * endpoint by its developer, and a request from another developer's skill
     * carries a perfectly valid Amazon signature — the cert chain and body
     * checks above are origin proofs, not destination proofs. Without this arm
     * any Alexa developer who learns the endpoint URL can drive hub intent
     * handling with payloads this skill was never designed or reviewed for.
     * Amazon's own contract answers the gap: the verified body carries
     * `request.application.applicationId`, and the device console prints the
     * same id in JSON under Skills Kit's "Skill Endpoint Information" — the
     * value to configure is a copy-paste, not a guess.
     *
     * Posture:
     *  - id configured → the envelope must carry EXACTLY this id (constant
     *    time). Absent, non-string, or foreign → reject.
     *  - id unconfigured and strict (production) → reject. A gate whose
     *    identity half is unset is not a gate: the alternative — skipping —
     *    is exactly the hole this card closes, silently re-opened by an
     *    operator who forgets one env var.
     *  - id unconfigured and permissive (dev/PHPUnit, wired by the provider)
     *    → allow, so the pre-existing suite semantics are untouched and
     *    local development does not require a skill to exist.
     *
     * The rejection travels the EXISTING ALEXA_VERIFICATION_ERROR arm: the
     * detail names the precise cause, but the client-visible literals stay
     * byte-identical to every other verification failure — a foreign-skill
     * probe learns nothing it could not already learn from a bad signature,
     * and the contracts error registry (FROZEN) gains no new code.
     */
    private function rejectApplicationId(Request $request, string $verifiedRawBody): ?Response
    {
        try {
            /** @var mixed $decoded */
            $decoded = Json::decodeInbound($verifiedRawBody, Json::MAX_INBOUND_DEPTH);
        } catch (JsonException) {
            // Same bytes, same ceiling: rejectTimestamp already refuses the
            // over-nested body one arm earlier, so reaching here means the
            // envelope cannot be read for the application node. Treat it as
            // the seam's unreadable arm (decoded = null) and let the posture
            // logic below answer — the dev/test permissive arm keeps its
            // pre-seam behavior, and the strict arm refuses on the existing
            // ALEXA_VERIFICATION_ERROR literal.
            $decoded = null;
        }
        /** @var mixed $requestNode */
        $requestNode = is_array($decoded) ? ($decoded['request'] ?? null) : null;
        /** @var mixed $applicationNode */
        $applicationNode = is_array($requestNode) ? ($requestNode['application'] ?? null) : null;
        /** @var mixed $envelopeApplicationId */
        $envelopeApplicationId = is_array($applicationNode)
            ? ($applicationNode['applicationId'] ?? null)
            : null;

        if ($this->applicationId === null && !$this->unconfiguredIsRejection) {
            return null; // dev/test posture — see method docblock.
        }

        if ($this->applicationId === null) {
            return $this->reject(
                $request,
                'ALEXA_VERIFICATION_ERROR',
                'HUB_ALEXA_APPLICATION_ID is not configured on a non-dev hub',
            );
        }

        if (!is_string($envelopeApplicationId) || !hash_equals($this->applicationId, $envelopeApplicationId)) {
            return $this->reject(
                $request,
                'ALEXA_VERIFICATION_ERROR',
                'request.application.applicationId does not name this skill',
            );
        }

        return null;
    }

    /**
     * Build the 400 rejection and record why.
     *
     * The response body carries the registered dotted wire code (via {@see
     * REJECTION_CODE_MAP}) with the legacy `ALEXA_*` literal parked byte-identical
     * in the `error` TEXT field — dual placement, mirroring the #318 enrollment
     * flip — and NOT the detail: the detail goes to the log and the audit row
     * only, so probing this endpoint does not hand an attacker a description of
     * which specific rule they tripped beyond the rejection literal itself.
     *
     * The audited client IP is re-derived from the request rather than threaded
     * down from {@see __invoke()}. {@see Request::getTrustedClientIp()} is a pure
     * function of the request's peer address and headers, so the audited address
     * is provably the same one the limiter bucketed — and the recomputation only
     * happens on a path that is itself rate-limited.
     *
     * The auditor is contractually non-throwing; if a future implementation
     * breaks that, the throw is caught by {@see __invoke()}'s fail-closed
     * `catch`, which still refuses the request.
     */
    private function reject(Request $request, string $code, string $detail = ''): Response
    {
        // Fail-fast on an unmapped code: a new ALEXA_* literal without a
        // registry twin is a programming error, and the throw still refuses the
        // request because __invoke()'s fail-closed catch relabels it as
        // ALEXA_VERIFICATION_ERROR → alexa.verification_error.
        $wireCode = self::REJECTION_CODE_MAP[$code]
            ?? throw new \LogicException('Unmapped Alexa rejection code: ' . $code);

        $this->logger->warning('Alexa request signature rejected', [
            'code' => $code,
            'detail' => $detail,
        ]);

        $this->auditor->record(
            $code,
            $detail,
            $request->getTrustedClientIp(),
            $request->getHeader('User-Agent'),
            self::auditableRequestId($request->rawBody),
        );

        // Dual placement: dotted code on the wire-code channel, legacy literal
        // byte-identical in the error TEXT (Response::error puts $message into
        // `error`). Key order error,code is unchanged from the pre-flip frame.
        return (new Response())->error(400, $wireCode, $code);
    }

    /**
     * `request.requestId` out of an UNVERIFIED body, for correlation only.
     *
     * Parsed here rather than through {@see \Phlix\Hub\Alexa\AlexaEnvelope}
     * on purpose: that class documents itself as a reader of bytes whose
     * signature has ALREADY been proven, and this is the opposite situation. The
     * value is treated as hostile — string-checked and clamped to
     * {@see MAX_AUDITED_REQUEST_ID_CHARS} — and is only ever used as a bound
     * parameter in the audit INSERT. Depth exhaustion (the seam's rethrown
     * class, S-identity-017) is simply "no correlatable id": this helper
     * decorates an audit row for a request the gate has ALREADY refused — the
     * logged, named depth refusal is {@see rejectTimestamp()}'s verdict, not
     * something to mint a second one from here.
     */
    private static function auditableRequestId(string $rawBody): ?string
    {
        if ($rawBody === '') {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = Json::decodeInbound($rawBody, Json::MAX_INBOUND_DEPTH);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded)) {
            return null;
        }

        $envelope = $decoded['request'] ?? null;
        if (!is_array($envelope)) {
            return null;
        }

        $requestId = $envelope['requestId'] ?? null;
        if (!is_string($requestId) || $requestId === '') {
            return null;
        }

        return mb_substr($requestId, 0, self::MAX_AUDITED_REQUEST_ID_CHARS);
    }
}
