<?php

/**
 * Phlix hub test support: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use PDO;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Socket-free {@see Connection} double owning ONE auth_password_resets row,
 * replaying its live-read and spend semantics against a modelled MySQL clock.
 *
 * It exists to drive the window the shipped SQL exists to close: a row that
 * is live when {@see \Phlix\Hub\Auth\PasswordResetService::findByToken()}
 * reads it and dead by the time
 * {@see \Phlix\Hub\Auth\PasswordResetService::consume()} spends it. No mock
 * can show that, because a mock returns whatever the fixture scripted it to
 * return; this double decides the verdict from the row's own state.
 *
 * ⚠ The double enforces exactly the WHERE arms the STATEMENT CARRIES. It reads
 * its own captured SQL and honours `consumed_at IS NULL` only when that guard
 * is in the text, and `expires_at > NOW()` only when that one is. That is the
 * whole mechanism that makes identity-004's acceptance testable: delete the
 * expiry arm from the consume UPDATE and this double stops honouring it, the
 * expired row spends, and the read-then-expire-then-spend case in
 * PasswordResetServiceTest goes red. A double that hard-coded "expired rows
 * never spend" would pass either way and pin nothing.
 *
 * Like {@see SingleUseInviteConnection}, it never opens a socket: the parent
 * constructor is deliberately skipped.
 *
 * @package Phlix\Hub\Tests\Support
 *
 * @psalm-suppress PropertyNotSetInConstructor
 *   The parent {@see Connection} lazily initialises its query-builder
 *   properties on first use; this double overrides {@see query()} and never
 *   touches them.
 */
final class PasswordResetStoreConnection extends Connection
{
    /**
     * Every query issued against this double, in order.
     *
     * @var list<array{sql: string, params: array<string, mixed>}>
     */
    public array $calls = [];

    /** The row's consumed_at stamp as the modelled database holds it (null = unspent). */
    private ?int $consumedAt = null;

    /**
     * @param string $rowId     The row's `id` column (the consume handle).
     * @param string $userId    The row's `user_id` column.
     * @param string $tokenHash The row's `token_hash` column — pass
     *                          `hash('sha256', $raw)` for the raw secret the
     *                          fixture presents.
     * @param int    $expiresAt The row's `expires_at` column as a UNIX stamp.
     * @param int    $dbNow     The modelled MySQL `NOW()` at construction:
     *                          earlier than `$expiresAt`, so the row is live.
     */
    public function __construct(
        private readonly string $rowId = 'row-1',
        private readonly string $userId = 'user-1',
        private readonly string $tokenHash = 'token-hash-1',
        private readonly int $expiresAt = 2_000_000_000,
        private int $dbNow = 1_999_999_990,
    ) {
        // Intentionally no parent::__construct(): this double never opens a
        // real MySQL socket — it only models one row's spend semantics.
    }

    /**
     * Run the modelled clock past the row's expiry — the DB-clock equivalent
     * of the integration suites' `UPDATE … SET expires_at = DATE_SUB(NOW(), …)`
     * backdating, taken on the clock here so the read that already happened
     * stays honest about what it saw.
     */
    public function expireOnDbClock(): void
    {
        $this->dbNow = $this->expiresAt + 1;
    }

    /** The row's consumed_at stamp as the modelled database holds it (null = unspent). */
    public function consumedAt(): ?int
    {
        return $this->consumedAt;
    }

    /**
     * Replay the auth_password_resets live-read and consume arms.
     *
     * @param array<int|string, mixed>|string|null $params
     * @param int                                  $fetchmode
     *
     * @return list<array<string, mixed>>|int
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $sql = (string) $query;
        /** @var array<string, mixed> $bind */
        $bind = is_array($params) ? $params : [];
        $this->calls[] = ['sql' => $sql, 'params' => $bind];

        if (str_starts_with($sql, 'SELECT id, user_id FROM auth_password_resets')) {
            $presented = $bind['token_hash'] ?? null;
            if (!is_string($presented) || $presented !== $this->tokenHash || !$this->guardsLive($sql)) {
                return [];
            }

            return [['id' => $this->rowId, 'user_id' => $this->userId]];
        }

        if (str_starts_with($sql, 'UPDATE auth_password_resets SET consumed_at = NOW()')) {
            $id = $bind['id'] ?? null;
            if (!is_string($id) || $id !== $this->rowId || !$this->guardsLive($sql)) {
                return 0;
            }

            $this->consumedAt = $this->dbNow;

            return 1;
        }

        throw new RuntimeException(
            'PasswordResetStoreConnection models the live-read and consume arms only; got: ' . $sql,
        );
    }

    /**
     * Did the row satisfy every guard THIS statement asked about?
     *
     * The guards are read out of the captured SQL rather than hard-coded, so
     * the double's verdict always tracks what the shipped statement actually
     * enforces — see the class docblock for why that is the point.
     */
    private function guardsLive(string $sql): bool
    {
        if (str_contains($sql, 'consumed_at IS NULL') && $this->consumedAt !== null) {
            return false;
        }

        if (str_contains($sql, 'expires_at > NOW()') && $this->expiresAt <= $this->dbNow) {
            return false;
        }

        return true;
    }
}
