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

use function explode;
use function file_get_contents;
use function implode;
use function ltrim;
use function str_starts_with;
use function strpos;
use function substr_count;

/**
 * Migration 079 anchors the OTHER half of a client relay token's binding —
 * `client_relay_tokens.server_id` — to `servers(id)` with a real FOREIGN KEY
 * ... ON DELETE CASCADE (phlix-hub-tunnel-008 / S-tunnel-008).
 *
 * 063 did the user axis on this same table; this file is the server axis, so
 * the two read as one rule: relay identity rows follow their anchor out of the
 * database. The shape pins below are the 041-lineage contract the estate
 * already enforces, restated for the new objects:
 *
 *  - the orphan sweep runs BEFORE the constraint add, so a database that
 *    already carries the residue this finding documents still applies the file
 *    (an unguarded ALTER would die with errno 1452);
 *  - the index rides along because InnoDB needs a key leading with the
 *    referencing column and 032's `idx_client_relay_tokens_user_server` leads
 *    with user_id — without it InnoDB mints the un-scoped implicit key
 *    phlix-hub-edge-039 retired;
 *  - each block probes its object by NAME in information_schema (STATISTICS for
 *    the index shape, TABLE_CONSTRAINTS for the constraint) and no-ops via
 *    'SELECT 0' when present, so a repair re-run cannot die on errno 1061 or
 *    1826;
 *  - the ALTER strings are exact, the prepared triplets are complete, and
 *    nothing is created, dropped or rewritten.
 *
 * WHY AN FK AND NOT A SWEEP is the NOTE this step carries; the reasoning is in
 * the file's own header (a reaper sweep is eventually-consistent — a tick of
 * 60 s during which a deregistered server's tokens stay ACTIVE — while the
 * cascade is synchronous with the DELETE that killed the row). This suite pins
 * that the FK was the choice actually shipped, so the decision cannot be
 * silently reversed by a later edit to the file.
 *
 * The app half lives in {@see \Phlix\Hub\Hub\ClientRelayTokenService}'s joined
 * reads and the two delete surfaces;
 * {@see \Phlix\Hub\Tests\Integration\Hub\TokenPruneRealDbTest} and
 * {@see \Phlix\Hub\Tests\Integration\Hub\RelayIdentityFkRealDbTest} exercise
 * the schema on a real InnoDB when `HUB_TEST_DB_*` is configured.
 */
final class ClientRelayServerFkMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/079_client_relay_server_fk.sql';
    private const BASE_TOKENS = __DIR__ . '/../../../migrations/032_client_relay_tokens.sql';

    private const TABLE = 'client_relay_tokens';
    private const INDEX = 'idx_client_relay_tokens_server_id';
    private const FK = 'fk_client_relay_tokens_server';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, "migration {$path} must be readable");

        return $sql;
    }

    /**
     * Executable statements only. The file's header prose deliberately names
     * the same strings the exact-occurrence pins count (it has to explain the
     * choice), so those counts measure the SQL, never the commentary.
     */
    private static function executable(string $sql): string
    {
        $kept = [];
        foreach (explode("\n", $sql) as $line) {
            if (str_starts_with(ltrim($line), '--')) {
                continue;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    public function testMigrationIsHeadered(): void
    {
        self::assertStringStartsWith('-- migration: 079_client_relay_server_fk', self::read(self::MIGRATION));
    }

    public function testOrphanSweepPrecedesBothAlters(): void
    {
        $sql = self::read(self::MIGRATION);

        $purge = "DELETE " . self::TABLE . "\nFROM " . self::TABLE
            . "\nLEFT JOIN servers ON servers.id = " . self::TABLE . ".server_id"
            . "\nWHERE servers.id IS NULL;";
        self::assertStringContainsString($purge, $sql, 'the orphan sweep must be the file\'s first act');

        $purgePos = strpos($sql, $purge);
        $indexPos = strpos($sql, 'ALTER TABLE ' . self::TABLE . ' ADD INDEX');
        $fkPos = strpos($sql, 'ALTER TABLE ' . self::TABLE . ' ADD CONSTRAINT');
        self::assertIsInt($purgePos);
        self::assertIsInt($indexPos);
        self::assertIsInt($fkPos);
        self::assertLessThan($indexPos, $purgePos, 'the sweep must run before the index add');
        self::assertLessThan($fkPos, $purgePos, 'the sweep must run before the constraint add (else errno 1452)');

        self::assertSame(
            1,
            substr_count($sql, 'LEFT JOIN servers'),
            'exactly one sweep rides along — a second join means a second delete nobody asked for',
        );
    }

    public function testTheIndexBlockProbesTheColumnShapeAndGuardsItsOwnAlter(): void
    {
        $sql = self::read(self::MIGRATION);

        // 051's shape probe: a single-column index on server_id already satisfies
        // InnoDB whether or not it carries this file's name, so the probe asks
        // about the COLUMN SET, not the label.
        self::assertStringContainsString('SET @phlix_crt_server_index = (', $sql);
        self::assertStringContainsString('FROM information_schema.STATISTICS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = '" . self::TABLE . "'", $sql);
        self::assertStringContainsString(
            "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'server_id'",
            $sql,
        );

        self::assertStringContainsString('SET @phlix_crt_index_sql = IF(', $sql);
        self::assertStringContainsString('@phlix_crt_server_index > 0,', $sql);
        self::assertStringContainsString(
            "'ALTER TABLE " . self::TABLE . " ADD INDEX " . self::INDEX . " (server_id)'",
            $sql,
            'the explicit index name is the point — an implicit InnoDB key is what this pin retires',
        );
    }

    public function testTheConstraintBlockProbesByNameAndTypeAndGuardsItsOwnAlter(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringContainsString('SET @phlix_crt_server_fk = (', $sql);
        self::assertStringContainsString('FROM information_schema.TABLE_CONSTRAINTS', $sql);
        self::assertStringContainsString("AND TABLE_NAME = '" . self::TABLE . "'", $sql);
        self::assertStringContainsString("AND CONSTRAINT_NAME = '" . self::FK . "'", $sql);
        self::assertStringContainsString("AND CONSTRAINT_TYPE = 'FOREIGN KEY'", $sql);

        self::assertStringContainsString('SET @phlix_crt_server_sql = IF(', $sql);
        self::assertStringContainsString('@phlix_crt_server_fk > 0,', $sql);
        self::assertStringContainsString(
            "'ALTER TABLE " . self::TABLE . " ADD CONSTRAINT " . self::FK
                . " FOREIGN KEY (server_id) REFERENCES servers(id) ON DELETE CASCADE'",
            $sql,
            'the exact ALTER — the cascade is the whole contract this file exists for',
        );
    }

    public function testTheForeignKeyIsTheShippedChoiceNotASweep(): void
    {
        // The NOTE this step carries had two answers. Pin the one that landed:
        // a scheduled reaper sweep would leave a deregistered server's tokens
        // ACTIVE for a tick, which is the window this closes.
        $executable = self::executable(self::read(self::MIGRATION));

        self::assertSame(
            1,
            substr_count($executable, 'ON DELETE CASCADE'),
            'exactly one cascade — the server axis; the user axis is 063\'s',
        );
        self::assertSame(1, substr_count($executable, 'REFERENCES servers(id)'));
        self::assertSame(
            1,
            substr_count($executable, 'FOREIGN KEY (server_id)'),
            'the constraint keys on server_id alone, so the cascade can find every token of one server',
        );
    }

    public function testPreparedExecutionTripletsAreComplete(): void
    {
        $sql = self::read(self::MIGRATION);

        foreach (['@phlix_crt_index_sql', '@phlix_crt_server_sql'] as $var) {
            self::assertStringContainsString("PREPARE stmt FROM {$var};", $sql, "prepared run for {$var}");
        }

        self::assertSame(2, substr_count($sql, 'PREPARE stmt FROM'));
        self::assertSame(2, substr_count($sql, 'EXECUTE stmt;'));
        self::assertSame(2, substr_count($sql, 'DEALLOCATE PREPARE stmt;'));
    }

    public function testBothGuardsNoOpViaSelectZero(): void
    {
        $executable = self::executable(self::read(self::MIGRATION));

        // Present -> 'SELECT 0'. As common as the two guarded blocks, in
        // executable text only — the header quotes the arm in prose.
        self::assertSame(2, substr_count($executable, "'SELECT 0'"));
    }

    public function testCascadeIsDeleteOnly(): void
    {
        $sql = self::read(self::MIGRATION);

        // servers.id is an immutable UUID minted at claim: the delete rule is
        // the entire contract, so no update propagation rides in.
        self::assertStringNotContainsString('ON UPDATE', $sql);
        self::assertStringNotContainsString('UPDATE', $sql);
    }

    public function testNothingIsDroppedCreatedOrRewritten(): void
    {
        $sql = self::read(self::MIGRATION);

        $forbidden = [
            'DROP TABLE', 'DROP INDEX', 'DROP KEY', 'DROP CONSTRAINT', 'DROP FOREIGN KEY',
            'CREATE TABLE', 'ADD COLUMN', 'MODIFY COLUMN', 'CHANGE COLUMN', 'TRUNCATE',
        ];
        foreach ($forbidden as $pattern) {
            self::assertStringNotContainsString($pattern, $sql);
        }

        // MySQL 8 has no ADD CONSTRAINT IF NOT EXISTS and the file must not
        // pretend otherwise — idempotency comes from the probes alone.
        self::assertStringNotContainsString('IF NOT EXISTS', $sql);
    }

    public function testParenthesesBalance(): void
    {
        // A guarded migration dies on an unbalanced quote long before the
        // probe runs; the shape tests above would still pass on truncated
        // text, so the file is counted as well as matched.
        $sql = self::read(self::MIGRATION);

        self::assertSame(
            substr_count($sql, '('),
            substr_count($sql, ')'),
            'unbalanced parentheses mean a statement the parser will never accept',
        );
    }

    public function testBaseTableStillDeclaresTheBareServerIdColumn(): void
    {
        // 079 adds constraints; it never rewrites history. 032 ships as
        // originally written, still declaring the bare CHAR(36) server_id this
        // file anchors — its checksum is untouched.
        $tokens = self::read(self::BASE_TOKENS);

        self::assertMatchesRegularExpression("/server_id\s+CHAR\(36\) NOT NULL/", $tokens);
        self::assertStringNotContainsString(
            'FOREIGN KEY (server_id)',
            $tokens,
            'the anchor is added by 079, not back-pitted into 032',
        );
    }
}
