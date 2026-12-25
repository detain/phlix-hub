<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use Phlix\Hub\Common\Database\KeySweeper;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Shared\Auth\GrantConsume;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Token store for the self-service password-reset flow (Phase 1, finding
 * phlix-hub-once-064) — the auth_password_resets table's only door.
 *
 * Rest-at-rest law: rows carry the SHA-256 hash of the presented secret,
 * never the secret itself (same posture as password hashing one layer up:
 * a table dump must mint no live credentials). {@see issue()} is the ONE
 * point where the raw token exists in process memory and it returns that
 * raw value to the caller precisely so the caller can spend it inside the
 * request — Phase-1 has no mail transport, and the value is never persisted,
 * never written into any response, and (since finding phlix-hub-once-009)
 * never logged: AuthManager's hand-off line carries only the token's SHA-256
 * fingerprint. The raw secret has no outlet.
 *
 * Expiry and single-use are SQL-side facts, not caller-trusted state:
 * {@see findByToken()} only ever matches rows unspent AND unexpired at the
 * MySQL clock, and {@see consume()} is the SOLE arbiter of the spend — its
 * claiming UPDATE carries the atomic `consumed_at IS NULL` flip AND the
 * `expires_at > NOW()` arm exactly like the refresh-grant ledger, so two
 * concurrent confirms of the same token cannot both rotate the secret, and
 * neither can one confirm that raced the row past its expiry between the
 * read and the write.
 *
 * Live-read law (house rule for credential stores): no in-memory cache.
 * Every read hits the database so a revoked/spent token is invisible the
 * instant it changes state, on every worker.
 *
 * Not final so tests can substitute a double.
 *
 * @package Phlix\Hub\Auth
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class PasswordResetService
{
    /**
     * Validity window of a minted token. One hour: long enough for a member
     * to complete a self-service reset once a delivery transport exists,
     * short enough that an unspent row in the store is a decaying
     * credential (the raw secret itself has no outlet — see the class
     * docblock and finding phlix-hub-once-009).
     */
    public const int RESET_TTL_SECONDS = 3600;

    /** Retire spent/expired rows only after this much silence (janitor grace). */
    private const int PRUNE_GRACE_SECONDS = 86400;

    /** Rows deleted per KeySweeper batch (bounded work per wake). */
    private const int PRUNE_BATCH_SIZE = 1000;

    /** Entropy of the raw secret: 256 bits, hex-encoded to 64 chars. */
    private const int TOKEN_BYTES = 32;

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    /**
     * Mint a reset token for the account: the raw secret is RETURNED for the
     * caller's transient use (never stored, never logged — the auth log line
     * carries only its fingerprint) and ONLY its hash is stored.
     *
     * Housekeeping runs before the write inside a swallow — a prune failure
     * must never 500 a credential write (the TokenSessionRepository grant-mint
     * law, restated here because the failure the log line records is always
     * a transient condition).
     *
     * identity-010: the announcement rides the AUTH channel through
     * LoggerFactory, never the bare error_log builtin — the exact shape of
     * {@see RefreshTokenRevocationService::revoke()}'s prune catch. Channel
     * routing keeps the line inside the HUB_LOG_LEVEL / HUB_LOG_DIR seams
     * every other operator surface respects (AGENTS.md logging law); the
     * builtin wrote wherever PHP's ini pointed and escaped them.
     */
    public function issue(string $userId): string
    {
        try {
            $this->pruneExpired();
        } catch (Throwable $pruneFailure) {
            LoggerFactory::get(LogChannels::AUTH)->warning(
                'expiry prune failed during token mint; minting anyway: {error}',
                ['error' => $pruneFailure->getMessage()],
            );
        }

        $rawToken = Ids::token(self::TOKEN_BYTES);

        $this->db->query(
            'INSERT INTO auth_password_resets (id, user_id, token_hash, expires_at)'
            . ' VALUES (:id, :user_id, :token_hash, FROM_UNIXTIME(:expires_at))',
            [
                'id' => Ids::uuidV4(),
                'user_id' => $userId,
                'token_hash' => hash('sha256', $rawToken),
                'expires_at' => time() + self::RESET_TTL_SECONDS,
            ],
        );

        return $rawToken;
    }

    /**
     * Match a presented raw token against live rows: unspent AND unexpired,
     * decided by the MySQL clock at read time. Unknown, expired, and spent
     * all return null — the collapse the caller's single failure message
     * depends on.
     *
     * @return array{id: string, user_id: string}|null
     */
    public function findByToken(string $rawToken): ?array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, user_id FROM auth_password_resets'
            . ' WHERE token_hash = :token_hash AND consumed_at IS NULL AND expires_at > NOW()',
            ['token_hash' => hash('sha256', $rawToken)],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        /** @var mixed $id */
        $id = $rows[0]['id'] ?? null;
        /** @var mixed $userId */
        $userId = $rows[0]['user_id'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($userId) || $userId === '') {
            return null;
        }

        return ['id' => $id, 'user_id' => $userId];
    }

    /**
     * Spend the matched row: the atomic `consumed_at IS NULL` flip AND the
     * `expires_at > NOW()` arm, same verdict law as the refresh-grant ledger —
     * a true return means THIS caller holds the exclusive right to rotate the
     * secret; false means a concurrent confirm already spent it, the row
     * vanished between read and write, or it aged past its expiry in that same
     * gap (which is equally final). The read in {@see findByToken()} is a
     * lookup, never an authorisation: this UPDATE is the SOLE validity
     * arbiter — the parity posture {@see AuthorizationCodeService::consume()}
     * and {@see OAuthTokenService::consumeRefresh()} ship.
     */
    public function consume(string $id): bool
    {
        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE auth_password_resets SET consumed_at = NOW()'
                . ' WHERE id = :id AND consumed_at IS NULL AND expires_at > NOW()',
            ['id' => $id],
        );

        return GrantConsume::fromWriteVerdict($result)->won();
    }

    /**
     * Retire every remaining unspent token of the account — once the secret
     * rotates, tokens minted against the old loss must not survive to spend
     * against the new one.
     */
    public function revokeOutstandingFor(string $userId): void
    {
        $this->db->query(
            'UPDATE auth_password_resets SET consumed_at = NOW() WHERE user_id = :user_id AND consumed_at IS NULL',
            ['user_id' => $userId],
        );
    }

    /**
     * Janitor: delete spent and expired rows past the grace window (hashed
     * receipts are cheap to keep for audit tail-questions, but the table is
     * a credential surface — it stays small on purpose).
     */
    public function pruneExpired(): int
    {
        $sweeper = new KeySweeper($this->db, 'auth_password_resets', self::PRUNE_BATCH_SIZE, 'id');
        $pruned = $sweeper->sweep('expires_at < NOW() - INTERVAL ' . self::PRUNE_GRACE_SECONDS . ' SECOND');

        return $pruned + $sweeper->sweep(
            'consumed_at IS NOT NULL AND consumed_at < NOW() - INTERVAL ' . self::PRUNE_GRACE_SECONDS . ' SECOND',
        );
    }
}
