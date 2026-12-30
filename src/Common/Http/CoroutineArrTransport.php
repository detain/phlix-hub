<?php

/**
 * Phlix hub component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Http;

use Closure;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use RuntimeException;
use Swoole\Coroutine\Http\Client;

/**
 * Coroutine-safe *arr HTTP transport for the hub's resident Swoole workers.
 *
 * S-hub-edge-02 (supersedes the S425 adjudication that deferred this port).
 * The hub's HTTP workers run under the CURATED hook mask resolved by
 * {@see \Phlix\Hub\Runtime\SwooleRuntime::resolveHookFlags()} — start.php
 * enables that mask and the onWorkerStart delivery re-asserts it, and the
 * allowlist deliberately EXCLUDES the curl hooks. The shared
 * CurlArrTransport therefore does not yield there: a slow Sonarr/Radarr
 * freezes the whole worker for up to its 30-second total timeout — a plain
 * worker STALL, not a coroutine yield. This client is coroutine-native by
 * construction ({@see Client} never consults the runtime hook flags), so an
 * *arr round-trip suspends and resumes ONE coroutine while the worker keeps
 * serving every other connection.
 *
 * Degraded posture is honest, not silent: with ext-swoole absent,
 * {@see self::newClient()} fails loud BEFORE touching a socket — the request
 * surfaces as the {@see RequestManager} approval failure it always could be
 * (row stays pending, warning logged) rather than the blocking-curl stall the
 * stale S425 note used to guarantee on exactly those hosts.
 *
 * TLS posture (mirrors the server twin): peer verification is always on —
 * `ssl_verify_peer` on, `ssl_allow_self_signed` off, `ssl_host_name` pinned
 * to the URL host, and `ssl_cafile` set only when a real CA file exists.
 * Self-signed local *arr installs are served by pointing
 * `caBundle`/config at their CA certificate, never by silently disabling
 * verification. Because *arr API keys travel in the `X-Api-Key` header
 * (shared `AbstractArrClient`), plaintext `http://` to a NON-loopback host
 * is refused unless the operator opts in explicitly (arr boot config
 * `allow_insecure` resolved to literal `true` by HubServicesProvider);
 * `https://` and loopback targets are always allowed. Plain `http://` to a
 * foreign host would leak the key in clear text and must be a decision, not
 * a default.
 *
 * Redirect law: Swoole's coroutine client follows NO redirects here
 * (redirect_count is never raised from its 0 default), matching the shared
 * transport contract that an echoed `X-Api-Key` can never be replayed onto
 * an attacker-chosen host.
 *
 * @package Phlix\Hub\Common\Http
 */
final class CoroutineArrTransport implements ArrTransportInterface
{
    /** Bundle path shipped by Debian/Ubuntu host roots; hub runtime fact. */
    public const DEFAULT_CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt';

    private const ALLOWED_SCHEMES = ['http' => true, 'https' => true];

    private readonly int $timeout;
    private readonly string $caBundle;
    private readonly bool $allowInsecure;

    /** @var Closure(string,int,bool):Client|null */
    private readonly ?Closure $clientFactory;

    /**
     * @param int                 $timeout       Per-request timeout seconds.
     * @param string              $caBundle      CA bundle file for `ssl_cafile`
     *                                           (ignored when it does not exist).
     * @param bool                $allowInsecure Explicit opt-in for plaintext
     *                                           `http://` to NON-loopback hosts
     *                                           (key-in-header leak posture). The
     *                                           container resolves this from the
     *                                           arr boot config `allow_insecure`
     *                                           key being literal `true` —
     *                                           fail-closed, no shipped key means
     *                                           strict.
     * @param (\Closure(string, int, bool): Client)|null $clientFactory
     *                                           Internal test seam: constructs
     *                                           the client for (host, port, ssl);
     *                                           production leaves it null.
     */
    public function __construct(
        int $timeout = 30,
        string $caBundle = self::DEFAULT_CA_BUNDLE,
        bool $allowInsecure = false,
        ?Closure $clientFactory = null,
    ) {
        $this->timeout       = $timeout;
        $this->caBundle      = $caBundle;
        $this->allowInsecure = $allowInsecure;
        $this->clientFactory = $clientFactory;
    }

    /**
     * @param string $method HTTP verb.
     * @param string $url    Absolute URL (http/https).
     * @param array<string> $headers Raw 'Name: value' headers.
     * @param string|null $body Request body.
     *
     * @return array{status: int, body: string}
     */
    #[\Override]
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        if ($url === '') {
            throw new RuntimeException('CoroutineArrTransport: empty request URL');
        }

        if ($method === '') {
            throw new RuntimeException('CoroutineArrTransport: empty request method');
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'])) {
            // Finding phlix-hub-edge-060: the raw value is never echoed here.
            // An arr base URL is operator-supplied and can carry `user:pass`
            // userinfo plus an identifying path, and this message reaches the
            // hub log channels verbatim. With no host derivable there is no
            // origin to name either, so the value is suppressed outright.
            throw new RuntimeException(
                'CoroutineArrTransport: malformed request URL (value suppressed: it may carry credentials)'
            );
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        if ($scheme === '') {
            // Origin only (same finding): which backend was misconfigured stays
            // answerable, the credential and route material does not travel.
            throw new RuntimeException(
                'CoroutineArrTransport: missing URL scheme (only http and https are allowed): '
                    . self::maskUrlOrigin($url)
            );
        }

        if (!isset(self::ALLOWED_SCHEMES[$scheme])) {
            throw new RuntimeException(
                'CoroutineArrTransport: unsupported URL scheme "' . $scheme
                    . '" (only http and https are allowed)'
            );
        }

        $ssl    = $scheme === 'https';
        $host   = strtolower($parts['host']);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            // parse_url keeps the brackets; the client and the TLS peer-name
            // both want the bare IPv6 literal.
            $host = substr($host, 1, -1);
        }

        $port   = $parts['port'] ?? ($ssl ? 443 : 80);
        $isLoop = self::isLoopbackHost($host);

        // Fail-closed plaintext law: without TLS every header — including
        // X-Api-Key — crosses the wire in clear text. Refuse foreign http
        // unless explicitly opted in.
        if (!$ssl && !$this->allowInsecure && !$isLoop) {
            throw new RuntimeException(
                'CoroutineArrTransport: refusing plaintext http to non-loopback host ' . $host
                    . ' — X-Api-Key would travel in clear text; use https or opt in explicitly'
            );
        }

        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }

        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?' . $parts['query'];
        }

        $client = $this->newClient($host, $port, $ssl);
        $client->set($this->clientSettings($host, $ssl));
        $client->setMethod($method);
        $client->setHeaders($this->parseHeaders($headers));

        if ($body !== null && $body !== '') {
            $client->setData($body);
        }

        $ok = $client->execute($path);

        $statusCode = is_int($client->statusCode) ? $client->statusCode : 0;
        $errCode    = is_int($client->errCode) ? $client->errCode : 0;
        $rawBody    = is_string($client->body) ? $client->body : '';

        $client->close();

        if ($ok === false || $statusCode <= 0 || $errCode !== 0) {
            throw new RuntimeException(
                'CoroutineArrTransport: HTTP request to ' . $host . ' failed (errCode ' . $errCode . ')',
                $errCode,
            );
        }

        return ['status' => $statusCode, 'body' => $rawBody];
    }

    /**
     * Client `set()` settings — verification always on for TLS, explicit
     * bundle only when it is a real file. Pure method consumed by
     * request() and pinned directly by unit tests.
     *
     * @return array<string, mixed>
     */
    private function clientSettings(string $host, bool $ssl): array
    {
        $settings = ['timeout' => $this->timeout];

        if ($ssl) {
            // Explicit on every TLS dial: verification ON, self-signed NOT
            // accepted, SNI + peer-name pinned to the URL host.
            $settings['ssl_verify_peer']      = true;
            $settings['ssl_allow_self_signed'] = false;
            $settings['ssl_host_name']        = $host;

            if ($this->caBundle !== '' && is_file($this->caBundle)) {
                $settings['ssl_cafile'] = $this->caBundle;
            }
        }

        return $settings;
    }

    private function newClient(string $host, int $port, bool $ssl): Client
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($host, $port, $ssl);
        }

        if (!class_exists(Client::class)) {
            throw new RuntimeException(
                'CoroutineArrTransport requires the Swoole coroutine HTTP client (ext-swoole)'
            );
        }

        return new Client($host, $port, $ssl);
    }

    private static function isLoopbackHost(string $host): bool
    {
        $lower = strtolower(trim($host));
        if (str_starts_with($lower, '[') && str_ends_with($lower, ']')) {
            $lower = substr($lower, 1, -1);
        }

        if ($lower === 'localhost' || $lower === '::1') {
            return true;
        }

        return filter_var($lower, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && str_starts_with($lower, '127.');
    }

    /**
     * Origin-only projection of a URL: `scheme://host[:port]`, with userinfo,
     * path and query dropped (finding phlix-hub-edge-060).
     *
     * An arr base URL is operator-supplied and can carry `user:pass`
     * credentials and identifying path material; every hub log line that
     * quotes a URL must quote only its origin, so the misconfigured backend
     * stays identifiable while the secret legs never persist into a log
     * channel. A URL with no derivable host has no origin to name and
     * collapses to the suppression notice instead — the value itself is the
     * leak there.
     */
    public static function maskUrlOrigin(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'])) {
            return '(unparseable URL suppressed)';
        }

        $host = strtolower($parts['host']);
        if (!isset($parts['scheme']) || strtolower($parts['scheme']) === '') {
            $origin = $host;
        } else {
            $origin = strtolower($parts['scheme']) . '://' . $host;
        }

        return isset($parts['port']) ? $origin . ':' . $parts['port'] : $origin;
    }

    /**
     * @param array<string> $headers
     *
     * @return array<string, string>
     */
    private function parseHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $header) {
            $split = strpos($header, ':');
            if ($split === false) {
                continue;
            }

            $name = trim(substr($header, 0, $split));
            if ($name !== '') {
                $map[$name] = trim(substr($header, $split + 1));
            }
        }

        return $map;
    }
}
