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
 * Migration 080 creates `federation_admin_delegation_requests`, the leaf-side
 * CONSENT store for inbound federation admin delegations
 * (phlix-hub__tunnel::S-tunnel-011).
 *
 * {@see MigrationFileTest} already guards the generic shape of every file
 * (header, InnoDB/utf8mb4, balanced parens, CHAR(36) keys, table-scoped index
 * names). What is pinned HERE is the design law the file's header argues for,
 * and each of those is a clause a later edit could quietly undo while every
 * generic guard stayed green:
 *
 *  - the privilege-bearing table is NOT touched by this migration — the whole
 *    fail-safe rests on a pending ask living somewhere `isUserAdminOnPeer()`
 *    cannot read;
 *  - there is no `status` / `responded_at` / `responded_by` column: the decision
 *    IS the removal of the row, so a confirmed ask and a live delegation can
 *    never be two copies of one fact that disagree;
 *  - both identity columns carry their own ON DELETE CASCADE FK at creation
 *    (063's law, applied forward rather than backfilled behind an orphan sweep).
 *
 * The cascade BEHAVIOUR is proven against a live database by
 * {@see \Phlix\Hub\Tests\Integration\Federation\AdminDelegationConsentRealDbTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Migrations
 */
final class AdminDelegationConsentMigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../migrations/080_federation_admin_delegation_consent.sql';
    private const TABLE = 'federation_admin_delegation_requests';

    private static function read(string $path): string
    {
        $sql = file_get_contents($path);
        self::assertNotFalse($sql, "migration {$path} must be readable");

        return $sql;
    }

    /**
     * Executable statements only. The header prose deliberately names the same
     * columns and tables these counts measure, so a match against the raw file
     * would be a match against the commentary.
     *
     * @return list<string>
     */
    private static function executableLines(string $sql): array
    {
        $kept = [];
        foreach (explode("\n", $sql) as $line) {
            if (str_starts_with(ltrim($line), '--')) {
                continue;
            }
            $kept[] = $line;
        }

        return $kept;
    }

    private static function executable(string $sql): string
    {
        return implode("\n", self::executableLines($sql));
    }

    /** The CREATE TABLE block, from its name to its terminating semicolon. */
    private static function createBlock(string $sql): string
    {
        $start = strpos($sql, 'CREATE TABLE');
        self::assertIsInt($start, 'the migration must contain a CREATE TABLE');
        $end = strpos($sql, ';', $start);
        self::assertIsInt($end, 'the CREATE TABLE must be terminated');

        return substr($sql, $start, $end - $start + 1);
    }

    public function testMigrationIsHeadered(): void
    {
        self::assertStringStartsWith(
            '-- migration: 080_federation_admin_delegation_consent',
            self::read(self::MIGRATION),
        );
    }

    public function testItCreatesExactlyOneTableAndAltersNothing(): void
    {
        $sql = self::executable(self::read(self::MIGRATION));

        self::assertSame(1, substr_count($sql, 'CREATE TABLE'), 'one new table, no incidental creates');
        self::assertStringContainsString(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE,
            $sql,
            're-runnable: the runner may replay a file whose ledger row was lost',
        );
        foreach (['ALTER TABLE', 'DROP TABLE', 'DROP COLUMN', 'RENAME'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sql, "{$forbidden} would touch shipped schema");
        }
    }

    /**
     * The load-bearing clause of the whole design: this migration must not add
     * a pending state to the PRIVILEGE table. Every reader of
     * `federation_admin_delegations` today filters only `revoked_at IS NULL`, so
     * a status column there turns each of them into a site that can hand out
     * admin rights from an unconfirmed row. Keeping the ask in its own table
     * makes the fail-safe structural.
     */
    public function testThePrivilegeTableIsUntouched(): void
    {
        $sql = self::executable(self::read(self::MIGRATION));

        self::assertStringNotContainsString('federation_admin_delegations', $sql);
    }

    /**
     * No decision bookkeeping lives in this table. A `status` column would be a
     * second copy of "is this granted", and the copy that goes stale first is
     * the one that misleads — a row still reading 'confirmed' for a delegation
     * the master withdrew is an invitation to re-grant without asking. Who
     * decided, when, and what the state was before and after rides `audit_logs`.
     */
    public function testThereIsNoStatusColumnAnywhere(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        foreach (['status', 'responded_at', 'responded_by', 'decided_at', 'decided_by', 'confirmed'] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $block,
                "a {$forbidden} column would duplicate the fact the row's existence already carries",
            );
        }
    }

    public function testEveryIdentityColumnIsCharThirtySixAndNotNull(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        foreach (['id', 'peer_id', 'user_id'] as $column) {
            self::assertMatchesRegularExpression(
                '/' . $column . '\s+CHAR\(36\) NOT NULL/',
                $block,
                "{$column} must be a NOT NULL CHAR(36) — the estate id shape, and a nullable anchor breaks the FK",
            );
        }

        self::assertStringContainsString('PRIMARY KEY (id)', $block);
    }

    /**
     * The ask is about a PAIR, not about an event: the master re-pushes its
     * delegation set on every ceremony, and a re-push must refresh one row
     * rather than stack duplicates the UI would then list twice.
     */
    public function testTheAskIsUniquePerPeerAndUser(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        self::assertStringContainsString(
            'UNIQUE KEY uq_federation_admin_delegation_requests_peer_user (peer_id, user_id)',
            $block,
        );
    }

    /**
     * Both anchors must fall together with the ask. A request that outlived its
     * user would be an ask about nobody, and one that outlived its peer row an
     * ask from a channel this hub no longer trusts — confirming either has to be
     * impossible, not merely unlikely. 063 established the user-axis law for
     * `federation_admin_delegations`; this table is new enough to carry both
     * halves at creation.
     */
    public function testBothIdentityColumnsCarryAnOnDeleteCascadeForeignKey(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        $expected = [
            'fk_federation_admin_delegation_requests_peer' => 'federation_peers',
            'fk_federation_admin_delegation_requests_user' => 'users',
        ];
        foreach ($expected as $name => $parent) {
            self::assertMatchesRegularExpression(
                '/CONSTRAINT ' . $name . ' FOREIGN KEY \((?:peer_id|user_id)\) REFERENCES '
                    . $parent . '\(id\) ON DELETE CASCADE/',
                $block,
                "{$name} must cascade to {$parent}(id)",
            );
        }

        self::assertSame(
            2,
            substr_count($block, 'ON DELETE CASCADE'),
            'exactly the two identity FKs — no third cascade nobody asked for',
        );
    }

    /**
     * InnoDB requires an index leading with each FK column, and a minted
     * implicit one is the table-invisible shape phlix-hub-edge-039 retired — so
     * both FK columns must lead a DECLARED key. `peer_id` leads the composite
     * UNIQUE KEY (the estate's own prefix law, 075–077, forbids a standalone
     * index that duplicates it); `user_id` needs its own because the composite
     * cannot serve a lookup by user alone.
     */
    public function testEveryForeignKeyColumnLeadsADeclaredKey(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        self::assertMatchesRegularExpression(
            '/(UNIQUE KEY|INDEX)\s+[a-z_]+ \(peer_id(,|\))/',
            $block,
            'peer_id must lead a declared key, not an implicitly minted one',
        );
        self::assertMatchesRegularExpression(
            '/INDEX\s+idx_federation_admin_delegation_requests_user \(user_id\)/',
            $block,
        );
    }

    /**
     * ...and the converse of the same law: no standalone index duplicating a
     * composite prefix (075/076/077's retirement family), because an unused
     * secondary is write amplification that outlives the reason it was added.
     */
    public function testThereIsNoRedundantPeerPrefixIndex(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        self::assertStringNotContainsString(
            'INDEX idx_federation_admin_delegation_requests_peer (peer_id)',
            $block,
            'the UNIQUE KEY already leads with peer_id',
        );
    }

    /**
     * The payload column is an ENUM over the envelope's grammar: a column that
     * cannot hold a hostile value is the cheaper guard than a validator, and the
     * wire's `action` field is exactly 'grant'|'revoke' (docs/websockets.md
     * `:8805` DATA table).
     */
    public function testTheActionColumnIsBoundedToTheWireGrammar(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        self::assertMatchesRegularExpression(
            "/action\s+ENUM\('grant', 'revoke'\) NOT NULL/",
            $block,
            "the domain must be exactly the two words the envelope carries",
        );
    }

    public function testTheAskCarriesItsOwnTimestampAndIndex(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        self::assertMatchesRegularExpression(
            '/requested_at\s+TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP/',
            $block,
            'the ask is stamped by the database, not by the pushing peer',
        );
        self::assertStringContainsString(
            'INDEX idx_federation_admin_delegation_requests_requested_at (requested_at)',
            $block,
            'the pending list is ordered by it, so it needs an index',
        );
    }

    /**
     * The header's reasoning is part of the artefact: a reader of the schema
     * needs to learn WHY there is no status column, or the next contributor adds
     * one. These are the clauses the file must keep arguing for.
     */
    public function testTheHeaderCarriesTheDesignLawsItPins(): void
    {
        $sql = self::read(self::MIGRATION);

        $clauses = [
            'WHY A SEPARATE TABLE AND NOT A `status` COLUMN',
            'WHY THERE IS NO `status` / `responded_at` / `responded_by` COLUMN HERE',
            'WHY THE UNIQUE KEY IS (peer_id, user_id)',
            'WHY BOTH IDENTITY COLUMNS CARRY ON DELETE CASCADE FKs',
            'WHY `action` IS AN ENUM OVER THE WIRE GRAMMAR',
        ];
        foreach ($clauses as $clause) {
            self::assertStringContainsString($clause, $sql, "header clause {$clause} must survive");
        }

        self::assertStringContainsString('federation_admin_delegations', $sql, 'only in the prose');
        self::assertStringNotContainsString('federation_admin_delegations', self::executable($sql));
    }

    public function testEngineAndCharsetAreTheEstateShape(): void
    {
        $block = self::createBlock(self::read(self::MIGRATION));

        self::assertStringContainsString(
            'ENGINE=InnoDB',
            $block,
            'FKs need InnoDB — MyISAM would silently ignore them',
        );
        self::assertStringContainsString('DEFAULT CHARSET=utf8mb4', $block);
        self::assertStringContainsString('COLLATE=utf8mb4_unicode_ci', $block);
    }
}
