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
 * Static pins on the three guarded DROP INDEX migrations for the redundant
 * secondary indexes the DBA review named (phlix-hub-edge-008 / -034 / -035):
 *
 *  - `075_drop_redundant_rollup_bucket_indexes.sql` — the two 033 telemetry
 *    rollups each carry a standalone `(bucket_started_at)` key that is a strict
 *    left prefix of their composite PRIMARY KEY, so it is a pure write tax on
 *    every 5-second flush upsert.
 *  - `076_drop_redundant_library_shares_owner_index.sql` — 009's `idx_owner`
 *    became a strict left prefix of 064's
 *    `uk_library_share_server_scoped (owner_user_id, …)`; `idx_collaborator`
 *    is NOT covered (its column is the unique's second key part) and must stay.
 *  - `077_drop_redundant_audit_session_index.sql` — 029's fat
 *    `idx_session_id` (VARCHAR(255)) serves zero query: `AuditLogRepository`
 *    filters only event/user_id/resource/action/success/created_at, and the
 *    session_id COLUMN stays for provenance.
 *
 * Each file is the 054/058 replay-safe family: probe
 * `information_schema.STATISTICS` for the column SHAPE under `NON_UNIQUE = 1`
 * (structurally unable to aim at a UNIQUE or the PRIMARY), DROP INDEX under
 * whatever real name answers to the shape, else a `SELECT 0` no-op.
 *
 * Apply/replay behaviour against a live InnoDB is
 * {@see \Phlix\Hub\Tests\Integration\Hub\DropRedundantSecondaryIndexesRealDbTest};
 * the census rotation this change rides is pinned in
 * {@see MigrationFileTest::testGrandfatheredIndexNameCensusIsExact()}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class DropRedundantSecondaryIndexesMigrationTest extends TestCase
{
    private const ROLLUP = __DIR__ . '/../../../migrations/075_drop_redundant_rollup_bucket_indexes.sql';
    private const OWNER = __DIR__ . '/../../../migrations/076_drop_redundant_library_shares_owner_index.sql';
    private const AUDIT = __DIR__ . '/../../../migrations/077_drop_redundant_audit_session_index.sql';

    private const METRICS_SCHEMA = __DIR__ . '/../../../migrations/033_metrics_schema.sql';
    private const LIBRARY_SHARES = __DIR__ . '/../../../migrations/009_library_shares.sql';
    private const SERVER_SCOPED_UK = __DIR__ . '/../../../migrations/064_library_shares_server_scoped_uk.sql';
    private const AUDIT_LOGS = __DIR__ . '/../../../migrations/029_audit_logs.sql';
    private const AUDIT_REPO = __DIR__ . '/../../../src/Hub/AuditLogRepository.php';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    // ------------------------------------------------------------------
    // 075 — the two rollup bucket prefixes
    // ------------------------------------------------------------------

    public function testRollupMigrationHeaderAndBothProbes(): void
    {
        $sql = self::read(self::ROLLUP);

        self::assertStringStartsWith('-- migration: 075_drop_redundant_rollup_bucket_indexes', $sql);

        foreach (['metrics_rollup', 'metrics_route_rollup'] as $table) {
            self::assertStringContainsString("AND TABLE_NAME = '" . $table . "'", $sql);
        }

        // Both probes must be shape-not-name, single-column, non-unique.
        self::assertStringContainsString('AND NON_UNIQUE = 1', $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'bucket_started_at'",
            $sql,
        );
    }

    public function testRollupMigrationBothArmsAndLeastPrivilegeEnvelope(): void
    {
        $sql = self::read(self::ROLLUP);

        foreach (['metrics_rollup' => 'mrb', 'metrics_route_rollup' => 'mrrb'] as $table => $var) {
            self::assertMatchesRegularExpression(
                '/IF\(\s*\@phlix_' . $var . '_redundant IS NULL,\s*\'SELECT 0\',\s*CONCAT\(\'ALTER TABLE '
                    . preg_quote($table, '/') . ' DROP INDEX /',
                $sql,
            );
            self::assertStringContainsString('PREPARE stmt FROM @phlix_' . $var . '_sql;', $sql);
        }

        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
        self::assertStringNotContainsString('DROP TABLE', $sql);
        self::assertStringNotContainsString('DROP PRIMARY KEY', $sql);
    }

    public function testRollupMigrationLeavesThePkPrefixesIntact(): void
    {
        // The drop is only safe because each secondary is a strict left prefix
        // of its own PRIMARY KEY, which stays. Pin the PKs the retention scans
        // and windowed aggregates continue to ride.
        $schema = self::read(self::METRICS_SCHEMA);

        self::assertStringContainsString('PRIMARY KEY (bucket_started_at, worker_id)', $schema);
        self::assertStringContainsString('PRIMARY KEY (bucket_started_at, worker_id, method, route)', $schema);
    }

    // ------------------------------------------------------------------
    // 076 — library_shares idx_owner (and the idx_collaborator it must NOT touch)
    // ------------------------------------------------------------------

    public function testOwnerMigrationProbesTheOwnerShapeOnly(): void
    {
        $sql = self::read(self::OWNER);

        self::assertStringStartsWith('-- migration: 076_drop_redundant_library_shares_owner_index', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'library_shares'", $sql);
        self::assertStringContainsString('AND NON_UNIQUE = 1', $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'owner_user_id'",
            $sql,
        );
        self::assertMatchesRegularExpression(
            "/IF\(\s*\@phlix_ls_owner_redundant IS NULL,\s*'SELECT 0',\s*"
                . "CONCAT\('ALTER TABLE library_shares DROP INDEX /",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_ls_owner_sql;', $sql);
        self::assertStringNotContainsString('DROP TABLE', $sql);
        self::assertStringNotContainsString('DROP PRIMARY KEY', $sql);
    }

    public function testOwnerMigrationCanNeverAimAtTheCollaboratorKey(): void
    {
        // phlix-hub-edge-034's explicit carve-out: idx_collaborator is NOT a
        // prefix of the server-scoped unique (collaborator_user_id is its
        // SECOND column) and must survive. The probe is pinned to the
        // single-column 'owner_user_id' shape, so it structurally cannot match
        // idx_collaborator — and the file must never carry a collaborator-shape
        // drop at all.
        $sql = self::read(self::OWNER);

        self::assertStringNotContainsString("= 'collaborator_user_id'", $sql);
        self::assertStringNotContainsString("DROP INDEX `idx_collaborator`", $sql);

        // And the key that DOES subsume idx_owner really leads at owner_user_id.
        $uk = self::read(self::SERVER_SCOPED_UK);
        self::assertStringContainsString(
            'ADD UNIQUE KEY uk_library_share_server_scoped (owner_user_id, collaborator_user_id, '
                . 'server_id, library_id)',
            $uk,
        );
    }

    public function testLibrarySharesStillShipsBothLegacyKeysForTheCensus(): void
    {
        // 009 is checksum-frozen: it keeps minting idx_owner AND idx_collaborator
        // on a fresh create. The census counts only the name the chain's END
        // STATE carries (idx_owner retired by 076, idx_collaborator kept), so
        // both must remain present in the creating file for that accounting to
        // be honest.
        $base = self::read(self::LIBRARY_SHARES);

        self::assertStringContainsString('INDEX idx_owner (owner_user_id)', $base);
        self::assertStringContainsString('INDEX idx_collaborator (collaborator_user_id)', $base);
    }

    // ------------------------------------------------------------------
    // 077 — audit_logs idx_session_id (column stays, index goes)
    // ------------------------------------------------------------------

    public function testAuditMigrationProbesTheSessionShapeOnly(): void
    {
        $sql = self::read(self::AUDIT);

        self::assertStringStartsWith('-- migration: 077_drop_redundant_audit_session_index', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'audit_logs'", $sql);
        self::assertStringContainsString('AND NON_UNIQUE = 1', $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'session_id'",
            $sql,
        );
        self::assertMatchesRegularExpression(
            "/IF\(\s*\@phlix_al_session_redundant IS NULL,\s*'SELECT 0',\s*"
                . "CONCAT\('ALTER TABLE audit_logs DROP INDEX /",
            $sql,
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_al_session_sql;', $sql);
        self::assertStringNotContainsString('DROP TABLE', $sql);
        self::assertStringNotContainsString('DROP COLUMN', $sql);
    }

    public function testAuditMigrationKeepsTheProvenanceColumn(): void
    {
        // Only the index goes; the session_id column is a forensic fact the row
        // map hands back to the admin audit UI.
        $schema = self::read(self::AUDIT_LOGS);

        self::assertMatchesRegularExpression('/session_id\s+VARCHAR\(255\)\s+NULL/', $schema);
    }

    public function testNoAuditReaderDependsOnTheDroppedSessionIndex(): void
    {
        // The drop is only safe because nothing filters on session_id. The
        // repository's WHERE grammar is a closed allow-list (FILTER_FRAGMENTS);
        // session_id must appear ONLY in the INSERT column list, the SELECT
        // projection and the row map — never as a predicate.
        $repo = self::read(self::AUDIT_REPO);

        self::assertStringNotContainsString('al.session_id =', $repo);
        self::assertStringNotContainsString('session_id = :', $repo);
        self::assertStringNotContainsString("'session_id' => ['sql'", $repo);

        // The three legitimate (non-predicate) homes, so the guard above cannot
        // pass on a repository that dropped session_id entirely.
        self::assertStringContainsString('id, event, user_id, session_id, device_id', $repo);
        self::assertStringContainsString("'session_id' => \$row['session_id'] ?? null,", $repo);
    }
}
