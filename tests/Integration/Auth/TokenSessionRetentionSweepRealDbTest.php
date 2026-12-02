<?php

/**
 * Phlix hub component: Auth tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Common\Database\MigrationRunner;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

use function array_map;
use function explode;
use function file_get_contents;
use function implode;
use function is_string;
use function password_hash;
use function preg_match;
use function sprintf;
use function str_contains;
use function trim;

/**
 * Migration 061 + the revoked-session retention sweep against REAL MySQL
 * (phlix-hub-identity-004 + phlix-hub-identity-018). The unit suite decides
 * WHAT the sweep describes; this file proves the rows the retention law
 * stands on actually die, survive, and stay ordered under the real storage
 * engine and the real clock:
 *
 *  - `pruneRevokedSessions()` collects EXACTLY revoked rows whose
 *    `revoked_at` is older than 90 database days — fresh revoked rows,
 *    active rows, and unstamped (NULL revoked_at) rows all survive;
 *  - the sweep is idempotent and the delete is batch-bounded through the
 *    shared KeySweeper (repeated calls converge to zero);
 *  - a retired family's grant ledger goes with it via the FK CASCADE — the
 *    dead tail leaves no orphans;
 *  - the deploy-time DELETE limb of 061 re-executes as the same predicate
 *    (raw-statement replay conviction, 055 raw-test idiom);
 *  - the composite `idx_ats_user_status_last` lands in position (user_id,
 *    status, last_used_at), is offered as possible_keys to the listing
 *    EXPLAIN, and replays idempotently under the 057-shape guard (no-op
 *    when present, recreation when missing) — deliberately NOT asserting the
 *    optimizer's chosen `key` (an empty-table full scan is legitimate —
 *    TokenPruneRealDbTest law).
 *
 * @package Phlix\Hub\Tests\Integration\Auth
 */
#[Group('integration')]
final class TokenSessionRetentionSweepRealDbTest extends RealDatabaseTestCase
{
    private const MIGRATION = '061_auth_token_sessions_retention.sql';
    private const INDEX = 'idx_ats_user_status_last';

    private TokenSessionRepository $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new TokenSessionRepository($this->db);
    }

    // ------------------------------------------------------------------
    // Sweep semantics
    // ------------------------------------------------------------------

    public function testTheSweepCollectsExactlyTheExpiredRevokedHistory(): void
    {
        $user = $this->seedUser('shi05sweep');
        $stale = $this->store->createSession($user);
        $fresh = $this->store->createSession($user);
        $active = $this->store->createSession($user);

        $this->store->revokeSession($stale, 'logout');
        $this->store->revokeSession($fresh, 'logout');
        $this->backdate($stale, 91);
        $this->backdate($fresh, 89);

        self::assertSame(1, $this->store->pruneRevokedSessions(), 'only the 91-day revoked row dies');

        self::assertSame(0, $this->countSessionRows($stale), 'the stale row is gone');
        self::assertSame(1, $this->countSessionRows($fresh), '89-day revoked history survives the window');
        self::assertSame(1, $this->countSessionRows($active));
        self::assertTrue($this->store->isSessionActive($active), 'active families are untouchable');
    }

    public function testAnUnstampedRevokedRowIsNeverCollected(): void
    {
        // A revoked row with NULL revoked_at carries no end-time claim; the
        // '< NOW() - …' predicate can never match NULL, and the sweep must
        // not grow an IS NULL arm that collects by guess.
        $user = $this->seedUser('shi05null');
        $session = $this->store->createSession($user);
        $this->store->revokeSession($session, 'logout');
        self::assertNotFalse($this->db->query(
            'UPDATE auth_token_sessions SET revoked_at = NULL WHERE id = :id',
            ['id' => $session],
        ));

        self::assertSame(0, $this->store->pruneRevokedSessions());
        self::assertSame(1, $this->countSessionRows($session));
    }

    public function testTheSweepIsIdempotentOnAPopulatedThenEmptyTail(): void
    {
        self::assertSame(0, $this->store->pruneRevokedSessions(), 'empty table converges immediately');

        $user = $this->seedUser('shi05idem');
        $stale = $this->store->createSession($user);
        $this->store->revokeSession($stale, 'logout');
        $this->backdate($stale, 400);

        self::assertSame(1, $this->store->pruneRevokedSessions());
        self::assertSame(0, $this->store->pruneRevokedSessions(), 'second pass finds nothing new');
    }

    public function testARetiredFamilyCascadesItsGrantLedger(): void
    {
        // The FK edge (auth_refresh_grants.session_id -> auth_token_sessions
        // ON DELETE CASCADE) is WHY the sweep may retire families the grant
        // prune has not reached: no live decision loses evidence, and no
        // orphan grant rows are left behind.
        $user = $this->seedUser('shi05casc');
        $stale = $this->store->createSession($user);
        $this->store->recordGrant('jti-shi05-00000000000000000000c1', $stale);
        $this->store->revokeSession($stale, 'admin_revoked');
        $this->backdate($stale, 91);

        self::assertSame(1, $this->countRows('auth_refresh_grants'));
        self::assertSame(1, $this->store->pruneRevokedSessions());
        self::assertSame(0, $this->countRows('auth_refresh_grants'), 'the cascade took the ledger with it');
        self::assertSame(0, $this->countSessionRows($stale));
    }

    public function testTheMigrationBacklogLimbReExecutesAsTheSamePredicate(): void
    {
        // Raw-statement replay (055 raw-test idiom): the file's DELETE,
        // executed verbatim a second time against live rows, must collect the
        // same shape the sweep collects — fresh revoked and active survive.
        $user = $this->seedUser('shi05raw');
        $stale = $this->store->createSession($user);
        $fresh = $this->store->createSession($user);
        $active = $this->store->createSession($user);
        $this->store->revokeSession($stale, 'logout');
        $this->store->revokeSession($fresh, 'logout');
        $this->backdate($stale, 91);

        $sql = (string) file_get_contents(self::migrationsDirectory() . '/' . self::MIGRATION);
        self::assertSame(
            1,
            preg_match('/DELETE FROM auth_token_sessions\s+WHERE\s+status\s*=\s*\'revoked\'[^;]*;/', $sql, $m),
            'the retention limb must be extractable as ONE statement',
        );
        if (!isset($m[0])) {
            self::fail('retention DELETE statement must capture');
        }

        self::assertNotFalse($this->db->query(trim($m[0])), 'raw re-execute must not throw');
        self::assertSame(0, $this->countSessionRows($stale));
        self::assertSame(1, $this->countSessionRows($fresh), 'the raw limb keeps the 90-day boundary');
        self::assertSame(1, $this->countSessionRows($active));
    }

    // ------------------------------------------------------------------
    // Index shape / listing / replay
    // ------------------------------------------------------------------

    public function testTheCompositeIndexArrivesInListingOrder(): void
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i ORDER BY SEQ_IN_INDEX',
            ['t' => 'auth_token_sessions', 'i' => self::INDEX],
        );
        $rows = Narrow::rows($rows);

        self::assertSame(
            ['user_id', 'status', 'last_used_at'],
            array_map(static fn (array $r): string => Narrow::castString($r['COLUMN_NAME']), $rows),
            'equality pair first, sort column last — the order IS the filesort cure',
        );
    }

    public function testTheListingQueryIsOfferedTheCompositeIndex(): void
    {
        $user = Ids::uuidV4();
        $select = "SELECT id, created_at, last_used_at, device_type, device_name FROM auth_token_sessions "
            . "WHERE user_id = '" . $user . "' AND status = 'active' ORDER BY last_used_at DESC LIMIT 200";

        // The pooled driver's query() only fetches SELECT/SHOW; row() is
        // the read primitive EXPLAIN needs (057 twin note).
        /** @var array<string, mixed>|false|null $plan */
        $plan = $this->db->row('EXPLAIN ' . $select);
        self::assertIsArray($plan);
        $keys = $plan['possible_keys'] ?? '';
        $possible = explode(',', is_string($keys) ? $keys : '');
        // NOT asserting `key` — an empty table may legitimately
        // full-scan (TokenPruneRealDbTest law). possible_keys is the
        // index existing and being IN SCOPE for this predicate shape.
        self::assertContains(
            self::INDEX,
            $possible,
            'the 061 composite must be a candidate for the device listing; possible_keys: '
                . implode(',', $possible),
        );
    }

    public function testReplayingTheGuardIsANoOpWhenTheIndexIsPresent(): void
    {
        $this->forgetLedgerRow();

        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();
        self::assertSame([self::MIGRATION], $executed, 'only the forgotten file re-runs');
        self::assertSame(1, $this->countIndexes(), 'the shape guard no-oped: still exactly one composite');
    }

    public function testTheMissingArmRecreatesTheIndexAndTheBacklogLimbStillConverges(): void
    {
        // Dropped index + a stale revoked row: replay must re-ADD the index
        // (missing arm) AND the DELETE limb must converge the backlog — the
        // two limbs are ordered backlog-then-shape in one file.
        $user = $this->seedUser('shi05replay');
        $stale = $this->store->createSession($user);
        $this->store->revokeSession($stale, 'logout');
        $this->backdate($stale, 91);

        self::assertNotFalse($this->db->query(
            'ALTER TABLE auth_token_sessions DROP INDEX ' . self::INDEX,
        ));
        $this->forgetLedgerRow();

        try {
            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();
            self::assertSame([self::MIGRATION], $executed);
            self::assertSame(1, $this->countIndexes(), 'the missing arm recreated the composite');
            self::assertSame(0, $this->countSessionRows($stale), 'and the backlog limb retired the stale row');
        } finally {
            // Belt: leave the migrated-chain fingerprint satisfied even on a
            // red path between DROP and replay.
            if ($this->countIndexes() === 0) {
                $this->forgetLedgerRow();
                (new MigrationRunner($this->db, self::migrationsDirectory()))->run();
            }
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function forgetLedgerRow(): void
    {
        self::assertNotFalse($this->db->query(
            'DELETE FROM ' . MigrationRunner::TRACKING_TABLE . ' WHERE filename = :f',
            ['f' => self::MIGRATION],
        ));
    }

    private function countIndexes(): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COUNT(DISTINCT INDEX_NAME) AS c FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
            ['t' => 'auth_token_sessions', 'i' => self::INDEX],
        );
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    /**
     * Move a REVOKED row's `revoked_at` outside/inside the window on the
     * database clock (same DATE_SUB idiom the family twin uses).
     */
    private function backdate(string $sessionId, int $days): void
    {
        self::assertNotFalse($this->db->query(
            'UPDATE auth_token_sessions SET revoked_at = DATE_SUB(NOW(), INTERVAL :d DAY) WHERE id = :id',
            ['d' => $days, 'id' => $sessionId],
        ));
    }

    private function countSessionRows(string $id): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM auth_token_sessions WHERE id = :id',
            ['id' => $id],
        );
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    private function countRows(string $table): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM ' . $table);
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    private function seedUser(string $username): string
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin) '
            . 'VALUES (:id, :u, :e, :p, :d, 0)',
            [
                'id' => $id,
                'u' => $username,
                'e' => $username . '@example.test',
                'p' => password_hash('Str0ng-Passw0rd!', PASSWORD_ARGON2ID),
                'd' => $username,
            ],
        );

        return $id;
    }
}
