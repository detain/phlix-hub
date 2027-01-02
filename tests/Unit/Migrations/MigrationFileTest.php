<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Migrations;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Static checks on the migration files themselves: every `*.sql` file
 * must start with a `-- migration: NNN_name` header, must be non-empty,
 * must declare InnoDB + utf8mb4, and must have balanced parentheses.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class MigrationFileTest extends TestCase
{
    private const MIGRATIONS_DIR = __DIR__ . '/../../../migrations';

    /**
     * Enumerated grandfather list for un-scoped index names (phlix-hub-edge-039).
     *
     * The DBA review caught that 009 and 010 BOTH created an index literally
     * named `idx_owner`, and 011 and 028 BOTH created `idx_status` — single-word
     * names carry no table context, so they collide across tables and make the
     * information_schema.STATISTICS probes (and anyone reading SHOW INDEX) guess
     * which table a row refers to. The later family idiom is table-scoped:
     * `idx_<table>_<cols>` / `uq_<table>_<cols>`.
     *
     * The applied files cannot be fixed: 041 froze every migration's checksum,
     * so the cure is a closed grandfather list — these exact (file, name) pairs
     * pass; everything else must follow the convention. The list SHRINKS only
     * when a cleanup migration renames a legacy index forward, or drops it
     * outright behind an information_schema shape probe (delete the entry in
     * the same commit and lower the census), and is NEVER extended for a new
     * migration.
     *
     * A DROP leaves the creating file byte-frozen, so the name is still there
     * in the file's own DDL: what the list and the census count is the names
     * the chain's END STATE still carries. The pair is recorded in
     * {@see LEGACY_GENERIC_INDEX_RETIREMENTS}, and a name cannot leave the
     * census by assertion — the retirement must name a real later migration
     * that probes and drops that column shape, which
     * {@see self::testEveryRecordedIndexRetirementIsBackedByAForwardDrop}
     * checks. The roster is keyed by CREATING file, so a retirement excuses the
     * legacy name that file shipped and nothing else: a fresh migration minting
     * a bare generic name is still an unlisted violation in the per-file guard.
     *
     * @var array<string, list<string>>
     */
    private const LEGACY_GENERIC_INDEX_NAMES = [
        '009_library_shares.sql' => ['idx_collaborator'],
        '010_invite_links.sql' => ['idx_owner'],
        '011_media_requests.sql' => ['idx_status'],
        '028_federation.sql' => ['idx_status', 'idx_user'],
        '029_audit_logs.sql' => ['idx_event'],
    ];

    /**
     * Generic names the chain RETIRES forward, keyed by the file that creates
     * them, each entry naming the migration that drops the index plus the exact
     * column shape that migration probes.
     *
     * This is how a grandfathered name dies without touching a frozen file.
     * The library_shares case (phlix-hub-edge-034): 064's server-scoped UNIQUE
     * starts at owner_user_id, so 009's standalone `idx_owner` is a strict left
     * prefix of it and 076 drops it under the 054/058 shape guard. Keyed by
     * creating file on purpose — a retirement excuses the name THAT file
     * shipped and nothing else, so a fresh `idx_owner` minted by some later
     * migration is still an unlisted violation.
     *
     * @var array<string, array<string, array{by: string, table: string, columns: string}>>
     */
    private const LEGACY_GENERIC_INDEX_RETIREMENTS = [
        '009_library_shares.sql' => [
            'idx_owner' => [
                'by' => '076_drop_redundant_library_shares_owner_index.sql',
                'table' => 'library_shares',
                'columns' => 'owner_user_id',
            ],
        ],
    ];

    /**
     * Total number of grandfathered names the chain still carries. Fixed
     * census: any movement is loud in review. Downward only, in lockstep with a
     * rename or a shape-probed drop recorded in
     * {@see LEGACY_GENERIC_INDEX_RETIREMENTS} — a new generic name landing
     * (with or without an allow-list edit) reddens the census and the per-file
     * guard.
     */
    private const LEGACY_GENERIC_INDEX_CENSUS = 6;

    /**
     * @return list<array{0: string}>
     */
    public static function migrationFileProvider(): array
    {
        $files = glob(self::MIGRATIONS_DIR . '/*.sql') ?: [];
        sort($files);
        return array_map(static fn (string $f): array => [$f], $files);
    }

    public function testMigrationsDirectoryHasAtLeastOneFile(): void
    {
        $files = glob(self::MIGRATIONS_DIR . '/*.sql') ?: [];
        self::assertNotEmpty($files, 'migrations/ must contain at least one .sql file');
    }

    public function testExpectedMigrationsExist(): void
    {
        $expected = [
            '001_users.sql',
            '002_servers.sql',
            '003_shared_libraries.sql',
            '004_relay_sessions.sql',
            '005_webhooks.sql',
            '006_server_heartbeats_sent_at.sql',
            '007_server_claims_and_servers.sql',
            '008_subdomain_allocation.sql',
            '009_library_shares.sql',
            '010_invite_links.sql',
            '011_media_requests.sql',
            '012_enrolled_at_and_last_frame_at.sql',
            '027_hub_settings.sql',
            '028_federation.sql',
            '029_audit_logs.sql',
            '030_fix_server_claim_pairing.sql',
            '031_server_libraries.sql',
            '032_client_relay_tokens.sql',
            '033_metrics_schema.sql',
            '034_add_server_heartbeats_received_at_index.sql',
            '035_relay_user_quotas.sql',
            '036_relay_observability_metrics.sql',
            '037_server_library_hashes.sql',
            '038_relay_user_quotas_concurrency.sql',
            '039_relay_cancel_metric.sql',
            '040_login_rate_limit.sql',
            '041_migrations_checksum.sql',
            '042_relay_user_throttle.sql',
            '043_relay_user_settings.sql',
            '044_mcp_tokens.sql',
            '045_oauth_authorization_server.sql',
            '046_federation_peer_leaf_hub_id.sql',
            '047_auth_admin_election_and_refresh_revocation.sql',
            '048_claim_code_norm.sql',
            '049_invite_token_hash_unique.sql',
            '050_federation_peer_public_key_hash.sql',
            '051_token_prune_revoked_at_index.sql',
            '052_claim_code_hash.sql',
            '053_oauth_prune_sweep_indexes.sql',
            '054_drop_redundant_relay_user_quota_index.sql',
            '055_auth_token_sessions.sql',
            '056_auth_refresh_grants_expiry.sql',
            '057_relay_sessions_closed_at_index.sql',
            '058_drop_redundant_server_libraries_index.sql',
            '059_servers_subdomain_unique.sql',
            '060_auth_password_resets.sql',
            '061_auth_token_sessions_retention.sql',
            '062_oauth_tokens_client_id_index.sql',
            '063_relay_identity_fk.sql',
            '064_library_shares_server_scoped_uk.sql',
            '065_library_id_char36_normalize.sql',
            '066_invite_links_revoked_at.sql',
            '067_requests_arr_dedup.sql',
            '068_auth_token_sessions_cleanup.sql',
            '069_federation_session_reap_index.sql',
            '070_server_claims_dedupe_index.sql',
            '071_drop_shared_libraries.sql',
            '072_drop_vestigial_dead_columns.sql',
            '073_identity_index_sweep.sql',
            '074_users_is_admin_index.sql',
            '075_drop_redundant_rollup_bucket_indexes.sql',
            '076_drop_redundant_library_shares_owner_index.sql',
            '077_drop_redundant_audit_session_index.sql',
            '078_requests_pending_unique.sql',
            '079_client_relay_server_fk.sql',
            '080_federation_admin_delegation_consent.sql',
        ];

        $files = array_map('basename', glob(self::MIGRATIONS_DIR . '/*.sql') ?: []);
        sort($files);
        self::assertSame($expected, $files);
    }

    #[DataProvider('migrationFileProvider')]
    public function testFileIsNonEmpty(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);
        self::assertNotSame('', trim($contents), basename($file) . ' must not be empty');
    }

    #[DataProvider('migrationFileProvider')]
    public function testFileStartsWithMigrationHeader(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);
        self::assertMatchesRegularExpression(
            '/^-- migration: \d{3}_[a-z_]+/',
            ltrim($contents),
            basename($file) . ' must start with "-- migration: NNN_name"',
        );
    }

    #[DataProvider('migrationFileProvider')]
    public function testFileDeclaresInnodbAndUtf8mb4(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);
        if (!self::definesNewTable($contents)) {
            // ALTER-only migration: InnoDB/utf8mb4 was set by the original CREATE TABLE.
            $this->addToAssertionCount(1);
            return;
        }
        self::assertStringContainsString(
            'ENGINE=InnoDB',
            $contents,
            basename($file) . ' must declare ENGINE=InnoDB',
        );
        self::assertStringContainsString(
            'utf8mb4',
            $contents,
            basename($file) . ' must use utf8mb4 charset',
        );
    }

    #[DataProvider('migrationFileProvider')]
    public function testFileUsesCreateTableIfNotExists(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);
        if (!self::definesNewTable($contents)) {
            // ALTER-only migration: idempotency comes from the MigrationRunner
            // ledger — each file is applied at most once, so the DDL never needs
            // to be self-idempotent. When a re-run-safe ALTER is genuinely
            // wanted, the blessed pattern is a guarded information_schema probe
            // (`SET @phlix_guard ...`, enforced by
            // testGuardedDdlProbesEveryObjectKindItCreates; see the STATISTICS
            // probe in 034, the COLUMNS probes in 006/036/038, and the
            // 048/050 nested-IF guards that carry both) or
            // expand -> backfill -> contract spread across separate migrations.
            // `ALTER ... IF NOT EXISTS` is MariaDB-only: MySQL 8 rejects it with
            // error 1064, and AGENTS.md forbids the idiom outright.
            $this->addToAssertionCount(1);
            return;
        }
        self::assertStringContainsString(
            'CREATE TABLE IF NOT EXISTS',
            $contents,
            basename($file) . ' must use CREATE TABLE IF NOT EXISTS for idempotency',
        );
    }

    #[DataProvider('migrationFileProvider')]
    public function testParenthesesAreBalanced(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);
        $opens = substr_count($contents, '(');
        $closes = substr_count($contents, ')');
        self::assertSame(
            $opens,
            $closes,
            basename($file) . ' has mismatched parentheses (' . $opens . ' open, ' . $closes . ' close)',
        );
    }

    #[DataProvider('migrationFileProvider')]
    public function testFileUsesCharThirtySixForPrimaryKeys(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);
        if (!self::definesNewTable($contents)) {
            // ALTER-only migration: PK type was set by the original CREATE TABLE.
            $this->addToAssertionCount(1);
            return;
        }
        if (!self::declaresIdColumn($contents)) {
            // Natural-/composite-key table: the surrogate `id CHAR(36)` UUID
            // convention only applies to entity tables that declare an `id`
            // column. Telemetry rollups keyed by (bucket_started_at, worker_id)
            // and a live snapshot keyed by connection_id (033_metrics_schema)
            // legitimately have no `id` column and are exempt.
            $this->addToAssertionCount(1);
            return;
        }
        self::assertMatchesRegularExpression(
            '/\bid\s+CHAR\(36\)\s+NOT NULL/i',
            $contents,
            basename($file) . ' must use CHAR(36) NOT NULL for id primary keys',
        );
    }

    /**
     * A guarded replay probe must name EVERY object the guarded statement creates.
     *
     * Review minor (2026-11-03): migrations 008 and 046 wrapped an ALTER that adds a
     * COLUMN *and* an INDEX/UNIQUE KEY, but the `IF(...)` guard probed only
     * `information_schema.COLUMNS`. Whatever the probe saw decided the whole
     * statement, so a replay facing a schema whose index half had gone missing (or a
     * column half kept without its key) skipped the DDL that actually still applied —
     * the guard's coverage was narrower than the statement's effect. 034 already
     * demonstrates the STATISTICS-side probe, and the 048/050 nested-CASE arms carry
     * both; this writes the pairing down as a rule so it cannot regress in a new
     * migration.
     *
     * Scope is the pairing the review named: a file whose guarded DDL adds a column
     * AND an index must probe `COLUMNS` *and* `STATISTICS`. Column-only guards
     * (007, 036) and index-only guards (034, 049, 051) each cover exactly what their
     * statement creates and are exempt.
     *
     */
    #[DataProvider('migrationFileProvider')]
    public function testGuardedDdlProbesEveryObjectKindItCreates(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);

        $addsColumn = preg_match('/\bADD COLUMN\b/i', $contents) === 1;
        $addsIndex = preg_match(
            '/\bADD (?:UNIQUE |FULLTEXT )?(?:INDEX|KEY)\b|^\s*CREATE (?:UNIQUE )?INDEX\b/im',
            $contents,
        ) === 1;
        $guarded = stripos($contents, 'SET @phlix_guard') !== false;

        if (!$guarded || !$addsColumn || !$addsIndex) {
            // Nothing paired to cover: either unguarded table DDL, or a statement
            // whose effect is one object kind.
            $this->addToAssertionCount(1);

            return;
        }

        $name = basename($file);
        self::assertMatchesRegularExpression(
            '/information_schema\.COLUMNS/i',
            $contents,
            $name . ' adds a COLUMN under a guard but never probes information_schema.COLUMNS',
        );
        self::assertMatchesRegularExpression(
            '/information_schema\.STATISTICS/i',
            $contents,
            $name . ' adds an INDEX/KEY under a guard but never probes information_schema.STATISTICS '
                . '(the review-minor asymmetry: the column probe decided a statement that also created a key)',
        );
    }

    /**
     * Every index/constraint a migration CREATES must be table-scoped
     * (`idx_<table>_<cols>` and its family prefixes) unless it is enumerated
     * in LEGACY_GENERIC_INDEX_NAMES. Parse the created names, split the ones
     * that fail the convention, and pin the split against the closed list —
     * in BOTH directions: an unlisted violation reddens the file, and a stale
     * allow-list entry (name renamed forward but list left behind) reddens it
     * just as loudly.
     */
    #[DataProvider('migrationFileProvider')]
    public function testIndexNamesAreTableScopedUnlessGrandfathered(string $file): void
    {
        $contents = file_get_contents($file);
        self::assertNotFalse($contents);

        $name = basename($file);
        $unscoped = self::unscopedIndexNames($contents);
        $grandfathered = self::LEGACY_GENERIC_INDEX_NAMES[$name] ?? [];
        $carried = self::carriedGenericNames($name, $unscoped);

        self::assertSame(
            $grandfathered,
            $carried,
            $name . ' un-scoped index-name set ' . json_encode($carried)
                . ' does not match the closed grandfather list ' . json_encode($grandfathered)
                . ' — index names must carry their table (idx_<table>_<cols>, uq_<table>_<cols>; '
                . 'see the ix_/uk_ shapes in 002-005). A listed name missing on disk means a rename '
                . 'cleanup forgot to delete the entry; a name not listed means a generic name '
                . 'landed — only a cleanup migration that renames or shape-drops a grandfathered '
                . 'index forward may move the list (entry + census together, and a shape-drop must '
                . 'be recorded in LEGACY_GENERIC_INDEX_RETIREMENTS).',
        );
    }

    /**
     * The generic names a file still puts the chain on the hook for: everything
     * it mints un-scoped, minus the ones a forward migration retires. A retired
     * name is EXCUSED from the allow-list and the census (that is how a frozen
     * file's legacy key leaves the count without the file being touched), but
     * only while {@see self::testEveryRecordedIndexRetirementIsBackedByAForwardDrop}
     * proves a real later migration probes and drops exactly that shape.
     *
     * @param list<string> $unscoped names this file mints that fail the convention
     *
     * @return list<string>
     */
    private static function carriedGenericNames(string $creatingFile, array $unscoped): array
    {
        $retired = array_keys(self::LEGACY_GENERIC_INDEX_RETIREMENTS[$creatingFile] ?? []);

        return array_values(array_filter(
            $unscoped,
            static fn (string $n): bool => !in_array($n, $retired, true),
        ));
    }

    /**
     * The grandfather census is a fixed number, so the whole arrangement cannot
     * be quietly widened: adding a generic name to an existing file's allow-list
     * entry still has to survive this count, and the day a rename cleanup lands
     * the count drops with it (never let a stale entry ride along).
     */
    public function testGrandfatheredIndexNameCensusIsExact(): void
    {
        $found = 0;
        foreach (self::migrationFileProvider() as [$file]) {
            $contents = file_get_contents($file);
            self::assertNotFalse($contents);
            $found += count(self::carriedGenericNames(basename($file), self::unscopedIndexNames($contents)));
        }

        self::assertSame(
            self::LEGACY_GENERIC_INDEX_CENSUS,
            $found,
            'grandfathered generic index-name census moved: ' . $found . ' names on disk vs '
                . self::LEGACY_GENERIC_INDEX_CENSUS . ' pinned. Shrink-only — a cleanup migration '
                . 'that renames or shape-drops a legacy index forward lowers both the list and this '
                . 'number in the same commit (a shape-drop also gains a '
                . 'LEGACY_GENERIC_INDEX_RETIREMENTS row); any other movement means a new generic '
                . 'name landed.',
        );
    }

    /**
     * A grandfathered name may leave the census by a forward DROP only when a
     * real later migration actually performs that drop, behind an
     * information_schema shape probe aimed at exactly the retired column set.
     *
     * This is the anti-fabrication guard for the retirement mechanism: without
     * it, deleting an allow-list entry and bumping the census DOWN would look
     * like a legitimate cleanup while the legacy index stayed on every live
     * database. Each retirement row is checked against the named migration's
     * text — the probe's TABLE_NAME, its NON_UNIQUE = 1 filter, and its
     * GROUP_CONCAT column shape must all match what the row claims to drop.
     */
    public function testEveryRecordedIndexRetirementIsBackedByAForwardDrop(): void
    {
        $diskNames = [];
        foreach (self::migrationFileProvider() as [$file]) {
            $contents = file_get_contents($file);
            self::assertNotFalse($contents);
            $diskNames[basename($file)] = self::unscopedIndexNames($contents);
        }

        foreach (self::LEGACY_GENERIC_INDEX_RETIREMENTS as $creatingFile => $retirements) {
            self::assertArrayHasKey(
                $creatingFile,
                $diskNames,
                'a retirement is recorded for ' . $creatingFile . ' which is not a migration on disk',
            );

            foreach ($retirements as $indexName => $drop) {
                self::assertContains(
                    $indexName,
                    $diskNames[$creatingFile],
                    $creatingFile . ' carries no generic name ' . $indexName
                        . ' to retire — the retirement row is stale and must be deleted',
                );

                $dropPath = self::MIGRATIONS_DIR . '/' . $drop['by'];
                $dropSql = file_get_contents($dropPath);
                self::assertNotFalse(
                    $dropSql,
                    'retirement ' . $indexName . ' names a missing migration: ' . $drop['by'],
                );

                self::assertStringContainsString(
                    "AND TABLE_NAME = '" . $drop['table'] . "'",
                    $dropSql,
                    $drop['by'] . ' retires ' . $indexName . ' but never probes table ' . $drop['table'],
                );
                self::assertStringContainsString(
                    'AND NON_UNIQUE = 1',
                    $dropSql,
                    $drop['by'] . ' retires ' . $indexName . ' without the NON_UNIQUE = 1 filter'
                        . ' that keeps the probe from ever aiming at a UNIQUE or the PRIMARY key',
                );
                self::assertStringContainsString(
                    "GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = '" . $drop['columns'] . "'",
                    $dropSql,
                    $drop['by'] . ' retires ' . $indexName . ' but its shape probe is not exactly ('
                        . $drop['columns'] . ')',
                );
                self::assertMatchesRegularExpression(
                    '/DROP INDEX/i',
                    $dropSql,
                    $drop['by'] . ' is recorded as retiring ' . $indexName . ' but contains no DROP INDEX',
                );
            }
        }

        self::assertNotSame(
            [],
            self::LEGACY_GENERIC_INDEX_RETIREMENTS,
            'the retirement roster must not be vacuously empty',
        );
    }

    /**
     * Whether an index/constraint name follows the table-scoped convention: a
     * recognized scope prefix (idx_/ix_ secondaries, uq_/uk_/unique_ uniques,
     * fk_ named foreign keys) followed by AT LEAST TWO underscore-separated
     * identifier tokens, so the name identifies both its table and its columns.
     * The early alias tables (idx_ats_*, idx_arg_*, idx_apr_*) satisfy the shape
     * and are accepted as-is — this guard polices the collision class (a bare
     * single word reused across tables), not literal table-name matching.
     */
    private static function followsIndexNamingConvention(string $indexName): bool
    {
        return preg_match('/^(?:idx|ix|uq|uk|fk|unique)_[a-z0-9]+_[a-z0-9_]+$/i', $indexName) === 1;
    }

    /**
     * Names this file CREATES that fail the convention, sorted and unique.
     * Parse shapes: inline `KEY|INDEX name (` inside a CREATE TABLE, guarded or
     * direct `ADD [UNIQUE] KEY|INDEX name (` (including CONCAT-assembled
     * prepared strings), and standalone `CREATE [UNIQUE] INDEX name ON`.
     * `DROP INDEX` targets are always backtick-quoted in this family, so they
     * never match the bare-identifier pattern; PRIMARY/FOREIGN KEY clauses
     * without a name token do not match either (a name may not sit directly
     * before the parenthesis). Line comments are stripped first — the family's
     * own prose quotes legacy names (067's header names idx_ats_user), and
     * prose is not DDL.
     *
     * @return list<string>
     */
    private static function unscopedIndexNames(string $contents): array
    {
        $sql = preg_replace('/--[^\n]*/', '', $contents) ?? '';

        $names = [];
        $inlinePattern = '/\b(?:UNIQUE\s+|FULLTEXT\s+)?(?:KEY|INDEX)\s+([A-Za-z0-9_]+)\s*\(/i';
        if (preg_match_all($inlinePattern, $sql, $inline) > 0) {
            $names = array_merge($names, $inline[1]);
        }
        $standalonePattern = '/\bCREATE\s+(?:UNIQUE\s+|FULLTEXT\s+)?INDEX\s+([A-Za-z0-9_]+)\s+ON\b/i';
        if (preg_match_all($standalonePattern, $sql, $standalone) > 0) {
            $names = array_merge($names, $standalone[1]);
        }

        $unscoped = [];
        foreach (array_unique($names) as $indexName) {
            if (!self::followsIndexNamingConvention($indexName)) {
                $unscoped[] = $indexName;
            }
        }
        sort($unscoped);

        return $unscoped;
    }

    /**
     * Whether this migration file creates one or more new tables (as
     * opposed to ALTER-only edits against tables defined by earlier
     * migrations). Table-shape checks like InnoDB/utf8mb4 declaration
     * and CHAR(36) primary keys only apply to files that introduce a
     * fresh CREATE TABLE.
     */
    private static function definesNewTable(string $contents): bool
    {
        return stripos($contents, 'CREATE TABLE') !== false;
    }

    /**
     * Whether this migration declares an `id` column — the surrogate-UUID
     * primary-key convention. Tables that instead use a natural or composite
     * primary key (e.g. telemetry rollups keyed by time-bucket + worker) declare
     * no `id` column and are exempt from the CHAR(36) rule. Matches an `id`
     * column definition at the start of a line (allowing leading whitespace),
     * so `user_id` / `session_id` / `connection_id` columns do NOT count.
     */
    private static function declaresIdColumn(string $contents): bool
    {
        return preg_match('/^\s*id\s+/im', $contents) === 1;
    }
}
