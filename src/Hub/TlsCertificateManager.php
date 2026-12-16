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
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class TlsCertificateManager
{
    /** Duration before expiry to trigger renewal (60 days). */
    private const int RENEW_BEFORE_DAYS = 60;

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
     * Pure read; never mutates state or invokes ACME.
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

        $certFile = file_get_contents($certPath);
        if ($certFile === false || !str_contains($certFile, 'BEGIN CERTIFICATE')) {
            return null;
        }

        $exitCode = 0;
        $output = $this->runOpenssl(
            ['openssl', 'x509', '-noout', '-enddate'],
            (string) $certFile,
            $exitCode,
        );

        if ($exitCode !== 0 || $output === '') {
            return null;
        }

        $lines = preg_split('/\r?\n/', $output) ?: [];
        $firstLine = $lines[0] ?? '';
        if ($firstLine !== '' && preg_match('/notAfter=(.+)/i', $firstLine, $matches) === 1) {
            $expiry = strtotime(trim($matches[1]));
            if ($expiry !== false) {
                return (int) ceil(($expiry - time()) / 86400);
            }
        }

        return null;
    }

    /**
     * Check if a certificate needs renewal.
     *
     * Used by external monitoring/cron scripts. Pure read; never
     * mutates state or invokes ACME.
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

        $certFile = file_get_contents($certPath);
        if ($certFile === false) {
            return true;
        }
        if (!str_contains($certFile, 'BEGIN CERTIFICATE')) {
            return true;
        }

        // Use proc_open with an argv array so the FQDN-derived path
        // cannot influence shell parsing. The cert content is fed via
        // stdin rather than letting the shell expand redirection.
        $exitCode = 0;
        $output = $this->runOpenssl(
            ['openssl', 'x509', '-noout', '-enddate'],
            $certFile,
            $exitCode,
        );

        if ($exitCode !== 0 || $output === '') {
            return true;
        }

        $lines = preg_split('/\r?\n/', $output) ?: [];
        $firstLine = $lines[0] ?? '';
        if ($firstLine !== '' && preg_match('/notAfter=(.+)/i', $firstLine, $matches) === 1) {
            $expiry = strtotime(trim($matches[1]));
            if ($expiry !== false) {
                $renewalTime = $expiry - (self::RENEW_BEFORE_DAYS * 86400);
                return time() >= $renewalTime;
            }
        }

        return true;
    }

    /**
     * Run an openssl command via proc_open with an argv array.
     *
     * No shell, no escapeshellcmd. Argument values cannot be
     * misinterpreted as flags or redirection.
     *
     * NOTE: This method blocks the calling coroutine/worker while waiting
     * for the child process to complete. In the current build it is only
     * reached from the read-side expiry helpers, which feed one small
     * `openssl x509` invocation. If it is ever called on a hot path, the
     * call should be moved to a dedicated maintenance worker or run
     * inside a Swoole coroutine so it does not stall request-serving
     * workers.
     *
     * @param list<string> $argv     Argv (argv[0] is the program).
     * @param string|null  $stdin    Optional stdin payload.
     * @param int          $exitCode Out-param: child exit code.
     *
     * @return string Captured stdout.
     */
    private function runOpenssl(array $argv, ?string $stdin, int &$exitCode): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($argv, $descriptors, $pipes);
        if (!is_resource($process)) {
            $exitCode = -1;
            return '';
        }

        if ($stdin !== null) {
            // Non-blocking stdin: a small child that exits before fully
            // draining stdin must not deadlock the parent fwrite() if a
            // future caller passes a large payload.
            stream_set_blocking($pipes[0], false);
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);

        // Defensive: ensure stdout reads block until the child
        // closes its end, so stream_get_contents() returns the
        // full output rather than a partial buffer.
        stream_set_blocking($pipes[1], true);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return $stdout;
    }
}
