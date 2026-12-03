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
use function preg_match_all;
use function str_starts_with;
use function strpos;
use function substr_count;

/**
 * Migration 063 attaches FOREIGN KEY ... ON DELETE CASCADE from each bare
 * `user_id` relay-identity column to users(id) (phlix-hub-tunnel-008):
 * client_relay_tokens (032), relay_user_quotas (035) and
 * federation_admin_delegations (028).
 *
 * Pins the guarded shape (041/054 lineage): the orphan sweep precedes every
 * constraint add (so a database already carrying orphans still applies),
 * each probe checks the constraint NAME in information_schema.TABLE_CONSTRAINTS
 * and no-ops via 'SELECT 0' when present, the ALTER strings are exact, the
 * prepared triplets are complete, and nothing is dropped, created or
 * rewritten. The app half of the change lives in UserRepository::delete();
 * {@see \Phlix\Hub\Tests\Integration\Hub\RelayIdentityFkRealDbTest} proves
 * the cascade bites on a real database.
 */
final class RelayIdentityFkMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/063_relay_identity_fk.sql';
    private const BASE_TOKENS = __DIR__ . '/../../../migrations/032_client_relay_tokens.sql';
    private const BASE_QUOTAS = __DIR__ . '/../../../migrations/035_relay_user_quotas.sql';
    private const BASE_DELEGATIONS = __DIR__ . '/../../../migrations/028_federation.sql';

    /** @var array<string, array{table: string, fk: string, var: string}> */
    private const BLOCKS = [
        'crt' => [
            'table' => 'client_relay_tokens',
            'fk' => 'fk_client_relay_tokens_user',
            'var' => 'crt',
        ],
        'ruq' => [
            'table' => 'relay_user_quotas',
            'fk' => 'fk_relay_user_quotas_user',
            'var' => 'ruq',
        ],
        'fad' => [
            'table' => 'federation_admin_delegations',
            'fk' => 'fk_federation_admin_delegations_user',
            'var' => 'fad',
        ],
    ];

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, "migration {$path} must be readable");

        return $sql;
    }

    /**
     * Executable statements only. The file's header prose deliberately
     * names the same strings the exact-occurrence pins count, so those
     * counts measure the SQL, never the commentary.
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
        $sql = self::read(self::MIGRATION);

        self::assertStringStartsWith('-- migration: 063_relay_identity_fk', $sql);
    }

    public function testOrphanSweepPrecedesEveryConstraintAdd(): void
    {
        $sql = self::read(self::MIGRATION);

        foreach (self::BLOCKS as $block) {
            $table = $block['table'];

            $purge = "DELETE {$table}\nFROM {$table}"
                . "\nLEFT JOIN users ON users.id = {$table}.user_id"
                . "\nWHERE users.id IS NULL;";
            $alter = "ALTER TABLE {$table} ADD CONSTRAINT {$block['fk']}";

            self::assertStringContainsString($purge, $sql, "orphan sweep for {$table}");
            $purgePos = strpos($sql, $purge);
            $alterPos = strpos($sql, $alter);
            self::assertIsInt($purgePos);
            self::assertIsInt($alterPos);
            self::assertLessThan($alterPos, $purgePos, "the {$table} sweep must run before its ADD CONSTRAINT");
        }

        self::assertSame(3, substr_count($sql, 'LEFT JOIN users'), 'exactly the three sweeps ride along');
    }

    public function testProbesCheckTheConstraintNameAndType(): void
    {
        $sql = self::read(self::MIGRATION);

        foreach (self::BLOCKS as $block) {
            self::assertStringContainsString(
                "SET @phlix_{$block['var']}_fk = (",
                $sql,
                "probe variable for {$block['table']}"
            );
            self::assertStringContainsString("AND TABLE_NAME = '{$block['table']}'", $sql);
            self::assertStringContainsString("AND CONSTRAINT_NAME = '{$block['fk']}'", $sql);
        }

        self::assertSame(3, substr_count($sql, 'FROM information_schema.TABLE_CONSTRAINTS'));
        self::assertSame(3, substr_count($sql, "AND CONSTRAINT_TYPE = 'FOREIGN KEY'"));
        self::assertSame(3, substr_count($sql, 'WHERE TABLE_SCHEMA = DATABASE()'));
    }

    public function testGuardsNoOpWhenTheConstraintIsAlreadyPresent(): void
    {
        $sql = self::read(self::MIGRATION);

        foreach (self::BLOCKS as $block) {
            self::assertStringContainsString("SET @phlix_{$block['var']}_sql = IF(", $sql);
            self::assertStringContainsString("@phlix_{$block['var']}_fk > 0,", $sql);
        }

        // Present -> 'SELECT 0'; the no-op arm must be exactly as common as
        // the three guarded blocks (executable text — the header quotes the
        // arm in prose).
        self::assertSame(3, substr_count(self::executable($sql), "'SELECT 0'"));
    }

    public function testConstraintAltersAreExact(): void
    {
        $sql = self::read(self::MIGRATION);

        foreach (self::BLOCKS as $block) {
            self::assertStringContainsString(
                "'ALTER TABLE {$block['table']} ADD CONSTRAINT {$block['fk']}"
                    . " FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'",
                $sql,
                "exact guarded ALTER for {$block['table']}"
            );
        }

        self::assertSame(3, substr_count(self::executable($sql), 'ON DELETE CASCADE'));
        self::assertSame(3, substr_count(self::executable($sql), 'REFERENCES users(id)'));
    }

    public function testPreparedExecutionTripletsAreComplete(): void
    {
        $sql = self::read(self::MIGRATION);

        foreach (self::BLOCKS as $block) {
            self::assertStringContainsString("PREPARE stmt FROM @phlix_{$block['var']}_sql;", $sql);
        }

        self::assertSame(3, substr_count($sql, 'PREPARE stmt FROM'));
        self::assertSame(3, substr_count($sql, 'EXECUTE stmt;'));
        self::assertSame(3, substr_count($sql, 'DEALLOCATE PREPARE stmt;'));
    }

    public function testCascadeIsDeleteOnly(): void
    {
        $sql = self::read(self::MIGRATION);

        // users.id is an immutable UUID: no ON UPDATE propagation is
        // configured, and no UPDATE surface rides in this file at all.
        self::assertStringNotContainsString('ON UPDATE', $sql);
        self::assertStringNotContainsString('UPDATE', $sql);
    }

    public function testNothingIsDroppedCreatedOrRewritten(): void
    {
        $sql = self::read(self::MIGRATION);

        $forbidden = [
            'DROP TABLE', 'DROP INDEX', 'DROP KEY', 'DROP CONSTRAINT',
            'CREATE TABLE', 'ADD COLUMN', 'MODIFY COLUMN', 'CHANGE COLUMN', 'TRUNCATE',
        ];
        foreach ($forbidden as $pattern) {
            self::assertStringNotContainsString($pattern, $sql);
        }

        // MySQL 8 has no ADD CONSTRAINT IF NOT EXISTS and the file must not
        // pretend otherwise — idempotency comes from the probes alone.
        self::assertStringNotContainsString('IF NOT EXISTS', $sql);
    }

    public function testBaseTablesStillDeclareTheBareUserIdColumns(): void
    {
        // 063 adds constraints; it never rewrites history. The three base
        // migrations — and thus their checksums — stay as originally shipped,
        // each still declaring the bare CHAR(36) user_id this file anchors.
        $tokens = self::read(self::BASE_TOKENS);
        self::assertMatchesRegularExpression("/user_id\s+CHAR\(36\) NOT NULL/", $tokens);

        $quotas = self::read(self::BASE_QUOTAS);
        self::assertMatchesRegularExpression("/user_id\s+CHAR\(36\) NOT NULL/", $quotas);

        $delegations = self::read(self::BASE_DELEGATIONS);
        self::assertMatchesRegularExpression("/user_id\s+CHAR\(36\) NOT NULL/", $delegations);
    }
}
