<?php

/**
 * Phlix hub component: Logger.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Logger;

use Phlix\Hub\Hub\AuditLogRepository;

use function mb_substr;

/**
 * Specialised logger for security and audit events on the hub.
 *
 * Mirrors `phlix-server`'s `\Phlix\Common\Logger\AuditLogger` minus the
 * plugin-specific helpers; the hub does not host plugins so
 * `logPluginAction()` is intentionally omitted.
 *
 * Every method writes to the configured `audit` channel — see
 * {@see \Phlix\Hub\Common\Logger\LogChannels::AUDIT}. The channel writes
 * to `.logs/audit.log` by default (config/logger.php).
 *
 * When an {@see AuditLogRepository} is available, each event is ALSO persisted
 * to the `audit_logs` database table, which is what makes it queryable through
 * `GET /api/v1/me/audit-logs` and the admin dashboard activity feed.
 *
 * ⚠ `$auditRepo` is nullable for the benefit of unit tests and of
 * `phlix-server`'s mirror of this class — **not** because production may omit
 * it. It stayed `null` in production from H.5b until S269 because
 * `AuthServicesProvider` bound this class with an explicit `factory()` closure
 * that passed one argument, and an explicit closure bypasses PHP-DI autowiring,
 * so nothing ever filled the gap. Every `$this->auditRepo?->log(...)` below then
 * short-circuited silently. If you add a construction site, pass the repository.
 *
 * PII discipline (S-hub-once-08 / hub-once-034, hub-once-038): signup and
 * auth-failure events carry username/email/identifier context ONLY as
 * correlation fingerprints — plaintext signup identifiers never land in the
 * `audit_logs` resource/context columns, nor in the audit file channel.
 * Security rows additionally persist the request IP and User-Agent into their
 * dedicated columns when the caller has them ("when available" is enforced by
 * {@see self::presentOrNull()}: empty strings never reach the DB).
 *
 * @package Phlix\Hub\Common\Logger
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class AuditLogger
{
    /**
     * @param StructuredLogger    $logger   Underlying channel-bound logger.
     * @param AuditLogRepository|null $auditRepo Optional DB-backed audit repo.
     *
     * @since H.5b Added nullable $auditRepo parameter.
     */
    public function __construct(
        private readonly StructuredLogger $logger,
        private readonly ?AuditLogRepository $auditRepo = null,
    ) {
    }

    /**
     * Context keys whose string values are plaintext PII and must never be
     * persisted verbatim in an audit trail (S-hub-once-08).
     */
    private const array PII_CONTEXT_KEYS = ['username', 'email', 'identifier'];

    /**
     * Ceiling on the number of characters of a peer-supplied disconnect reason
     * that may ride into the `audit_logs.action` column (finding
     * hub-tunnel-013).
     *
     * The column is `VARCHAR(128)` (migrations/029_audit_logs.sql), and the
     * width is measured in characters, not bytes — the hub's established
     * measurement law (mb_strlen/mb_substr), the same shape
     * {@see \Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware::MAX_AUDITED_REQUEST_ID_CHARS}
     * took for the other peer-controlled string this class writes.
     */
    public const int MAX_AUDITED_ACTION_CHARS = 128;

    /**
     * Correlation fingerprint for a plaintext identifier (username, email, …).
     *
     * The estate hashing idiom: the same truncated SHA-256 used by
     * `phlix-server`'s `SdApiClient::usernameFingerprint()` (16 hex chars) and
     * by this hub's R20-04 claim-code fingerprints. Not intended as a secret
     * hash — it exists so an investigator can correlate a known identifier
     * across audit rows without the trail ever storing the plaintext.
     */
    public static function identifierFingerprint(string $identifier): string
    {
        return substr(hash('sha256', $identifier), 0, 16);
    }

    /**
     * Structural PII guard for free-form audit context arrays.
     *
     * String values under a {@see PII_CONTEXT_KEYS} key are replaced by their
     * {@see identifierFingerprint()} and renamed to `<key>_fp`, so the
     * redaction is visible in the row itself. Pre-fingerprinted `<key>_fp`
     * keys and every other key pass through untouched — this is the
     * defense-in-depth net beneath call sites that already fingerprint.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function redactPii(array $context): array
    {
        /** @var array<string, mixed> $redacted */
        $redacted = [];
        /** @psalm-suppress MixedAssignment context values are mixed by contract; each branch below either fingerprints or passes the value through untouched */
        foreach ($context as $key => $value) {
            if (is_string($value) && in_array($key, self::PII_CONTEXT_KEYS, true)) {
                $redacted[$key . '_fp'] = self::identifierFingerprint($value);
                continue;
            }
            /** @psalm-suppress MixedAssignment deliberate pass-through of a mixed audit value (redaction net, never reshaping) */
            $redacted[$key] = $value;
        }

        return $redacted;
    }

    /**
     * "When available" normaliser for request-scoped client facts: null and
     * the empty string both mean "the caller has nothing" — an empty
     * ip_address/user_agent column is never written.
     */
    private static function presentOrNull(?string $value): ?string
    {
        return $value !== null && $value !== '' ? $value : null;
    }

    /**
     * Record a successful or failed login attempt.
     *
     * @param string  $userId     UUID of the user (or empty string when unknown).
     * @param string  $deviceId   Opaque device/session identifier.
     * @param bool    $success    Whether authentication succeeded.
     * @param ?string $reason     Optional human-readable reason (e.g. "bad_password").
     * @param ?string $ipAddress  Requesting client IP when the caller has one (S-hub-once-08).
     * @param ?string $userAgent  Client User-Agent when the caller has one (S-hub-once-08).
     */
    public function logLogin(
        string $userId,
        string $deviceId,
        bool $success,
        ?string $reason = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): void {
        $ip = self::presentOrNull($ipAddress);
        $ua = self::presentOrNull($userAgent);

        $context = [
            'event' => 'login',
            'user_id' => $userId,
            'device_id' => $deviceId,
            'success' => $success,
            'reason' => $reason,
        ];
        if ($ip !== null) {
            $context['ip_address'] = $ip;
        }
        if ($ua !== null) {
            $context['user_agent'] = $ua;
        }

        $this->logger->info('User login attempt', $context);

        $this->auditRepo?->log(
            event: 'login',
            userId: $userId,
            deviceId: $deviceId,
            success: $success,
            reason: $reason,
            ipAddress: $ip,
            userAgent: $ua,
        );
    }

    /**
     * Record a successful logout.
     */
    public function logLogout(string $userId, string $sessionId): void
    {
        $this->logger->info('User logout', [
            'event' => 'logout',
            'user_id' => $userId,
            'session_id' => $sessionId,
        ]);

        $this->auditRepo?->log(
            event: 'logout',
            userId: $userId,
            sessionId: $sessionId,
        );
    }

    /**
     * Record a generic auth failure (rate limiting, invalid credentials, etc.).
     *
     * The context passes through {@see redactPii()} before EITHER sink sees
     * it: a plaintext username/email/identifier value can never land in the
     * audit file channel or the `audit_logs` columns (S-hub-once-08).
     *
     * @param string               $reason     Short machine-friendly tag.
     * @param array<string, mixed> $context    Additional structured context.
     * @param ?string              $ipAddress  Requesting client IP when the caller has one.
     * @param ?string              $userAgent  Client User-Agent when the caller has one.
     */
    public function logFailedAuth(
        string $reason,
        array $context = [],
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): void {
        $safeContext = self::redactPii($context);
        $ip = self::presentOrNull($ipAddress);
        $ua = self::presentOrNull($userAgent);

        $fileContext = array_merge([
            'event' => 'auth_failure',
            'reason' => $reason,
        ], $safeContext);
        if ($ip !== null) {
            $fileContext['ip_address'] = $ip;
        }
        if ($ua !== null) {
            $fileContext['user_agent'] = $ua;
        }

        $this->logger->warning('Authentication failure', $fileContext);

        $this->auditRepo?->log(
            event: 'auth_failure',
            reason: $reason,
            context: $safeContext,
            ipAddress: $ip,
            userAgent: $ua,
        );
    }

    /**
     * Record a permission-denied / authz failure.
     */
    public function logPermissionDenied(string $userId, string $resource, string $action): void
    {
        $this->logger->warning('Permission denied', [
            'event' => 'permission_denied',
            'user_id' => $userId,
            'resource' => $resource,
            'action' => $action,
        ]);

        $this->auditRepo?->log(
            event: 'permission_denied',
            userId: $userId,
            resource: $resource,
            action: $action,
        );
    }

    /**
     * Record a fresh user signup. Separate from login so dashboards can
     * count the two cardinalities independently.
     *
     * PII discipline (S-hub-once-08 / hub-once-034): the username and email
     * are persisted only as {@see identifierFingerprint()} correlation
     * hashes — `resource` carries the username fingerprint, `context_json`
     * the `*_fp` pair — so a plaintext signup identifier never lands in the
     * audit trail (nor in the audit file channel).
     *
     * @param string  $userId     New user's UUID.
     * @param string  $username   Plaintext username; fingerprinted at the boundary.
     * @param string  $email      Plaintext email; fingerprinted at the boundary.
     * @param ?string $ipAddress  Requesting client IP when the caller has one.
     * @param ?string $userAgent  Client User-Agent when the caller has one.
     */
    public function logSignup(
        string $userId,
        string $username,
        string $email,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): void {
        $resource = self::identifierFingerprint($username);
        $safeContext = self::redactPii(['username' => $username, 'email' => $email]);
        $ip = self::presentOrNull($ipAddress);
        $ua = self::presentOrNull($userAgent);

        $context = array_merge(['event' => 'signup', 'user_id' => $userId], $safeContext);
        if ($ip !== null) {
            $context['ip_address'] = $ip;
        }
        if ($ua !== null) {
            $context['user_agent'] = $ua;
        }

        $this->logger->info('User signup', $context);

        $this->auditRepo?->log(
            event: 'signup',
            userId: $userId,
            resource: $resource,
            context: $safeContext,
            ipAddress: $ip,
            userAgent: $ua,
        );
    }

    /**
     * Record a successful server claim (M-HUB-12).
     *
     * The persisted claim event deliberately sits on the SUCCESS, not the
     * failed guesses: `ClaimRequestHandler::handleClaimCode` writes file-log
     * warnings only for refusals (per-guess audit_logs rows were an
     * attacker-paced disk-growth vector — review hub__exploiter M1). A server
     * enrolling into a user's account is the security-relevant transition, so
     * that is what the permanent trail carries. The claim-code fingerprint
     * rides along (R20-04 law: never the plaintext code), correlating the row
     * with the file-log refusal/creation chain.
     *
     * @param string $userId              User who claimed the server.
     * @param string $serverId            Newly enrolled server id.
     * @param string $claimCodeFingerprint R20-04 fingerprint of the redeemed code.
     */
    public function logServerClaim(string $userId, string $serverId, string $claimCodeFingerprint): void
    {
        $this->logger->info('Server claim succeeded', [
            'event' => 'server_claim',
            'user_id' => $userId,
            'server_id' => $serverId,
            'claim_code_fp' => $claimCodeFingerprint,
        ]);

        $this->auditRepo?->log(
            event: 'server_claim',
            userId: $userId,
            resource: $serverId,
            success: true,
            context: ['claim_code_fp' => $claimCodeFingerprint],
        );
    }

    /**
     * Record a library-share grant landing (hub-tunnel-069 / S-tunnel-049).
     *
     * Persisted on the SUCCESS of the mutation only — a refused grant (absent
     * user, non-owner, cap, duplicate tuple) throws before the caller reaches
     * this method and must leave no row, the same events-not-attempts law
     * {@see logServerClaim()} states for the claim surface. One row covers
     * both grant shapes (fresh INSERT and reactivate of a revoked row): the
     * security-relevant fact is that collaborator X can now read library L on
     * server S, whichever write form produced it.
     *
     * @param string $ownerId        Granting owner's user UUID (the actor).
     * @param string $shareId        Share row id (resource the grant created).
     * @param string $collaboratorId Granted collaborator's user UUID.
     * @param string $serverId       Server the library lives on.
     * @param string $libraryId      Library UUID ('' = all-libraries sentinel).
     * @param string $permission     Granted permission level.
     */
    public function logLibraryShareGrant(
        string $ownerId,
        string $shareId,
        string $collaboratorId,
        string $serverId,
        string $libraryId,
        string $permission,
    ): void {
        $this->logger->info('Library share granted', [
            'event' => 'library_share_grant',
            'user_id' => $ownerId,
            'share_id' => $shareId,
            'collaborator_id' => $collaboratorId,
            'server_id' => $serverId,
            'library_id' => $libraryId,
            'permission' => $permission,
        ]);

        $this->auditRepo?->log(
            event: 'library_share_grant',
            userId: $ownerId,
            resource: $shareId,
            action: 'grant',
            context: [
                'collaborator_id' => $collaboratorId,
                'server_id' => $serverId,
                'library_id' => $libraryId,
                'permission' => $permission,
            ],
        );
    }

    /**
     * Record a library-share revocation landing (hub-tunnel-069 / S-tunnel-049).
     *
     * Only a write that actually flipped `revoked_at` reaches this method:
     * the handler's idempotent already-revoked return and every refusal arm
     * (404/403/409) leave no row — the trail records the state change, not
     * the intent (tunnel-017 log law, applied durably).
     *
     * @param string $ownerId Owner who revoked the grant (the actor).
     * @param string $shareId Share row id revoked.
     */
    public function logLibraryShareRevoke(string $ownerId, string $shareId): void
    {
        $this->logger->info('Library share revoked', [
            'event' => 'library_share_revoke',
            'user_id' => $ownerId,
            'share_id' => $shareId,
        ]);

        $this->auditRepo?->log(
            event: 'library_share_revoke',
            userId: $ownerId,
            resource: $shareId,
            action: 'revoke',
        );
    }

    /**
     * Record a nightly retention prune of a retired invite link
     * (hub-tunnel-045 / S-tunnel-029).
     *
     * The sweep HARD-deletes the row, so this entry is the only surviving
     * evidence the invite ever existed: it names the owner (the actor whose
     * link it was), the invite (resource), HOW it ended (the dedicated
     * `reason` column — 'revoked' or 'expired') and what it pointed at
     * (server / library / end-time in context). A deleted row that cannot be
     * attributed is an audit hole, and the whole reason the sweep may delete
     * at all is that this line rides with every delete.
     *
     * ⚠ Written only after the sweep's DELETE reported an affected-row verdict
     * of 1 for THIS id — the trail is evidence of the write, never of the
     * intent (tunnel-017 log law, the same discipline
     * {@see self::logLibraryShareRevoke()} applies).
     *
     * @param string    $ownerId  Invite owner's user UUID (the granting actor).
     * @param string    $inviteId Pruned invite row id.
     * @param string    $serverId Server the invite targeted.
     * @param string    $libraryId Library the invite targeted; null = all libraries.
     * @param string    $reason   End state that made the row collectible ('revoked' | 'expired').
     * @param int|null  $endedAt  Epoch of that end stamp (revoke time, or expiry time).
     */
    public function logInviteLinkPruned(
        string $ownerId,
        string $inviteId,
        string $serverId,
        string $libraryId,
        string $reason,
        ?int $endedAt,
    ): void {
        $this->logger->info('Invite link pruned by retention sweep', [
            'event' => 'invite_link_pruned',
            'user_id' => $ownerId,
            'invite_id' => $inviteId,
            'server_id' => $serverId,
            'library_id' => $libraryId,
            'reason' => $reason,
            'ended_at' => $endedAt,
        ]);

        $this->auditRepo?->log(
            event: 'invite_link_pruned',
            userId: $ownerId,
            resource: $inviteId,
            action: 'prune',
            reason: $reason,
            context: [
                'server_id' => $serverId,
                'library_id' => $libraryId,
                'ended_at' => $endedAt,
            ],
        );
    }

    /**
     * Record a nightly retention prune of a retired library share
     * (hub-tunnel-046 / S-tunnel-029).
     *
     * Sibling of {@see self::logInviteLinkPruned()} for the other soft-delete-
     * only sharing table, and the same law: the row is gone, so this entry is
     * what keeps a pruned grant attributable — owner (actor), share (resource),
     * the party it was granted to, the server and library it unlocked, the
     * permission it carried, and how it ended.
     *
     * ⚠ Written only after the sweep's DELETE reported an affected-row verdict
     * of 1 for THIS id (tunnel-017 log law).
     *
     * @param string   $ownerId        Grant owner's user UUID (the actor).
     * @param string   $shareId        Pruned share row id.
     * @param string   $collaboratorId Granted collaborator's user UUID.
     * @param string   $serverId       Server the library lives on.
     * @param string   $libraryId      Library UUID ('' = all-libraries sentinel).
     * @param string   $permission     Permission level the grant carried.
     * @param string   $reason         End state that made the row collectible ('revoked' | 'expired').
     * @param int|null $endedAt        Epoch of that end stamp.
     */
    public function logLibrarySharePruned(
        string $ownerId,
        string $shareId,
        string $collaboratorId,
        string $serverId,
        string $libraryId,
        string $permission,
        string $reason,
        ?int $endedAt,
    ): void {
        $this->logger->info('Library share pruned by retention sweep', [
            'event' => 'library_share_pruned',
            'user_id' => $ownerId,
            'share_id' => $shareId,
            'collaborator_id' => $collaboratorId,
            'server_id' => $serverId,
            'library_id' => $libraryId,
            'permission' => $permission,
            'reason' => $reason,
            'ended_at' => $endedAt,
        ]);

        $this->auditRepo?->log(
            event: 'library_share_pruned',
            userId: $ownerId,
            resource: $shareId,
            action: 'prune',
            reason: $reason,
            context: [
                'collaborator_user_id' => $collaboratorId,
                'server_id' => $serverId,
                'library_id' => $libraryId,
                'permission' => $permission,
                'ended_at' => $endedAt,
            ],
        );
    }

    /**
     * Record a voluntary server deregistration landing (hub-tunnel-069 /
     * S-tunnel-049).
     *
     * The actor here is the server (authenticated by its enrollment JWT), not
     * a logged-in user, so `user_id` stays NULL and the server id is the
     * resource — an enrollment carries no user session to name. A refused
     * deregistration (bad/expired JWT, row already gone) throws before the
     * caller reaches this method and leaves no row.
     *
     * @param string $serverId Deregistered server UUID.
     */
    public function logServerDeregister(string $serverId): void
    {
        $this->logger->info('Server deregistered', [
            'event' => 'server_deregister',
            'server_id' => $serverId,
        ]);

        $this->auditRepo?->log(
            event: 'server_deregister',
            resource: $serverId,
            action: 'deregister',
        );
    }

    /**
     * Record an admin-initiated action on a target resource (HUB-A09-2).
     *
     * The context passes through {@see redactPii()} before EITHER sink sees
     * it, the same law the auth-path writers state (S-hub-once-08): a
     * plaintext username/email/identifier value can never land in the audit
     * file channel or the `audit_logs` context column (phlix-hub-once-010).
     *
     * @param string               $userId   Admin user id performing the action.
     * @param string               $action   Short machine-friendly action tag
     *                                       (e.g. "request.approve").
     * @param string               $resource Resource id the action targets.
     * @param array<string, mixed> $context  Additional structured context.
     */
    public function logAdminAction(string $userId, string $action, string $resource, array $context = []): void
    {
        $safeContext = self::redactPii($context);

        $this->logger->info('Admin action', array_merge([
            'event' => 'admin_action',
            'user_id' => $userId,
            'action' => $action,
            'resource' => $resource,
        ], $safeContext));

        $this->auditRepo?->log(
            event: 'admin_action',
            userId: $userId,
            action: $action,
            resource: $resource,
            context: $safeContext,
        );
    }

    /**
     * Audit actor identity for one-shot CLI mutations (S-hub-identity-09).
     *
     * A `bin/phlix` command has no session, no token and no HTTP request, so
     * the only principal that can be named honestly is the OS user that ran
     * the process. Resolution order: `cli:<name>` from posix_getpwuid of the
     * effective uid; `cli:uid:<euid>` when the name is unavailable (account
     * outside passwd, or the extension is absent); `cli:unknown` when even the
     * euid is not — the same fail-loud-with-a-fallback posture as
     * `Ed25519KeyManager`'s posix idiom, never a fabricated identity.
     */
    public static function cliActor(): string
    {
        if (!function_exists('posix_geteuid')) {
            return 'cli:unknown';
        }

        $euid = posix_geteuid();
        $entry = function_exists('posix_getpwuid') ? posix_getpwuid($euid) : false;
        if (is_array($entry) && $entry['name'] !== '') {
            return 'cli:' . $entry['name'];
        }

        return 'cli:uid:' . $euid;
    }

    /**
     * Record a mutation performed by a one-shot CLI admin command
     * (S-hub-identity-09).
     *
     * Same `admin_action` event vocabulary as {@see logAdminAction()} so the
     * dashboards read one event family, but the actor is the process owner,
     * not a hub user id: `user_id` stays NULL (audit_logs has no FK and the
     * CLI has no session) and the identity rides in `context.actor` as
     * {@see cliActor()}. Context passes through the same PII redaction net as
     * the auth paths before EITHER sink sees it — a command that knows a
     * plaintext username must fingerprint it at the call site; this guard is
     * the belt beneath.
     *
     * @param string               $action   Machine-friendly action tag (e.g. "user.created").
     * @param string               $resource Resource id the mutation targeted (user UUID, client_id).
     * @param array<string, mixed> $context  Additional structured context (PII-free by law).
     */
    public function logCliAction(string $action, string $resource, array $context = []): void
    {
        $actor = self::cliActor();
        $safeContext = self::redactPii($context);

        $this->logger->info('CLI admin action', array_merge([
            'event' => 'admin_action',
            'actor' => $actor,
            'action' => $action,
            'resource' => $resource,
        ], $safeContext));

        $this->auditRepo?->log(
            event: 'admin_action',
            resource: $resource,
            action: $action,
            context: array_merge(['actor' => $actor], $safeContext),
        );
    }

    /**
     * Record a hub federation connection attempt.
     *
     * @param string  $peerId   Peer UUID.
     * @param string  $peerName Human-readable peer name.
     * @param string  $peerUrl  Public peer URL.
     * @param bool    $success  Whether the connection succeeded.
     * @param ?string $reason   Optional reason for failure.
     */
    public function logHubConnect(
        string $peerId,
        string $peerName,
        string $peerUrl,
        bool $success,
        ?string $reason = null,
    ): void {
        $this->logger->info('Hub connected', [
            'event' => 'hub_connect',
            'peer_id' => $peerId,
            'peer_name' => $peerName,
            'peer_url' => $peerUrl,
            'success' => $success,
            'reason' => $reason,
        ]);

        $this->auditRepo?->log(
            event: 'hub_connect',
            resource: $peerId,
            action: $peerUrl,
            success: $success,
            reason: $reason,
            context: ['peer_name' => $peerName],
        );
    }

    /**
     * Record a hub federation disconnection.
     *
     * @param string $peerId   Peer UUID.
     * @param string $peerName Human-readable peer name.
     * @param string $reason   Reason for disconnection.
     */
    public function logHubDisconnect(string $peerId, string $peerName, string $reason): void
    {
        $this->logger->info('Hub disconnected', [
            'event' => 'hub_disconnect',
            'peer_id' => $peerId,
            'peer_name' => $peerName,
            'reason' => $reason,
        ]);

        // hub-tunnel-013: the reason is PEER-SUPPLIED (the DISCONNECTED frame
        // payload) and rides into `audit_logs.action`, a VARCHAR(128) column.
        // Uncapped, a 500-byte goodbye raised MySQL 1406 on strict servers —
        // and that throw used to strand an open, unmapped socket at the call
        // site (fixed there by closing around the audit write). Clamp at the
        // boundary so the row is always written, and so a non-strict server
        // stores exactly what a strict one would (no silently poisoned
        // forensics). The full string stays on the file channel above.
        $this->auditRepo?->log(
            event: 'hub_disconnect',
            resource: $peerId,
            action: mb_substr($reason, 0, self::MAX_AUDITED_ACTION_CHARS),
            context: ['peer_name' => $peerName],
        );
    }

    /**
     * Record a cross-hub library share event.
     *
     * @param string $peerId     Peer UUID.
     * @param string $libraryId  Library UUID.
     * @param string $permission Share permission level.
     * @param string $action    Action performed ('created'|'revoked'|'accepted'|'rejected').
     */
    public function logLibraryShareCrossHub(string $peerId, string $libraryId, string $permission, string $action): void
    {
        $this->logger->info('Cross-hub library share', [
            'event' => 'library_share_cross_hub',
            'peer_id' => $peerId,
            'library_id' => $libraryId,
            'permission' => $permission,
            'action' => $action,
        ]);

        $this->auditRepo?->log(
            event: 'library_share_cross_hub',
            resource: $libraryId,
            action: $action,
            context: ['peer_id' => $peerId, 'permission' => $permission],
        );
    }

    /**
     * Record an admin delegation change.
     *
     * @param string $peerId Peer UUID.
     * @param string $userId User UUID.
     * @param string $action Action performed ('grant'|'revoke').
     */
    public function logAdminDelegation(string $peerId, string $userId, string $action): void
    {
        $this->logger->info('Admin delegation changed', [
            'event' => 'admin_delegation',
            'peer_id' => $peerId,
            'user_id' => $userId,
            'action' => $action,
        ]);

        $this->auditRepo?->log(
            event: 'admin_delegation',
            userId: $userId,
            resource: $peerId,
            action: $action,
        );
    }

    /**
     * Record that a PEER hub asked this hub for an admin delegation (S-tunnel-011).
     *
     * The leaf-side consent gate's inbound half: a verified master push is a
     * REQUEST awaiting a local decision, never a granted privilege, and the
     * request itself is an auditable event even though nothing was mutated.
     * Same `admin_delegation` event vocabulary as {@see
     * logAdminDelegation()} so the dashboards read one family; the action tag
     * 'requested' is what distinguishes the ask from the effect.
     *
     * @param string $peerId          LOCAL federation_peers.id of the asking peer.
     * @param string $userId          Local users.id the delegation names.
     * @param string $requestedAction The effect the peer asked for ('grant'|'revoke').
     */
    public function logAdminDelegationRequested(string $peerId, string $userId, string $requestedAction): void
    {
        $this->logger->info('Admin delegation requested by peer', [
            'event' => 'admin_delegation',
            'peer_id' => $peerId,
            'user_id' => $userId,
            'action' => 'requested',
            'requested_action' => $requestedAction,
        ]);

        $this->auditRepo?->log(
            event: 'admin_delegation',
            userId: $userId,
            resource: $peerId,
            action: 'requested',
            context: ['requested_action' => $requestedAction],
        );
    }

    /**
     * Record a LOCAL admin's decision on an inbound admin-delegation request,
     * with the privilege state on BOTH sides of it (S-tunnel-011).
     *
     * Why before/after is part of the record rather than an inference from the
     * sequence: the confirm path is idempotent-by-upsert (re-confirming a
     * delegation the hub already holds changes nothing), and a reject changes
     * nothing at all — so "what was the state before, and what is it now" is
     * the only audit question that distinguishes a decision that took effect
     * from one that merely agreed with reality. `admin_before`/`admin_after`
     * are read from the delegation table around the mutation, so they describe
     * the database, not the caller's intent.
     *
     * @param string $peerId          LOCAL federation_peers.id the request came from.
     * @param string $userId          Local users.id the delegation names.
     * @param string $requestedAction The effect the peer asked for ('grant'|'revoke').
     * @param string $decision        'confirmed'|'rejected'.
     * @param bool   $adminBefore     Active delegation existed when the decision was made.
     * @param bool   $adminAfter      Active delegation exists after it.
     * @param string $decidedBy       Local users.id of the admin who decided.
     */
    public function logAdminDelegationConsent(
        string $peerId,
        string $userId,
        string $requestedAction,
        string $decision,
        bool $adminBefore,
        bool $adminAfter,
        string $decidedBy,
    ): void {
        $this->logger->info('Admin delegation decision recorded', [
            'event' => 'admin_delegation',
            'peer_id' => $peerId,
            'user_id' => $userId,
            'action' => $decision,
            'requested_action' => $requestedAction,
            'admin_before' => $adminBefore,
            'admin_after' => $adminAfter,
            'decided_by' => $decidedBy,
        ]);

        $this->auditRepo?->log(
            event: 'admin_delegation',
            userId: $userId,
            resource: $peerId,
            action: $decision,
            context: [
                'requested_action' => $requestedAction,
                'admin_before' => $adminBefore,
                'admin_after' => $adminAfter,
                'decided_by' => $decidedBy,
            ],
        );
    }
}
