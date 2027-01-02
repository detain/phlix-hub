<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use InvalidArgumentException;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Mcp\McpTokenService;
use Phlix\Hub\OAuth\OAuthTokenService;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Hub-side users repository.
 *
 * Mirrors the public surface of `phlix-server`'s
 * `\Phlix\Auth\UserRepository` but adapted to:
 *
 *  - the hub schema in `migrations/001_users.sql` (no `user_settings`
 *    table, no `avatar_url`, no `last_login`-named column — the hub
 *    uses `updated_at` for now);
 *  - workerman/mysql's named-placeholder requirement (see
 *    {@see \Phlix\Hub\Common\Database\MigrationRunner::recordApplied()}
 *    for the binding quirk).
 *
 * @package Phlix\Hub\Auth
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class UserRepository
{
    /**
     * @param Connection $db Workerman MySQL connection.
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Lazily built over the SAME connection as the user rows, so a
     * credential revoke issued through it joins the transaction the caller
     * already has open (S-hub-identity-03/03b). The trio behind the
     * revoke-all SSOT ({@see self::revokeAllCredentialsForUser()}) — the
     * delete seam and both password doors (S-identity-005); never
     * constructed for pure readers — repositories that never revoke cost
     * zero.
     */
    private ?OAuthTokenService $oauthTokenService = null;

    private ?McpTokenService $mcpTokenService = null;

    private ?TokenSessionRepository $tokenSessions = null;

    /**
     * Fetch a user row by primary key.
     *
     * @return array<string, mixed>|null Row map, or null when not found.
     */
    public function findById(string $id): ?array
    {
        $result = $this->db->query(
            'SELECT id, username, email, password_hash, display_name, is_admin, created_at, updated_at '
            . 'FROM users WHERE id = :id',
            ['id' => $id],
        );
        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }
        return $this->normaliseRow($result[0]);
    }

    /**
     * Fetch a user row by username.
     *
     * @return array<string, mixed>|null Row map, or null when not found.
     */
    public function findByUsername(string $username): ?array
    {
        $result = $this->db->query(
            'SELECT id, username, email, password_hash, display_name, is_admin, created_at, updated_at '
            . 'FROM users WHERE username = :username',
            ['username' => $username],
        );
        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }
        return $this->normaliseRow($result[0]);
    }

    /**
     * Fetch a user row by email.
     *
     * @return array<string, mixed>|null Row map, or null when not found.
     */
    public function findByEmail(string $email): ?array
    {
        $result = $this->db->query(
            'SELECT id, username, email, password_hash, display_name, is_admin, created_at, updated_at '
            . 'FROM users WHERE email = :email',
            ['email' => $email],
        );
        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }
        return $this->normaliseRow($result[0]);
    }

    /**
     * Look up a user row only when `is_admin = 1`. Returns null for both
     * unknown ids and known-but-non-admin users. Used by
     * {@see \Phlix\Hub\Http\Middleware\AdminMiddleware}.
     *
     * @return array<string, mixed>|null
     */
    public function findAdminById(string $id): ?array
    {
        $result = $this->db->query(
            'SELECT id, username, email, password_hash, display_name, is_admin, created_at, updated_at '
            . 'FROM users WHERE id = :id AND is_admin = 1',
            ['id' => $id],
        );
        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }
        return $this->normaliseRow($result[0]);
    }

    /**
     * Total user count. Used by
     * {@see \Phlix\Hub\Auth\AuthManager::register()} to detect the very
     * first registration and auto-promote that user to admin.
     */
    public function countUsers(): int
    {
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM users');
        if (!is_array($rows) || $rows === []) {
            return 0;
        }
        $row = $rows[0];
        if (!is_array($row)) {
            return 0;
        }
        /**
         * @var mixed $raw
         * @psalm-suppress MixedAssignment
         */
        $raw = $row['c'] ?? 0;
        return is_numeric($raw) ? (int) $raw : 0;
    }

    /**
     * Toggle the `is_admin` flag on a user.
     */
    public function setAdmin(string $id, bool $isAdmin): void
    {
        $this->db->query(
            'UPDATE users SET is_admin = :flag WHERE id = :id',
            ['flag' => $isAdmin ? 1 : 0, 'id' => $id],
        );
    }

    /**
     * Insert a new user row. The caller supplies the plain password — this
     * method hashes it with Argon2ID before persisting.
     *
     * Email uniqueness is enforced by the `uk_users_email` index; this
     * method does NOT pre-check (race-free behaviour is the index's job).
     * Callers should catch the thrown exception and translate it to a
     * domain-level "email already registered" error if needed.
     *
     * Credential arms — EXACTLY one is required (Minor 45):
     *  - `password` — plaintext; hashed here with Argon2id (the classic path).
     *  - `password_hash` — a PRECOMPUTED Argon2id digest, so a caller that
     *    already opened a transaction can keep the ~50-100 ms CPU-bound hash
     *    OUT of it (register() elects an admin inside the same txn; holding
     *    the `auth_signup_guard` gap locks across pure hashing stretches
     *    lock-hold time under signup bursts on resident workers).
     * Both arms, or neither, is a caller bug and throws immediately.
     *
     * @param array{
     *     username: string, email: string, password?: string,
     *     password_hash?: string, display_name?: ?string
     * } $data
     *
     * @return string Generated UUID for the new row.
     */
    public function create(array $data): string
    {
        $id = Ids::uuidV4();

        if (isset($data['password_hash']) && isset($data['password'])) {
            throw new InvalidArgumentException(
                'create() needs exactly one credential arm: password (plaintext) or password_hash (precomputed digest)'
            );
        }

        if (isset($data['password_hash'])) {
            /** @var mixed $digest */
            $digest = $data['password_hash'];
            if (!is_string($digest)) {
                throw new InvalidArgumentException('password_hash must be a precomputed Argon2id digest string');
            }
            if (!str_starts_with($digest, '$argon2id$')) {
                throw new InvalidArgumentException('password_hash must be a precomputed Argon2id digest string');
            }
            $passwordHash = $digest;
        } elseif (isset($data['password'])) {
            /** @var mixed $plaintext */
            $plaintext = $data['password'];
            if (!is_string($plaintext)) {
                throw new InvalidArgumentException('password must be a string');
            }
            $passwordHash = PasswordHasher::hash($plaintext);
        } else {
            throw new InvalidArgumentException(
                'create() needs exactly one credential arm: password (plaintext) or password_hash (precomputed digest)'
            );
        }

        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name) '
            . 'VALUES (:id, :username, :email, :pwd, :display)',
            [
                'id'       => $id,
                'username' => $data['username'],
                'email'    => $data['email'],
                'pwd'      => $passwordHash,
                'display'  => $data['display_name'] ?? $data['username'],
            ],
        );

        return $id;
    }

    /**
     * Return every user row ordered oldest-first, projected to the public
     * columns only — `password_hash` is never selected, so it cannot leak
     * through the admin user list (`GET /api/v1/admin/users`).
     *
     * @return list<array<string, mixed>> Zero or more user rows.
     */
    public function findAll(): array
    {
        $result = $this->db->query(
            'SELECT id, username, email, is_admin, created_at, updated_at '
            . 'FROM users ORDER BY created_at ASC, username ASC',
        );
        if (!is_array($result)) {
            return [];
        }
        $out = [];
        /**
         * @var mixed $row
         * @psalm-suppress MixedAssignment
         */
        foreach ($result as $row) {
            if (is_array($row)) {
                $out[] = $this->normaliseRow($row);
            }
        }
        return $out;
    }

    /**
     * Apply a partial update to a user. Only the keys present in `$data`
     * are written; every other column is left untouched, and passing no
     * recognised key is a no-op (no query is issued). A `password` entry
     * is treated as a PLAIN password and hashed with Argon2ID before
     * persisting — mirroring {@see self::create()} so callers never deal
     * in hashes. `updated_at` bumps automatically via the column's
     * `ON UPDATE CURRENT_TIMESTAMP`.
     *
     * Column names are a fixed allow-list (never interpolated from user
     * input) and every value is bound through a named placeholder.
     *
     * hub-identity-011: a UNIQUE collision that survives the caller's
     * read-before-write probe is mapped here, exactly as `register()` maps it
     * on the INSERT door. The callers that pre-check (AdminUserController)
     * answer a collision as a 400 field error from their own probe, so this
     * arm only ever fires on the race the probe cannot span — and the mapped
     * type is what keeps that race from surfacing as an unmapped 500.
     *
     * @param array<string, string> $data Recognised keys: `username`,
     *        `email`, `display_name`, and `password` (plain text).
     *
     * @throws DuplicateUserFieldException When the UPDATE loses a UNIQUE-index
     *         race on `uk_users_username` / `uk_users_email`.
     */
    public function update(string $id, array $data): void
    {
        $sets = [];
        $params = [];

        foreach (['username', 'email', 'display_name'] as $column) {
            if (array_key_exists($column, $data)) {
                $sets[] = $column . ' = :' . $column;
                $params[$column] = $data[$column];
            }
        }

        if (array_key_exists('password', $data)) {
            $sets[] = 'password_hash = :password_hash';
            $params['password_hash'] = PasswordHasher::hash($data['password']);
        }

        if ($sets === []) {
            return;
        }

        $params['id'] = $id;

        // hub-identity-011: this UPDATE can carry a fresh argon2id digest, and
        // the vendor handle renders a failure as
        // `'SQL:' . lastSQL() . ' ' . $driverMessage` — the statement with
        // every bound value ALREADY interpolated. So the collision is
        // adjudicated here from the exception's IDENTITY (code + index name),
        // and nothing derived from the statement escapes: the typed exception
        // carries only which field lost, never the message it came from.
        try {
            $this->db->query(
                'UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id',
                $params,
            );
        } catch (Throwable $e) {
            $dupeKey = CredentialWriteError::duplicateRegistrationKey($e);
            if ($dupeKey !== null) {
                throw new DuplicateUserFieldException($dupeKey);
            }

            throw $e;
        }
    }

    /**
     * Permanently delete a user row by primary key, plus the user's
     * relay-identity rows and any first-admin election-guard row it holds.
     *
     * Primitive — but no longer plain: the user's rows in the three
     * relay-identity tables (client_relay_tokens 032, relay_user_quotas
     * 035, federation_admin_delegations 028) are purged first, so a
     * deleted user can never leave a live hashed bearer token behind
     * (S-tunnel-25, review phlix-hub-tunnel-008), and the signup-guard
     * leg releases the election mutex when the deleted user was its
     * holder (hub-identity-030, S-identity-027). All five statements
     * run in the caller's transaction, so a rollback restores the
     * children exactly as it restores the parent; migration
     * 063_relay_identity_fk.sql adds the ON DELETE CASCADE foreign keys
     * that make this purge the database's own floor for paths that
     * bypass this class.
     *
     * WHY THE GUARD LEG IS APP-SIDE AND ITS FK IS DELIBERATELY NOT ADDED
     * (S-identity-027): a `auth_signup_guard.user_id -> users(id)` ON
     * DELETE CASCADE cannot express this contract — the guard is a
     * one-row ELECTION MUTEX keyed by guard_key, and its rows may
     * legitimately name ids that are absent from `users`: the
     * upgraded-install ancestor case pinned by SignupLoginFlowTest
     * pre-seeds exactly such a row (`u-ancestor`), which an FK would
     * reject at INSERT. The purge predicate `user_id = :id` therefore
     * lives here, surgical: a non-holder delete sweeps no guard row and
     * the live holder's election survives every unrelated teardown.
     *
     * It still does not revoke OAuth/MCP grants or token sessions —
     * every deletion surface must route through
     * {@see self::deleteGuardingLastAdmin()}, which wraps these
     * statements with the last-admin lock and the credential teardown
     * (S-hub-identity-03); calling this one directly leaves a deleted
     * user's OAuth grants live.
     */
    public function delete(string $id): void
    {
        $this->purgeRelayIdentitiesFor($id);
        $this->purgeSignupGuardFor($id);
        $this->db->query('DELETE FROM users WHERE id = :id', ['id' => $id]);
    }

    /**
     * Hard-purge every relay-identity row owned by a user.
     *
     * DELETE, not a revoked_at stamp: the rows are forensic residue of
     * an account that no longer exists, validate() resolves identity
     * from the token row alone, and the service's own prune sweep
     * deletes rather than stamps (mirrors 063's cascade semantics — the
     * FK would remove these same rows row-for-row on the parent
     * delete). Runs inside the caller-open transaction, like the rest
     * of the teardown seam.
     */
    private function purgeRelayIdentitiesFor(string $userId): void
    {
        $this->db->query(
            'DELETE FROM client_relay_tokens WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
        $this->db->query(
            'DELETE FROM relay_user_quotas WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
        $this->db->query(
            'DELETE FROM federation_admin_delegations WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * Release the first-admin election mutex when the deleted user was its
     * holder (hub-identity-030, S-identity-027).
     *
     * `auth_signup_guard` (047) decides self-election by who holds its one
     * `first-admin-election` row: a signup wins only when its INSERT IGNORE
     * takes the row AND the read-back names it. A guard row that outlived
     * its user therefore blocked the path PERMANENTLY — every later
     * registrant loses the election to a holder that can never commit
     * again, and the hub stays zero-admin with no self-service recovery.
     * The delete paths are the only place a holder's row vanishes, so the
     * release rides the same transaction as the DELETE that vanishes it.
     *
     * Surgical by predicate, not by table: `user_id = :id` sweeps ONLY a
     * row naming this user, so deleting a non-holder leaves the live
     * holder's election byte-intact. No FK was added to express this
     * (see {@see self::delete()}'s WHY arm — the table legitimately holds
     * ancestor rows absent from `users`). Runs inside the caller-open
     * transaction, like the rest of the teardown seam: a rollback restores
     * the guard exactly as it restores the user row.
     */
    private function purgeSignupGuardFor(string $userId): void
    {
        $this->db->query(
            'DELETE FROM auth_signup_guard WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * Count users flagged `is_admin = 1`. Used to refuse demoting or
     * deleting the final administrator. Mirrors {@see self::countUsers()}
     * with a fixed `is_admin = 1` predicate.
     */
    public function countAdmins(): int
    {
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM users WHERE is_admin = 1');
        if (!is_array($rows) || $rows === []) {
            return 0;
        }
        $row = $rows[0];
        if (!is_array($row)) {
            return 0;
        }
        /**
         * @var mixed $raw
         * @psalm-suppress MixedAssignment
         */
        $raw = $row['c'] ?? 0;
        return is_numeric($raw) ? (int) $raw : 0;
    }

    /**
     * Read the current admin id set under row locks (S-hub-identity-07).
     *
     * This is the transactional "count admins FOR UPDATE" read: the
     * result's count is only honest while the rows are locked, so callers
     * must run it inside an open transaction — {@see self::mutateRemovingAdmin()}
     * composes that. Under autocommit the FOR UPDATE lock would release
     * the instant the SELECT returned and could not serialise a concurrent
     * demote/delete of the same last admin; an explicit transaction holds
     * it until COMMIT/ROLLBACK. A locking read sees the latest committed
     * rows (not the transaction's snapshot), which is exactly what the
     * guard needs. Mirrors the hub's existing `SELECT … FOR UPDATE`
     * precedent in {@see \Phlix\Hub\ClaimRequestHandler} /
     * {@see \Phlix\Hub\HeartbeatHandler} and the server's B2
     * AuthMethodPolicy::guardAndPersistThrough protocol.
     *
     * @return list<string> admin user ids as locked by this statement
     */
    public function lockedAdminIds(): array
    {
        $rows = $this->db->query('SELECT id FROM users WHERE is_admin = 1 FOR UPDATE');
        if (!is_array($rows)) {
            return [];
        }
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            /**
             * @var mixed $id
             * @psalm-suppress MixedAssignment
             */
            $id = $row['id'] ?? null;
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Single protocol for every "admin-removing" mutation (demote or
     * delete): BEGIN → locked admin read → last-admin guard → persist →
     * COMMIT; refusal and failure paths ROLLBACK (S-hub-identity-07).
     *
     * All four guard surfaces (user:promote --revoke, user:delete,
     * PUT /api/v1/admin/users/{id}/admin, DELETE /api/v1/admin/users/{id})
     * converge here, so the count-admins-FOR-UPDATE shape is pinned once
     * and the check-then-write window cannot be raced by a concurrent
     * demote of the same admin set. Returns false (having written
     * nothing) when $targetId is one of the admins and it is the only
     * one; true once $persist has run inside the committed transaction.
     *
     * @param callable(): void $persist the guarded write
     */
    public function mutateRemovingAdmin(string $targetId, callable $persist): bool
    {
        $this->db->beginTrans();
        try {
            $adminIds = $this->lockedAdminIds();
            if (in_array($targetId, $adminIds, true) && count($adminIds) <= 1) {
                $this->db->rollBackTrans();
                return false;
            }
            $persist();
            $this->db->commitTrans();
            return true;
        } catch (Throwable $e) {
            // The rollback is best-effort: when the connection is sick enough
            // that ROLLBACK itself throws, that secondary failure must not
            // mask the original persist error (hub-identity-024). Guard the
            // rollback in its own try/catch, announce the secondary through
            // the AUTH channel (identity-010: no bare error_log builtin call
            // site survives under src/Auth/ — the builtin escaped the
            // HUB_LOG_LEVEL / HUB_LOG_DIR seams), and rethrow $e so the
            // caller still sees why the mutation failed.
            // Mirrors AuthManager::register()'s rollback shape.
            try {
                $this->db->rollBackTrans();
            } catch (Throwable $rollbackError) {
                // hub-identity-011: the secondary is recorded through the
                // scrubbed credential-write sink. A ROLLBACK that dies on a
                // connection which has just echoed an interpolated users-row
                // write can carry that statement in its own rendering, and the
                // AUTH channel is a durable store — the line keeps the
                // failure's identity (class + SQLSTATE + driver code) and the
                // driver's own words whenever no statement is echoed.
                LoggerFactory::get(LogChannels::AUTH)->error(
                    'roll back of a failed last-admin mutation threw; original failure rethrown: {error}',
                    CredentialWriteError::logContext($rollbackError),
                );
            }

            throw $e;
        }
    }

    /**
     * Guarded counterpart of {@see self::setAdmin()} (S-hub-identity-07).
     *
     * Promotion is monotone-safe — it can never remove an admin, so it
     * needs neither the transaction nor the lock read (mirrors the
     * server B2 pinned law) and delegates the plain UPDATE. Demotion
     * runs the full BEGIN → LOCK → guard → WRITE → COMMIT protocol via
     * {@see self::mutateRemovingAdmin()}.
     *
     * @return bool false when the demote was refused (last admin).
     */
    public function setAdminGuardingLastAdmin(string $id, bool $isAdmin): bool
    {
        if ($isAdmin) {
            $this->setAdmin($id, true);
            return true;
        }
        return $this->mutateRemovingAdmin($id, function () use ($id): void {
            $this->setAdmin($id, false);
        });
    }

    /**
     * Guarded counterpart of {@see self::delete()} (S-hub-identity-07):
     * the credential teardown and the DELETE run inside the same
     * BEGIN → LOCK(admins) → guard → REVOKE → WRITE → COMMIT protocol, so
     * deleting the last admin — or racing a concurrent demote against the
     * same admin set — is impossible, and no user ever dies with its OAuth
     * grants, MCP tokens, or login families still live
     * (S-hub-identity-03/03b, {@see self::revokeAllCredentialsForUser()}).
     * Refusal by the guard writes nothing, including no revoke; a failing
     * persist rolls the whole teardown back with the DELETE. The DELETE
     * leg carries the signup-guard release
     * ({@see self::purgeSignupGuardFor()}, hub-identity-030), so the
     * guarded paths — the seat's named delete surfaces — can never strand
     * a vanished holder on the election mutex.
     *
     * @return bool false when the delete was refused (last admin).
     */
    public function deleteGuardingLastAdmin(string $id): bool
    {
        return $this->mutateRemovingAdmin($id, function () use ($id): void {
            // Revoke first, delete second — one transaction makes the order
            // immaterial to atomicity, but the order is what the recorder
            // tests pin as the shape of the teardown: credentials go dark
            // before the identity that minted them disappears. The revoke
            // is the same SSOT primitive both password doors fire
            // (S-identity-005); 'user_deleted' is this seam's reason.
            $this->revokeAllCredentialsForUser($id, 'user_deleted');
            $this->delete($id);
        });
    }

    /**
     * Darken EVERY credential family the user minted — the single
     * revoke-all SSOT (S-hub-identity-03 + the 03b widening, made the one
     * door-shared primitive by S-identity-005):
     *
     *  1. OAuth grants across all clients — {@see OAuthTokenService::revokeForUser()},
     *     the ghost-30-day-rotation cure;
     *  2. MCP personal access tokens — {@see McpTokenService::revokeAllForUser()},
     *     the ghost-90-day-PAT cure (044 gives `mcp_tokens` no users FK, so
     *     nothing else ever touches these rows on deletion);
     *  3. login session families — {@see TokenSessionRepository::revokeAllForUser()}
     *     with the caller's $reason, the service-level first cut over the
     *     tables whose 055 FK CASCADE stays as the storage-level belt.
     *
     * $reason is the door's audit vocabulary — 'user_deleted' from the
     * delete seam, 'password_changed' and 'password_reset' from the two
     * password doors ({@see AuthManager::changePassword()} and {@see
     * AuthManager::completePasswordReset()}); it rides the session leg's
     * revoke_reason column, the OAuth and MCP legs darken reason-free by
     * construction. Every leg is a user-keyed bulk UPDATE, cap-free and
     * idempotent, which is what makes the primitive safe on both caller
     * shapes: the delete seam runs it INSIDE its BEGIN → LOCK → guard →
     * REVOKE → WRITE → COMMIT so a user row and its credentials can never
     * be observed half-deleted and a rollback discards every revoke
     * exactly as it discards the DELETE; the password doors run it
     * standalone, strictly after the credential write, so a write failure
     * never signs anyone out. This is the single teardown seam; no caller
     * — door or delete — may call any leg raw instead.
     *
     * @param string $userId Owner whose credentials all die.
     * @param string $reason Audit context carried into revoke_reason —
     *                       free-form, never a wire code.
     */
    public function revokeAllCredentialsForUser(string $userId, string $reason): void
    {
        if ($this->oauthTokenService === null) {
            $this->oauthTokenService = new OAuthTokenService($this->db);
        }

        if ($this->mcpTokenService === null) {
            $this->mcpTokenService = new McpTokenService($this->db);
        }

        if ($this->tokenSessions === null) {
            $this->tokenSessions = new TokenSessionRepository($this->db);
        }

        $this->oauthTokenService->revokeForUser($userId);
        $this->mcpTokenService->revokeAllForUser($userId);
        $this->tokenSessions->revokeAllForUser($userId, $reason);
    }

    /**
     * Refresh `updated_at` for a user — the hub treats this as a
     * surrogate for "last activity" (there is no dedicated
     * `last_login_at` column).
     */
    public function updateLastLogin(string $id): void
    {
        $this->db->query(
            'UPDATE users SET updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * Verify a plain password against the stored Argon2ID hash.
     *
     * Three law-bearing arms (B-06 hub twin of the server's shape):
     *  - absent user: the timing burn runs HERE, on the repository lookup
     *    path, so every entry point pays one full Argon2id verification and
     *    response time cannot enumerate account existence;
     *  - failed verify: plain false — a bad password never reaches the
     *    re-mint line below, and no write happens on a wrong guess;
     *  - successful verify of a non-canonical hash: forward-only cost
     *    correction (see below).
     *
     * @param array<string, mixed>|null $loadedRow The row the caller ALREADY
     *        holds for `$id` — the `findById()`/`findByUsername()`/
     *        `findByEmail()` return of this very request. When it carries that
     *        id its `password_hash` is verified directly and NO second read of
     *        the users row happens (hub-identity-028: an auth request must cost
     *        exactly one users SELECT). A null, or a row keyed by a different
     *        id, falls back to the lookup, so every caller keeps the historical
     *        answer for every arm (absent-user burn included).
     */
    public function verifyPassword(string $id, string $password, ?array $loadedRow = null): bool
    {
        $user = self::rowForId($loadedRow, $id) ?? $this->findById($id);
        if ($user === null) {
            $this->burnPasswordVerifyTime($password);
            return false;
        }
        $hash = $user['password_hash'] ?? null;
        if (!is_string($hash)) {
            return false;
        }
        if (!PasswordHasher::verify($password, $hash)) {
            return false;
        }

        // B-06 (2026-11-19) forward-only cost correction: a credential that
        // just authenticated but was minted outside the canonical ARGON2ID
        // parameters — old bare password_hash() calls, drifted host ini
        // defaults, bcrypt/argon2i history — is re-minted now, at the moment
        // the plaintext is legitimately in hand. No migration exists or is
        // needed: password verification always reads the parameters embedded
        // in each hash, so stale shapes keep working until their owner logs
        // in.
        if (PasswordHasher::needsRehash($hash)) {
            // Hub divergence from the server shape (B-06 dispatch brief,
            // item c): the re-mint is a best-effort cost refresh — a failed
            // write must NEVER undo an already-authenticated login. The old
            // hash keeps verifying (parameters are embedded in the hash),
            // so the worst case is exactly the pre-B-06 status quo and the
            // owner's next login retries the refresh.
            try {
                $this->persistPasswordHash($id, PasswordHasher::hash($password));
            } catch (Throwable) {
                // Swallowed by design: a failed UPDATE leaves the stored
                // hash untouched, so there is no half-written state to
                // reconcile — the refresh is simply deferred, not lost.
            }
        }

        return true;
    }

    /**
     * The caller-supplied row when it genuinely IS the full users row for
     * `$id`; null otherwise, which sends {@see self::verifyPassword()} back to
     * its own lookup so the historical answer is kept for every degenerate
     * input (wrong id, projection without `password_hash`, malformed id).
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    private static function rowForId(?array $row, string $id): ?array
    {
        if ($row === null) {
            return null;
        }
        $rowId = $row['id'] ?? null;
        if (!is_string($rowId) || $rowId !== $id) {
            return null;
        }
        $hash = $row['password_hash'] ?? null;
        if (!is_string($hash)) {
            return null;
        }

        return $row;
    }

    /**
     * Persist a re-minted credential from {@see self::verifyPassword()}.
     *
     * A transparent cost re-mint keeps the SAME secret valid: sessions and
     * tokens minted under the old (weaker) parameters stay valid — unlike
     * {@see self::update()} with a `password` key, which is a real password
     * change. The hub repository holds no request-scoped row cache, so no
     * cache invalidation is needed here. The CALLER owns the failure
     * posture: see the try/catch in verifyPassword() — a throw from this
     * method never reaches the login responder.
     */
    private function persistPasswordHash(string $id, string $hash): void
    {
        $this->db->query(
            'UPDATE users SET password_hash = :password_hash WHERE id = :id',
            ['password_hash' => $hash, 'id' => $id],
        );
    }

    /**
     * Spend one Argon2id verification's worth of CPU on a password that will
     * never match (L-1 lineage — login timing oracle).
     *
     * An unknown identifier returning immediately while a known one burned a
     * full argon2id verify made the response time itself enumerate accounts.
     * AuthManager's login path calls this on its no-such-user arm; since
     * B-06 the repository's own {@see self::verifyPassword()} absent-user
     * arm pays it too, so any future entry point that hits the repository
     * directly inherits the equalisation. The dummy hash below is a real
     * argon2id hash minted with the same canonical cost parameters
     * {@see PasswordHasher::ARGON2ID_OPTIONS} that every mint in the hub now
     * passes explicitly (m=65536,t=4,p=1); its plaintext is unknown by
     * construction and the stored value is irrelevant — only its cost shape
     * matters, and being a class constant it is deterministic across
     * instances and processes (the pre-B-06 shape minted a fresh random
     * dummy lazily per AuthManager instance).
     *
     * @param string $password The candidate password to burn-verify.
     *
     * @return void
     */
    public function burnPasswordVerifyTime(string $password): void
    {
        PasswordHasher::verify($password, self::TIMING_BURN_DUMMY_HASH);
    }

    /**
     * Argon2id (canonical costs — {@see PasswordHasher::ARGON2ID_OPTIONS})
     * dummy hash for {@see burnPasswordVerifyTime()}. Regenerate it in
     * lockstep with any change to the canonical options; PasswordHasherTest
     * pins the embedded parameters against the SSOT constant.
     */
    private const string TIMING_BURN_DUMMY_HASH =
        '$argon2id$v=19$m=65536,t=4,p=1$ajhMV1lZWk0wNUZYMUJJeA'
        . '$GnAZV0jZAc3B24RwsTj5qLoSiy6ITh4BFMMHxFIDdSQ';

    /**
     * Quick existence probe for email (used by signup pre-validation).
     */
    public function emailExists(string $email): bool
    {
        /**
         * @var mixed $result
         * @psalm-suppress MixedAssignment
         */
        $result = $this->db->query(
            'SELECT 1 FROM users WHERE email = :email',
            ['email' => $email],
        );
        return is_array($result) && $result !== [];
    }

    /**
     * Quick existence probe for user id — used by
     * {@see \Phlix\Hub\Http\Middleware\AuthMiddleware} to confirm a valid
     * userId claim without loading the full row on every authenticated request.
     */
    public function userExists(string $id): bool
    {
        /**
         * @var mixed $result
         * @psalm-suppress MixedAssignment
         */
        $result = $this->db->query(
            'SELECT 1 FROM users WHERE id = :id LIMIT 1',
            ['id' => $id],
        );
        return is_array($result) && $result !== [];
    }

    /**
     * Quick existence probe for username (used by signup pre-validation).
     */
    public function usernameExists(string $username): bool
    {
        /**
         * @var mixed $result
         * @psalm-suppress MixedAssignment
         */
        $result = $this->db->query(
            'SELECT 1 FROM users WHERE username = :username',
            ['username' => $username],
        );
        return is_array($result) && $result !== [];
    }

    /**
     * Coerce a raw DB row (mixed array shape) into a string-keyed map.
     *
     * @param array<int|string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function normaliseRow(array $row): array
    {
        $out = [];
        /**
         * @var mixed $value
         * @psalm-suppress MixedAssignment
         */
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
