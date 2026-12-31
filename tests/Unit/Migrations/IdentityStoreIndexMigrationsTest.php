<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Migrations;

use PHPUnit\Framework\TestCase;

/**
 * Static pins on migrations `073_identity_index_sweep.sql` and
 * `074_users_is_admin_index.sql` (hub-identity-012 / hub-identity-013): the
 * revoked-session retention sweep gets a `(status, revoked_at)` composite on
 * `auth_token_sessions`, and the last-admin guard's locking read gets an
 * `is_admin` key on `users` — both applied under the 057/061/069/070
 * replay-safe shape guard.
 *
 * Runs in the unit suite (no DB) so the index columns, the guard's shape
 * strings and the least-privilege DDL envelope cannot drift silently. The
 * apply/replay BEHAVIOUR against a real InnoDB — including both EXPLAIN legs
 * and the signup-blocks-without-the-index contrast — is
 * {@see \Phlix\Hub\Tests\Integration\Hub\IdentityStoreIndexRealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class IdentityStoreIndexMigrationsTest extends TestCase
{
    private const SWEEP = __DIR__ . '/../../../migrations/073_identity_index_sweep.sql';
    private const ADMIN = __DIR__ . '/../../../migrations/074_users_is_admin_index.sql';
    private const SWEEP_SHAPE = 'revoked_at,status';
    private const ADMIN_SHAPE = 'is_admin';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    public function test073AddsTheStatusRevokedCompositeOnAuthTokenSessions(): void
    {
        $sql = self::read(self::SWEEP);

        self::assertStringStartsWith('-- migration: 073_identity_index_sweep', $sql);
        self::assertStringContainsString(
            "'ALTER TABLE auth_token_sessions ADD INDEX"
             . " idx_ats_status_revoked (status, revoked_at)'",
            $sql,
            'the index must lead on the status equality and range revoked_at inside it — the'
            . ' sweep carries no user_id equality, so 055/061\'s per-user composites cannot'
            . ' serve it',
        );
    }

    public function test073GuardIsTheShapeProbe(): void
    {
        $sql = self::read(self::SWEEP);

        self::assertStringContainsString('FROM information_schema.STATISTICS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'auth_token_sessions'", $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = '" . self::SWEEP_SHAPE . "'",
            $sql,
        );
        // Present -> no-op arm; missing -> the ADD INDEX arm. Both branches of the IF.
        self::assertMatchesRegularExpression(
            "/IF\(\s*@phlix_ats_sweep_index > 0,\s*'SELECT 0',\s*'ALTER TABLE auth_token_sessions"
            . " ADD INDEX/",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_ats_sweep_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
    }

    public function test074AddsTheIsAdminKeyOnUsers(): void
    {
        $sql = self::read(self::ADMIN);

        self::assertStringStartsWith('-- migration: 074_users_is_admin_index', $sql);
        self::assertStringContainsString(
            "'ALTER TABLE users ADD INDEX idx_users_is_admin (is_admin)'",
            $sql,
            'the locking read projects only the PRIMARY KEY id, so this single-column key is'
            . ' covering — the whole point is to keep the FOR UPDATE scan inside the'
            . ' is_admin = 1 region instead of next-key-locking every row of the table',
        );
    }

    public function test074GuardIsTheShapeProbe(): void
    {
        $sql = self::read(self::ADMIN);

        self::assertStringContainsString('FROM information_schema.STATISTICS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'users'", $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = '" . self::ADMIN_SHAPE . "'",
            $sql,
        );
        self::assertMatchesRegularExpression(
            "/IF\(\s*@phlix_uia_lock_index > 0,\s*'SELECT 0',\s*'ALTER TABLE users ADD INDEX/",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_uia_lock_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
    }

    /**
     * The sweep predicate this index exists to serve, pinned from the
     * repository's own source: the guard's shape and the query's
     * status-equality-plus-revoked_at-range pair must not drift apart
     * silently (a future `reaped_at` column, say, would make the composite
     * serve a predicate nobody wrote).
     */
    public function testTheSweepPredicateIsPinnedFromRepositorySource(): void
    {
        $repo = self::read(__DIR__ . '/../../../src/Auth/TokenSessionRepository.php');

        self::assertStringContainsString(
            "status = 'revoked' AND revoked_at < NOW() - INTERVAL ",
            $repo,
            'pruneRevokedSessions() must keep the status-equality + revoked_at-range pair'
            . ' that 073 indexes',
        );
    }

    /**
     * The locking read 074 exists to serve, pinned verbatim from
     * UserRepository::lockedAdminIds().
     */
    public function testTheAdminLockPredicateIsPinnedFromRepositorySource(): void
    {
        $repo = self::read(__DIR__ . '/../../../src/Auth/UserRepository.php');

        self::assertStringContainsString(
            'SELECT id FROM users WHERE is_admin = 1 FOR UPDATE',
            $repo,
            'lockedAdminIds() must keep the is_admin equality + FOR UPDATE pair that 074'
            . ' confines to a key range',
        );
    }

    /**
     * The guard must NOT be satisfied by 055's `idx_ats_user_status
     * (user_id, status)` or 061's `idx_ats_user_status_last` — status is a
     * SECOND part in both, so neither key can open the sweep's range without
     * the user_id equality the sweep does not carry. The concatenations are
     * computed from the base migrations themselves, using the probe's own
     * alphabetical GROUP_CONCAT ordering.
     */
    public function testThePerUserKeysDoNotSatisfyTheSweepProbeShape(): void
    {
        $base = self::read(__DIR__ . '/../../../migrations/055_auth_token_sessions.sql');

        self::assertSame(
            1,
            preg_match('/INDEX\s+idx_ats_user_status\s*\(([^)]*)\)/', $base, $userStatus),
            '055 must still declare idx_ats_user_status',
        );
        if (!isset($userStatus[1])) {
            self::fail('055 index column list must capture');
        }

        $columns = array_map('trim', explode(',', $userStatus[1]));
        sort($columns);
        self::assertSame(['status', 'user_id'], $columns);
        self::assertNotSame(self::SWEEP_SHAPE, implode(',', $columns));

        $retention = self::read(__DIR__ . '/../../../migrations/061_auth_token_sessions_retention.sql');
        self::assertSame(
            1,
            preg_match('/idx_ats_user_status_last \(([^)]*)\)/', $retention, $userStatusLast),
            '061 must still declare idx_ats_user_status_last',
        );
        if (!isset($userStatusLast[1])) {
            self::fail('061 index column list must capture');
        }

        $lastColumns = array_map('trim', explode(',', $userStatusLast[1]));
        sort($lastColumns);
        self::assertNotSame(self::SWEEP_SHAPE, implode(',', $lastColumns));
    }

    /**
     * 001 must still carry no key containing is_admin — the defect 074 closes
     * is the absence of any such lead, and a future CREATE TABLE edit that
     * added one would make this migration's guard (rightly) no-op forever.
     */
    public function testNoExistingUsersKeySatisfiesTheAdminProbeShape(): void
    {
        $base = self::read(__DIR__ . '/../../../migrations/001_users.sql');

        self::assertMatchesRegularExpression('/PRIMARY KEY \(id\)/', $base);
        self::assertMatchesRegularExpression('/uk_users_username \(username\)/', $base);
        self::assertMatchesRegularExpression('/uk_users_email \(email\)/', $base);
        self::assertDoesNotMatchRegularExpression(
            '/(?:UNIQUE\s+)?(?:KEY|INDEX)\s+\w+\s*\([^)]*\bis_admin\b/i',
            $base,
            '001 must not declare a key on is_admin — if it ever did, 074 would be the wrong fix',
        );
    }

    /**
     * Least-privilege envelope for BOTH files: the README grant set is SELECT,
     * INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES. Each file may
     * only issue the ALTER TABLE ... ADD INDEX that rides those grants — no
     * DROP, no MariaDB-only `IF NOT EXISTS` on the index, no table-copy
     * algorithm that would block traffic for the length of the rebuild.
     */
    public function testBothFilesStayInsideTheLeastPrivilegeOnlineDdlEnvelope(): void
    {
        foreach ([self::SWEEP, self::ADMIN] as $path) {
            $sql = self::read($path);
            $code = (string) preg_replace('/^\s*--.*$/m', '', $sql);

            self::assertStringContainsString('ADD INDEX', $code, basename($path));
            self::assertDoesNotMatchRegularExpression('/\bDROP\b/i', $code, basename($path));
            self::assertDoesNotMatchRegularExpression('/\bIF\s+(NOT\s+)?EXISTS\b/i', $code, basename($path));
            self::assertDoesNotMatchRegularExpression(
                '/ALGORITHM\s*=\s*COPY|LOCK\s*=\s*(SHARED|EXCLUSIVE)/i',
                $code,
                basename($path),
            );
            self::assertDoesNotMatchRegularExpression('/\b(GRANT|SUPER|PARTITION)\b/i', $code, basename($path));
        }
    }
}
