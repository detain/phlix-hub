<?php

/**
 * Phlix hub component: Mcp.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Mcp;

use Phlix\Hub\Common\Database\KeySweeper;
use Phlix\Hub\Common\Support\Ids;
use Workerman\MySQL\Connection;

use function hash;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function str_starts_with;
use function time;

/**
 * Mint, validate, list, and revoke MCP personal access tokens (S62).
 *
 * Cloned from {@see \Phlix\Hub\Hub\ClientRelayTokenService} — same security
 * model, same storage discipline — with the two differences the MCP surface
 * needs (see `migrations/044_mcp_tokens.sql`):
 *
 *  - the token is scoped to a USER, not to a single server, because
 *    `list_servers` must enumerate every server that user owns; and
 *  - it carries a {@see McpScopes} list so a user can mint a token narrower
 *    than their own account.
 *
 * Security model (identical to the relay token):
 *
 *  - the plaintext is drawn from {@see Ids::token()} (CSPRNG, 256 bits) and
 *    returned to the caller exactly ONCE at mint time. Only its SHA-256 hash is
 *    persisted, so a database disclosure never yields a usable credential;
 *  - {@see validate()} hashes the presented token and looks the hash up,
 *    rejecting anything expired, revoked, or owned by an account that no
 *    longer exists, and returns the bound identity so the caller can
 *    re-derive `user_id` — callers must never take a user id from the
 *    request envelope.
 *
 * ⚠ Ownership is NOT this class's job and must not be read into it. A valid
 * token says only "this is user X". Which servers user X may reach is decided
 * by {@see \Phlix\Hub\Http\Controllers\ServerProxyController}'s existing 404/403
 * gate, reached through {@see McpToolContext}. Scopes narrow that; they never
 * widen it.
 *
 * Database access is exclusively through the async {@see Connection} client with
 * named parameterised queries — never PDO/mysqli, never string-interpolated SQL
 * — per the hub runtime rules. Named placeholder keys are colon-free.
 *
 * @package Phlix\Hub\Mcp
 * @since   S62 (MCP core route/dispatcher/tools + PAT auth)
 */
final class McpTokenService
{
    /**
     * Default token lifetime in seconds (90 days) when no override is given.
     *
     * Deliberately far longer than {@see \Phlix\Hub\Hub\ClientRelayTokenService::DEFAULT_TTL_SECONDS}
     * (1 hour): an MCP client is a long-lived desktop/agent process that pastes
     * the token into a config file once, not a browser that can silently
     * re-mint. It is still FINITE — a perpetual token is not offered — and
     * {@see revoke()} cuts access immediately without waiting for expiry.
     */
    public const int DEFAULT_TTL_SECONDS = 7776000;

    /**
     * Human-visible prefix on every minted plaintext token.
     *
     * Two reasons, both operational rather than cryptographic: a leaked token
     * is recognisable as a Phlix MCP credential in a log or a paste (so secret
     * scanners can match it), and {@see looksLikeMcpToken()} lets the MCP
     * endpoint tell "you presented the wrong KIND of credential" from "you
     * presented a bad token". The entropy is entirely in the suffix.
     */
    public const string TOKEN_PREFIX = 'phlix-mcp-';

    /**
     * PK rows deleted per arm per tick by {@see pruneExpiredTokens()} — same
     * scale as {@see \Phlix\Hub\ServerReaper::HEARTBEAT_SWEEP_BATCH_SIZE};
     * backlogs drain over ticks instead of one unbounded DELETE.
     */
    private const int PRUNE_BATCH_SIZE = 1000;

    /**
     * Janitor grace window carried by BOTH arms of
     * {@see self::pruneExpiredTokens()} — how long a dead row (expired OR
     * revoked) stays in `mcp_tokens`, and therefore stays listable by
     * {@see self::listForUser()}.
     *
     * ONE width for both arms is the point (hub-identity-032): the expired arm
     * always had it, while the revoked arm deleted at the next sweep tick, so
     * the owner-visible history of a revocation was whatever fell between
     * {@see self::revokeForUser()} and the reaper's cadence — effectively
     * nothing — against a listing docblock that promises revoked rows are
     * included "so the owner can see the history". Post-incident review asks
     * "which PAT did the attacker mint, and when were they cut off?", and only
     * a surviving revoked row can answer the second half.
     *
     * No security cost: the credential is already dead at revoke time, because
     * {@see self::validate()} reads `revoked_at` on every request.
     *
     * Interpolated into SQL as a bounded compile-time int — this file's own
     * `LIMIT ' . self::MAX_LISTED_TOKENS` idiom — never from input.
     */
    private const int PRUNE_GRACE_DAYS = 30;

    /**
     * Listing page ceiling for {@see self::listForUser()}.
     *
     * Law parity with TokenSessionRepository::MAX_LISTED_SESSIONS (D1a): an
     * unbounded list is an unbounded response body and an unbounded array in
     * every caller. The page is capped and newest-first, so what truncation
     * drops is the OLDEST history — the least-attended rows. Capping the page
     * costs no capability: revokeForUser() and revokeAllForUser() key on the
     * user or on a token id the caller already holds and never consult the
     * list, so a token past the page tail is still revocable.
     */
    public const int MAX_LISTED_TOKENS = 200;

    /**
     * Standing-token ceiling per user for {@see self::mint()}.
     *
     * Number parity with ClientRelayTokenService::MAX_ACTIVE_TOKENS_PER_SCOPE
     * (M-HUB-22); the MCP surface is per-user rather than per-scope, so the
     * scope here is the user. Unlike the relay family — which RETIRES the
     * oldest overflow after a successful insert — MCP minting REFUSES at the
     * ceiling. A long-lived PAT is pasted into someone's agent config; a
     * silent eviction would kill a running agent with a dead credential and
     * no explanation. Refusal keeps the choice with the user: revoke a token
     * you no longer use, then mint. ACTIVE means unrevoked and unexpired —
     * rows the auth path could never authenticate again (revoked, or past
     * expires_at) never occupy a slot.
     */
    public const int MAX_ACTIVE_TOKENS_PER_USER = 20;

    /** @var Connection Async MySQL connection used for all queries. */
    private Connection $db;

    /** @var int Token lifetime in seconds applied at mint time. */
    private int $ttlSeconds;

    /**
     * @param Connection $db         Workerman MySQL connection.
     * @param int        $ttlSeconds Token lifetime in seconds (clamped to a
     *                               positive value; defaults to 90 days).
     */
    public function __construct(Connection $db, int $ttlSeconds = self::DEFAULT_TTL_SECONDS)
    {
        $this->db = $db;
        $this->ttlSeconds = $ttlSeconds > 0 ? $ttlSeconds : self::DEFAULT_TTL_SECONDS;
    }

    /**
     * Whether a presented credential is shaped like an MCP PAT at all.
     *
     * Used only to choose the error message; it is NOT an authentication
     * decision and must never gate one. {@see validate()} is the only authority.
     *
     * @param string $token Presented bearer credential.
     */
    public static function looksLikeMcpToken(string $token): bool
    {
        return str_starts_with($token, self::TOKEN_PREFIX);
    }

    /**
     * Mint a fresh user-scoped MCP personal access token.
     *
     * The plaintext is returned to the caller and must be shown immediately —
     * it is NOT recoverable afterwards (only its hash is stored). The caller is
     * responsible for having authenticated `$userId` first; this method trusts
     * its argument, exactly as `ClientRelayTokenService::mint()` does.
     *
     * The mint is refused once the user already holds
     * {@see self::MAX_ACTIVE_TOKENS_PER_USER} standing tokens — see the const
     * docblock for why this surface refuses rather than evicts. ACTIVE means
     * unrevoked and unexpired (`revoked_at IS NULL AND expires_at > NOW()`):
     * rows the auth path could never authenticate again do not occupy a slot.
     *
     * @param string       $userId Hub user UUID the token authenticates as.
     * @param string       $name   Operator-supplied label for the token list.
     * @param list<string> $scopes Requested scopes; unknown values are dropped.
     *
     * @return array{id: string, token: string, expires_at: int, scopes: list<string>}
     *         The row id, the plaintext token, its absolute Unix expiry, and
     *         the scopes actually granted (after {@see McpScopes} filtering).
     *
     * @throws McpTokenLimitExceededException when the user's standing-token
     *         ceiling is already reached and no row was written.
     */
    public function mint(string $userId, string $name, array $scopes): array
    {
        $granted = McpScopes::parse(McpScopes::toStorage($scopes));

        $standing = $this->countActiveForUser($userId);
        if ($standing >= self::MAX_ACTIVE_TOKENS_PER_USER) {
            throw new McpTokenLimitExceededException(
                'MCP token mint refused: this user already holds '
                    . self::MAX_ACTIVE_TOKENS_PER_USER . ' active tokens'
                    . ' (revoking one frees a slot)',
            );
        }

        $token = self::TOKEN_PREFIX . Ids::token();
        $id = Ids::uuidV4();
        $expiresAt = time() + $this->ttlSeconds;

        $this->db->query(
            'INSERT INTO mcp_tokens (id, token_hash, user_id, name, scopes, expires_at)'
                . ' VALUES (:id, :token_hash, :user_id, :name, :scopes, FROM_UNIXTIME(:expires_at))',
            [
                'id' => $id,
                'token_hash' => $this->hashToken($token),
                'user_id' => $userId,
                'name' => $name,
                'scopes' => McpScopes::toStorage($granted),
                'expires_at' => $expiresAt,
            ],
        );

        return [
            'id' => $id,
            'token' => $token,
            'expires_at' => $expiresAt,
            'scopes' => $granted,
        ];
    }

    /**
     * How many ACTIVE tokens a user currently holds.
     *
     * The predicate is exactly the standing condition {@see validate()}
     * enforces (unrevoked, unexpired) so the ceiling counts the rows that can
     * still authenticate — dark rows never occupy a slot and the sweeper
     * removes them. A malformed read-back is treated as zero: this is an
     * abuse-bound ceiling on a fully-authenticated self-service surface, not
     * an authentication law, so a driver-shape quirk must not deny a user
     * their own mint.
     *
     * @param string $userId Hub user UUID to count standing tokens for.
     */
    private function countActiveForUser(string $userId): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COUNT(*) AS cnt FROM mcp_tokens'
                . ' WHERE user_id = :user_id'
                . ' AND revoked_at IS NULL'
                . ' AND expires_at > NOW()',
            ['user_id' => $userId],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return 0;
        }

        /** @var mixed $count */
        $count = $rows[0]['cnt'] ?? null;

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Validate a presented plaintext token.
     *
     * Hashes the token and looks up an active row (matching hash, not
     * expired, not revoked) whose OWNER STILL EXISTS — the `users` join is
     * the S-hub-identity-03b liveness arm. Returns null for unknown,
     * expired, revoked, or ghost-owned tokens so callers fail closed.
     *
     * Why the join exists even though the delete path now revokes every
     * PAT in-transaction (S-hub-identity-03b): `mcp_tokens` deliberately
     * carries NO users FK (044), and the sweeper only deletes rows that are
     * already revoked or expired — so a revoke leg that never landed (raw
     * SQL removal, a restore from before the teardown commit, a future
     * deletion surface that forgets the seam) would leave a minted PAT
     * authenticating a ghost identity for its full 90-day TTL. The join
     * makes account existence a per-request condition of credential validity
     * at one indexed primary-key lookup, mirroring how the server twin's
     * watermark arbiter fails closed for gone accounts.
     *
     * @param string $token The plaintext token presented by the client.
     *
     * @return McpToken|null The bound identity, or null when invalid.
     */
    public function validate(string $token): ?McpToken
    {
        if ($token === '') {
            return null;
        }

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT m.id, m.user_id, m.scopes FROM mcp_tokens m'
                . ' JOIN users u ON u.id = m.user_id'
                . ' WHERE m.token_hash = :token_hash'
                . ' AND m.revoked_at IS NULL'
                . ' AND m.expires_at > NOW()'
                . ' LIMIT 1',
            ['token_hash' => $this->hashToken($token)],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        $row = $rows[0];
        /** @var mixed $id */
        $id = $row['id'] ?? null;
        /** @var mixed $userId */
        $userId = $row['user_id'] ?? null;
        /** @var mixed $scopes */
        $scopes = $row['scopes'] ?? '';
        if (!is_string($id) || !is_string($userId) || $userId === '') {
            return null;
        }

        return new McpToken($id, $userId, McpScopes::parse(is_string($scopes) ? $scopes : ''));
    }

    /**
     * Record that a token was just used successfully, at minute granularity.
     *
     * Separate from {@see validate()} (which must stay a pure read) so the
     * write happens on the authenticated request rather than once per lookup.
     *
     * The write is COARSENED in SQL (hub-identity-029): the extra WHERE arm
     * `AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 60 SECOND)`
     * matches the row only when its stored value is outside the window, so the
     * first touch of a token in any 60-second span changes the row and every
     * later touch inside that span matches nothing and affects 0 rows. A busy
     * MCP client therefore costs one UPDATE per minute per token instead of one
     * per JSON-RPC message — that is what removes the same-row lock churn and
     * the redo amplification on the shared `mcp_tokens` table. Nothing is lost:
     * the column only feeds the management list's "last used" value, and
     * `IS NULL` keeps a never-used token's first touch writable, so "never
     * used" stays distinguishable from "used this minute".
     *
     * MySQL evaluates WHERE against the stored row (the SET applies afterwards),
     * so the guard needs no read-then-write dance: it stays the single
     * statement it always was, with the id bound as a named `:id` placeholder.
     *
     * @param string $tokenId `mcp_tokens.id` of the row to touch.
     */
    public function touch(string $tokenId): void
    {
        if ($tokenId === '') {
            return;
        }

        $this->db->query(
            'UPDATE mcp_tokens SET last_used_at = NOW()'
                . ' WHERE id = :id'
                . ' AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 60 SECOND)',
            ['id' => $tokenId],
        );
    }

    /**
     * List a user's tokens for the management surface.
     *
     * Returns metadata ONLY — never `token_hash`, and there is no column that
     * could return the plaintext. Revoked and expired rows are included so the
     * owner can see the history; each row carries the flags to render that.
     * The history is real, not decorative (hub-identity-032): a revoked or
     * expired row stays in the table — and therefore listable here — for
     * {@see self::PRUNE_GRACE_DAYS} days before
     * {@see self::pruneExpiredTokens()} sweeps it, so a post-incident review
     * can still ask which PAT was minted and when its owner was cut off.
     * The page is capped at {@see self::MAX_LISTED_TOKENS} newest rows; a row
     * past the tail is still revocable, because revocation keys on the id and
     * never consults this list.
     *
     * @param string $userId Hub user UUID whose tokens to list.
     *
     * @return list<array{
     *     id: string,
     *     name: string,
     *     scopes: list<string>,
     *     created_at: int,
     *     expires_at: int,
     *     last_used_at: int|null,
     *     revoked: bool,
     *     expired: bool
     * }>
     */
    public function listForUser(string $userId): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, name, scopes,'
                . ' UNIX_TIMESTAMP(created_at) AS created_ts,'
                . ' UNIX_TIMESTAMP(expires_at) AS expires_ts,'
                . ' UNIX_TIMESTAMP(last_used_at) AS last_used_ts,'
                . ' revoked_at'
                . ' FROM mcp_tokens WHERE user_id = :user_id'
                . ' ORDER BY created_at DESC'
                . ' LIMIT ' . self::MAX_LISTED_TOKENS,
            ['user_id' => $userId],
        );

        if (!is_array($rows)) {
            return [];
        }

        $now = time();
        $out = [];
        /** @var mixed $row */
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            /** @var mixed $id */
            $id = $row['id'] ?? null;
            if (!is_string($id)) {
                continue;
            }
            /** @var mixed $name */
            $name = $row['name'] ?? '';
            /** @var mixed $scopes */
            $scopes = $row['scopes'] ?? '';
            $expiresAt = self::toTimestamp($row['expires_ts'] ?? null) ?? 0;

            $out[] = [
                'id' => $id,
                'name' => is_string($name) ? $name : '',
                'scopes' => McpScopes::parse(is_string($scopes) ? $scopes : ''),
                'created_at' => self::toTimestamp($row['created_ts'] ?? null) ?? 0,
                'expires_at' => $expiresAt,
                'last_used_at' => self::toTimestamp($row['last_used_ts'] ?? null),
                'revoked' => ($row['revoked_at'] ?? null) !== null,
                'expired' => $expiresAt <= $now,
            ];
        }

        return $out;
    }

    /**
     * Revoke one of a user's tokens by row id.
     *
     * The `user_id` predicate is load-bearing, not decoration: without it a
     * caller who learned any token id could revoke another user's credential (a
     * denial-of-service on someone else's account). Returns false when the id
     * is unknown, already revoked, or belongs to somebody else — the caller
     * cannot distinguish those three, which is deliberate.
     *
     * @param string $userId  Hub user UUID that must own the row.
     * @param string $tokenId `mcp_tokens.id` to revoke.
     *
     * @return bool True when a row was revoked by this call.
     */
    public function revokeForUser(string $userId, string $tokenId): bool
    {
        if ($userId === '' || $tokenId === '') {
            return false;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE mcp_tokens SET revoked_at = NOW()'
                . ' WHERE id = :id AND user_id = :user_id AND revoked_at IS NULL',
            ['id' => $tokenId, 'user_id' => $userId],
        );

        return is_int($result) && $result > 0;
    }

    /**
     * Revoke EVERY live PAT a user holds — the "user is gone" cut-off
     * (S-hub-identity-03b, the third-party-credential twin of
     * {@see \Phlix\Hub\OAuth\OAuthTokenService::revokeForUser()}).
     *
     * `mcp_tokens` has no users FK (044), so unlike the session tables this
     * row family does NOT cascade away with the account: without this leg a
     * deleted user's PAT kept authenticating until its 90-day expiry. The
     * predicate constrains `idx_mcp_tokens_user` (044), so the direct UPDATE
     * is the index range scan; `revoked_at IS NULL` keeps already-dark rows
     * from having their forensic timestamps re-stamped. Revoking rather than
     * deleting keeps the audit trail (the row stays listable until
     * {@see pruneExpiredTokens()} sweeps it).
     *
     * MUST run on the transaction the delete path has open, exactly like the
     * OAuth leg; the empty-id guard issues NO query at all.
     *
     * @param string $userId Hub user whose PATs are cut off.
     *
     * @return int Rows revoked.
     */
    public function revokeAllForUser(string $userId): int
    {
        if ($userId === '') {
            return 0;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE mcp_tokens SET revoked_at = NOW() WHERE user_id = :user_id AND revoked_at IS NULL',
            ['user_id' => $userId],
        );

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Prune tokens that expired more than {@see self::PRUNE_GRACE_DAYS} days
     * ago OR were revoked more than that same grace ago.
     *
     * Mirrors {@see \Phlix\Hub\Hub\ClientRelayTokenService::pruneExpiredTokens()},
     * with a wider grace window because MCP tokens are long-lived and an
     * operator investigating "why did my agent stop working" wants the expired
     * row to still be listable for a while.
     *
     * hub-identity-032: BOTH arms carry that same grace. The revoked arm used
     * to be a bare `revoked_at IS NOT NULL`, so a freshly revoked PAT vanished
     * at the next sweep tick — the owner-visible history of a revocation was
     * whatever fell between {@see self::revokeForUser()} and the reaper's
     * cadence, which contradicted {@see self::listForUser()}'s promise that
     * revoked rows stay listable. Now a revoked row survives 30 days and goes
     * at the same width as an expired one, one shared constant.
     *
     * H-D2's OR is STRUCTURAL here (review hub Minor 42): two independent
     * {@see KeySweeper} arms — expired-by-grace and revoked-by-grace — whose
     * deletions sum, each bounded per tick and keyed by PRIMARY KEY through
     * the `idx_mcp_tokens_expires_at` (044) and `idx_mcp_tokens_revoked_at`
     * (051) indexes. An AND-style single statement is no longer expressible,
     * which is the point: the old text needed precedence commentary precisely
     * because the one-character regression was live.
     *
     * @return int Number of rows deleted across both arms.
     */
    public function pruneExpiredTokens(): int
    {
        $sweeper = new KeySweeper($this->db, 'mcp_tokens', self::PRUNE_BATCH_SIZE);
        $grace = ' INTERVAL ' . self::PRUNE_GRACE_DAYS . ' DAY';

        return $sweeper->sweep('expires_at < NOW() -' . $grace)
            + $sweeper->sweep('revoked_at IS NOT NULL AND revoked_at < NOW() -' . $grace);
    }

    /**
     * Coerce a `UNIX_TIMESTAMP()` column (which the driver may hand back as an
     * int, a numeric string, or null) into an int, or null when absent.
     *
     * @param mixed $value Raw column value.
     */
    private static function toTimestamp(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '' && (string) (int) $value === $value) {
            return (int) $value;
        }

        return null;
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
        return hash('sha256', $token);
    }
}
