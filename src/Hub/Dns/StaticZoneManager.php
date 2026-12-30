<?php

/**
 * Phlix hub component: Dns.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub\Dns;

/**
 * Static zone file writer for DNS management.
 *
 * Writes zone files to a directory for later propagation to DNS servers.
 * This is a pluggable interface - Cloudflare/Route53 implementations can
 * be added later without changing the calling code.
 *
 * ## The write law (phlix-hub-once-037)
 *
 * 🔴 EVERY filesystem operation in this class — every write AND every read
 * that feeds a write — checks its result and throws. No syscall result in
 * here is ever discarded, coerced or branched-over silently.
 *
 * This is not a style rule, it is the load-bearing half of a contract held
 * two classes away. `DnsAliasManager::allocateSubdomain()` writes the
 * `servers.subdomain` row FIRST and only then calls {@see addRecord()} /
 * {@see updateSoa()}, wrapped in a `try` whose `catch` reverts that row and
 * rethrows. That revert is reachable ONLY through an exception. The native
 * `file_put_contents()` / `mkdir()` / `file_get_contents()` calls report
 * failure by returning `false` and raising an `E_WARNING` — they never throw
 * on their own — so an unchecked call under a full write path returned
 * normally, the `catch` never ran, and the row was left permanently
 * claiming a subdomain whose zone data was never written. The allocation
 * looked like a success to its caller and to the server that asked for it.
 *
 * `@`-suppression is deliberate and load-bearing at each call: the write
 * still has to be *checked*, and letting the raw warning escape would make
 * the failure a PHPUnit warning (phpunit.xml sets `failOnWarning="true"`)
 * instead of the exception the revert contract consumes. Silencing without
 * checking would be the original bug wearing a hat, so every `@` here is
 * paired with an immediate `=== false` / `=== null` test that throws.
 *
 * Disclosed consequence: a failed write now surfaces as an exception on the
 * HTTP allocate path (`SubdomainController` catches only
 * `InvalidArgumentException`), where before it produced a 200 with a phantom
 * FQDN. Refusing the allocation is the point.
 *
 * @package Phlix\Hub\Hub\Dns
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class StaticZoneManager
{
    /**
     * @param string $zoneDir Directory where zone files are written.
     */
    public function __construct(
        private readonly string $zoneDir,
    ) {
    }

    /**
     * Add a DNS record to a zone file.
     *
     * @param string $zone  Zone name (e.g. "phlix.media").
     * @param string $name   Record name (e.g. "abc123" for abc123.phlix.media).
     * @param string $type   Record type (A, AAAA, CNAME, TXT, etc.).
     * @param string $value Record value.
     *
     * @return void
     *
     * @throws \RuntimeException When $name, $type, or $value fails validation,
     *                           or when the zone directory / zone file cannot be
     *                           created, read or written (the write law above).
     */
    public function addRecord(string $zone, string $name, string $type, string $value): void
    {
        $this->validateRecordLabel($name);
        $this->validateRecordType($type);
        $this->validateRecordValue($value);

        $zoneFile = $this->getZonePath($zone);
        $this->ensureZoneDirExists($zone);

        $ttl = 300;
        $line = sprintf('%s.%s. %d IN %s %s', $name, $zone, $ttl, $type, $value);

        $content = '';
        if (file_exists($zoneFile)) {
            $existing = @file_get_contents($zoneFile);
            if ($existing === false) {
                throw new \RuntimeException(
                    'Failed to read existing zone file before adding a record: ' . $zoneFile
                );
            }
            $content = $existing;
        }

        if (str_contains($content, $line)) {
            return;
        }

        if (@file_put_contents($zoneFile, $content . $line . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Failed to write DNS record to zone file: ' . $zoneFile);
        }
    }

    /**
     * Validate a DNS record label (name) against RFC 1123 / LDH rules.
     *
     * A label must:
     *  - Be 1–63 characters long
     *  - Contain only LDH (letters, digits, hyphens)
     *  - Not start or end with a hyphen
     *
     * @param string $label The record label to validate.
     *
     * @throws \RuntimeException When the label is invalid.
     */
    private function validateRecordLabel(string $label): void
    {
        if ($label === '' || strlen($label) > 63) {
            throw new \RuntimeException('DNS label must be 1–63 characters');
        }

        // RFC 1123: each label is alphanumerics and hyphens, not starting/ending with hyphen.
        if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i', $label)) {
            throw new \RuntimeException('DNS label contains invalid characters or starts/ends with a hyphen');
        }
    }

    /**
     * Validate a DNS record type string.
     *
     * Permitted types are the standard DNS record types that are safe to
     * write into a zone file (alphanumeric, 1–10 chars).
     *
     * @param string $type The record type to validate.
     *
     * @throws \RuntimeException When the type is invalid.
     */
    private function validateRecordType(string $type): void
    {
        if ($type === '' || strlen($type) > 10) {
            throw new \RuntimeException('DNS record type must be 1–10 characters');
        }

        // Restrict to well-known DNS record types to prevent injecting
        // arbitrary text that could be interpreted as directives.
        static $allowed = [
            'A' => true, 'AAAA' => true, 'CNAME' => true, 'TXT' => true,
            'MX' => true, 'NS' => true, 'SOA' => true, 'PTR' => true,
            'SRV' => true, 'SPF' => true, 'CAA' => true, 'DNAME' => true,
            'TLSA' => true, 'URI' => true,
        ];

        if (!isset($allowed[strtoupper($type)])) {
            throw new \RuntimeException('DNS record type is not a recognised standard type');
        }
    }

    /**
     * Validate a DNS record value has no control characters.
     *
     * Prevents injecting extra zone file lines via embedded CR/LF in the value.
     *
     * @param string $value The record value to validate.
     *
     * @throws \RuntimeException When the value contains control characters.
     */
    private function validateRecordValue(string $value): void
    {
        if (strpbrk($value, "\r\n") !== false) {
            throw new \RuntimeException('DNS record value must not contain newline characters');
        }
    }

    /**
     * Remove a DNS record from a zone file.
     *
     * @param string $zone  Zone name.
     * @param string $name  Record name.
     * @param string $type  Record type.
     *
     * @return void
     *
     * @throws \RuntimeException When the zone file cannot be read, the rewrite
     *                           cannot be pattern-matched, or the write fails.
     */
    public function removeRecord(string $zone, string $name, string $type): void
    {
        $zoneFile = $this->getZonePath($zone);

        if (!file_exists($zoneFile)) {
            return;
        }

        $content = @file_get_contents($zoneFile);
        if ($content === false) {
            throw new \RuntimeException('Failed to read zone file to remove a record from: ' . $zoneFile);
        }

        $nameQuoted = preg_quote($name, '/');
        $zoneQuoted = preg_quote($zone, '/');
        $typeQuoted = preg_quote($type, '/');
        $pattern = sprintf('/^%s\.%s\..*%s.*/m', $nameQuoted, $zoneQuoted, $typeQuoted);
        $newContent = preg_replace($pattern, '', $content);

        // `null` is a PCRE failure (backtrack/recursion limit), NOT "no
        // match" — an empty result is a legitimate ''. Branching on it used to
        // skip the rewrite and return normally, so a revoke reported success
        // with the record still in the zone file.
        if ($newContent === null) {
            throw new \RuntimeException(
                'Failed to pattern-match zone file while removing a record: '
                . $zoneFile . ' (' . preg_last_error_msg() . ')'
            );
        }

        if (@file_put_contents($zoneFile, $newContent, LOCK_EX) === false) {
            throw new \RuntimeException('Failed to write zone file after removing a record: ' . $zoneFile);
        }
    }

    /**
     * Update the SOA record for a zone.
     *
     * @param string $zone Zone name.
     *
     * @return void
     *
     * @throws \RuntimeException When the zone file cannot be read, the SOA
     *                           serial cannot be matched, or the write fails.
     */
    public function updateSoa(string $zone): void
    {
        $zoneFile = $this->getZonePath($zone);

        if (!file_exists($zoneFile)) {
            return;
        }

        $content = @file_get_contents($zoneFile);
        if ($content === false) {
            throw new \RuntimeException('Failed to read zone file to refresh its SOA: ' . $zoneFile);
        }

        $serial = date('YmdHis');

        // `false` is a PCRE failure and `0` is "this zone has no SOA line" —
        // the truthy test used to route BOTH into a silent return, so a
        // pattern-engine failure refreshed nothing while reporting success.
        // The 0 arm stays a legitimate no-op (see the existing-zone-without-
        // SOA case in the tests).
        $matched = preg_match('/(\d+\s+IN\s+SOA\s+.+?\s+)([0-9]+)/s', $content, $matches);
        if ($matched === false) {
            throw new \RuntimeException(
                'Failed to pattern-match zone file while refreshing its SOA: '
                . $zoneFile . ' (' . preg_last_error_msg() . ')'
            );
        }

        if ($matched === 0) {
            return;
        }

        $content = str_replace($matches[2], $serial, $content);

        if (@file_put_contents($zoneFile, $content, LOCK_EX) === false) {
            throw new \RuntimeException('Failed to write zone file after refreshing its SOA: ' . $zoneFile);
        }
    }

    /**
     * Get the path to a zone file.
     *
     * @param string $zone Zone name.
     *
     * @return string Absolute path to zone file.
     */
    private function getZonePath(string $zone): string
    {
        return $this->zoneDir . '/' . $zone . '.zone';
    }

    /**
     * Ensure the zone directory exists.
     *
     * @param string $zone Zone name.
     *
     * @return void
     *
     * @throws \RuntimeException When the directory does not exist and cannot be
     *                           created (unwritable parent, disk full, ...).
     */
    private function ensureZoneDirExists(string $zone): void
    {
        $dir = dirname($this->getZonePath($zone));
        if (is_dir($dir)) {
            return;
        }

        // The second is_dir() is the mkdir race, not a redundancy: a parallel
        // allocation for the same zone can create it between the probe above
        // and this call, which makes mkdir return false for a reason that is
        // not a failure. Anything that leaves no directory is a failure and
        // must throw — an unchecked mkdir(false) used to let the very next
        // file_put_contents() fail too, and BOTH faults were swallowed.
        if (@mkdir($dir, 0755, true) === false && !is_dir($dir)) {
            throw new \RuntimeException('Failed to create zone directory: ' . $dir);
        }
    }
}
