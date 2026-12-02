<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use InvalidArgumentException;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\Dns\StaticZoneManager;
use Workerman\MySQL\Connection;

/**
 * Manages DNS aliases (subdomains) for enrolled servers.
 *
 * Responsibilities:
 *   - Allocate a unique subdomain when a server requests one
 *   - Store subdomain mappings in the database
 *   - Create/remove DNS records via the configured DNS provider
 *   - Provision and manage TLS certificates
 *
 * @package Phlix\Hub\Hub
 */
class DnsAliasManager
{
    public const string DOMAIN = 'phlix.media';

    /** Subdomain length (8 chars). */
    private const int SUBDOMAIN_LENGTH = 8;

    /**
     * @param Connection                                  $db           MySQL connection.
     * @param StaticZoneManager                          $dnsProvider  DNS provider for record management.
     * @param TlsCertificateManager                      $certManager TLS certificate manager.
     * @param \Phlix\Hub\Common\Logger\StructuredLogger    $logger      Application logger.
     * @param string                                      $providerType DNS provider type.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly StaticZoneManager $dnsProvider,
        private readonly TlsCertificateManager $certManager,
        private readonly \Phlix\Hub\Common\Logger\StructuredLogger $logger,
        private readonly string $providerType = 'static',
    ) {
    }

    /**
     * Allocate a unique subdomain for a server.
     *
     * Generates a deterministic 8-char subdomain based on sha256(server_id).
     * If the server already has a subdomain allocated, returns the existing one.
     *
     * @param string $serverId Hub-assigned server UUID.
     *
     * @return string The allocated subdomain label (e.g. "abc12345").
     *
     * @throws InvalidArgumentException When server is not found.
     *
     */
    public function allocateSubdomain(string $serverId): string
    {
        $existing = $this->getSubdomain($serverId);
        if ($existing !== null) {
            return $existing;
        }

        $subdomain = $this->generateSubdomain($serverId);

        $this->db->query(
            'UPDATE servers SET subdomain = :subdomain WHERE id = :id',
            [
                'subdomain' => $subdomain,
                'id' => $serverId,
            ],
        );

        // Review hub Minor 43: the UPDATE above and the DNS writes below were
        // an unguarded DB-then-DNS sequence — any provider failure left the
        // `servers.subdomain` row claiming an alias that does not resolve,
        // and the existing-subdomain short-circuit at the top of this method
        // then made the state PERMANENT (retries return the phantom label;
        // the record is never written). Cure: on any provider throw, revert
        // the row to its previous NULL state, log at error, and rethrow so
        // the caller still sees the failure. Retryability is total: the label
        // is deterministic in server_id and StaticZoneManager::addRecord() is
        // idempotent (skips a byte-ident existing line), so a clean revert
        // lets the next allocation redo the whole step.
        //
        // Disclosed residual window: if addRecord() SUCCEEDS but updateSoa()
        // throws, the revert removes the DB row while the zone file keeps the
        // orphan A-record line. The next attempt re-adds the identical line
        // (addRecord no-ops) and completes updateSoa — the orphan is inert
        // ('0.0.0.0' placeholder value, deleted with the zone) and converges,
        // so this is drift-repair, not drift-proofing.
        try {
            $this->dnsProvider->addRecord(self::DOMAIN, $subdomain, 'A', '0.0.0.0');
            $this->dnsProvider->updateSoa(self::DOMAIN);
        } catch (\Throwable $dnsFailure) {
            try {
                $this->db->query(
                    'UPDATE servers SET subdomain = NULL WHERE id = :id',
                    ['id' => $serverId],
                );
            } catch (\Throwable $revertFailure) {
                // The drift is now BOTH sides' fault — scream with both
                // contexts, but never mask the DNS failure that got us here.
                $this->logger->error('Subdomain revert FAILED after DNS error — row left claiming an alias', [
                    'server_id' => $serverId,
                    'subdomain' => $subdomain,
                    'dns_error' => $dnsFailure->getMessage(),
                    'revert_error' => $revertFailure->getMessage(),
                    'dns_provider' => $this->providerType,
                ]);
            }

            $this->logger->error('Subdomain allocation rolled back after DNS provider failure', [
                'server_id' => $serverId,
                'subdomain' => $subdomain,
                'error' => $dnsFailure->getMessage(),
                'dns_provider' => $this->providerType,
            ]);

            throw $dnsFailure;
        }

        // NOTE: TLS provisioning is intentionally NOT triggered here.
        // In this build TlsCertificateManager::provisionCertificate()
        // throws RuntimeException (ACME not implemented); operators
        // install certs out-of-band — see phlix-docs/docs/hub-admin/tls.md.
        // Allocating the subdomain (DNS record + DB row) must still
        // succeed independently. Use refreshCertificate() for an
        // explicit cert-refresh call site that surfaces the
        // limitation as HTTP 501.

        $this->logger->info('Subdomain allocated', [
            'server_id' => $serverId,
            'subdomain' => $subdomain,
            'dns_provider' => $this->providerType,
        ]);

        return $subdomain;
    }

    /**
     * Get the allocated subdomain for a server.
     *
     * The `LIMIT 1` is belt-and-braces: since migration
     * 059_servers_subdomain_unique, `servers.subdomain` carries UNIQUE KEY
     * uk_servers_subdomain, so a non-NULL label can never exist on more than
     * one row — there is no second row for the clause to silently skip.
     *
     * @param string $serverId Server UUID.
     *
     * @return string|null Subdomain label or null if not allocated.
     *
     */
    public function getSubdomain(string $serverId): ?string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT subdomain FROM servers WHERE id = :id AND subdomain IS NOT NULL LIMIT 1',
            ['id' => $serverId],
        );

        if (empty($rows)) {
            return null;
        }

        /** @var string|null $subdomain */
        $subdomain = $rows[0]['subdomain'] ?? null;

        return $subdomain;
    }

    /**
     * Resolve a subdomain to its server ID.
     *
     * Under migration 059_servers_subdomain_unique the equality predicate on
     * `subdomain` matches at most one row by DB constraint, so the reverse
     * lookup is deterministic. LIMIT 1 is retained only as a defensive shape;
     * the check-then-act TOCTOU in ensureUnique now fails loud (1062) at the
     * UPDATE rather than silently creating an ambiguous second claim.
     *
     * @param string $subdomain Subdomain label.
     *
     * @return string|null Server ID or null if subdomain is not allocated.
     *
     */
    public function resolve(string $subdomain): ?string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            ['subdomain' => $subdomain],
        );

        if (empty($rows)) {
            return null;
        }

        /** @var string $serverId */
        $serverId = $rows[0]['id'];

        return $serverId;
    }

    /**
     * Revoke a server's subdomain.
     *
     * Removes the DNS record and clears the subdomain from the database.
     *
     * @param string $serverId Server UUID.
     *
     * @return void
     *
     */
    public function revokeSubdomain(string $serverId): void
    {
        $subdomain = $this->getSubdomain($serverId);
        if ($subdomain === null) {
            return;
        }

        $this->dnsProvider->removeRecord(self::DOMAIN, $subdomain, 'A');
        $this->dnsProvider->updateSoa(self::DOMAIN);

        $this->db->query(
            'UPDATE servers SET subdomain = NULL WHERE id = :id',
            ['id' => $serverId],
        );

        $this->logger->info('Subdomain revoked', [
            'server_id' => $serverId,
            'subdomain' => $subdomain,
        ]);
    }

    /**
     * Refresh the TLS certificate for a subdomain.
     *
     * In this build, automated ACME provisioning is not implemented;
     * {@see TlsCertificateManager::provisionCertificate()} throws
     * {@see \RuntimeException}. Callers should catch it and surface
     * a 501 Not Implemented to the client. See phlix-docs/docs/hub-admin/tls.md.
     *
     * @param string $serverId Server UUID.
     *
     * @return bool True if renewal succeeded.
     *
     * @throws \RuntimeException When ACME provisioning is not implemented.
     *
     */
    public function refreshCertificate(string $serverId): bool
    {
        $subdomain = $this->getSubdomain($serverId);
        if ($subdomain === null) {
            return false;
        }

        return $this->certManager->provisionCertificate($subdomain);
    }

    /**
     * Get the FQDN for a subdomain.
     *
     * @param string $subdomain Subdomain label.
     *
     * @return string FQDN (e.g. "abc12345.phlix.media").
     *
     */
    public function getFqdn(string $subdomain): string
    {
        return $subdomain . '.' . self::DOMAIN;
    }

    /**
     * Generate a deterministic subdomain from a server ID.
     *
     * Uses the first 8 characters of the sha256 hash of the server ID,
     * taken verbatim from the lowercase hex digest (charset [0-9a-f]).
     *
     * @param string $serverId Server UUID.
     *
     * @return string 8-character subdomain label matching /^[0-9a-f]{8}$/.
     *
     */
    private function generateSubdomain(string $serverId): string
    {
        $hash = hash('sha256', $serverId);
        $subdomain = substr($hash, 0, self::SUBDOMAIN_LENGTH);

        return $this->ensureUnique($subdomain, $serverId);
    }

    /**
     * Ensure subdomain uniqueness by appending chars if collision.
     *
     * @param string $subdomain Initial subdomain.
     * @param string $serverId  Server ID for additional entropy.
     *
     * @return string Unique subdomain.
     */
    private function ensureUnique(string $subdomain, string $serverId): string
    {
        $candidate = $subdomain;
        $counter = 0;

        while ($this->subdomainExists($candidate) && $counter < 100) {
            $hash = hash('sha256', $serverId . $counter);
            $candidate = substr($hash, 0, self::SUBDOMAIN_LENGTH);
            $counter++;
        }

        return $candidate;
    }

    /**
     * Check if a subdomain already exists in the database.
     *
     * A check-then-act probe (ensureUnique): two racing allocations could both
     * see "free" here. That is no longer a silent corruption — since migration
     * 059 the loser's UPDATE in allocateSubdomain fails loud with 1062 on
     * uk_servers_subdomain before any DNS record is written, and the row keeps
     * its NULL subdomain, so the retry reallocates cleanly.
     *
     * @param string $subdomain Subdomain label.
     *
     * @return bool True if subdomain is already allocated.
     */
    private function subdomainExists(string $subdomain): bool
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM servers WHERE subdomain = :subdomain LIMIT 1',
            ['subdomain' => $subdomain],
        );

        return !empty($rows);
    }
}
