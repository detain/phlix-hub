<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

/**
 * Read-side view onto operator-installed TLS certificates for server subdomains.
 *
 * NOTE: This build contains no ACME machinery at all. The provisioning
 * stub was removed by the phlix.media subdomain adjudication
 * (S-hub-once-11); certificates are installed out-of-band by the
 * operator — see phlix-docs/docs/hub-admin/tls.md and
 * docs/phlix-media-subdomains.md.
 *
 * The read-side helpers ({@see getCertificatePath()},
 * {@see getPrivateKeyPath()}) honestly return null when the on-disk
 * files are missing, so callers can detect "not provisioned" without
 * being lied to.
 *
 * Expiry reads (S-tunnel-015) are in-process: the certificate is parsed
 * with openssl_x509_parse() — the precedent set by
 * {@see \Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware} — behind an
 * mtime-keyed memo, so the server-detail request path spawns no `openssl`
 * child process at all.
 *
 * @package Phlix\Hub\Hub
   *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class TlsCertificateManager
{
    /** Duration before expiry to trigger renewal (60 days). */
    private const int RENEW_BEFORE_DAYS = 60;

    /**
     * Upper bound on the expiry memo (paths retained). The memo key is
     * derived from caller-supplied subdomain labels, so — same law as the
     * Alexa chain cache — it is bounded with oldest-first eviction rather
     * than allowed to grow with every distinct path a caller can mint.
     */
    private const int MEMO_CAPACITY = 256;

    /**
     * Parsed notAfter per certificate path, keyed by the mtime recorded at
     * parse time: a re-stat hit serves the memo, a changed mtime re-parses.
     *
     * @var array<string, array{mtime: int, expiry: int|null}>
     */
    private array $expiryMemo = [];

    /**
     * @param string $certsDir Directory holding operator-installed certificates.
     */
    public function __construct(
        private readonly string $certsDir,
    ) {
    }

    /**
     * Check whether a subdomain has a usable cert on disk.
     *
     * Truthful: returns true iff both fullchain.pem and privkey.pem
     * exist for the FQDN under the configured certs dir. Does not
     * attempt to provision anything.
     *
     * @param string $subdomain Subdomain label (e.g. "abc12345").
     *
     * @return bool True if both cert files are present.
     *
     */
    public function isProvisioned(string $subdomain): bool
    {
        $fqdn = $subdomain . '.phlix.media';

        return $this->certificateExists($fqdn);
    }

    /**
     * Get the fullchain certificate path for a subdomain.
     *
     * @param string $subdomain Subdomain label.
     *
     * @return string|null Full path to fullchain.pem or null if not provisioned.
     *
     */
    public function getCertificatePath(string $subdomain): ?string
    {
        $fqdn = $subdomain . '.phlix.media';
        $path = $this->certsDir . '/' . $fqdn . '/fullchain.pem';

        if (!file_exists($path)) {
            return null;
        }

        return $path;
    }

    /**
     * Get the private key path for a subdomain.
     *
     * @param string $subdomain Subdomain label.
     *
     * @return string|null Full path to privkey.pem or null if not provisioned.
     *
     */
    public function getPrivateKeyPath(string $subdomain): ?string
    {
        $fqdn = $subdomain . '.phlix.media';
        $path = $this->certsDir . '/' . $fqdn . '/privkey.pem';

        if (!file_exists($path)) {
            return null;
        }

        return $path;
    }

    /**
     * Check if a certificate exists for a subdomain.
     *
     * @param string $fqdn Full domain name.
     *
     * @return bool True if certificate files exist.
     */
    private function certificateExists(string $fqdn): bool
    {
        $certPath = $this->certsDir . '/' . $fqdn . '/fullchain.pem';
        $keyPath = $this->certsDir . '/' . $fqdn . '/privkey.pem';

        return file_exists($certPath) && file_exists($keyPath);
    }

    /**
     * Get the number of days until the certificate expires.
     *
     * Reads through the mtime-keyed memo (S-tunnel-015): no subprocess,
     * no re-parse while the file's mtime is unchanged. Never invokes ACME.
     *
     * @param string $subdomain Subdomain label.
     *
     * @return int|null Days remaining until expiry, or null if not provisioned / error.
     */
    public function getExpiryDaysRemaining(string $subdomain): ?int
    {
        $fqdn = $subdomain . '.phlix.media';
        $certPath = $this->certsDir . '/' . $fqdn . '/fullchain.pem';

        if (!file_exists($certPath)) {
            return null;
        }

        $expiry = $this->expiryTimestamp($certPath);
        if ($expiry === null) {
            return null;
        }

        return (int) ceil(($expiry - time()) / 86400);
    }

    /**
     * Check if a certificate needs renewal.
     *
     * Used by external monitoring/cron scripts and by the server-detail
     * request path. Reads through the mtime-keyed memo (S-tunnel-015):
     * no subprocess, no re-parse while the file's mtime is unchanged.
     * Never invokes ACME.
     *
     * @param string $subdomain Subdomain label.
     *
     * @return bool True if certificate is missing or expires within RENEW_BEFORE_DAYS.
     *
     */
    public function needsRenewal(string $subdomain): bool
    {
        $fqdn = $subdomain . '.phlix.media';
        $certPath = $this->certsDir . '/' . $fqdn . '/fullchain.pem';

        if (!file_exists($certPath)) {
            return true;
        }

        $expiry = $this->expiryTimestamp($certPath);
        if ($expiry === null) {
            return true;
        }

        $renewalTime = $expiry - (self::RENEW_BEFORE_DAYS * 86400);

        return time() >= $renewalTime;
    }

    /**
     * Parse (or reuse the memoized parse of) a certificate's notAfter.
     *
     * S-tunnel-015: the expiry read was a blocking `openssl x509` child
     * process per call — two per server-detail request. It is now the
     * in-process openssl_x509_parse() the Alexa chain verifier already
     * uses ({@see \Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware}),
     * behind a memo keyed by the file's mtime: a repeat read of an
     * unchanged certificate costs one stat, and an operator-installed
     * replacement (new mtime) is picked up on the next read.
     *
     * The fullchain is passed whole; like the old `openssl x509` stdin
     * read, the parse takes the first (leaf) certificate in the PEM.
     *
     * @return int|null The notAfter unix timestamp, or null when the
     *                  certificate cannot be read or does not parse.
     */
    private function expiryTimestamp(string $certPath): ?int
    {
        // The worker process is long-lived and PHP's stat cache never
        // expires on its own: without this, an operator-installed
        // replacement could hide behind a cached mtime forever. The memo
        // saves the read + parse; the one fresh stat is the point.
        clearstatcache(true, $certPath);
        $mtime = filemtime($certPath);
        if ($mtime === false) {
            return null;
        }

        $memoEntry = $this->expiryMemo[$certPath] ?? null;
        if ($memoEntry !== null && $memoEntry['mtime'] === $mtime) {
            return $memoEntry['expiry'];
        }

        $expiry = $this->parseExpiry($certPath);

        // Bounded memo: the key derives from caller-supplied subdomain
        // labels, so — the Alexa chain-cache law — insertions evict the
        // oldest entry rather than growing with every distinct path a
        // caller can mint.
        while (count($this->expiryMemo) >= self::MEMO_CAPACITY) {
            $oldest = array_key_first($this->expiryMemo);
            if ($oldest === null) {
                break;
            }
            unset($this->expiryMemo[$oldest]);
        }
        $this->expiryMemo[$certPath] = ['mtime' => $mtime, 'expiry' => $expiry];

        return $expiry;
    }

    /**
     * Read and parse a certificate's notAfter in one shot (no memo).
     *
     * @return int|null The notAfter unix timestamp, or null when the
     *                  certificate cannot be read or does not parse.
     */
    private function parseExpiry(string $certPath): ?int
    {
        $certFile = file_get_contents($certPath);
        if ($certFile === false) {
            return null;
        }
        if (!str_contains($certFile, 'BEGIN CERTIFICATE')) {
            return null;
        }

        $parsed = openssl_x509_parse($certFile);
        if (!is_array($parsed)) {
            return null;
        }

        $validTo = $parsed['validTo_time_t'] ?? null;
        if (!is_int($validTo)) {
            return null;
        }

        return $validTo;
    }
}
