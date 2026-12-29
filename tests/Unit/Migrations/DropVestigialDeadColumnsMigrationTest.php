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
 * Static pins on migration `072_drop_vestigial_dead_columns.sql` (hub-tunnel-049).
 *
 * Three columns carry payload no live code path reads: `servers.jwks_json` and
 * `server_claims.jwks_json` (002's NOT NULL blobs, relaxed to NULL by 030
 * precisely because the code never populated them — 007's public_key_jwk is the
 * real key) and `relay_user_quotas.throttle_bps` (042's throttle home, frozen
 * payload since 043 moved the durable throttle to relay_user_settings). The
 * code-drop (the three hot ClaimRequestHandler SELECTs stop projecting
 * jwks_json) lands in the SAME commit as this migration — the seat's recorded
 * plan call, argued in the file's own header.
 *
 * Runs in the unit suite (no DB) so the guard shape, the plain-DDL ban, the
 * src/ zero-reference law and the historical files' immutability cannot drift
 * silently. The apply/replay BEHAVIOUR against a real InnoDB — the chain
 * leaving no such columns, and both arms of each guard — is
 * {@see \Phlix\Hub\Tests\Integration\Hub\DropVestigialDeadColumnsRealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class DropVestigialDeadColumnsMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/072_drop_vestigial_dead_columns.sql';
    private const BASE_SERVERS = __DIR__ . '/../../../migrations/002_servers.sql';
    private const BASE_RELAX = __DIR__ . '/../../../migrations/030_fix_server_claim_pairing.sql';
    private const BASE_THROTTLE = __DIR__ . '/../../../migrations/042_relay_user_throttle.sql';

    /** One line naming BOTH the period rollup and the retired throttle column. */
    private const QUOTA_THROTTLE_PAIR =
        '/relay_user_quotas[^\n]*throttle_bps|throttle_bps[^\n]*relay_user_quotas/';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, $path . ' must be readable');

        return $sql;
    }

    public function testDropsTheThreeColumnsUnderGuardedPresentProbes(): void
    {
        $sql = self::read(self::MIGRATION);

        self::assertStringStartsWith('-- migration: 072_drop_vestigial_dead_columns', $sql);

        // One COLUMNS probe per retired column — the 054/058/071 replay-safe
        // family, where a present column drops and a gone column no-ops.
        self::assertSame(3, substr_count($sql, 'FROM information_schema.COLUMNS'));
        self::assertStringContainsString("AND TABLE_NAME = 'servers'\n    AND COLUMN_NAME = 'jwks_json'", $sql);
        self::assertStringContainsString("AND TABLE_NAME = 'server_claims'\n    AND COLUMN_NAME = 'jwks_json'", $sql);
        self::assertStringContainsString(
            "AND TABLE_NAME = 'relay_user_quotas'\n    AND COLUMN_NAME = 'throttle_bps'",
            $sql,
        );

        // Present -> plain ALTER TABLE ... DROP COLUMN; gone -> SELECT 0.
        self::assertStringContainsString("'ALTER TABLE servers DROP COLUMN jwks_json'", $sql);
        self::assertStringContainsString("'ALTER TABLE server_claims DROP COLUMN jwks_json'", $sql);
        self::assertStringContainsString(
            "'ALTER TABLE relay_user_quotas DROP COLUMN throttle_bps'",
            $sql,
        );
        self::assertSame(3, substr_count($sql, "'SELECT 0'"));

        // Each arm is assembled and executed through PREPARE, three times over.
        // Line-anchored: `DEALLOCATE PREPARE` also contains the word PREPARE, so
        // a bare substr_count would double-count it.
        self::assertSame(3, preg_match_all('/^PREPARE /m', $sql));
        self::assertSame(3, preg_match_all('/^EXECUTE /m', $sql));
        self::assertSame(3, preg_match_all('/^DEALLOCATE /m', $sql));
    }

    public function testDdlStaysPlainNoMariadbIdiom(): void
    {
        $sql = self::read(self::MIGRATION);
        $code = (string) preg_replace('/^\s*--.*$/m', '', $sql);

        // AGENTS law: the family's idempotency comes from the runner ledger plus
        // the probe, never from `IF [NOT] EXISTS`, which MySQL 8 rejects (1064).
        self::assertDoesNotMatchRegularExpression('/\bIF\s+(NOT\s+)?EXISTS\b/i', $code);
        // The file removes exactly three columns and nothing else: no table,
        // index, row or database is in scope.
        self::assertSame(3, substr_count($code, 'DROP COLUMN'));
        self::assertStringNotContainsString('DROP TABLE', $code);
        self::assertStringNotContainsString('DROP DATABASE', $code);
        self::assertDoesNotMatchRegularExpression('/\b(TRUNCATE|DELETE FROM|DROP INDEX|ADD COLUMN)\b/i', $code);
    }

    public function testZeroSrcJwksJsonReferencesArePinned(): void
    {
        // The acceptance grep: the columns are only dead weight while nothing in
        // src/ touches them. A re-introduction must re-open this row, not land
        // quietly behind a column the chain is dropping.
        $hits = self::srcFilesContaining('jwks_json');

        self::assertSame([], $hits, 'src/ references to jwks_json: ' . implode(', ', $hits));
    }

    public function testNoSrcStatementCarriesQuotasAndThrottleTogether(): void
    {
        // The throttle read/write must never name the period-scoped rollup in
        // the same statement as the retired column (the durable home is
        // relay_user_settings). The behavioural half of this law is pinned in
        // RelaySessionManagerTest's throttle SQL arms; this is the textual
        // whole-corpus sweep.
        $hits = [];
        foreach (self::srcPhpFiles() as $rel => $contents) {
            if (preg_match(self::QUOTA_THROTTLE_PAIR, $contents) === 1) {
                $hits[] = $rel;
            }
        }

        self::assertSame([], $hits, 'src/ lines pairing relay_user_quotas with throttle_bps: ' . implode(', ', $hits));
    }

    public function testHistoricalMigrationsStayImmutable(): void
    {
        // The 041 checksum law: the cure is a forward file, never an edit to an
        // applied one. 002 keeps declaring the blob columns, 030 keeps relaxing
        // them, 042 keeps adding the throttle column — 072 removes them as the
        // chain lands, after 043's backfill has had its turn mid-chain.
        $base = self::read(self::BASE_SERVERS);
        self::assertSame(2, substr_count($base, 'jwks_json'), '002 must stay as born: both blob columns present');

        $relax = self::read(self::BASE_RELAX);
        self::assertStringContainsString('MODIFY COLUMN jwks_json  TEXT NULL', $relax);

        $throttle = self::read(self::BASE_THROTTLE);
        self::assertStringContainsString('ADD COLUMN throttle_bps BIGINT UNSIGNED NOT NULL DEFAULT 3000000', $throttle);
    }

    /**
     * Repository-relative paths under src/ whose contents contain $needle.
     *
     * @return list<string>
     */
    private static function srcFilesContaining(string $needle): array
    {
        $root = dirname(__DIR__, 3) . '/src';
        $hits = [];
        foreach (self::srcPhpFiles() as $rel => $contents) {
            if (str_contains($contents, $needle)) {
                $hits[] = str_replace($root . '/', '', $rel);
            }
        }

        return $hits;
    }

    /**
     * Every PHP file under src/, keyed by absolute path, value = contents.
     *
     * @return array<string, string>
     */
    private static function srcPhpFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/src';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $files = [];
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo || !$entry->isFile() || $entry->getExtension() !== 'php') {
                continue;
            }
            $contents = file_get_contents($entry->getPathname());
            $files[$entry->getPathname()] = $contents === false ? '' : $contents;
        }

        return $files;
    }
}
