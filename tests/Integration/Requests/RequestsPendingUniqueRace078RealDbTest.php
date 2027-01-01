<?php

/**
 * Migration 078 (requests pending-dedup UNIQUE) against a real MySQL database.
 *
 * Finding phlix-hub-edge-037: the M-HUB-23 dedup probe is a check-then-act,
 * so two concurrent same-target submits by one member could both miss it and
 * both INSERT — twin `pending` rows for one request. Migration
 * 078_requests_pending_unique moves the law into the schema (a UNIQUE over a
 * pending-only generated column) and createRequest() answers the loser's 1062
 * with PendingDuplicateException carrying the winner, so the controller
 * echoes the 200 "already pending" frame instead of landing a twin.
 *
 * This file is the acceptance evidence: every leg runs against the REAL
 * InnoDB through the REAL manager — the twin INSERT is genuinely refused and
 * genuinely surfaces the winner (no mock can prove a UNIQUE), the two-
 * connection leg reproduces the race itself (an uncommitted winner makes the
 * rival BLOCK, which is the window the constraint closes), and the guarded
 * statements replay clean — twice over — including the retirement arm
 * paying down pre-migration twins on a hand-rolled old-shape schema.
 *
 * Phlix hub test: Requests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Requests;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Requests\PendingDuplicateException;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use Phlix\Shared\Arr\ArrClientFactory;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Throwable;
use Workerman\MySQL\Connection;

use function file_get_contents;
use function password_hash;
use function preg_split;
use function trim;

#[Group('integration')]
final class RequestsPendingUniqueRace078RealDbTest extends RealDatabaseTestCase
{
    /** Holder of the racing winner in the two-connection leg; rolled back on tearDown. */
    private ?Connection $holder = null;

    /** The real manager wired to the harness connection — the production write path. */
    private RequestManager $manager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $logger = new StructuredLogger('test', [
            'handlers' => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            'processors' => [],
        ]);

        // autoApproveResolver null: the queue stays exactly as createRequest
        // wrote it — the approval machinery is S-edge-030's neighbour, not
        // its subject.
        $this->manager = new RequestManager($this->db, new ArrClientFactory([]), $logger);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // A red mid-race must not strand the holder's open transaction — the
        // harness's DELETE-FROM reset would hang on its row locks (the
        // FirstAdminElection precedent, same reason).
        if ($this->holder !== null) {
            try {
                $this->holder->rollBackTrans();
            } catch (Throwable) {
                // Already committed or the connection died: nothing to unwind.
            }
            $this->holder = null;
        }

        parent::tearDown();
    }

    /**
     * The chain apply must leave the exact 078 shape: the virtual generated
     * column and a UNIQUE over that one column, nothing else.
     */
    public function testTheGeneratedColumnAndUniqueKeyArriveWithTheMigrationChain(): void
    {
        /** @var mixed $columns */
        $columns = $this->db->query(
            'SELECT DATA_TYPE, IS_NULLABLE, EXTRA FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => 'requests', 'column' => 'pending_dedup_key'],
        );
        $columnRows = Narrow::rows($columns);
        self::assertCount(1, $columnRows, 'the generated column must exist after the chain');
        self::assertSame('varchar', Narrow::castString($columnRows[0]['DATA_TYPE']));
        self::assertSame(
            'YES',
            Narrow::castString($columnRows[0]['IS_NULLABLE']),
            'non-pending rows compute NULL and share it',
        );
        self::assertSame('VIRTUAL GENERATED', Narrow::castString($columnRows[0]['EXTRA']));

        /** @var mixed $indexes */
        $indexes = $this->db->query(
            'SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) AS cols'
            . ' FROM information_schema.STATISTICS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
            . ' GROUP BY INDEX_NAME, NON_UNIQUE',
            ['table' => 'requests'],
        );
        $shapes = [];
        foreach (Narrow::rows($indexes) as $row) {
            $shapes[] = Narrow::castString($row['INDEX_NAME']) . ':' . Narrow::castString($row['NON_UNIQUE']);
        }
        self::assertContains('uk_requests_pending_dedup:0', $shapes, 'the UNIQUE must exist over the dedup key');

        /** @var mixed $ukCols */
        $ukCols = $this->db->query(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index',
            ['table' => 'requests', 'index' => 'uk_requests_pending_dedup'],
        );
        $ukColumns = [];
        foreach (Narrow::rows($ukCols) as $row) {
            $ukColumns[] = Narrow::castString($row['COLUMN_NAME']);
        }
        self::assertSame(['pending_dedup_key'], $ukColumns, 'the UNIQUE spans exactly the generated column');
    }

    /**
     * The acceptance leg proper: two same-target submits through the real
     * manager — the second INSERT is refused by InnoDB and the loser gets the
     * winner row back through PendingDuplicateException. No twin pending
     * rows exist afterwards; a mock cannot prove any of that.
     */
    public function testSecondSameTargetSubmitSurfacesTheWinnerAndNoTwinLands(): void
    {
        $user = $this->seedUser('e030dup');

        $first = $this->manager->createRequest($user, 'movie', 9001, 'Race Movie', 'https://poster.test/a.jpg');

        try {
            $this->manager->createRequest($user, 'movie', 9001, 'Race Movie (retyped)', 'https://poster.test/b.jpg');
            self::fail('the second same-target submit must lose to the pending-dedup UNIQUE');
        } catch (PendingDuplicateException $race) {
            // The loser is handed the WINNER — same id, same title, same
            // poster — not its own never-created row: this is the exact
            // payload the controller echoes as the 200 frame.
            self::assertSame($first['id'], $race->request['id']);
            self::assertSame('Race Movie', $race->request['title']);
            self::assertSame('https://poster.test/a.jpg', $race->request['poster_url']);
            self::assertSame('pending', $race->request['status']);
        }

        self::assertSame(1, $this->manager->countPendingForUser($user), 'exactly one pending row survived the race');
    }

    /**
     * The constraint must refuse duplicates and ONLY duplicates: different
     * tmdb ids, different types and different season/episode coordinates all
     * coexist as pending, and the same tuple re-lands once the first row left
     * `pending` (the NULL-sharing arm — a member may re-request after
     * release; pinning this is what stops a future "just UNIQUE the tuple"
     * shortcut from shipping).
     */
    public function testDistinctCoordinatesAndNonPendingTwinsCoexist(): void
    {
        $user = $this->seedUser('e030coexist');

        $movie = $this->manager->createRequest($user, 'movie', 9001, 'Movie', null);
        $otherTmdb = $this->manager->createRequest($user, 'movie', 9002, 'Other Movie', null);
        $season1 = $this->manager->createRequest($user, 'series', 9001, 'Series S1', null, 1, null);
        $seasonNull = $this->manager->createRequest($user, 'series', 9001, 'Series whole', null, null, null);

        self::assertNotSame($movie['id'], $otherTmdb['id']);
        self::assertNotSame(
            $season1['id'],
            $seasonNull['id'],
            'season 1 and season NULL are distinct coordinates, not sentinel collisions',
        );

        // The movie row leaves `pending` (approved): its dedup key computes
        // NULL and the tuple is free again for the next honest request.
        $this->db->query(
            'UPDATE requests SET status = :status WHERE id = :id',
            ['status' => 'approved', 'id' => $movie['id']],
        );
        $reRequest = $this->manager->createRequest($user, 'movie', 9001, 'Movie', null);
        self::assertNotSame($movie['id'], $reRequest['id'], 'a re-request after approval is a new pending row');

        self::assertSame(4, $this->manager->countPendingForUser($user));
    }

    /**
     * The race itself, driven LIVE: winner A holds an uncommitted pending
     * INSERT; rival B's same-target INSERT must BLOCK on A's index entry
     * (1205 on the one-second probe timeout) — that blocking window is
     * exactly where pre-078 twins used to land. After A commits, B's retry
     * loses to the committed row through PendingDuplicateException, and the
     * settled truth is one pending row naming A.
     */
    public function testRivalBlocksOnUncommittedWinnerAndThenLosesToTheCommittedRow(): void
    {
        $user = $this->seedUser('e030race');
        $winnerId = Ids::uuidV4();

        $this->holder = $this->secondConnection();
        $this->holder->beginTrans();
        $this->holder->query(
            "INSERT INTO requests (id, user_id, type, tmdb_id, title, status)
             VALUES (:id, :user_id, 'movie', 9003, 'Uncommitted Winner', 'pending')",
            ['id' => $winnerId, 'user_id' => $user],
        );

        // Sync probe on B's own session: the rival must NOT wait A out.
        $this->db->query('SET SESSION innodb_lock_wait_timeout = 1');

        $blocked = false;
        try {
            $this->manager->createRequest($user, 'movie', 9003, 'Rival Submit', null);
        } catch (PDOException $e) {
            // Same conviction shape as FirstAdminElection: assert the type
            // AND the reason, so a different failure mode can never satisfy
            // this leg. 1205 is not a duplicate-key code, so createRequest's
            // race arm must have rethrown it untouched.
            $blocked = str_contains($e->getMessage(), 'Lock wait timeout')
                || str_contains($e->getMessage(), '1205');
        }
        self::assertTrue($blocked, "rival's INSERT must block on the uncommitted winner and surface 1205");
        self::assertSame(
            0,
            $this->countPendingFor($user, 9003),
            'the blocked rival persisted no row of its own',
        );

        $this->holder->commitTrans();

        // B retries against the committed truth: the UNIQUE refuses
        // immediately and the manager hands back A's row — the outcome the
        // controller answers with the 200 echo.
        try {
            $this->manager->createRequest($user, 'movie', 9003, 'Rival Retry', null);
            self::fail('the post-commit rival must lose to the committed pending row');
        } catch (PendingDuplicateException $race) {
            self::assertSame($winnerId, $race->request['id'], 'the committed winner is the row the loser echoes');
        }

        self::assertSame(1, $this->countPendingFor($user, 9003), 'one pending row per target is the settled state');
    }

    /**
     * Re-applying the raw 078 statements on an already migrated database is
     * a no-op — twice over — and existing rows survive untouched (the
     * guarded-arm contract 059/064/067/070 keep, pinned for this file).
     */
    public function testTheRawStatementsReExecuteIdempotentlyWithoutLosingRows(): void
    {
        $user = $this->seedUser('e030replay');
        $this->manager->createRequest($user, 'movie', 9004, 'Replay Movie', null);

        $this->replayRaw078();
        $this->replayRaw078();

        self::assertSame(1, $this->manager->countPendingForUser($user), 'replay must not disturb existing rows');
    }

    /**
     * The retirement arm against the scenario it exists for: a database
     * that still carries pending twins when 078 first runs (the documented
     * race, already live). The schema is rolled back to its pre-078 shape by
     * hand, twins are seeded, and the raw file runs fresh — the retirement
     * UPDATE must pay the twins down BEFORE the CREATE UNIQUE, keeping the
     * oldest row, or the ALTER would die 1062 and abort the whole chain
     * (MigrationRunner never replays 1062 inside a migration).
     */
    public function testTheRetirementArmPaysDownLiveTwinsBeforeTheUniqueLands(): void
    {
        $user = $this->seedUser('e030retire');

        $this->db->query('ALTER TABLE requests DROP INDEX uk_requests_pending_dedup');
        $this->db->query('ALTER TABLE requests DROP COLUMN pending_dedup_key');

        $this->db->query(
            "INSERT INTO requests (id, user_id, type, tmdb_id, title, status, created_at)
             VALUES ('e030-older', :u1, 'movie', 9005, 'Older Twin', 'pending', '2020-01-01 00:00:00')",
            ['u1' => $user],
        );
        $this->db->query(
            "INSERT INTO requests (id, user_id, type, tmdb_id, title, status, created_at)
             VALUES ('e030-younger', :u2, 'movie', 9005, 'Younger Twin', 'pending', '2020-01-02 00:00:00')",
            ['u2' => $user],
        );

        $this->replayRaw078();

        $older = $this->requestRow('e030-older');
        $younger = $this->requestRow('e030-younger');

        self::assertSame(
            'pending',
            $older['status'],
            'the oldest twin keeps its queue slot — it is the row the app would have echoed',
        );
        self::assertSame(
            'rejected',
            $younger['status'],
            'the younger twin is retired, not deleted: the audit fact stays visible',
        );
        self::assertSame(
            'pending duplicate retired by migration 078 (oldest kept)',
            $younger['rejection_reason'],
        );

        // The unique landed over the now twin-free table — and refuses a new
        // submit for the retired twin's tuple, proving the paydown was real.
        try {
            $this->manager->createRequest($user, 'movie', 9005, 'Post-Retirement Submit', null);
            self::fail('the retired tuple is occupied by the kept row');
        } catch (PendingDuplicateException $race) {
            self::assertSame('e030-older', $race->request['id']);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Execute every raw 078 statement against the live schema, exactly as
     * the 067 replay idiom does — the guard family must degrade to its
     * no-op on a healthy shape and to its real arm on a hand-patched one.
     */
    private function replayRaw078(): void
    {
        $sql = (string) file_get_contents(self::migrationsDirectory() . '/078_requests_pending_unique.sql');
        $statements = preg_split('/;\s*\n/', $sql) ?: [];

        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }

            self::assertNotFalse(
                $this->db->query($statement),
                'raw 078 statement must not throw: ' . $statement,
            );
        }
    }

    /**
     * A SECOND real connection to the same schema: the uncommitted winner in
     * the race leg. Deliberate mirror of the harness's own connection
     * parameters (the 055/047 twin idiom).
     */
    private function secondConnection(): Connection
    {
        return new Connection(
            (string) getenv('HUB_TEST_DB_HOST'),
            (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            (string) getenv('HUB_TEST_DB_USER') ?: 'root',
            (string) getenv('HUB_TEST_DB_PASSWORD') ?: '',
            (string) getenv('HUB_TEST_DB_NAME'),
        );
    }

    private function seedUser(string $username): string
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin)
             VALUES (:id, :username, :email, :password_hash, :display_name, 0)',
            [
                'id' => $id,
                'username' => $username,
                'email' => $username . '@example.test',
                'password_hash' => password_hash('Str0ng-Passw0rd!', PASSWORD_ARGON2ID),
                'display_name' => $username,
            ],
        );

        return $id;
    }

    private function countPendingFor(string $userId, int $tmdbId): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            "SELECT COUNT(*) AS c FROM requests
              WHERE user_id = :uid AND tmdb_id = :tmdb AND status = 'pending'",
            ['uid' => $userId, 'tmdb' => $tmdbId],
        );
        $rows = Narrow::rows($rows);

        return Narrow::castInt($rows[0]['c']);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function requestRow(string $requestId): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, status, rejection_reason FROM requests WHERE id = :id',
            ['id' => $requestId],
        );

        $rows = Narrow::rows($rows);
        self::assertArrayHasKey(0, $rows, 'the seeded request row must exist: ' . $requestId);

        return $rows[0];
    }
}
