<?php

/**
 * Phlix hub component: Alexa.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Alexa;

use Workerman\Http\Client;

/**
 * Time-bounded fetch of an Alexa signing-certificate chain.
 *
 * ## Why every bound here is load-bearing
 *
 * This runs inside a resident Workerman worker. The async leg
 * ({@see startFetch()}) is the production request-path transport: it hands the
 * retrieval to the event loop and never blocks the worker. The sync leg
 * ({@see fetch()}) remains as a bounded fallback for callers outside the
 * middleware's async branch — and its bounds stay exactly as load-bearing as
 * ever, because under the Swoole event loop a plain https request falls back to
 * **blocking cURL**, and a blocking syscall freezes every coroutine on the
 * process, not just the one Alexa request. phlix-server's S44-b documents the
 * same hazard. So:
 *
 * - {@see CURLOPT_CONNECTTIMEOUT} bounds the connection phase (DNS + TCP + TLS
 *   handshake) at {@see DEFAULT_CONNECT_TIMEOUT_SECONDS} seconds.
 * - {@see CURLOPT_TIMEOUT} bounds the **whole** transfer at
 *   {@see DEFAULT_TIMEOUT_SECONDS} seconds. This is NOT redundant with the
 *   connect timeout, and the difference is not academic: measured on this box
 *   against a TLS peer that completes the handshake and then never sends a byte,
 *   `CURLOPT_CONNECTTIMEOUT => 1` did **not** end the call — the request was
 *   still open 25 s later. Only `CURLOPT_TIMEOUT` ended it, at 3.00 s, with
 *   "Operation timed out … with 0 bytes received". A stalled-after-handshake
 *   peer is the exact shape of a hostile or overloaded S3 edge.
 *   {@see \Phlix\Hub\Tests\Unit\Alexa\CurlCertChainFetcherTimeoutTest} pins that
 *   with a real local TLS server; deleting the `CURLOPT_TIMEOUT` line makes it
 *   red rather than slow-but-green.
 *
 * The middleware caches a verified chain, so on the common path neither leg is
 * called at all — the bounds above cover the cold path and the attacker-driven
 * path (a caller that varies the cert URL to force a miss).
 *
 * ## Status: the blocking residual is cured (S-hub-edge-20)
 *
 * phlix-hub-edge-022 named the remaining hazard honestly: a synchronous cURL
 * inside the request path, worst case a ~7 s loop freeze on a cold-cache fetch
 * from a hostile peer. That cure SHIPPED here: the class now also implements
 * {@see AsyncCertChainFetcherInterface}, and
 * {@see \Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware} runs its cold path
 * through {@see startFetch()} — a challenge that arrives while a chain is in
 * flight is answered with the already-shipped retry frame (429 + `Retry-After`)
 * instead of waiting on the socket. What IS unchanged is the bound discipline:
 * every bound stays numeric, small, and pinned.
 * {@see \Phlix\Hub\Tests\Unit\Alexa\CertFetcherBoundsPinTest} asserts the
 * connect 2 s / transfer 5 s / 64 KiB values straight from the constants below,
 * so widening any of them is a red, deliberate decision — never silent drift.
 * The behavioral proofs (that the bounds actually fire) live in
 * {@see \Phlix\Hub\Tests\Unit\Alexa\CurlCertChainFetcherTimeoutTest}.
 *
 * ## Why redirects are refused
 *
 * The caller validates the URL against Amazon's documented cert host BEFORE
 * calling here. A followed redirect would move the fetch to a host that never
 * passed that check, turning the validated allowlist into decoration — the
 * textbook SSRF bypass. {@see CURLOPT_FOLLOWLOCATION} is therefore `false` and
 * the protocol is pinned to https, so neither a 3xx nor a `file://`/`gopher://`
 * URL can redirect the worker anywhere. The async leg honors the same law by
 * construction: workerman/http-client is not handed any redirect-following
 * option and refuses to dial a non-https scheme outright.
 *
 * @package Phlix\Hub\Alexa
 */
final class CurlCertChainFetcher implements CertChainFetcherInterface, AsyncCertChainFetcherInterface
{
    /** Seconds allowed for DNS + TCP + TLS handshake. */
    public const DEFAULT_CONNECT_TIMEOUT_SECONDS = 2;

    /** Seconds allowed for the ENTIRE transfer, handshake included. */
    public const DEFAULT_TIMEOUT_SECONDS = 5;

    /**
     * Largest chain body accepted. Amazon's real chains measured 3.8–6.9 KiB
     * (the recorded `echo-api-cert-12.pem` fixture is 6,909 bytes), so 64 KiB is
     * two decimal orders of headroom and still bounds worker memory against a
     * peer that streams forever inside the transfer timeout.
     */
    public const MAX_CHAIN_BYTES = 65536;

    /** Request-identifying UA sent on the async leg; mirrors the sync leg's pinned `CURLOPT_USERAGENT`. */
    private const USER_AGENT = 'phlix-hub-alexa-cert-fetch/1';

    /**
     * Bytes asked for per step when the async leg accumulates a streamed body.
     * The cap is re-checked between steps, so an over-cap chain costs the worker
     * at most `maxBytes + this` of reader-held bytes — never whatever the peer
     * happens to push inside the transfer deadline.
     */
    private const READ_CHUNK_BYTES = 8192;

    /**
     * TLS context for the async leg — verification ON.
     *
     * The vendored connection pool defaults to `verify_peer => false`
     * (`src/Connection.php` of workerman/http-client); this array is merged
     * OVER that default by `ConnectionPool::create()`, so the values below are
     * what the socket actually runs. Same law the sync leg pins with
     * `CURLOPT_SSL_VERIFYPEER => true` / `CURLOPT_SSL_VERIFYHOST => 2`: a
     * cert-chain transport that does not verify the peer's TLS is a transport
     * that fetches its trust anchor from an attacker.
     *
     * @var array<string, array<string, bool>>
     */
    private const STRICT_TLS_CONTEXT = [
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
        ],
    ];

    /**
     * @param int         $connectTimeoutSeconds Connection-phase bound (sync leg).
     * @param int         $timeoutSeconds        Whole-transfer bound; the async leg
     *        passes it to the client as its socket deadline (connect + transfer).
     *        The vendor has no separate connect knob — the async twin of the 2 s
     *        connect bound is this same 5 s overall ceiling, which is the tighter
     *        contract the stall the CONNECTTIMEOUT measurement proved against.
     * @param int         $maxBytes              Largest accepted body, both legs.
     * @param string|null $caInfoPath            Optional CA bundle pinned for
     *        peer verification. `null` (production) uses the system trust store.
     *        Setting it NEVER relaxes verification —
     *        {@see CURLOPT_SSL_VERIFYPEER} stays `true` and
     *        {@see CURLOPT_SSL_VERIFYHOST} stays `2` either way; it only changes
     *        WHICH roots are trusted, which is what lets the timeout test point
     *        the production option set at a local TLS server. (Sync leg only —
     *        the async leg trusts the system store exactly as production does.)
     * @param Client|null $client                Test seam: a recording
     *        `Workerman\Http\Client` double. `null` builds the real one lazily.
     *        NOT `readonly`: the lazily-built shared transport lives here —
     *        ONE `Client` per worker process, not per request, because each
     *        client owns a connection pool and a timer and minting one per
     *        challenge would reproduce the resource churn this step exists to
     *        remove. Until the first async fetch it stays null, so a worker
     *        that only ever serves cache hits (or only the sync leg) never
     *        builds one at all.
     */
    public function __construct(
        private readonly int $connectTimeoutSeconds = self::DEFAULT_CONNECT_TIMEOUT_SECONDS,
        private readonly int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly int $maxBytes = self::MAX_CHAIN_BYTES,
        private readonly ?string $caInfoPath = null,
        private ?Client $client = null,
    ) {
    }

    /**
     * The cURL option set. Kept as one readable array so a reviewer can see
     * every security-relevant option in a single glance, and so a mutation that
     * removes one of them is a one-line diff.
     *
     * @return array<int, mixed>
     */
    private function curlOptions(string $url): array
    {
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            // SSRF: never leave the host the caller validated.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_REDIR_PROTOCOLS_STR => 'https',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Resident-worker bounds. See the class docblock.
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_MAXFILESIZE => $this->maxBytes,
            CURLOPT_USERAGENT => 'phlix-hub-alexa-cert-fetch/1',
        ];

        if ($this->caInfoPath !== null) {
            $options[CURLOPT_CAINFO] = $this->caInfoPath;
        }

        return $options;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function fetch(string $url): ?string
    {
        $handle = curl_init();
        if (!$handle instanceof \CurlHandle) {
            // Documented as impossible on PHP 8 but typed as possible; a
            // handle we could not create is a fetch we did not make.
            return null;
        }

        try {
            curl_setopt_array($handle, $this->curlOptions($url));

            $body = curl_exec($handle);
            if (!is_string($body)) {
                return null;
            }

            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($status !== 200) {
                return null;
            }

            // ⚠ The length half of this condition and {@see CURLOPT_MAXFILESIZE}
            // above are MUTUALLY REDUNDANT on libcurl 8.5.0, and the mutation
            // campaign says so precisely: deleting either one alone leaves the
            // suite green, deleting BOTH reds
            // `testAnOversizedChunkedBodyIsRefusedByTheLengthCheck`. So the
            // property "an over-cap body is refused" IS pinned; neither
            // individual line is.
            //
            // Both are kept on purpose. Measured here, CURLOPT_MAXFILESIZE
            // aborts an over-cap download even when the peer declares no
            // Content-Length (chunked), failing with CURLE_FILESIZE_EXCEEDED
            // "with 3000 bytes" — but that mid-transfer abort for an
            // unknown-length body is a property of the LINKED LIBRARY VERSION,
            // not of this code, and the cost of being wrong about it is
            // unbounded memory growth in a resident worker. Do not delete either
            // line on a coverage argument.
            if ($body === '' || strlen($body) > $this->maxBytes) {
                return null;
            }

            return $body;
        } catch (\Throwable) {
            // Fail closed: the caller reads null as "reject this request".
            return null;
        }
        // No curl_close(): the function has had no effect since PHP 8.0 and is
        // deprecated since 8.5 — the CurlHandle object is released when $handle
        // leaves scope at the return above.
    }

    /**
     * Retrieve `$url` on the event loop, completing `$onComplete` exactly once.
     *
     * The single-shot latch is the AsyncVersionMarkerFetcher discipline ported
     * to this transport: a completion that fires twice would let a late error
     * overwrite a good chain (or double-clear the middleware's pending slot),
     * and the first completion always wins. Every failure — non-https scheme,
     * transport error, non-200 status, empty or over-cap body, a client that
     * throws before returning — funnels to `$onComplete(null)`; nothing throws
     * out of `startFetch()`. The fetcher never logs: it has no vocabulary for
     * "why", only for "not a chain"
     * ({@see \Phlix\Hub\Alexa\AsyncCertChainFetcherInterface}).
     *
     * Both callbacks are supplied to `Client::request()` deliberately: with a
     * `success` AND an `error` in the options the request takes the plain
     * callback path instead of the coroutine-suspending one (vendor
     * `Client.php::request()`), so there is no `inCoroutine()`-dependent fork —
     * production runs exactly the code these tests execute, on both the real
     * Workerman loop and under Swoole.
     *
     * The status-200 rule mirrors the sync leg (`curl_getinfo` CHECK): an
     * HTML error page served with 302/403/500 is not a certificate chain, and
     * the async transport hands the success callback whatever bytes arrived.
     */
    #[\Override]
    public function startFetch(string $url, callable $onComplete): void
    {
        // Defensive scheme gate. The middleware SSRF-gates the URL before this
        // is ever reached; the transport still refuses to dial anything it
        // cannot speak, so a future caller cannot route this class at `file://`
        // by forgetting to validate first.
        if (!str_starts_with($url, 'https://')) {
            $onComplete(null);

            return;
        }

        $done = false;
        $complete = static function (?string $body) use (&$done, $onComplete): void {
            if ($done) {
                return;
            }
            $done = true;
            $onComplete($body);
        };

        try {
            $client = $this->client ??= new Client([
                'timeout' => $this->timeoutSeconds,
                'context' => self::STRICT_TLS_CONTEXT,
            ]);

            $client->request($url, [
                'method' => 'GET',
                'headers' => ['User-Agent' => self::USER_AGENT],
                // Both callbacks supplied: keeps Client::request() out of the
                // coroutine-suspending branch — no fork between production and
                // the tests.
                'success' => function (mixed $response) use ($complete): void {
                    $complete($this->readChainBody($response));
                },
                'error' => static function (mixed $exception) use ($complete): void {
                    $complete(null);
                },
            ]);
        } catch (\Throwable) {
            // A request that fails to start still completes: an exception
            // escaping here would strand the caller's pending bookkeeping, and
            // in a Workerman timer context it would take the tick with it.
            $complete(null);
        }
    }

    /**
     * Extract a chain from an async response, enforcing the same body laws as
     * the sync leg: 200-only, non-empty, at most `$this->maxBytes`.
     *
     * The length check is enforced HERE, not advertised to the transport —
     * workerman/http-client has no `MAXFILESIZE` analogue, so the cap is the
     * reader's job, and the same "refuse an over-cap body" property the sync
     * leg pins by mutation holds for this leg too
     * ({@see \Phlix\Hub\Tests\Unit\Alexa\AlexaAsyncCertChainFetcherTest}).
     *
     * S-identity-018 (finding hub-identity-021): the cap is applied as the body
     * ARRIVES, not after it has all been materialised. A streaming body is read
     * in {@see READ_CHUNK_BYTES} steps and the stream is DESTROYED the moment the
     * running total crosses `maxBytes`, so an over-cap chain costs the resident
     * worker at most `maxBytes + READ_CHUNK_BYTES` of reader-held bytes rather
     * than whatever the peer pushes inside the 5 s transfer deadline. A declared
     * `Content-Length` above the cap is refused at the header line, before a
     * single body byte is read — the async twin of the sync leg's
     * `CURLOPT_MAXFILESIZE` header fast-fail, and the belt under the chunked
     * (unknown-length) accumulate path the reader still has to walk.
     *
     * @param mixed $response Whatever the client handed the success callback.
     */
    private function readChainBody(mixed $response): ?string
    {
        if (!is_object($response) || !method_exists($response, 'getBody')) {
            return null;
        }

        // PSR-7-shaped response: getStatusCode() is part of the same interface
        // as getBody(). A double that lacks it is treated as failure — not a
        // chain we can trust the status of.
        if (
            !method_exists($response, 'getStatusCode')
            || $response->getStatusCode() !== 200
        ) {
            return null;
        }

        // Belt: a peer that DECLARES a body above the cap is refused on the
        // header line, before getBody() is touched at all.
        if ($this->declaredLengthExceedsCap($response)) {
            return null;
        }

        try {
            /** @var mixed $stream */
            $stream = $response->getBody();
        } catch (\Throwable) {
            return null;
        }

        // A stream (the shape workerman/http-client hands the success callback,
        // and the shape an unknown-length peer forces) is accumulated in bounded
        // chunks and destroyed past the cap. Anything else keeps the original
        // whole-body law.
        if (is_object($stream) && method_exists($stream, 'read') && method_exists($stream, 'eof')) {
            return $this->accumulateBounded($stream);
        }

        try {
            $body = is_scalar($stream) || (is_object($stream) && method_exists($stream, '__toString'))
                ? (string) $stream
                : '';
        } catch (\Throwable) {
            return null;
        }

        if ($body === '' || strlen($body) > $this->maxBytes) {
            return null;
        }

        return $body;
    }

    /**
     * True when the response declares a `Content-Length` above the cap.
     *
     * A missing accessor, a non-numeric or absent value, or a throwing header
     * read all return false: this is a fast-fail optimisation, never a new
     * reason to refuse a body the accumulate path would have accepted.
     */
    private function declaredLengthExceedsCap(object $response): bool
    {
        if (!method_exists($response, 'getHeaderLine')) {
            return false;
        }

        try {
            /** @var mixed $declared */
            $declared = $response->getHeaderLine('Content-Length');
        } catch (\Throwable) {
            return false;
        }

        if (!is_string($declared) || $declared === '' || !ctype_digit($declared)) {
            return false;
        }

        return (int) $declared > $this->maxBytes;
    }

    /**
     * Read a streaming body under the cap, destroying it the instant the
     * running total crosses `maxBytes`.
     *
     * @param object $stream A PSR-7-ish readable stream: `read(int): string`,
     *        `eof(): bool`, and a `close()`/`detach()` we call to abort.
     */
    private function accumulateBounded(object $stream): ?string
    {
        // The call site duck-types these in; re-assert here so this function is
        // self-contained to the analysers (the same method_exists-then-call
        // shape readChainBody() uses for getBody()/getStatusCode()).
        if (!method_exists($stream, 'eof') || !method_exists($stream, 'read')) {
            return null;
        }

        $body = '';

        // The transport writes each arriving chunk into the body stream, so by
        // the time the success callback fires the pointer sits at the end of a
        // seekable buffer. Rewind before accumulating — the original
        // `(string) $stream` relied on `Stream::__toString()` doing exactly
        // this. A forward-only (non-seekable) stream is already at its start and
        // either lacks rewind() or throws it; read it from where it sits.
        try {
            if (method_exists($stream, 'rewind')) {
                $stream->rewind();
            }
        } catch (\Throwable) {
            // Non-seekable: nothing to reset, continue reading forward.
        }

        try {
            while (!$stream->eof()) {
                /** @var mixed $chunk */
                $chunk = $stream->read(self::READ_CHUNK_BYTES);
                if (!is_string($chunk) || $chunk === '') {
                    // A stream that yields nothing (or a non-string, which a
                    // well-behaved PSR-7 read never is) without reaching eof is
                    // a stalled/broken transport, not a chain: stop, refuse.
                    break;
                }

                $body .= $chunk;

                if (strlen($body) > $this->maxBytes) {
                    // First chunk past the cap: destroy before reading another
                    // byte, then refuse. This is the mid-stream abort the
                    // finding asked for — the over-cap tail is never materialised.
                    $this->destroyStream($stream);

                    return null;
                }
            }
        } catch (\Throwable) {
            $this->destroyStream($stream);

            return null;
        }

        return $body === '' ? null : $body;
    }

    /**
     * Best-effort destroy of a stream we have decided to stop reading. A stream
     * we cannot close is still a stream we refused to finish reading, so every
     * failure here is swallowed: the caller has already resolved to null.
     */
    private function destroyStream(object $stream): void
    {
        try {
            if (method_exists($stream, 'close')) {
                $stream->close();

                return;
            }

            if (method_exists($stream, 'detach')) {
                $stream->detach();
            }
        } catch (\Throwable) {
            // Refused regardless; nothing to report.
        }
    }
}
