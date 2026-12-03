<?php

/**
 * Async cert-chain transport contract — the cure for blocking https on the worker.
 *
 * phlix-hub-edge-022: the cert-chain fetch lived in the request path as a
 * synchronous {@see CurlCertChainFetcher::fetch()} call. The middleware's
 * per-URL verified-chain cache made that rare, and the bounded connect/transfer
 * timeouts made it survivable, but "rare and survivable" is still "a network
 * round-trip on the hot path of a resident worker" — a stalled S3 response
 * freezes every other task in the process for the timeout window. This
 * interface is the shape the fetch should always have had: start the retrieval,
 * answer with a retry frame while it is in flight, verify from the event loop.
 *
 * The contract is the same funnel discipline `src/Hub/Updates/
 * AsyncVersionMarkerFetcher.php` ships for the update probe, adapted to one
 * channel: the fetcher itself never logs, never throws
 * out of `startFetch`, and the completion callback fires EXACTLY ONCE — a PEM
 * body or `null` for every failure (transport error, non-200 status, empty or
 * oversized body). The caller therefore has nothing to classify: null means
 * "not a chain", and the wire reason is the middleware's law, not the
 * transport's.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0 https://www.mozilla.org/en-US/MPL/2.0/
 */

declare(strict_types=1);

namespace Phlix\Hub\Alexa;

/**
 * Transport that retrieves a cert chain without blocking the caller.
 */
interface AsyncCertChainFetcherInterface
{
    /**
     * Begin retrieving `$url`, completing `$onComplete` exactly once.
     *
     * `$onComplete` receives the PEM chain as a string, or `null` for ANY
     * failure. The fetcher never logs anything: a failure detail is not a
     * verdict the transport is allowed to render.
     *
     * `startFetch()` MUST NOT block on network I/O. It MAY invoke
     * `$onComplete` before it returns (inline completion is the documented
     * test seam and the shape a loopless context produces), and it MUST
     * invoke it even when the request fails to start at all — a completion
     * that never arrives would strand the caller's pending bookkeeping.
     * Implementations guarantee the exactly-once property with a single-shot
     * latch; `CurlCertChainFetcherAsyncTest` pins it (a success and an error
     * racing on the same request must not double-complete).
     *
     * The URL arrives pre-validated by the caller
     * ({@see AlexaSignatureMiddleware::rejectCertChainUrl()} — the SSRF gate
     * is the caller's law); a transport that can name its own scheme still
     * refuses anything it cannot speak, defensively.
     *
     * @param string                $url        The cert-chain URL to fetch.
     * @param callable(?string):void $onComplete Receives the PEM chain or null,
     *                                           exactly once.
     */
    public function startFetch(string $url, callable $onComplete): void;
}
