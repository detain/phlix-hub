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
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Static pins on migration `071_drop_shared_libraries.sql` (hub-tunnel-052).
 *
 * `shared_libraries` is 003's first-attempt grant table: library_shares (009)
 * plus server_libraries (031) is the sharing surface `src/` actually serves,
 * and `src/` carries ZERO references to this one — yet every fresh install
 * created the table and 065 kept repairing its column. 071 removes it as the
 * chain's end state, under the 054/058 replay-safe guard family with a
 * `information_schema.TABLES` probe standing in for the STATISTICS one.
 *
 * Runs in the unit suite (no DB) so the guard shape, the zero-reference law,
 * 003's immutability and the DROP-privilege docs contract cannot drift
 * silently. The apply/replay BEHAVIOUR against a real InnoDB — the chain
 * leaving no such table, and both arms of the guard — is
 * {@see \Phlix\Hub\Tests\Integration\Hub\DropSharedLibrariesRealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class DropSharedLibrariesMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/071_drop_shared_libraries.sql';
    private const BASE_TABLE = __DIR__ . '/../../../migrations/003_shared_libraries.sql';
    private const REPAIR_FILE = __DIR__ . '/../../../migrations/065_library_id_char36_normalize.sql';
    private const README = __DIR__ . '/../../../README.md';
    private const INSTALL_SH = __DIR__ . '/../../../scripts/install.sh';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    public function testDropsTheTableUnderTheGuardedPresentProbe(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringStartsWith('-- migration: 071_drop_shared_libraries', $sql);
        self::assertStringContainsString('FROM information_schema.TABLES', $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'shared_libraries'", $sql);
        // Present -> DROP TABLE; already gone -> SELECT 0. Both arms of the IF.
        self::assertMatchesRegularExpression(
            "/IF\(\s*\@phlix_sl_present = 0,\s*'SELECT 0',\s*'DROP TABLE shared_libraries'/",
            $sql,
            'the guard must no-op once the table is gone and drop it while it is there',
        );
        self::assertStringContainsString('PREPARE stmt FROM @phlix_sl_drop_sql;', $sql);
        self::assertStringContainsString('EXECUTE stmt;', $sql);
        self::assertStringContainsString('DEALLOCATE PREPARE stmt;', $sql);
    }

    public function testDdlStaysPlainNoMariadbIdiom(): void
    {
        $sql = self::read(self::MIGRATION);
        $code = (string) preg_replace('/^\s*--.*$/m', '', $sql);

        // AGENTS law: the family's idempotency comes from the runner ledger plus
        // the probe, never from `IF [NOT] EXISTS`, which MySQL 8 rejects (1064).
        self::assertDoesNotMatchRegularExpression('/\bIF\s+(NOT\s+)?EXISTS\b/i', $code);
        // The file removes exactly one table and nothing else: no column, index,
        // key, row or database is in scope, and no other table is named.
        self::assertSame(1, substr_count($code, 'DROP TABLE'));
        self::assertStringNotContainsString('DROP DATABASE', $code);
        self::assertDoesNotMatchRegularExpression('/\b(TRUNCATE|DELETE FROM|DROP COLUMN|DROP INDEX)\b/i', $code);
    }

    public function testZeroSrcReferencesArePinned(): void
    {
        // The acceptance grep: the finding is only dead weight while nothing in
        // src/ touches the table. A re-introduction must re-open this row, not
        // land quietly behind a table the chain is dropping.
        $root = dirname(__DIR__, 3) . '/src';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $hits = [];
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo || !$entry->isFile() || $entry->getExtension() !== 'php') {
                continue;
            }
            if (str_contains((string) file_get_contents($entry->getPathname()), 'shared_libraries')) {
                $hits[] = str_replace($root . '/', '', $entry->getPathname());
            }
        }

        self::assertSame([], $hits, 'src/ references to shared_libraries: ' . implode(', ', $hits));
    }

    public function testBaseMigration003StaysImmutable(): void
    {
        // The 041 checksum law: the cure is a forward file, never an edit to the
        // applied one. 003 keeps creating the table; 071 removes it afterwards.
        $base = self::read(self::BASE_TABLE);

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS shared_libraries', $base);
        self::assertStringNotContainsString('DROP TABLE', $base, '003 must stay as born: it creates, never removes');
    }

    public function testRepairArmIn065IsAnnotatedAsRetiredPurpose(): void
    {
        // 065's shared_libraries arm keeps its text (checksum) but must say what
        // it is now: a one-replay-window repair for a table 071 retires.
        $repair = self::read(self::REPAIR_FILE);

        self::assertStringContainsString('RETIRED PURPOSE (hub-tunnel-052, migration 071)', $repair);
        // The annotation is comment-only: the executable arms are untouched, so
        // the file still carries exactly its four MODIFY arms and four probes.
        self::assertSame(4, substr_count($repair, 'MODIFY COLUMN library_id'));
        self::assertSame(4, substr_count($repair, "AND TABLE_NAME = '"));
    }

    public function testTheDropPrivilegeIsDocumentedWhereverTheChainIsGranted(): void
    {
        // This is the first migration in the chain that removes a TABLE, and a
        // table drop rides the DROP privilege (an index drop rides ALTER —
        // measured on MySQL 8.0.46, see the README note). Every production
        // grant recipe must carry it or the chain breaks at 071 on install.
        $readme = self::read(self::README);
        $install = self::read(self::INSTALL_SH);

        $readmeGrants = preg_match_all(
            '/GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER,([^;]*?)INDEX, REFERENCES/',
            $readme,
            $readmeHits,
        );
        self::assertGreaterThanOrEqual(3, $readmeGrants, 'README must still carry its grant recipes');
        foreach ($readmeHits[1] as $between) {
            self::assertStringContainsString('DROP', $between, 'README GRANT line missing DROP: ' . $between);
        }

        $installGrants = preg_match_all(
            '/GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER,([^;]*?)INDEX, REFERENCES/',
            $install,
            $installHits,
        );
        self::assertGreaterThanOrEqual(2, $installGrants, 'install.sh must still carry both host grant lines');
        foreach ($installHits[1] as $between) {
            self::assertStringContainsString('DROP', $between, 'install.sh GRANT line missing DROP: ' . $between);
        }

        // And the note that used to claim DROP was NOT required must now say it is.
        self::assertStringContainsString('`DROP` IS required', $readme);
        self::assertStringNotContainsString('`DROP` is NOT required', $readme);
    }
}
