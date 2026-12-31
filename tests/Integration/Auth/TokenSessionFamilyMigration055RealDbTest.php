<?php

/**
 * CP-029 / D-1a hub twin — migration 055 + family store, against REAL MySQL.
 *
 * Server twin: TokenSessionFamilyMigration127RealDbTest (413765b6). The unit
 * suite decides WHAT the adjudicator does; this file proves the rows the
 * decision depends on actually exist, stay consistent, and die when they
 * should — under the real storage engine, the real clock, and the real FK
 * graph. Everything the hub's family law rests on is convicted here:
 *
 *  - the DDL applies fresh through the full chain and matches the server
 *    twin's INFORMATION_SCHEMA fingerprint byte-for-shape on every shared
 *    leg (widths, ENUM domains, both CASCADE edges — post-061 the hub
 *    carries one extra session-listing composite, and post-068 the widened
 *    jti plus the dropped standalone user key join it as named
 *    divergences; the fingerprint and inventory pins state every one);
 *  - replay idempotence BOTH ways: the runner skips a recorded chain, and
 *    the raw statements re-execute as no-ops (CREATE IF NOT EXISTS truth) —
 *    the two together make the migration safe against any re-deploy posture;
 *  - the grace window is computed by the DATABASE clock against the same
 *    constant the adjudicator passes (a PHP-side now() would drift with the
 *    TZ-window flake class the estate already documents);
 *  - consume → reuse, family isolation, listing order, and — the hub's
 *    chosen nuclear edge — user delete CASCADEing families and grants.
 *    That CASCADE is the hub's ONLY account-wide revocation execution (no
 *    UPDATE primitive ships: there is no watermark choke and no
 *    disabled-but-alive user state on the hub — see the class docblock and
 *    the caller-census pin in the family suite), so the delete legs below
 *    are the whole blast-radius story.
 *
 * Phlix hub test: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Common\Database\MigrationRunner;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use Phlix\Hub\Common\Support\Ids;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Phlix\Hub\Tests\Support\Narrow;
use Workerman\MySQL\Connection;

use function array_column;
use function array_map;
use function file_get_contents;
use function password_hash;
use function preg_split;
use function str_contains;
use function trim;

/**
 * @package Phlix\Hub\Tests\Integration\Auth
 *
 */
#[Group('integration')]
final class TokenSessionFamilyMigration055RealDbTest extends RealDatabaseTestCase
{
    /** Mirrors AuthManager::ROTATION_GRACE_SECONDS — kept as a literal here
     *  on purpose: a rotation of the manager constant must redden the grace
     *  leg below, and this file's pin forces a conscious second look. */
    private const GRACE_SECONDS = 10;

    /** 068 (phlix-hub-edge-034/037): the cleanup migration this file's
     *  staged-shape arms replay through the REAL runner from BOTH eras. */
    private const MIGRATION_068 = '068_auth_token_sessions_cleanup.sql';

    private TokenSessionRepository $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // hub-identity-026: the write-time prune is latched per PROCESS, so a
        // test that asserts "minting sweeps dead grants" must start from an
        // unclaimed window rather than inherit whichever mint ran first.
        TokenSessionRepository::resetPruneLatchForTests();
        $this->store = new TokenSessionRepository($this->db);
    }

    // ------------------------------------------------------------------
    // Schema
    // ------------------------------------------------------------------

    public function testTheFamilyTablesArriveWithTheTwinDdlFingerprint(): void
    {
        /** @var mixed $columns */
        $columns = $this->db->query(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (:t1, :t2) ORDER BY TABLE_NAME, ORDINAL_POSITION',
            ['t1' => 'auth_token_sessions', 't2' => 'auth_refresh_grants'],
        );
        $columns = Narrow::rows($columns);

        $shape = [];
        foreach ($columns as $row) {
            $descriptor = Narrow::castString($row['COLUMN_NAME']) . ':' . Narrow::castString($row['COLUMN_TYPE'])
                . ':' . Narrow::castString($row['IS_NULLABLE']);
            $shape[Narrow::castString($row['TABLE_NAME'])][] = $descriptor;
        }

        // The query orders by TABLE_NAME (alphabetical: auth_refresh_grants
        // before auth_token_sessions) — the expectation mirrors that order so
        // the comparison stays strict (assertSame) on both keys and columns.
        self::assertSame([
            'auth_refresh_grants' => [
                // 068 (phlix-hub-edge-037): the hub's two refresh ledgers
                // now share ONE declared jti width — the VARCHAR(64) 047
                // gave auth_revoked_refresh_tokens. The server twin's 127
                // era keeps the narrower CHAR(32): a named divergence.
                'jti:varchar(64):NO',
                'session_id:char(36):NO',
                'consumed_at:timestamp:YES',
                'created_at:timestamp:NO',
                'expires_at:timestamp:YES',
            ],
            'auth_token_sessions' => [
                'id:char(36):NO',
                'user_id:char(36):NO',
                "status:enum('active','revoked'):NO",
                'revoke_reason:varchar(64):YES',
                'device_type:varchar(50):YES',
                'device_name:varchar(255):YES',
                'created_at:timestamp:NO',
                'last_used_at:timestamp:NO',
                'revoked_at:timestamp:YES',
            ],
        ], $shape);
    }

    public function testTheIndexAndCascadeInventoryMatchTheServerTwin(): void
    {
        /** @var mixed $indexes */
        $indexes = $this->db->query(
            'SELECT TABLE_NAME, INDEX_NAME FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (:t1, :t2) '
            . 'AND SEQ_IN_INDEX = 1 ORDER BY TABLE_NAME, INDEX_NAME',
            ['t1' => 'auth_token_sessions', 't2' => 'auth_refresh_grants'],
        );
        $indexes = Narrow::rows($indexes);
        self::assertSame(
            ['auth_refresh_grants:idx_arg_consumed', 'auth_refresh_grants:idx_arg_expires_at',
                'auth_refresh_grants:idx_arg_session',
                'auth_refresh_grants:PRIMARY',
                // 073 (hub-identity-012): the revoked-retention sweep gets a
                // (status, revoked_at) composite — a second named divergence
                // from the server twin's era, same class as 061's listing key
                // below. IdentityStoreIndexRealDbTest pins its behaviour.
                'auth_token_sessions:idx_ats_status_revoked',
                'auth_token_sessions:idx_ats_user_status',
                // 061 (phlix-hub-identity-018): the hub's session listing
                // carries one composite the server twin's era predates —
                // every SHARED fingerprint leg above still holds.
                // 068 (phlix-hub-edge-034): the hub ALSO drops 055's
                // standalone idx_ats_user — a strict left prefix of the
                // composite. The server twin's 127 era keeps its copy: a
                // named divergence. User-scoped reads ride the composites
                // (the EXPLAIN arms below convict this on the real engine).
                'auth_token_sessions:idx_ats_user_status_last', 'auth_token_sessions:PRIMARY'],
            array_map(
                static fn (array $r): string => Narrow::castString($r['TABLE_NAME']) . ':'
                    . Narrow::castString($r['INDEX_NAME']),
                $indexes,
            ),
        );

        /** @var mixed $fks */
        $fks = $this->db->query(
            'SELECT k.TABLE_NAME, k.REFERENCED_TABLE_NAME, d.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k '
            . 'JOIN information_schema.REFERENTIAL_CONSTRAINTS d '
            . 'ON d.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND d.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA '
            . 'WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME IN (:t1, :t2) ORDER BY k.TABLE_NAME',
            ['t1' => 'auth_token_sessions', 't2' => 'auth_refresh_grants'],
        );
        $fks = Narrow::rows($fks);
        self::assertSame([
            [
                'TABLE_NAME' => 'auth_refresh_grants',
                'REFERENCED_TABLE_NAME' => 'auth_token_sessions',
                'DELETE_RULE' => 'CASCADE',
            ],
            ['TABLE_NAME' => 'auth_token_sessions', 'REFERENCED_TABLE_NAME' => 'users', 'DELETE_RULE' => 'CASCADE'],
        ], array_map(static fn (array $r): array => [
            'TABLE_NAME' => $r['TABLE_NAME'],
            'REFERENCED_TABLE_NAME' => $r['REFERENCED_TABLE_NAME'],
            'DELETE_RULE' => $r['DELETE_RULE'],
        ], $fks));
    }

    public function testTheRunnerSkipsAlreadyRecordedMigrationsOnReplay(): void
    {
        // The harness migrated the schema once; a second full run must
        // execute NOTHING (empty list = every file ledger-recorded with a
        // matching checksum). This is the deploy-pod-restart idempotence.
        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();
        self::assertSame([], $executed);
    }

    public function testTheRawStatementsReExecuteAsNoOpsWithoutLosingRows(): void
    {
        $family = $this->store->createSession($this->seedUser('cp055raw'));
        self::assertSame(1, $this->countRows('auth_token_sessions'));

        $sql = (string) file_get_contents(self::migrationsDirectory() . '/055_auth_token_sessions.sql');
        $statements = preg_split('/;\s*\n/', $sql) ?: [];
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if (!str_contains($statement, 'CREATE TABLE')) {
                continue;
            }
            self::assertNotFalse($this->db->query($statement), 'raw re-execute must not throw: ' . $statement);
        }

        self::assertSame(1, $this->countRows('auth_token_sessions'));
        $stillThere = $this->store->isSessionActive($family);
        self::assertTrue($stillThere, 'the IF NOT EXISTS no-op must leave the live family intact');
    }

    // ------------------------------------------------------------------
    // Migration 068 (phlix-hub-edge-034/037) — both cleanup legs staged
    // and replayed on the real engine, from either schema era.
    // ------------------------------------------------------------------

    public function testMigration068WidensTheGrantLedgerJtiWithoutLosingTheMintShape(): void
    {
        $user = $this->seedUser('cp055widen');
        $family = $this->store->createSession($user);
        $jti = bin2hex(random_bytes(16));
        self::assertSame(32, strlen($jti), 'the JWT mint shape: 32 hex characters');
        $this->store->recordGrant($jti, $family);

        try {
            // Stage the pre-068 era: the ledger narrowed back to CHAR(32).
            $this->db->query('ALTER TABLE auth_refresh_grants MODIFY COLUMN jti CHAR(32) NOT NULL');
            self::assertSame(['char', 32], $this->jtiShape());
            $this->forget068();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::MIGRATION_068], $executed);
            self::assertSame(['varchar', 64], $this->jtiShape(), '068 widens to the width 047 declares');
            $survivor = $this->db->query(
                'SELECT jti FROM auth_refresh_grants WHERE jti = :j',
                ['j' => $jti],
            );
            $survivor = Narrow::rows($survivor);
            self::assertCount(1, $survivor);
            self::assertSame(
                $jti,
                Narrow::castString($survivor[0]['jti']),
                'the 32-hex value survives the widen byte-identical',
            );
        } finally {
            $this->ensure068Applied();
        }
    }

    public function testMigration068DropsTheRedundantStandaloneUserIndexAndReadsStillRangeTheComposite(): void
    {
        try {
            $this->db->query('ALTER TABLE auth_token_sessions ADD INDEX idx_ats_user (user_id)');
            self::assertContains(
                'idx_ats_user',
                $this->sessionIndexNames(),
                'the staged pre-068 era carries the standalone key',
            );
            $this->forget068();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::MIGRATION_068], $executed);
            self::assertNotContains('idx_ats_user', $this->sessionIndexNames(), '068 drops the standalone key');
            self::assertSame([], $this->userOnlyStandaloneIndexNames(), 'the guard shape finds nothing left to drop');

            foreach (
                [
                    "SELECT id FROM auth_token_sessions WHERE user_id = 'x' AND status = 'active'",
                    "DELETE FROM auth_token_sessions WHERE user_id = 'x' AND user_id NOT IN ('y')",
                ] as $sql
            ) {
                /** @var array<string, mixed>|false|null $plan */
                $plan = $this->db->row('EXPLAIN ' . $sql);
                self::assertIsArray($plan);
                $keys = $plan['possible_keys'] ?? '';
                self::assertContains(
                    'idx_ats_user_status',
                    explode(',', is_string($keys) ? $keys : ''),
                    $sql,
                );
            }
        } finally {
            $this->ensure068Applied();
        }
    }

    public function testMigration068StagingTheFullPreCleanupShapeKeepsEveryLiveFamilyRow(): void
    {
        $user = $this->seedUser('cp055arc');
        $family = $this->store->createSession($user);

        try {
            $this->db->query('ALTER TABLE auth_refresh_grants MODIFY COLUMN jti CHAR(32) NOT NULL');
            $this->db->query('ALTER TABLE auth_token_sessions ADD INDEX idx_ats_user (user_id)');
            $jti = 'jti-068arc-00000000000000000b7';
            $this->store->recordGrant($jti, $family);
            $this->forget068();

            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            self::assertSame([self::MIGRATION_068], $executed);
            self::assertTrue(
                $this->store->isSessionActive($family),
                'the live family rides through the cleanup untouched',
            );
            self::assertSame(['varchar', 64], $this->jtiShape());
            self::assertNotContains('idx_ats_user', $this->sessionIndexNames());
            self::assertTrue($this->grantExists($jti), 'the grant row survives both legs');
        } finally {
            $this->ensure068Applied();
        }
    }

    public function testMigration068ReplayOverTheHealthyShapeIsANoOpForBothLegs(): void
    {
        $user = $this->seedUser('cp055noop');
        $family = $this->store->createSession($user);
        $jti = 'jti-068noop-0000000000000000c3';
        $this->store->recordGrant($jti, $family);

        // Steady state: the full-chain migration already applied 068.
        self::assertNotContains('idx_ats_user', $this->sessionIndexNames());
        self::assertSame(['varchar', 64], $this->jtiShape());

        $this->forget068();
        try {
            $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();

            // Re-apply over the healthy shapes: both legs land on their
            // `SELECT 0` arms — the cleanup can be replayed onto an
            // already-clean chain without touching a single object.
            self::assertSame([self::MIGRATION_068], $executed);
            self::assertNotContains('idx_ats_user', $this->sessionIndexNames());
            self::assertSame(['varchar', 64], $this->jtiShape());
            self::assertTrue($this->store->isSessionActive($family));
            self::assertTrue($this->grantExists($jti));
        } finally {
            $this->ensure068Applied();
        }
    }

    // ------------------------------------------------------------------
    // Clock / grace
    // ------------------------------------------------------------------

    public function testTheGraceWindowIsComputedByTheDatabaseClock(): void
    {
        $user = $this->seedUser('cp055grace');
        $family = $this->store->createSession($user);
        $this->store->recordGrant('jti-fresh-000000000000000000aa', $family);

        // 2 s into a 10 s window: benign multi-tab race territory.
        $this->setConsumedAt($family, 'jti-fresh-000000000000000000aa', 2);
        $grant = $this->store->findGrant('jti-fresh-000000000000000000aa', self::GRACE_SECONDS);
        self::assertNotNull($grant);
        self::assertTrue($grant['consumed']);
        self::assertTrue($grant['withinGrace']);

        // 30 s in: outside by any reading of the constant — reuse territory.
        $this->setConsumedAt($family, 'jti-fresh-000000000000000000aa', 30);
        $grant = $this->store->findGrant('jti-fresh-000000000000000000aa', self::GRACE_SECONDS);
        self::assertNotNull($grant);
        self::assertTrue($grant['consumed']);
        self::assertFalse($grant['withinGrace']);
    }

    public function testConsumeThenReuseFlowsThroughTheRealRows(): void
    {
        $user = $this->seedUser('cp055reuse');
        $family = $this->store->createSession($user);
        $jti = 'jti-reuse-00000000000000000000bb';
        $this->store->recordGrant($jti, $family);

        // SRV-S16 twin: the consume is an ARBITER, not a fire-and-forget.
        // The first flip wins, the second consume of the same row loses,
        // and a jti this store never minted consumes nothing.
        self::assertTrue($this->store->markGrantConsumed($jti), 'the first consume flips the row');
        $first = $this->store->findGrant($jti, self::GRACE_SECONDS);
        self::assertNotNull($first);
        self::assertTrue($first['consumed']);
        self::assertTrue($first['withinGrace'], 'immediate replay is the race, not the theft');

        // A second consume attempt must NOT move the first stamp (the
        // UPDATE's consumed_at IS NULL guard, convicted on real rows) —
        // and it must ANSWER false, which is the hub's lost-race signal.
        $before = $this->consumedAtOf($jti);
        self::assertFalse($this->store->markGrantConsumed($jti), 'the second consume of the same jti LOSES');
        self::assertSame($before, $this->consumedAtOf($jti));
        self::assertFalse(
            $this->store->markGrantConsumed('jti-ghost-000000000000000000b1'),
            'an unknown jti consumes nothing',
        );

        // The adjudicator's kill arm, executed for real: family dies.
        $this->store->revokeSession($family, 'refresh_token_reuse');
        $after = $this->store->findGrant($jti, self::GRACE_SECONDS);
        self::assertNotNull($after);
        self::assertSame('revoked', $after['sessionStatus']);
        self::assertFalse($this->store->isSessionActive($family));
    }

    /**
     * SRV-S16 twin — the arbiter under REAL row contention: two connections,
     * one grant. The winner's flip holds the row lock inside its open
     * transaction (this is exactly the window the double-spend bug lived in:
     * the hub could not SEE the loser before this port). The loser queues on
     * the lock (convicted by the short innodb timeout firing), and once the
     * winner commits, the loser's flip answers FALSE against the consumed
     * row — exactly one true across the race. The rollback leg pins the
     * other half of the contract: an uncommitted winner never consumed
     * anything, and the next consume still wins.
     */
    public function testTwoConnectionsContendingForOneGrantProduceExactlyOneWinner(): void
    {
        $user = $this->seedUser('cp055race');
        $family = $this->store->createSession($user);

        $jti = 'jti-race-00000000000000000000f1';
        $this->store->recordGrant($jti, $family);

        $loser = new TokenSessionRepository($this->secondConnectionWithShortLockWait());

        self::assertTrue($this->db->beginTrans());
        try {
            self::assertTrue(
                $this->store->markGrantConsumed($jti),
                'the winner flips the row (answer true, transaction still open)',
            );

            $blocked = false;
            try {
                $loser->markGrantConsumed($jti);
            } catch (PDOException) {
                // Lock wait timeout on the loser's own connection: the
                // contention the arbiter exists for. (Measured vendor
                // contract: non-gone-away SQL errors throw; the winner's
                // transaction is a DIFFERENT connection and stays open.)
                $blocked = true;
            }
            self::assertTrue($blocked, 'the loser must queue behind the winner row lock');

            self::assertTrue($this->db->commitTrans());

            self::assertFalse(
                $loser->markGrantConsumed($jti),
                'after the winner commits, the loser sees the consumed row and LOSES',
            );
        } finally {
            // Safe no-op once committed; unwinds the lock on any red path.
            $this->db->rollBackTrans();
        }

        self::assertNotNull($this->consumedAtOf($jti), 'the winner stamp survived the race');

        // Rollback leg: an uncommitted flip is NOT a consumption.
        $jti2 = 'jti-rb2-00000000000000000000f2';
        $this->store->recordGrant($jti2, $family);
        self::assertTrue($this->db->beginTrans());
        try {
            self::assertTrue($this->store->markGrantConsumed($jti2));
        } finally {
            // Rolls back the uncommitted flip; no-op if it was committed.
            self::assertTrue($this->db->rollBackTrans());
        }
        self::assertTrue(
            $this->store->markGrantConsumed($jti2),
            'a rolled-back winner never consumed — the verdict is the committed row state',
        );
        self::assertFalse($this->store->markGrantConsumed($jti2), 'and the fresh consume is now spent');
    }

    // ------------------------------------------------------------------
    // Isolation / listing
    // ------------------------------------------------------------------

    public function testRevokingOneFamilyNeverTouchesAnotherFamilyOfTheSameUser(): void
    {
        $user = $this->seedUser('cp055isolate');
        $familyA = $this->store->createSession($user);
        $familyB = $this->store->createSession($user);
        $jtiB = 'jti-isolate-000000000000000000cc';
        $this->store->recordGrant($jtiB, $familyB);

        $this->store->revokeSession($familyA, 'logout');

        self::assertTrue($this->store->isSessionActive($familyB));
        $grant = $this->store->findGrant($jtiB, self::GRACE_SECONDS);
        self::assertNotNull($grant);
        self::assertSame('active', $grant['sessionStatus']);
        self::assertFalse($grant['consumed']);
        self::assertSame($familyB, $grant['sessionId']);
    }

    public function testActiveListingOrdersByLastUseAndPassesDeviceNullsThrough(): void
    {
        $user = $this->seedUser('cp055list');
        $older = $this->store->createSession($user);
        $newer = $this->store->createSession($user, 'tablet', null);

        $this->db->query(
            'UPDATE auth_token_sessions SET last_used_at = DATE_SUB(NOW(), INTERVAL 3600 SECOND) WHERE id = :id',
            ['id' => $older],
        );
        $this->store->touchSession($newer);

        $rows = $this->store->listActiveSessions($user);
        self::assertSame([$newer, $older], array_column($rows, 'id'), 'newest-used first, always');
        self::assertSame('tablet', $rows[0]['device_type']);
        self::assertNull($rows[0]['device_name']);
        self::assertNull($rows[1]['device_type']);

        // A revoked family leaves the list immediately (it is a live view).
        $this->store->revokeSession($newer, 'logout');
        self::assertSame([$older], array_column($this->store->listActiveSessions($user), 'id'));
    }

    // ------------------------------------------------------------------
    // D1a cure twin — listing ceiling + grants retention (2026-11-11)
    // ------------------------------------------------------------------

    public function testTheActiveListingIsBoundedAtTheCeilingDroppingTheOldest(): void
    {
        // Cure limb 2: the list is a live view for a device picker, not an
        // archive — 201 families must answer exactly the published ceiling
        // (200), newest-used first, with the oldest as the truncated tail.
        // Red at the parent: the unbounded query returns all 201.
        $user = $this->seedUser('cp055bound');
        $ids = [];
        for ($slot = 1; $slot <= 201; $slot++) {
            $id = $this->store->createSession($user);
            $ids[] = $id;
            $this->db->query(
                'UPDATE auth_token_sessions SET last_used_at = DATE_SUB(NOW(), INTERVAL :m MINUTE) WHERE id = :id',
                ['m' => $slot, 'id' => $id],
            );
        }

        $rows = $this->store->listActiveSessions($user);
        self::assertCount(200, $rows, 'the published ceiling is 200 rows');
        self::assertSame($ids[0], $rows[0]['id'], 'newest-used first, still');
        $listed = array_column($rows, 'id');
        self::assertNotContains($ids[200], $listed, 'the oldest family is the truncated one');
        self::assertContains($ids[199], $listed);
    }

    public function testMintingSweepsDeadGrantsAndKeepsEveryLiveSensor(): void
    {
        // Cure limb 1 (hub): write-time self-prune, exactly as the sibling
        // 047 registry does it. The row mix below IS the safety argument —
        // migrations/056 states why consumed_at is not the sweep key. Red at
        // the parent: nothing prunes, every dead row sits on.
        $user = $this->seedUser('cp055prune');
        $family = $this->store->createSession($user);

        // (1) stamped, expired one full grace beyond: dead weight, must leave.
        $dead = 'jti-dead-0000000000000000000a1';
        $this->insertGrantRow($dead, $family, 'DATE_SUB(NOW(), INTERVAL 3 DAY)', null, null);
        // (2) stamped, expired only an hour ago: inside the kept-for-86400
        //     grace — a clock-skewed mint must not lose its sensor early.
        $recent = 'jti-recent-000000000000000000a2';
        $hourAgo = 'DATE_SUB(NOW(), INTERVAL 1 HOUR)';
        $this->insertGrantRow($recent, $family, $hourAgo, null, null);
        // (3) consumed five days ago but its token still lives: THE PREMISE
        //     CONVICT — a consumed_at-keyed sweep would wrongly delete this.
        $sensor = 'jti-sensor-00000000000000000a3';
        $twoDays = 'DATE_ADD(NOW(), INTERVAL 2 DAY)';
        $fiveDaysAgo = 'DATE_SUB(NOW(), INTERVAL 5 DAY)';
        $this->insertGrantRow($sensor, $family, $twoDays, $fiveDaysAgo, null);
        // (4) pre-056 legacy shape: unstamped AND older than the grandfather
        //     horizon — collected by the conservative arm.
        $legacyOld = 'jti-legacy-00000000000000000a4';
        $this->insertGrantRow($legacyOld, $family, null, null, 'DATE_SUB(NOW(), INTERVAL 400 DAY)');
        // (5) unstamped but recent: grandfathered, stays.
        $legacyFresh = 'jti-legacy-00000000000000000a5';
        $this->insertGrantRow($legacyFresh, $family, null, null, 'DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        // (6) stamped live with an ancient created_at: only the precise arm
        //     judges it — age without expiry never collects a stamped row.
        $live = 'jti-live-0000000000000000000a6';
        $dayAhead = 'DATE_ADD(NOW(), INTERVAL 1 DAY)';
        $fourHundredDays = 'DATE_SUB(NOW(), INTERVAL 400 DAY)';
        $this->insertGrantRow($live, $family, $dayAhead, null, $fourHundredDays);

        $fresh = 'jti-fresh-00000000000000000a7';
        $horizon = time() + 604800;
        $this->store->recordGrant($fresh, $family, $horizon);

        self::assertFalse($this->grantExists($dead), 'expired beyond grace is pruned at the next mint');
        self::assertTrue($this->grantExists($recent), 'inside grace is kept');
        self::assertTrue(
            $this->grantExists($sensor),
            'a consumed row of a live token is the theft sensor — it survives',
        );
        self::assertFalse($this->grantExists($legacyOld), 'unstamped rows leave on the grandfather arm');
        self::assertTrue($this->grantExists($legacyFresh), 'recent unstamped rows are grandfathered');
        self::assertTrue($this->grantExists($live), 'stamped live rows are never collected by created_at');

        // The fresh mint itself is stamped (per-row expiry, not legacy shape).
        self::assertTrue($this->grantExists($fresh));
        self::assertSame($horizon, $this->unixExpiresOf($fresh));
    }

    // ------------------------------------------------------------------
    // Cascade + the primitive without a production call site
    // ------------------------------------------------------------------

    public function testDeletingTheUserCascadesFamiliesAndGrants(): void
    {
        // The hub's shipped nuclear edge: no watermark choke exists, so the
        // user-row CASCADE IS the kill-all path (register deviation table).
        $user = $this->seedUser('cp055cascade');
        $family = $this->store->createSession($user);
        $jti = 'jti-cascade-000000000000000000dd';
        $this->store->recordGrant($jti, $family);

        $this->db->query('DELETE FROM users WHERE id = :id', ['id' => $user]);

        self::assertSame(0, $this->countRows('auth_token_sessions'));
        self::assertSame(0, $this->countRows('auth_refresh_grants'));
    }

    public function testDeletingAFamilyCascadesItsGrants(): void
    {
        $user = $this->seedUser('cp055famdelete');
        $family = $this->store->createSession($user);
        $this->store->recordGrant('jti-famdel-000000000000000000ee', $family);

        $this->db->query('DELETE FROM auth_token_sessions WHERE id = :id', ['id' => $family]);
        self::assertSame(0, $this->countRows('auth_refresh_grants'));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * A SECOND real connection to the same schema with a one-second InnoDB
     * lock-wait: the contention probe for the arbiter race above. Deliberate
     * mirror of the harness's own connection parameters.
     */
    private function secondConnectionWithShortLockWait(): Connection
    {
        $db = new Connection(
            (string) getenv('HUB_TEST_DB_HOST'),
            (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            (string) (getenv('HUB_TEST_DB_USER') ?: 'root'),
            (string) (getenv('HUB_TEST_DB_PASSWORD') ?: ''),
            (string) getenv('HUB_TEST_DB_NAME'),
        );
        $db->query('SET SESSION innodb_lock_wait_timeout = 1');

        return $db;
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

    /** Move a grant's consumption stamp into the past ON THE DB CLOCK. */
    private function setConsumedAt(string $family, string $jti, int $secondsAgo): void
    {
        $this->db->query(
            'UPDATE auth_refresh_grants SET consumed_at = DATE_SUB(NOW(), INTERVAL :s SECOND) '
            . 'WHERE jti = :jti AND session_id = :sid',
            ['s' => $secondsAgo, 'jti' => $jti, 'sid' => $family],
        );
    }

    private function consumedAtOf(string $jti): ?string
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT consumed_at FROM auth_refresh_grants WHERE jti = :jti', ['jti' => $jti]);
        $rows = Narrow::rows($rows);
        self::assertCount(1, $rows);

        return $rows[0]['consumed_at'] === null ? null : Narrow::castString($rows[0]['consumed_at']);
    }

    /**
     * Raw backdated grant insert — bypasses the repository on purpose: the
     * sweep is about row history the API can no longer mint (pre-056 shapes,
     * aged expiries). The time expressions are CODE LITERALS, the same law
     * the repository states for the INTERVAL interpolation; identity values
     * stay bound.
     *
     * @param string      $jti          32-hex-shaped fixture id (the JWT mint shape).
     * @param string      $family       Owning session id (FK-live by caller).
     * @param string|null $expiresExpr  SQL expression for expires_at, or NULL literal.
     * @param string|null $consumedExpr SQL expression for consumed_at, or NULL literal.
     * @param string|null $createdExpr  SQL expression for created_at, default NOW().
     */
    private function insertGrantRow(
        string $jti,
        string $family,
        ?string $expiresExpr,
        ?string $consumedExpr,
        ?string $createdExpr,
    ): void {
        $this->db->query(
            'INSERT INTO auth_refresh_grants (jti, session_id, consumed_at, created_at, expires_at)'
            . ' VALUES (:jti, :sid, ' . ($consumedExpr ?? 'NULL') . ', '
            . ($createdExpr ?? 'NOW()') . ', ' . ($expiresExpr ?? 'NULL') . ')',
            ['jti' => $jti, 'sid' => $family],
        );
    }

    private function grantExists(string $jti): bool
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM auth_refresh_grants WHERE jti = :jti', ['jti' => $jti]);
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']) > 0;
    }

    /** expires_at read back as a UNIX stamp (both directions on the DB clock). */
    private function unixExpiresOf(string $jti): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT UNIX_TIMESTAMP(expires_at) AS x FROM auth_refresh_grants WHERE jti = :jti',
            ['jti' => $jti],
        );
        $rows = Narrow::rows($rows);
        self::assertCount(1, $rows);
        $raw = $rows[0]['x'] ?? null;

        return is_numeric($raw) ? (int) $raw : 0;
    }

    private function countRows(string $table): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT COUNT(*) AS c FROM ' . $table);
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    /** Erase 068's ledger row so the runner treats it as never applied. */
    private function forget068(): void
    {
        $this->db->query(
            'DELETE FROM `' . MigrationRunner::TRACKING_TABLE . '` WHERE filename = :f',
            ['f' => self::MIGRATION_068],
        );
    }

    /**
     * Red-path restore: forget + re-run puts the schema back on the post-068
     * census shape from EITHER staged era (both legs are shape-guarded, so a
     * healthy chain re-applies through the no-op arms) and leaves 068
     * recorded with its true checksum for every later test in the file.
     */
    private function ensure068Applied(): void
    {
        $this->forget068();
        $executed = (new MigrationRunner($this->db, self::migrationsDirectory()))->run();
        self::assertSame(
            [self::MIGRATION_068],
            $executed,
            'the guard legs re-apply clean from either staged shape',
        );
    }

    /**
     * Declared shape of auth_refresh_grants.jti: [DATA_TYPE, length].
     *
     * @return array{0:string,1:int}
     */
    private function jtiShape(): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auth_refresh_grants'"
                . " AND COLUMN_NAME = 'jti'"
        );
        $rows = Narrow::rows($rows);
        self::assertCount(1, $rows);

        return [
            Narrow::castString($rows[0]['DATA_TYPE']),
            Narrow::castInt($rows[0]['CHARACTER_MAXIMUM_LENGTH']),
        ];
    }

    /**
     * @return list<string>
     */
    private function sessionIndexNames(): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auth_token_sessions'"
                . ' AND SEQ_IN_INDEX = 1 ORDER BY INDEX_NAME'
        );
        $rows = Narrow::rows($rows);

        return array_values(array_map(static fn (array $r): string => Narrow::castString($r['INDEX_NAME']), $rows));
    }

    /**
     * Indexes matching 068's own guard predicate: a non-unique,
     * single-column (user_id) key, under whatever name a chain carries it.
     *
     * @return list<string>
     */
    private function userOnlyStandaloneIndexNames(): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auth_token_sessions'"
                . ' AND NON_UNIQUE = 1 GROUP BY INDEX_NAME'
                . " HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'user_id'"
        );
        $rows = Narrow::rows($rows);

        return array_values(array_map(static fn (array $r): string => Narrow::castString($r['INDEX_NAME']), $rows));
    }
}
