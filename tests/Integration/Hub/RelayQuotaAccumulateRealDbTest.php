<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use Phlix\Shared\Database\UpsertSyntax;
use PHPUnit\Framework\Attributes\Group;

/**
 * Real-MySQL integration test for the quota ACCUMULATE-ON-CONFLICT upsert
 * (phlix-hub__tunnel::S-tunnel-018).
 *
 * Proves {@see RelaySessionManager::recordUserBandwidth()} SUMS bytes_in /
 * bytes_out into the single (user_id, period_start) rollup row migration 035
 * keys — never replaces the stored totals and never strands a second row.
 *
 * The three failure modes this case is built to catch:
 *  - UpsertSyntax::adapt() regressing to a plain INSERT (e.g. the
 *    ON DUPLICATE KEY UPDATE clause dropped by a future rewrite): the second
 *    call then dies on the 035 PRIMARY KEY with errno 1062 — the test errors.
 *  - the clause surviving but REPLACING instead of summing
 *    (`bytes_in = new_row.bytes_in` instead of `bytes_in = relay_user_quotas.bytes_in + new_row.bytes_in`):
 *    the sums below read back the last call's value — the assertions go red.
 *  - the 035 PK shape drifting (period_start dropped from PRIMARY KEY, or the
 *    composite replaced by a surrogate): the conflict that drives accumulation
 *    disappears — the row-count and cross-period assertions fail, and
 *    {@see self::testPrimaryKeyShapeIsTheCompositeUserPeriodKey()} names the
 *    drift directly.
 *
 * Runs against the REAL schema produced by the whole migration chain (035
 * plus the 038/042 columns plus the 063 FK relay_user_quotas.user_id ->
 * users(id)), via the shared {@see RealDatabaseTestCase} harness. Gated on
 * the HUB_TEST_DB_* environment like every other real-database case; the CI
 * phpunit job provides them.
 *
 * Required env vars: `HUB_TEST_DB_HOST`, `HUB_TEST_DB_PORT`, `HUB_TEST_DB_USER`,
 * `HUB_TEST_DB_PASSWORD`, `HUB_TEST_DB_NAME`. The named database **must already
 * exist** and the user must hold full privileges on it — every table is dropped
 * and re-applied as the harness sees fit.
 *
 * @package Phlix\Hub\Tests\Integration\Hub
 */
#[Group('integration')]
final class RelayQuotaAccumulateRealDbTest extends RealDatabaseTestCase
{
    private RelaySessionManager $manager;

    /**
     * First day of the calendar month the SERVER's clock is in — the period the
     * manager writes. Read through the connection under test, NOT recomputed
     * with PHP date('Y-m-01'): the manager derives `period_start` from MySQL's
     * CURRENT_DATE (S-tunnel-028, hub-tunnel-044), so a host-clock expectation
     * here would go red for the hours at each month edge where the host
     * timezone trails the server's — the very skew the fix removes.
     */
    private string $periodStart;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Mirror what PhlixMySQLConnection::connect() does in production: probe
        // the LIVE server version so UpsertSyntax::adapt() renders the upsert in
        // the flavor the engine that will actually run it understands. The raw
        // Workerman connection this harness hands the manager never detects on
        // its own, so without this the test would silently pin only the default
        // (MySQL row-alias) flavor.
        UpsertSyntax::detect($this->liveServerVersion());

        $this->periodStart = $this->dbClockPeriodStart();
        $logger = $this->createMock(StructuredLogger::class);
        $this->manager = new RelaySessionManager($this->db, $logger);
    }

    public function testDoubleCallSumsBytesIntoTheSinglePeriodRow(): void
    {
        $userId = $this->seedUser('quota-accum');

        $this->manager->recordUserBandwidth($userId, 1_000, 200);
        $this->manager->recordUserBandwidth($userId, 1_000, 200);

        $row = $this->manager->getUserBandwidth($userId);
        self::assertNotNull($row, 'the first call must create the period row');
        // SUMMED, not replaced: replace semantics would read back 1_000 / 200.
        self::assertSame(2_000, $row['bytes_in']);
        self::assertSame(400, $row['bytes_out']);

        // Exactly ONE row for (user, period). A plain INSERT would already have
        // thrown errno 1062 against the 035 PK on the second call; a PK shape
        // that no longer covers the conflict columns would let a second row
        // land and this count would read 2.
        self::assertSame(1, $this->quotaRowCount($userId, $this->periodStart));

        // A third call keeps accumulating on the SAME row.
        $this->manager->recordUserBandwidth($userId, 2_500, 100);

        $row = $this->manager->getUserBandwidth($userId);
        self::assertNotNull($row);
        self::assertSame(4_500, $row['bytes_in']);
        self::assertSame(500, $row['bytes_out']);
        self::assertSame(1, $this->quotaRowCount($userId, $this->periodStart));
    }

    public function testAccumulationIsScopedToThePeriodKey(): void
    {
        // Two periods for one user: each upsert must conflict ONLY with its own
        // (user_id, period_start) row. If period_start ever drifts out of the
        // PK, the calls below collide with the seeded prior-period row and
        // these numbers can no longer both hold.
        $userId = $this->seedUser('quota-periods');
        $prevEpoch = strtotime($this->periodStart . ' -1 month');
        self::assertIsInt($prevEpoch, 'period anchor must be parseable');
        $prevPeriod = date('Y-m-01', $prevEpoch);
        self::assertNotSame($this->periodStart, $prevPeriod, 'period anchor must move');

        $this->manager->recordUserBandwidth($userId, 700, 70);

        // Seed the PREVIOUS period directly (the manager only ever writes "now").
        $this->db->query(
            'INSERT INTO relay_user_quotas (user_id, period_start, bytes_in, bytes_out)'
            . ' VALUES (:user_id, :period_start, :bytes_in, :bytes_out)',
            [
                'user_id' => $userId,
                'period_start' => $prevPeriod,
                'bytes_in' => 111,
                'bytes_out' => 11,
            ],
        );

        $this->manager->recordUserBandwidth($userId, 300, 30);

        $row = $this->manager->getUserBandwidth($userId);
        self::assertNotNull($row);
        self::assertSame(1_000, $row['bytes_in'], 'the current period sums only its own calls');
        self::assertSame(100, $row['bytes_out']);

        // The prior-period row coexists, untouched.
        self::assertSame(1, $this->quotaRowCount($userId, $prevPeriod));
        self::assertSame(1, $this->quotaRowCount($userId, $this->periodStart));
        $prev = $this->rawPeriodRow($userId, $prevPeriod);
        self::assertSame(111, $prev['bytes_in'], 'the prior period must not absorb current usage');
        self::assertSame(11, $prev['bytes_out']);
    }

    public function testPrimaryKeyShapeIsTheCompositeUserPeriodKey(): void
    {
        // Direct pin of the 035 PK shape. The accumulate-on-conflict law the
        // two behavioural tests prove holds ONLY while PRIMARY KEY is exactly
        // (user_id, period_start) in that order — so name the drift here rather
        // than leaving it to surface as a mystery double-row elsewhere.
        $rows = $this->db->query(
            'SELECT COLUMN_NAME, SEQ_IN_INDEX FROM information_schema.STATISTICS'
            . ' WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table AND INDEX_NAME = :idx'
            . ' ORDER BY SEQ_IN_INDEX ASC',
            [
                'schema' => self::testDatabaseName(),
                'table' => 'relay_user_quotas',
                'idx' => 'PRIMARY',
            ],
        );

        self::assertIsArray($rows);
        $cols = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $cell = $row['COLUMN_NAME'] ?? null;
            $cols[] = is_string($cell) ? $cell : '';
        }

        self::assertSame(
            ['user_id', 'period_start'],
            $cols,
            'migration 035 defines PRIMARY KEY (user_id, period_start); the quota'
            . ' upsert accumulates BECAUSE of that conflict key — a drift here'
            . ' silently turns recordUserBandwidth() into a second-row INSERT.',
        );
    }

    /**
     * `SELECT VERSION()` of the server the harness is connected to, mirroring
     * the production flavor probe in PhlixMySQLConnection::connect().
     */
    private function liveServerVersion(): string
    {
        $rows = $this->db->query('SELECT VERSION()');
        if (!is_array($rows) || $rows === [] || !is_array($rows[0])) {
            self::fail('SELECT VERSION() returned no rows — cannot detect the server flavor.');
        }

        /** @var mixed $version */
        $version = reset($rows[0]);

        return is_string($version) ? $version : '';
    }

    /**
     * The DB-clock month boundary — the same DATE_FORMAT(CURRENT_DATE,
     * '%Y-%m-01') expression {@see RelaySessionManager} embeds in every quota
     * statement, read through this connection.
     */
    private function dbClockPeriodStart(): string
    {
        $rows = $this->db->query("SELECT DATE_FORMAT(CURRENT_DATE, '%Y-%m-01') AS period_start");
        self::assertIsArray($rows);
        self::assertNotEmpty($rows, 'the DB-clock boundary read returned nothing');
        $first = $rows[0];
        self::assertIsArray($first);
        $value = $first['period_start'] ?? null;
        self::assertIsString($value, 'the DB-clock boundary must be a string');

        return $value;
    }

    /**
     * Seed the parent `users` row the 063 FK requires; returns the user id.
     */
    private function seedUser(string $label): string
    {
        $userId = substr(md5($label . ':' . microtime(true) . ':' . mt_rand()), 0, 32);
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash)'
            . ' VALUES (:id, :username, :email, :pwd)',
            [
                'id' => $userId,
                'username' => $label . '-' . $userId,
                'email' => $label . '-' . $userId . '@example.com',
                'pwd' => password_hash('irrelevant', PASSWORD_ARGON2ID),
            ],
        );

        return $userId;
    }

    private function quotaRowCount(string $userId, string $periodStart): int
    {
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM relay_user_quotas'
            . ' WHERE user_id = :user_id AND period_start = :period_start',
            ['user_id' => $userId, 'period_start' => $periodStart],
        );
        if (!is_array($rows) || $rows === [] || !is_array($rows[0])) {
            return 0;
        }
        $c = $rows[0]['c'] ?? null;

        return is_numeric($c) ? (int) $c : 0;
    }

    /**
     * Raw bytes_in/bytes_out of one (user, period) row, read straight from the
     * table (bypassing the manager, so the manager's own period clock can
     * never mask what the database actually holds).
     *
     * @return array{bytes_in: int, bytes_out: int}
     */
    private function rawPeriodRow(string $userId, string $periodStart): array
    {
        $rows = $this->db->query(
            'SELECT bytes_in, bytes_out FROM relay_user_quotas'
            . ' WHERE user_id = :user_id AND period_start = :period_start',
            ['user_id' => $userId, 'period_start' => $periodStart],
        );
        self::assertIsArray($rows);
        self::assertCount(1, $rows, 'exactly one rollup row per (user, period)');
        $row = $rows[0];
        self::assertIsArray($row);

        return [
            'bytes_in' => is_numeric($row['bytes_in'] ?? null) ? (int) $row['bytes_in'] : -1,
            'bytes_out' => is_numeric($row['bytes_out'] ?? null) ? (int) $row['bytes_out'] : -1,
        ];
    }
}
