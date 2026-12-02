<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Migrations;

use Phlix\Hub\Auth\TokenSessionRepository;
use PHPUnit\Framework\TestCase;

use function array_map;
use function explode;
use function file_get_contents;
use function implode;
use function preg_match;
use function preg_replace;
use function sort;
use function sprintf;
use function str_contains;

/**
 * Static pins on migration `061_auth_token_sessions_retention.sql`
 * (phlix-hub-identity-004 + phlix-hub-identity-018). Two limbs on
 * `auth_token_sessions`: a retention DELETE for revoked rows older than 90
 * days, and the composite `(user_id, status, last_used_at)` index that lets
 * the device listing read its rows already in ORDER BY order instead of
 * filesorting them, applied under the 057 replay-safe shape guard.
 *
 * Runs in the unit suite (no DB) so the retention predicate, the index
 * column list, the guard's shape string and the least-privilege DDL envelope
 * cannot drift silently. The apply/replay/sweep BEHAVIOUR against a real
 * InnoDB is
 * {@see \Phlix\Hub\Tests\Integration\Auth\TokenSessionRetentionSweepRealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class TokenSessionRetentionMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/061_auth_token_sessions_retention.sql';
    private const BASE_TABLE = __DIR__ . '/../../../migrations/055_auth_token_sessions.sql';

    /** The probe's GROUP_CONCAT ordering is alphabetical on COLUMN_NAME. */
    private const PROBE_SHAPE = 'last_used_at,status,user_id';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    /**
     * The migration text with full-line comments stripped and whitespace
     * runs collapsed, so pins assert the executable statements alone.
     */
    private static function code(string $path): string
    {
        $stripped = (string) preg_replace('/^\s*--.*$/m', '', self::read($path));

        return (string) preg_replace('/\s+/', ' ', $stripped);
    }

    public function testCarriesTheNinetyDayRevokedHistoryRetentionDelete(): void
    {
        $sql = self::read(self::MIGRATION);
        self::assertStringStartsWith('-- migration: 061_auth_token_sessions_retention', $sql);

        $code = self::code(self::MIGRATION);
        self::assertStringContainsString(
            "DELETE FROM auth_token_sessions WHERE status = 'revoked' AND revoked_at < NOW() - INTERVAL 90 DAY;",
            $code,
            'the deploy-time backlog limb must describe the SAME rows the periodic sweep '
                . 'collects: revoked only, database clock, 90-day horizon',
        );
        // A NULL revoked_at never matches '<' — the file must not add an
        // IS NULL arm that would collect unstamped rows by claim.
        self::assertStringNotContainsString('OR revoked_at IS NULL', $code);
        // The ONLY DML in the file is that one DELETE: no UPDATE rewriting
        // history, no INSERT, nothing that could touch live rows.
        self::assertSame(1, preg_match('/\bDELETE\b/i', $code));
        self::assertDoesNotMatchRegularExpression('/\b(UPDATE|INSERT|TRUNCATE)\b/i', $code);
    }

    public function testAddsTheCompositeSessionListingIndex(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringContainsString(
            "'ALTER TABLE auth_token_sessions ADD INDEX idx_ats_user_status_last (user_id, status, last_used_at)'",
            $sql,
            'equality pair first, sort column last — the listing read '
                . '(user_id = ? AND status = ? ORDER BY last_used_at DESC) can only be '
                . 'served in index order with exactly this column order',
        );
    }

    public function testIndexGuardIsThe057CompositeShapeProbe(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringContainsString('FROM information_schema.STATISTICS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'auth_token_sessions'", $sql);
        self::assertStringContainsString(
            'HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = ' . "'" . self::PROBE_SHAPE . "'",
            $sql,
        );
        // Present → no-op arm; missing → the ADD INDEX arm. Both branches of the IF.
        self::assertMatchesRegularExpression(
            '/IF\(\s*@phlix_ats_retention_index > 0,\s*\'SELECT 0\',\s*\'ALTER TABLE auth_token_sessions ADD INDEX/',
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_ats_retention_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
    }

    /**
     * The guard must NOT be satisfied by 055's `idx_ats_user (user_id)` or
     * `idx_ats_user_status (user_id, status)` — neither carries
     * `last_used_at`, which is the whole filesort defect (identity-018).
     * Their sorted column concatenations (the probe's own GROUP_CONCAT
     * ordering) are computed from 055 itself, so a silent 055 edit that DID
     * add the third column would redden here and force this guard to be
     * re-read, not assumed.
     */
    public function testTheExisting055ListingKeysDoNotSatisfyTheProbeShape(): void
    {
        $base = self::read(self::BASE_TABLE);
        $listingKeys = [
            'idx_ats_user' => ['user_id'],
            'idx_ats_user_status' => ['status', 'user_id'],
        ];

        foreach ($listingKeys as $indexName => $expectedColumns) {
            self::assertSame(
                1,
                preg_match('/INDEX\s+' . $indexName . '\s*\(([^)]*)\)/', $base, $m),
                sprintf('055 must still declare %s', $indexName),
            );
            if (!isset($m[1])) {
                self::fail(sprintf('055 %s column list must capture', $indexName));
            }
            $columns = array_map('trim', explode(',', $m[1]));
            sort($columns);

            self::assertSame($expectedColumns, $columns);
            self::assertNotSame(
                self::PROBE_SHAPE,
                implode(',', $columns),
                sprintf('%s would satisfy the probe — the guard must then be re-derived, not kept', $indexName),
            );
        }
    }

    /**
     * The migration window and the repository sweep must be the SAME policy
     * spelled twice (deploy backlog + steady state). Drift either way
     * reddens here: a repository-only change would leave the migration
     * collect a different set at apply, and a migration-only change would
     * re-collect (or stop collecting) rows the job still governs.
     */
    public function testTheMigrationWindowAndTheRepositoryRetentionConstantAgree(): void
    {
        $code = self::code(self::MIGRATION);
        self::assertSame(
            1,
            preg_match('/INTERVAL (\d+) DAY/', $code, $m),
            'the retention DELETE must state its window in days',
        );
        if (!isset($m[1])) {
            self::fail('retention window capture must succeed');
        }

        $constant = (new \ReflectionClass(TokenSessionRepository::class))
            ->getConstant('REVOKED_SESSION_RETENTION_SECONDS');
        self::assertIsInt($constant, 'the repository must carry the sweep horizon as a constant');
        self::assertSame(
            (int) $m[1] * 86400,
            $constant,
            'migration 061 and TokenSessionRepository::pruneRevokedSessions() describe the SAME retention',
        );
    }

    /**
     * Least-privilege envelope: the README grant set is SELECT, INSERT,
     * UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES. The file may only
     * issue the retention DELETE (DELETE grant) and the ADD INDEX that rides
     * ALTER+INDEX — no DROP, no MariaDB-only `IF NOT EXISTS` on the index,
     * no table-copy algorithm that would block auth writes for the length of
     * a rebuild.
     */
    public function testStaysInsideTheLeastPrivilegeOnlineDdlEnvelope(): void
    {
        $sql = self::read(self::MIGRATION);
        $code = (string) preg_replace('/^\s*--.*$/m', '', $sql);

        self::assertDoesNotMatchRegularExpression('/\bDROP\b/i', $code);
        self::assertDoesNotMatchRegularExpression('/\bIF\s+(NOT\s+)?EXISTS\b/i', $code);
        self::assertDoesNotMatchRegularExpression('/ALGORITHM\s*=\s*COPY|LOCK\s*=\s*(SHARED|EXCLUSIVE)/i', $code);
        self::assertDoesNotMatchRegularExpression('/\b(GRANT|SUPER|PARTITION)\b/i', $code);
    }

    /**
     * The sweep's home law, pinned at the text the wiring builds on: the
     * repository method exists, returns int, and the migration predicate and
     * the sweep predicate name the same table. (Behaviour legs — real rows
     * in, real rows gone — live in the real-DB twin named by this class's
     * docblock; this pin only keeps the docblock's claim checkable.)
     */
    public function testTheSteadyStateCounterpartExistsInFamilyStyle(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../../src/Auth/TokenSessionRepository.php');
        self::assertStringContainsString(
            'function pruneRevokedSessions(): int',
            $src,
            'migration 061 is the backlog limb; the steady-state limb is the repository sweep',
        );
        self::assertTrue(
            str_contains($src, "new KeySweeper(\n            \$this->db,\n            'auth_token_sessions',"),
            'the sweep must ride the shared KeySweeper idiom on auth_token_sessions, not ad-hoc SQL',
        );
    }
}
