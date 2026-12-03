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
 * DTO representing a library shared with the current user.
 *
 * This is what a collaborator sees when browsing "Shared with me".
 *
 * @package Phlix\Hub\Hub
 */
final class SharedLibraryDto
{
    /**
     * @param string      $shareId          Share UUID.
     * @param string      $ownerUserId       Owner's user UUID.
     * @param string      $ownerName         Owner's display name.
     * @param string      $serverId         Server UUID.
     * @param string      $serverName       Human-readable server name.
     * @param string      $libraryId        Library UUID on the server — or the
     *                                      '' all-libraries sentinel when the
     *                                      grant covers every library
     *                                      (CHAR(36) NOT NULL storage per
     *                                      migration 065; the wildcard is
     *                                      not an identifier).
     * @param string      $libraryName      Human-readable library name.
     * @param int         $libraryItemCount Approximate item count in library.
     * @param string      $permissionLevel  Permission level (read or readwrite).
     * @param array<int, string> $accessUrls  URLs to access the library (direct + relay).
     * @param int|null    $expiresAt         Unix timestamp when share expires, or null.
     * @param int|null    $createdAt         Unix timestamp when the share was created, or null.
     * @param string      $serverLiveness    Hub-vantage reachability of the hosting server
     *                                       (ShareServerLiveness::REACHABLE/UNREACHABLE/UNKNOWN).
     *                                       Defaults to UNKNOWN: an absent signal must never read as false-live.
     * @param int|null    $serverLastSeenAt  UNIX epoch of the server's last heartbeat, or null when never seen.
     * @param bool        $serverRelayActive True when the server holds an open relay tunnel to the hub right now.
     */
    public function __construct(
        public readonly string $shareId,
        public readonly string $ownerUserId,
        public readonly string $ownerName,
        public readonly string $serverId,
        public readonly string $serverName,
        public readonly string $libraryId,
        public readonly string $libraryName,
        public readonly int $libraryItemCount,
        public readonly string $permissionLevel,
        public readonly array $accessUrls,
        public readonly ?int $expiresAt = null,
        public readonly ?int $createdAt = null,
        public readonly string $serverLiveness = ShareServerLiveness::UNKNOWN,
        public readonly ?int $serverLastSeenAt = null,
        public readonly bool $serverRelayActive = false,
    ) {
    }

    /**
     * Returns true when the share grants write permission.
     */
    public function canWrite(): bool
    {
        return $this->permissionLevel === LibraryShare::PERMISSION_READWRITE;
    }

    /**
     * Convert to array for JSON serialization.
     *
     * Wire note (tunnel-033): 'library_id' may carry the '' all-libraries
     * sentinel instead of a UUID — consumers must treat '' as the wildcard
     * grant and never render or re-validate it as an identifier.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'share_id' => $this->shareId,
            'owner_user_id' => $this->ownerUserId,
            'owner_name' => $this->ownerName,
            'server_id' => $this->serverId,
            'server_name' => $this->serverName,
            'library_id' => $this->libraryId,
            'library_name' => $this->libraryName,
            'library_item_count' => $this->libraryItemCount,
            'permission_level' => $this->permissionLevel,
            'access_urls' => $this->accessUrls,
            'created_at' => $this->createdAt,
            'expires_at' => $this->expiresAt,
            // Hub-vantage liveness trio [review hub__casualgamer M3]: additive,
            // trusted by the hub-local SPA; older consumers ignore unknown keys.
            'server_liveness' => $this->serverLiveness,
            'server_last_seen_at' => $this->serverLastSeenAt,
            'server_relay_active' => $this->serverRelayActive,
        ];
    }
}
