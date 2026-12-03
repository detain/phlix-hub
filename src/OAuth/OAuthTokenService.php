<?php

/**
 * Phlix hub component: OAuth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\OAuth;

use Phlix\Hub\Common\Database\KeySweeper;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Shared\Auth\SessionFamily;
use Workerman\MySQL\Connection;

use function count;
use function hash;
use function implode;
use function is_array;
use function is_numeric;
use function is_string;
use function time;

/**
 * Mints, validates, rotates and revokes OAuth 2.0 access and refresh tokens
 * (S92).
 *
 * A near-clone of {@see \Phlix\Hub\Hub\ClientRelayTokenService} and
 * {@see \Phlix\Hub\Mcp\McpTokenService}, deliberately: the hashed-at-rest,
 * revocable, prune-on-a-timer convention is already established in this repo
 * and a fourth token store that invented its own would be the odd one out.
 * What it adds over `McpTokenService` is:
 *
 *  - **two kinds in one table** ({@see KIND_ACCESS}/{@see KIND_REFRESH}) with
 *    different TTLs, so `validateAccess()` can never be satisfied by a refresh
 *    token and vice versa;
 *  - **a client id**, because an OAuth token belongs to a third-party client
 *    and not only to a user; and
 *  - **a lineage handle** (`code_id`), so every token descended from one
 *    authorization code can be revoked in a single statement when that code is
 *    replayed (RFC 6749 §4.1.2) or when a rotated refresh token is re-presented
 *    (OAuth 2.0 Security BCP §4.14.2).
 *
 * ## Rotation
 *
 * {@see consumeRefresh()} revokes the presented refresh token in the same
 * atomic conditional `UPDATE` that authorises its use, so a refresh token is
 * strictly single-use. The caller then issues a fresh pair. That makes a
 * *stolen* refresh token detectable: the legitimate client will eventually
 * present the token the thief already burned, {@see consumeRefresh()} will
 * refuse it, and {@see revokedLineageFor()} identifies the whole lineage to cut.
 *
 * The cut is gated by the same grace window the JWT refresh arm applies
 * ({@see \Phlix\Hub\Auth\AuthManager}, arms (g)/(f) — single-sourced to
 * {@see SessionFamily::ROTATION_GRACE_SECONDS}). A token re-presented within
 * {@see REFRESH_REUSE_GRACE_SECONDS} of its rotation is indistinguishable from
 * a lost-response retry or a double-tap, so {@see refreshReuseWithinGrace()}
 * answers with the grant and the controller re-issues a head onto the same
 * lineage; the theft cut only fires BEYOND the window, when a replay is no
 * longer plausibly benign. The grace answer is additionally gated on the
 * lineage still holding a LIVE refresh head — the OAuth shape of the JWT
 * arm's kill-immunity (arm (d): a family a revocation killed never rotates
 * on). A normal rotation always leaves its winner live, so every benign race
 * still answers; a lineage cut revokes the head too, so presenting a cut
 * victim can never resurrect a family the theft detector already executed.
 * Rotation itself never passes through the grace arm:
 * the grace read consumes nothing, so the head a race re-issued stays the
 * single live credential and the next legitimate rotation still consumes it.
 *
 * @package Phlix\Hub\OAuth
 * @since   S92 (shared OAuth 2.0 Authorization Server)
 */
final class OAuthTokenService
{
    /** Token kind: a bearer credential presented to protected resources. */
    public const string KIND_ACCESS = 'access';

    /** Token kind: a credential exchangeable for a fresh access token. */
    public const string KIND_REFRESH = 'refresh';

    /**
     * Access-token prefix.
     *
     * Distinct from the refresh prefix so a token pasted into a bug report is
     * identifiable at a glance, and so a client that swaps the two gets a clean
     * refusal rather than a confusing one. The prefix is NOT a security control
     * — {@see validateAccess()} still filters on the `kind` column, which is
     * what actually decides.
     */
    public const string ACCESS_TOKEN_PREFIX = 'phlix-oat-';

    /** Refresh-token prefix. See {@see ACCESS_TOKEN_PREFIX}. */
    public const string REFRESH_TOKEN_PREFIX = 'phlix-ort-';

    /** Access-token lifetime (1 hour). */
    public const int ACCESS_TTL_SECONDS = 3600;

    /** Refresh-token lifetime (30 days). */
    public const int REFRESH_TTL_SECONDS = 2592000;

    /**
     * Width of the refresh-reuse grace window (seconds).
     *
     * The OAuth arm reads the SAME seam as the JWT arm
     * ({@see \Phlix\Hub\Auth\AuthManager::ROTATION_GRACE_SECONDS}, which
     * delegates to {@see SessionFamily::ROTATION_GRACE_SECONDS}) — a rotation
     * of the kernel value moves both ladders together. The reference is to the
     * constant itself, never to a copied literal: the parity test
     * (OAuthRefreshGraceParityTest) fails the drift.
     */
    private const int REFRESH_REUSE_GRACE_SECONDS = SessionFamily::ROTATION_GRACE_SECONDS;

    /**
     * Rows one sweep may delete, per arm — the same batch ceiling the MCP and
     * relay-token pruners give {@see KeySweeper} (SH-053).
     */
    private const int PRUNE_BATCH_SIZE = 1000;

    private int $accessTtl;

    private int $refreshTtl;

    /**
     * @param Connection $db         Workerman MySQL connection.
     * @param int        $accessTtl  Access-token lifetime; non-positive falls back to the default.
     * @param int        $refreshTtl Refresh-token lifetime; non-positive falls back to the default.
     */
    public function __construct(
        private readonly Connection $db,
        int $accessTtl = self::ACCESS_TTL_SECONDS,
        int $refreshTtl = self::REFRESH_TTL_SECONDS,
    ) {
        $this->accessTtl  = $accessTtl > 0 ? $accessTtl : self::ACCESS_TTL_SECONDS;
        $this->refreshTtl = $refreshTtl > 0 ? $refreshTtl : self::REFRESH_TTL_SECONDS;
    }

    /**
     * Issue an access/refresh pair for a consented grant.
     *
     * ⚠ `$scopes` must be the scope set the USER consented to
     * ({@see AuthorizationCode::$scopes}), never a scope list re-read from the
     * token request. A client that could restate its scopes here would be able
     * to redeem a code consented for `phlix:profile:read` and receive
     * `mcp:playback:control`.
     *
     * @param string       $clientId Client the tokens belong to.
     * @param string       $userId   Hub user the tokens act as.
     * @param list<string> $scopes   Consented scopes.
     * @param string|null  $codeId   Lineage handle — the authorization code these
     *                               tokens descend from.
     *
     * @return array{
     *     access_token: string,
     *     refresh_token: string,
     *     token_type: string,
     *     expires_in: int,
     *     scope: string
     * } An RFC 6749 §5.1 token response body. Both plaintexts are returned
     *   exactly once and are unrecoverable afterwards.
     */
    public function issue(string $clientId, string $userId, array $scopes, ?string $codeId): array
    {
        $accessToken  = self::ACCESS_TOKEN_PREFIX . Ids::token();
        $refreshToken = self::REFRESH_TOKEN_PREFIX . Ids::token();
        $storedScopes = OAuthScopes::toStorage($scopes);
        $now          = time();

        $this->insert(
            $accessToken,
            self::KIND_ACCESS,
            $clientId,
            $userId,
            $storedScopes,
            $now + $this->accessTtl,
            $codeId,
        );
        $this->insert(
            $refreshToken,
            self::KIND_REFRESH,
            $clientId,
            $userId,
            $storedScopes,
            $now + $this->refreshTtl,
            $codeId,
        );

        return [
            'access_token'  => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type'    => 'Bearer',
            'expires_in'    => $this->accessTtl,
            'scope'         => $storedScopes,
        ];
    }

    /**
     * Persist one token row.
     *
     * @param string      $token     Plaintext token (hashed here; never stored).
     * @param string      $kind      {@see KIND_ACCESS} or {@see KIND_REFRESH}.
     * @param string      $clientId  Owning client.
     * @param string      $userId    Owning user.
     * @param string      $scopes    Space-delimited stored scope list.
     * @param int         $expiresAt Absolute Unix expiry.
     * @param string|null $codeId    Lineage handle.
     */
    private function insert(
        string $token,
        string $kind,
        string $clientId,
        string $userId,
        string $scopes,
        int $expiresAt,
        ?string $codeId,
    ): void {
        $this->db->query(
            'INSERT INTO oauth_tokens (id, token_hash, kind, client_id, user_id, scopes, code_id, expires_at)'
                . ' VALUES (:id, :token_hash, :kind, :client_id, :user_id, :scopes, :code_id,'
                . ' FROM_UNIXTIME(:expires_at))',
            [
                'id'         => Ids::uuidV4(),
                'token_hash' => hash('sha256', $token),
                'kind'       => $kind,
                'client_id'  => $clientId,
                'user_id'    => $userId,
                'scopes'     => $scopes,
                'code_id'    => $codeId,
                'expires_at' => $expiresAt,
            ],
        );
    }

    /**
     * Validate a presented access token.
     *
     * Filters on `kind = 'access'`, so a refresh token presented as a bearer
     * credential is rejected even though both live in the same table.
     *
     * @param string $token Presented plaintext access token.
     *
     * @return OAuthGrant|null The bound identity + scopes, or null when the
     *         token is unknown, expired, revoked, or of the wrong kind.
     */
    public function validateAccess(string $token): ?OAuthGrant
    {
        return $this->lookupActive($token, self::KIND_ACCESS);
    }

    /**
     * Atomically claim a refresh token exactly once, revoking it in the same
     * statement.
     *
     * Refresh tokens ROTATE: the caller must issue a replacement pair. The
     * revocation and the authorisation decision are one conditional `UPDATE`,
     * so two concurrent refreshes cannot both CONSUME the same token. A loser
     * of that race is not stranded: the caller may still ask
     * {@see refreshReuseWithinGrace()}, which is the JWT-path grace arm.
     *
     * @param string $token Presented plaintext refresh token.
     *
     * @return OAuthGrant|null What the token was bound to, or null when it is
     *         unknown, expired, already rotated, or of the wrong kind.
     */
    public function consumeRefresh(string $token): ?OAuthGrant
    {
        if ($token === '') {
            return null;
        }

        $hash = hash('sha256', $token);

        /** @var mixed $updateResult */
        $updateResult = $this->db->query(
            'UPDATE oauth_tokens SET revoked_at = NOW()'
                . ' WHERE token_hash = :token_hash AND kind = :kind'
                . ' AND revoked_at IS NULL AND expires_at > NOW()',
            ['token_hash' => $hash, 'kind' => self::KIND_REFRESH],
        );

        if ((is_numeric($updateResult) ? (int) $updateResult : 0) !== 1) {
            return null;
        }

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, kind, client_id, user_id, scopes, code_id FROM oauth_tokens'
                . ' WHERE token_hash = :token_hash LIMIT 1',
            ['token_hash' => $hash],
        );

        return self::hydrate($rows);
    }

    /**
     * Read the grant behind a refresh token that was rotated moments ago.
     *
     * The grace arm of rotation, mirroring the JWT ladder's arms (g)+(d) in
     * {@see \Phlix\Hub\Auth\AuthManager} (S-hub-identity-10): a presented
     * token whose revocation lands inside {@see REFRESH_REUSE_GRACE_SECONDS}
     * is treated as a benign lost-response retry, not theft — but ONLY while
     * the lineage still holds a live refresh head. The JWT arm gates its
     * grace read on arm (d) (a session that is not `active` never rotates
     * on: a kill is irreversible); there is no session table on this side,
     * so the equivalent liveness evidence is an unrevoked, unexpired
     * `kind = refresh` row on the SAME `code_id` lineage. A normal rotation
     * always leaves its winner live, so every benign race answers; every
     * deliberate cut (`revokeForCode` — the theft cut and the code-replay
     * cut) revokes ALL rows, head included, so the grace arm refuses and the
     * request falls through to the beyond-window theft path rather than
     * resurrecting the executed family seconds after its own kill.
     *
     * The read remains strictly side-effect-free — it consumes nothing and
     * revokes nothing — so the head the caller re-issues from this grant
     * becomes the one live credential of the family exactly as a normal
     * rotation would, and the presented stale token stays dead.
     *
     * Deliberate parity with the JWT arm's grace read: the window is measured
     * from `revoked_at` with an INCLUSIVE boundary, and the PRESENTED row's
     * own expiry is NOT consulted here (a row pruned or expired past the
     * window cannot answer anyway; mint-time expiry is enforced downstream).
     * The live head the gate looks for must be unexpired — a lineage whose
     * only candidate head died of age is a dead family, not a race.
     *
     * @param string $token Presented plaintext refresh token.
     *
     * @return OAuthGrant|null The grant behind the just-rotated token, or
     *         null when it is unknown, never rotated, rotated beyond the
     *         window, or rotated by a cut that left the lineage no live head.
     */
    public function refreshReuseWithinGrace(string $token): ?OAuthGrant
    {
        if ($token === '') {
            return null;
        }

        // The grace width is inlined, not bound: `INTERVAL ? SECOND` is exactly
        // the shape vendored bindMore has been bitten by before (see
        // TokenSessionRepository::findGrant(), the JWT-arm twin), and an int
        // that comes from a class constant rather than request data makes the
        // interpolation injection-free by construction.
        $graceSeconds = self::REFRESH_REUSE_GRACE_SECONDS;

        /** @var mixed $rows */
        $rows = $this->db->query(
            // The presented (stale) row and the live head it needs are the
            // SAME table, so both sides of the anti-join get an alias; the
            // head is found on 045's idx_oauth_tokens_code (code_id), the
            // same ride revokeForCode's family UPDATE takes.
            'SELECT stale.id, stale.kind, stale.client_id, stale.user_id, stale.scopes, stale.code_id'
                . ' FROM oauth_tokens stale'
                . ' WHERE stale.token_hash = :token_hash AND stale.kind = :kind'
                . ' AND stale.revoked_at IS NOT NULL'
                . ' AND stale.revoked_at >= DATE_SUB(NOW(), INTERVAL ' . $graceSeconds . ' SECOND)'
                . ' AND EXISTS ('
                . 'SELECT 1 FROM oauth_tokens live'
                . ' WHERE live.code_id = stale.code_id AND live.kind = :live_head_kind'
                . ' AND live.revoked_at IS NULL AND live.expires_at > NOW())'
                . ' LIMIT 1',
            [
                'token_hash'     => hash('sha256', $token),
                'kind'           => self::KIND_REFRESH,
                'live_head_kind' => self::KIND_REFRESH,
            ],
        );

        return self::hydrate($rows);
    }

    /**
     * The lineage handle of a refresh token that EXISTS but is no longer usable
     * because it was already rotated or revoked.
     *
     * Returned so the caller can cut the whole family when a burned refresh
     * token reappears — the signature of a stolen one. Returns null for a token
     * that never existed (a typo is not a breach).
     *
     * Age-blind by design: the caller on the rotation path decides grace first
     * ({@see refreshReuseWithinGrace()}) and only reaches this as the BEYOND-
     * grace theft detector; any other caller (prune retention) is answering a
     * different question entirely.
     *
     * @param string $token Presented plaintext refresh token.
     *
     * @return string|null The `code_id` lineage handle, when one is recorded.
     */
    public function revokedLineageFor(string $token): ?string
    {
        if ($token === '') {
            return null;
        }

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT code_id FROM oauth_tokens'
                . ' WHERE token_hash = :token_hash AND kind = :kind AND revoked_at IS NOT NULL LIMIT 1',
            ['token_hash' => hash('sha256', $token), 'kind' => self::KIND_REFRESH],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        /** @var mixed $codeId */
        $codeId = $rows[0]['code_id'] ?? null;

        return is_string($codeId) && $codeId !== '' ? $codeId : null;
    }

    /**
     * Look up an active token of a specific kind.
     *
     * @param string $token Plaintext token.
     * @param string $kind  {@see KIND_ACCESS} or {@see KIND_REFRESH}.
     */
    private function lookupActive(string $token, string $kind): ?OAuthGrant
    {
        if ($token === '') {
            return null;
        }

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, kind, client_id, user_id, scopes, code_id FROM oauth_tokens'
                . ' WHERE token_hash = :token_hash AND kind = :kind'
                . ' AND revoked_at IS NULL AND expires_at > NOW() LIMIT 1',
            ['token_hash' => hash('sha256', $token), 'kind' => $kind],
        );

        return self::hydrate($rows);
    }

    /**
     * Turn a result set into an {@see OAuthGrant}, failing closed.
     *
     * @param mixed $rows Raw query result.
     */
    private static function hydrate(mixed $rows): ?OAuthGrant
    {
        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        $row      = $rows[0];
        $id       = $row['id'] ?? null;
        $kind     = $row['kind'] ?? null;
        $clientId = $row['client_id'] ?? null;
        $userId   = $row['user_id'] ?? null;
        $scopes   = $row['scopes'] ?? null;

        if (
            !is_string($id) || !is_string($kind) || !is_string($clientId)
            || !is_string($userId) || !is_string($scopes)
        ) {
            return null;
        }

        $parsed = OAuthScopes::parse($scopes);
        if ($parsed === []) {
            // A token whose stored scopes no longer resolve to anything known
            // grants nothing. Refuse it rather than returning a grant with an
            // empty capability list that a caller might read as "unrestricted".
            return null;
        }

        /** @var mixed $codeId */
        $codeId = $row['code_id'] ?? null;

        return new OAuthGrant(
            $id,
            $kind,
            $clientId,
            $userId,
            $parsed,
            is_string($codeId) && $codeId !== '' ? $codeId : null,
        );
    }

    /**
     * Revoke every live token descended from one authorization code.
     *
     * @param string $codeId Lineage handle.
     *
     * @return int Rows revoked.
     */
    public function revokeForCode(string $codeId): int
    {
        if ($codeId === '') {
            return 0;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE oauth_tokens SET revoked_at = NOW() WHERE code_id = :code_id AND revoked_at IS NULL',
            ['code_id' => $codeId],
        );

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Revoke every live token a user granted to one client — the "disconnect
     * this app" action.
     *
     * @param string $userId   Hub user.
     * @param string $clientId Client to disconnect.
     *
     * @return int Rows revoked.
     */
    public function revokeForUserClient(string $userId, string $clientId): int
    {
        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE oauth_tokens SET revoked_at = NOW()'
                . ' WHERE user_id = :user_id AND client_id = :client_id AND revoked_at IS NULL',
            ['user_id' => $userId, 'client_id' => $clientId],
        );

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Revoke every live token a user ever granted, across every client — the
     * "user is gone" cut-off (S-hub-identity-03).
     *
     * This is the single statement that must ride the same transaction as the
     * user DELETE: identity-003's finding was that deleting an account left
     * third-party OAuth grants live until their TTL — a deleted identity kept
     * rotating refresh tokens for thirty days. The predicate constrains the
     * leading column of 045's `(user_id, client_id)` composite, so (unlike
     * {@see self::revokeForClient()}'s pre-062 problem) the direct `UPDATE` IS
     * the index range scan — the same ride {@see self::revokeForUserClient()}
     * documents. Revoking rather than deleting keeps the 1-day `revoked_at`
     * grace {@see revokedLineageFor()} needs for rotation-reuse detection.
     *
     * @param string $userId Hub user whose grants are cut off.
     *
     * @return int Rows revoked.
     */
    public function revokeForUser(string $userId): int
    {
        if ($userId === '') {
            return 0;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE oauth_tokens SET revoked_at = NOW() WHERE user_id = :user_id AND revoked_at IS NULL',
            ['user_id' => $userId],
        );

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Revoke every live token issued to one client — used when a client is
     * decommissioned or compromised.
     *
     * identity-011: the old statement was one wide
     * `UPDATE … WHERE client_id = ? AND revoked_at IS NULL` with no
     * client_id-leading index to range over (045's composite on this store is
     * `(user_id, client_id)`, whose leading column the predicate does not
     * constrain), so it full-scanned `oauth_tokens` and InnoDB next-key-locked
     * every row it examined — lock pressure spread across every OTHER
     * client's tokens, the opposite of a surgical cut-off. The siblings never
     * needed this: `revokeForCode()` rides 045's `idx_oauth_tokens_code` and
     * `revokeForUserClient()` the `(user_id, client_id)` composite.
     *
     * The cure is the two-phase keyed shape Minor 42 / SH-053 established for
     * this store's pruners ({@see KeySweeper}) adapted to an UPDATE: a
     * non-locking `SELECT id … ORDER BY id LIMIT n` per batch, then a PK-IN
     * stamp of exactly those rows — the keyed-revoke-UPDATE precedent is
     * `ClientRelayTokenService::capActiveTokens()`. Revoking rather than
     * deleting is untouched by this shape change: the 1-day `revoked_at`
     * grace that {@see pruneExpired()} guards for rotation-reuse detection
     * (OAuth 2.0 Security BCP §4.14.2) still stands.
     *
     * Unlike the timer-driven pruners — where ONE batch per arm per tick is
     * the point — this sweep drains to exhaustion: the decommission contract
     * is that the client is cut off COMPLETELY by the time
     * `oauth:client:disable --revoke-tokens` reports its count, so a partial
     * batch cannot strand live tokens. The new `idx_oauth_tokens_client_id`
     * (migration 062) is what makes each key read an index range scan.
     *
     * @param string $clientId Client to cut off.
     *
     * @return int Rows revoked.
     */
    public function revokeForClient(string $clientId): int
    {
        if ($clientId === '') {
            return 0;
        }

        $revoked = 0;

        while (true) {
            $ids = $this->selectLiveIdsForClient($clientId);

            if ($ids === []) {
                return $revoked;
            }

            $revoked += $this->revokeByIds($ids);

            if (count($ids) < self::PRUNE_BATCH_SIZE) {
                // A short batch is the last one: no live row matched beyond it.
                return $revoked;
            }
        }
    }

    /**
     * Phase 1 of the keyed revocation — non-locking PK read of one live-token
     * batch for one client, PK-ordered so phase 2 stamps in lock order.
     *
     * @return list<string>
     */
    private function selectLiveIdsForClient(string $clientId): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id FROM oauth_tokens WHERE client_id = :client_id AND revoked_at IS NULL'
                . ' ORDER BY id LIMIT ' . self::PRUNE_BATCH_SIZE,
            ['client_id' => $clientId],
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

        return $ids;
    }

    /**
     * Phase 2 of the keyed revocation — stamp exactly the named PRIMARY KEY
     * rows, locks bounded to the batch. Colon-free placeholder labels mirror
     * {@see KeySweeper::deleteByIds()} (workerman/mysql prepends `:`).
     *
     * @param list<string> $ids
     */
    private function revokeByIds(array $ids): int
    {
        $placeholders = [];
        $params = [];
        foreach ($ids as $i => $id) {
            $key = 'id_' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE oauth_tokens SET revoked_at = NOW() WHERE id IN (' . implode(', ', $placeholders) . ')',
            $params,
        );

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Delete tokens that expired more than a day ago, or were revoked more
     * than a day ago.
     *
     * Note the operator is OR-with-a-grace, not `OR revoked`: revocation alone
     * used to delete the row IMMEDIATELY, which silently killed the rotation-
     * reuse detection of OAuth 2.0 Security BCP §4.14.2 — {@see revokedLineageFor()}
     * answers only from `revoked_at IS NOT NULL` rows, and with the reaper
     * sweeping every 60 seconds the burned row the legitimate client will
     * re-present was always already gone, so the stolen-refresh-token family
     * cut could never fire. Revoked rows are therefore kept for the same
     * 1-day window as expired ones — the exact retained-row pattern
     * {@see AuthorizationCodeService::pruneExpired()} documents for replay
     * detection. The 1-day arm of the expiry predicate is the SAME grace for
     * the same reason: a code rotated moments ago must still be answerable.
     *
     * SH-053: each arm is an independent {@see KeySweeper} batch (review hub
     * Minor 42's two-phase shape, applied to the store it had not reached —
     * review hub__dba-code #3). A single `OR` DELETE made InnoDB next-key-lock
     * the union of both index spans on every tick; two keyed sweeps delete at
     * most {@see PRUNE_BATCH_SIZE} PK rows each and take no range locks, which
     * is also why `revoked_at` got its own index (migration 053) — the
     * grace-revoked arm's predicate is not an `IS NOT NULL`-only range like
     * the MCP sibling's, so the timestamp half needs the index to stay tight.
     *
     * @return int Rows deleted.
     */
    public function pruneExpired(): int
    {
        $sweeper = new KeySweeper($this->db, 'oauth_tokens', self::PRUNE_BATCH_SIZE);

        return $sweeper->sweep('expires_at < NOW() - INTERVAL 1 DAY')
            + $sweeper->sweep(
                'revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 1 DAY',
            );
    }
}
