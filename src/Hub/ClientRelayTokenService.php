<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Hub\Common\Database\KeySweeper;
use Phlix\Hub\Common\Support\Ids;
use Workerman\MySQL\Connection;

use function hash;
use function is_array;
use function is_string;
use function time;
use function array_chunk;
use function array_keys;
use function implode;

/**
 * Mint, validate, and revoke per-user, server-scoped client relay tokens
 * (Step S2a).
 *
 * A client relay token is a short-lived bearer credential issued to an
 * authenticated hub user and scoped to a single server the user owns. It
 * exists so the client relay worker can authenticate a browser/native client
 * mounting a tunnel WITHOUT handing out (or accepting) the server's
 * long-lived 7-day enrollment JWT. Tokens are independently revocable and
 * expire quickly, so a user's relay access can be cut without rotating the
 * Ed25519 enrollment keys.
 *
 * Security model:
 *  - The plaintext token is drawn from {@see Ids::token()} (CSPRNG,
 *    256 bits by default) and returned to the caller exactly ONCE at mint
 *    time. Only its SHA-256 hash is persisted, so a database disclosure
 *    never yields a usable credential.
 *  - {@see self::validate()} hashes the presented token and looks the hash
 *    up, rejecting anything expired or revoked. It returns the bound
 *    `user_id` + `server_id` so the worker (S2b) can re-confirm ownership.
 *
 * NOTE (scope): this service is the S2a half — minting + the validation/
 * revocation primitives + the storage table. Wiring the worker to require
 * one of these tokens (and dropping the `?token=` query path) is the
 * separate S2b follow-up; this class does not touch the relay worker.
 *
 * Database access is exclusively through the async
 * {@see \Workerman\MySQL\Connection} client with named parameterised queries
 * — never PDO/mysqli, never string-interpolated SQL — per the hub runtime
 * rules. Named placeholder keys are colon-free (`['id' => $x]`).
 *
 * @package Phlix\Hub\Hub
 * @since   S2a (per-user revocable hub relay token — mint + table)
 */
final class ClientRelayTokenService
{
    /**
     * M-HUB-22: active (unrevoked, unexpired) relay tokens allowed to stand
     * per (user, server) scope. The newest wins; older overflow is revoked
     * at mint time. 20 comfortably exceeds any real client topology (a
     * household of browsers/phones on one server) while capping the standing
     * credential population one member can hold.
     */
    public const MAX_ACTIVE_TOKENS_PER_SCOPE = 20;

    /**
     * Overflow rows revoked per {@see capActiveTokens()} call — drains a
     * legacy pre-cap scope over successive mints without one unbounded
     * IN-list (see the method docblock).
     */
    private const CAP_SWEEP_BATCH_SIZE = 1000;

    /**
     * PK rows deleted per arm per tick by {@see pruneExpiredTokens()} — same
     * scale as {@see \Phlix\Hub\ServerReaper::HEARTBEAT_SWEEP_BATCH_SIZE};
     * backlogs drain over ticks instead of one unbounded DELETE.
     */
    private const int PRUNE_BATCH_SIZE = 1000;

    /**
     * Default token lifetime in seconds (1 hour) when no override is given.
     */
    public const int DEFAULT_TTL_SECONDS = 3600;

    /** @var Connection Async MySQL connection used for all queries. */
    private Connection $db;

    /** @var int Token lifetime in seconds applied at mint time. */
    private int $ttlSeconds;

    /**
     * @param Connection $db         Workerman MySQL connection.
     * @param int        $ttlSeconds Token lifetime in seconds (clamped to a
     *                               positive value; defaults to one hour).
     *
     * @since S2a
     */
    public function __construct(Connection $db, int $ttlSeconds = self::DEFAULT_TTL_SECONDS)
    {
        $this->db = $db;
        $this->ttlSeconds = $ttlSeconds > 0 ? $ttlSeconds : self::DEFAULT_TTL_SECONDS;
    }

    /**
     * Mint a fresh per-user, server-scoped relay token.
     *
     * The plaintext token is returned to the caller and must be handed to the
     * client immediately — it is NOT recoverable afterwards (only its hash is
     * stored). The caller is responsible for having verified that `$userId`
     * owns `$serverId` BEFORE calling this (the mint controller enforces this
     * via {@see ServerInfoHandler}).
     *
     * @param string $userId   Hub user UUID the token authenticates as.
     * @param string $serverId Server UUID the token is scoped to.
     *
     * @return array{token: string, expires_at: int, pruned: int} The plaintext
     *         token, its absolute Unix expiry timestamp, and how many older
     *         active tokens the M-HUB-22 scope cap just revoked (for the
     *         caller's audit trail).
     *
     * @since S2a
     */
    public function mint(string $userId, string $serverId): array
    {
        $token = Ids::token();
        $hash = $this->hashToken($token);
        $id = Ids::uuidV4();
        $expiresAt = time() + $this->ttlSeconds;

        $this->db->query(
            'INSERT INTO client_relay_tokens (id, token_hash, user_id, server_id, expires_at)'
                . ' VALUES (:id, :token_hash, :user_id, :server_id, FROM_UNIXTIME(:expires_at))',
            [
                'id' => $id,
                'token_hash' => $hash,
                'user_id' => $userId,
                'server_id' => $serverId,
                'expires_at' => $expiresAt,
            ],
        );

        // M-HUB-22: bound the STANDING credential population per (user,
        // server). The controller's rate profile bounds the MINT RATE; this
        // cap bounds what a member can have live at once — the blast radius
        // of a leaked/abused scope and the table's growth, independent of the
        // window arithmetic. Best-effort by design: it runs AFTER the INSERT
        // so a pruning failure can never eat a legitimate mint, and
        // pruneExpiredTokens() plus the hard expires_at still retire rows.
        // Returns the count for the caller's audit trail.
        $pruned = $this->capActiveTokens($userId, $serverId, $id);

        return ['token' => $token, 'expires_at' => $expiresAt, 'pruned' => $pruned];
    }

    /**
     * Revoke everything active in a (user, server) scope except the newest
     * {@see MAX_ACTIVE_TOKENS_PER_SCOPE} rows, never touching the row just
     * minted.
     *
     * The just-minted `$freshId` is excluded explicitly: rows minted inside
     * the same second share a `created_at` and tie-break randomly (uuid ids),
     * so "newest 20" without the exclusion could revoke the token the caller
     * is about to hand out. Ordering the OTHER rows newest-first and skipping
     * the newest 19 (`OFFSET 19`) keeps total active at 20; the 1000-row
     * batch bound lets a legacy pre-cap scope drain across successive mints
     * without one unbounded DELETE...WHERE id IN (huge) statement.
     *
     * Revoking (setting `revoked_at`) rather than deleting keeps the audit
     * story legible: a cap eviction is distinguishable from the later
     * hard-delete the expired/revoked sweep performs.
     */
    private function capActiveTokens(string $userId, string $serverId, string $freshId): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id FROM client_relay_tokens
             WHERE user_id = :uid AND server_id = :sid
               AND revoked_at IS NULL
               AND expires_at > NOW()
               AND id != :fresh
             ORDER BY created_at DESC, id DESC
             LIMIT ' . self::CAP_SWEEP_BATCH_SIZE . ' OFFSET ' . (self::MAX_ACTIVE_TOKENS_PER_SCOPE - 1),
            ['uid' => $userId, 'sid' => $serverId, 'fresh' => $freshId],
        );

        $ids = [];
        if (is_array($rows)) {
            /** @var list<array<string, mixed>> $rows */
            foreach ($rows as $row) {
                /** @var mixed $rawId */
                $rawId = $row['id'] ?? null;
                if (is_string($rawId) && $rawId !== '') {
                    $ids[] = $rawId;
                }
            }
        }

        if ($ids === []) {
            return 0;
        }

        $placeholders = [];
        $params = [];
        foreach ($ids as $i => $id) {
            $key = 'id_' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE client_relay_tokens SET revoked_at = NOW() WHERE id IN ('
                . implode(', ', $placeholders) . ')',
            $params,
        );

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Validate a presented plaintext token.
     *
     * Hashes the token, looks up an active row (matching hash, not expired,
     * not revoked) and returns the bound identity. Returns null for unknown,
     * expired, or revoked tokens so callers fail closed.
     *
     * S-tunnel-008: ACTIVE is not enough. The lookup JOINs the bound
     * `servers` row on BOTH halves of the binding (`s.id = t.server_id AND
     * s.user_id = t.user_id`), so a token whose server row is gone — or
     * belongs to somebody else — is dead here, without the caller having to
     * remember to re-check. Before that join, a `servers` DELETE (voluntary
     * deregistration, the /me delete surface, an admin prune) left every
     * token minted for that server_id an ACTIVE, resolvable identity, and the
     * refusal lived only in each mount's own ownership recheck: a surface
     * that omitted the recheck inherited nothing. One law in one query now
     * covers every consumer, present and future.
     *
     * The mount-side rechecks stay as the belt (and carry the lean-status
     * signal they exist for); migration 079 makes the database itself refuse
     * the orphan. All three are the same rule at three depths.
     *
     * @param string $token The plaintext token presented by the client.
     *
     * @return array{user_id: string, server_id: string}|null The bound
     *         identity, or null when the token is invalid — unknown, expired,
     *         revoked, or no longer backed by a server row owned by its user.
     *
     * @since S2a
     */
    public function validate(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $hash = $this->hashToken($token);

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT t.user_id, t.server_id FROM client_relay_tokens t'
                . ' JOIN servers s ON s.id = t.server_id AND s.user_id = t.user_id'
                . ' WHERE t.token_hash = :token_hash'
                . ' AND t.revoked_at IS NULL'
                . ' AND t.expires_at > NOW()'
                . ' LIMIT 1',
            ['token_hash' => $hash],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        $row = $rows[0];
        $userId = $row['user_id'] ?? null;
        $serverId = $row['server_id'] ?? null;
        if (!is_string($userId) || !is_string($serverId)) {
            return null;
        }

        return ['user_id' => $userId, 'server_id' => $serverId];
    }

    /**
     * Revoke a token by its plaintext value.
     *
     * Sets `revoked_at` on the matching active row so the token can no longer
     * validate. Idempotent: revoking an unknown / already-revoked token is a
     * no-op.
     *
     * @param string $token The plaintext token to revoke.
     *
     * @since S2a
     */
    public function revoke(string $token): void
    {
        if ($token === '') {
            return;
        }

        $this->db->query(
            'UPDATE client_relay_tokens SET revoked_at = NOW()'
                . ' WHERE token_hash = :token_hash AND revoked_at IS NULL',
            ['token_hash' => $this->hashToken($token)],
        );
    }

    /**
     * Revoke every active token for a (user, server) pair.
     *
     * Useful when a user's access to a specific server is cut without
     * needing the individual plaintext tokens.
     *
     * @param string $userId   Hub user UUID.
     * @param string $serverId Server UUID.
     *
     * @since S2a
     */
    public function revokeForUserServer(string $userId, string $serverId): void
    {
        $this->db->query(
            'UPDATE client_relay_tokens SET revoked_at = NOW()'
                . ' WHERE user_id = :user_id AND server_id = :server_id AND revoked_at IS NULL',
            ['user_id' => $userId, 'server_id' => $serverId],
        );
    }

    /**
     * Prune tokens that expired more than 1 day ago OR were revoked.
     *
     * Runs the retention sweep on each idle-reaper tick so that rows are
     * cleaned up without extra cron or manual maintenance. A row is removed
     * when EITHER predicate holds (H-D2):
     *
     *  - it expired more than a day ago — the common case, since tokens have a
     *    ~1 h TTL and are rarely revoked, so this is what actually bounds table
     *    growth (the 1-day grace keeps a just-expired token queryable briefly); or
     *  - it has been explicitly revoked (removed regardless of expiry).
     *
     * H-D2's OR is now STRUCTURAL rather than a precedence hazard: the arms are
     * two independent keyed sweeps whose deletions sum. The old single
     * `DELETE … OR …` needed WHERE-precedence commentary to stay correct, and
     * an AND regression (only expired-AND-revoked rows prune → unbounded growth
     * of the expired-never-revoked majority) was one character away. With
     * separate arms that regression is impossible: dropping either arm deletes
     * strictly FEWER rows and the unit law-pins (each arm's SQL must not
     * mention the other's column) catch both directions.
     *
     * Review hub Minor 42: each arm runs through {@see KeySweeper} — a
     * non-locking indexed PK read (`idx_client_relay_tokens_expires_at` from
     * 032; `idx_client_relay_tokens_revoked_at` from 051) then a delete by
     * PRIMARY KEY, bounded to {@see PRUNE_BATCH_SIZE} rows per tick per arm.
     * Leftovers drain on subsequent ticks (60 s cadence).
     *
     * @return int Number of rows deleted across both arms.
     *
     * @since HB-4.2
     */
    public function pruneExpiredTokens(): int
    {
        $sweeper = new KeySweeper($this->db, 'client_relay_tokens', self::PRUNE_BATCH_SIZE);

        return $sweeper->sweep('expires_at < NOW() - INTERVAL 1 DAY')
            + $sweeper->sweep('revoked_at IS NOT NULL');
    }

    /**
     * Compute the storage hash of a plaintext token.
     *
     * @param string $token Plaintext token.
     *
     * @return string Lower-case SHA-256 hex digest (64 chars).
     */
    private function hashToken(string $token): string
    {
        return self::tokenHash($token);
    }

    /**
     * The ONE storage-hash primitive: SHA-256 hex of the plaintext token.
     *
     * Public so the live-mount revalidation sweep (S-tunnel-16) can record a
     * connection's token HASH at authenticated-connect time and later compare
     * against the active set WITHOUT ever storing (or re-deriving from) the
     * plaintext credential on the resident worker. Delegates to the same digest
     * {@see self::hashToken()} uses — one hash, one shape, mint and sweep
     * cannot drift.
     *
     * @param string $token Plaintext token.
     *
     * @return string Lower-case SHA-256 hex digest (64 chars).
     */
    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Batched active-set lookup for already-hashed tokens (S-tunnel-16).
     *
     * The live-mount revalidation sweep on :8803/:8804 re-checks every mount
     * on its ~60s tick. Doing that with one {@see self::validate()} per
     * connection would be a per-mount query storm on a count=1 worker and a
     * slow-DB stall vector; this is the single batched read the sweep runs
     * instead. Same active-row law as {@see self::validate()} — revoked and
     * expired hashes simply do not appear in the result, so absence IS the
     * revocation signal (rotation mints a new row and revokes the old one,
     * which means the retired hash stops matching too). S-tunnel-008 carries
     * the join to the bound `servers` row here as well, so a hash whose
     * server row is gone (or has left its owner) is absent for the same
     * reason: the sweep needs no per-surface re-derivation of that law to
     * sever the mount.
     *
     * Absence vs presence is deliberately not split into finer reasons: the
     * workers answer with one bundled 4401 for every auth-class loss (the
     * no-discriminating-oracle law on both mounts' close-code docblocks).
     *
     * Bounded IN() lists: each batch carries at most
     * {@see self::CAP_SWEEP_BATCH_SIZE} hashes (house idiom — numeric-indexed
     * named placeholders, never string interpolation), so a pathological
     * mount count drains over multiple bounded statements, never one unbounded
     * query.
     *
     * @param list<string> $tokenHashes SHA-256 hex digests to check.
     *
     * @return array<string, array{user_id: string, server_id: string}> Map of
     *         hash => bound identity for every hash with an ACTIVE row whose
     *         bound server row still exists and still names that user; a
     *         missing key means the token is revoked/expired/unknown, or the
     *         server it was scoped to is gone.
     */
    public function validateActiveHashes(array $tokenHashes): array
    {
        $unique = [];
        foreach ($tokenHashes as $hash) {
            // @param list<string>: an empty hash is the only value the declared
            // type still permits that must not reach the lookup — the guard is
            // load-bearing; a wider is_string probe would be dead code.
            if ($hash !== '') {
                $unique[$hash] = true;
            }
        }

        $active = [];
        foreach (array_chunk(array_keys($unique), self::CAP_SWEEP_BATCH_SIZE) as $batch) {
            $placeholders = [];
            $params = [];
            foreach ($batch as $i => $hash) {
                $key = 'token_hash_' . $i;
                $placeholders[] = ':' . $key;
                $params[$key] = $hash;
            }

            /** @var mixed $rows */
            $rows = $this->db->query(
                'SELECT t.token_hash, t.user_id, t.server_id FROM client_relay_tokens t'
                    . ' JOIN servers s ON s.id = t.server_id AND s.user_id = t.user_id'
                    . ' WHERE t.token_hash IN (' . implode(', ', $placeholders) . ')'
                    . ' AND t.revoked_at IS NULL'
                    . ' AND t.expires_at > NOW()',
                $params,
            );

            if (!is_array($rows)) {
                continue;
            }

            /** @var list<array<string, mixed>> $rows */
            foreach ($rows as $row) {
                /** @var mixed $rowHash */
                $rowHash = $row['token_hash'] ?? null;
                /** @var mixed $userId */
                $userId = $row['user_id'] ?? null;
                /** @var mixed $serverId */
                $serverId = $row['server_id'] ?? null;
                if (is_string($rowHash) && is_string($userId) && is_string($serverId)) {
                    $active[$rowHash] = ['user_id' => $userId, 'server_id' => $serverId];
                }
            }
        }

        return $active;
    }
}
