<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\RateLimit;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\DbRateLimiter;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Behaviour tests for {@see DbRateLimiter} — the shared, DB-backed login
 * limiter (HB-4.6 Option B, table `login_rate_limit`, migration 040).
 *
 * The DB is driven by a behavioural fake ({@see makeFakeDb()}) that models the
 * `login_rate_limit` table semantics from the SQL keywords, so the tests prove
 * the FULL hit/peek/reset/window-expiry behaviour matches the in-memory
 * {@see \Phlix\Hub\Common\RateLimit\RateLimiter} — not just query-string shape.
 * Time is driven by an injected clock so windows advance with no real sleeps.
 * Repository-style DB classes in this repo are unit-tested against a mock
 * {@see Connection} (the coroutine-safety of the socket lives in and is tested
 * on {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection}, not here).
 */
final class DbRateLimiterTest extends TestCase
{
    use LoggerFactoryIsolation;

    /**
     * Radix of the read-through pack the upsert's insert-id carries (2^32) —
     * mirrors {@see DbRateLimiter}'s private PACK_BASE. Duplicated as a literal
     * on purpose: a test that reads the production constant it is meant to
     * audit cannot catch the constant itself being wrong.
     */
    private const int PACK_BASE = 4294967296;

    /** The read-through leg {@see DbRateLimiter}'s upsert must carry verbatim. */
    private const string READ_THROUGH_LEG =
        ', attempts = LAST_INSERT_ID(attempts * 4294967296 + reset_at) DIV 4294967296';

    /**
     * @var list<array{sql: string, params: array<string, mixed>}> Captured queries.
     */
    private array $log = [];

    /**
     * @var array<string, array{attempts: int, reset_at: int}> In-memory table.
     */
    private array $table = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->log = [];
        $this->table = [];
    }

    public function testHitInsertsFreshWindowAtOne(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $state = $limiter->hit('auth:login:1.2.3.4');

        self::assertSame(1, $state->count);
        self::assertSame(4, $state->remaining);
        self::assertFalse($state->limited);
        self::assertSame(5, $state->limit);
        self::assertSame($now + 900, $state->resetAt);
    }

    public function testHitIncrementsAndTripsLimitWithinWindow(): void
    {
        $now = 2_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 3, static fn (): int => $now);

        $first = $limiter->hit('k');
        self::assertSame(1, $first->count);
        self::assertFalse($first->limited);

        $limiter->hit('k');
        $third = $limiter->hit('k');
        self::assertSame(3, $third->count);
        self::assertSame(0, $third->remaining);
        self::assertTrue($third->limited, 'Reaching maxAttempts must trip the limit.');

        // reset_at is fixed at the FIRST hit's window (does not slide on increment).
        self::assertSame($now + 900, $third->resetAt);

        $fourth = $limiter->hit('k');
        self::assertSame(4, $fourth->count);
        self::assertSame(0, $fourth->remaining, 'remaining clamps at 0.');
        self::assertTrue($fourth->limited);
    }

    public function testDistinctKeysHaveIndependentBuckets(): void
    {
        $now = 500;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 2, static fn (): int => $now);

        $limiter->hit('ip-a');
        $limiter->hit('ip-a');
        self::assertTrue($limiter->peek('ip-a')->limited);
        self::assertFalse($limiter->peek('ip-b')->limited, 'A separate key is unaffected.');
    }

    public function testHitRestartsWindowAfterExpiry(): void
    {
        $now = 1_000;
        $clock = $now;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 5, static function () use (&$clock): int {
            return $clock;
        });

        $limiter->hit('k');
        $limiter->hit('k');
        self::assertSame(2, $limiter->peek('k')->count);

        // Advance past the window: the next hit restarts the counter at 1.
        $clock = $now + 101;
        $restarted = $limiter->hit('k');
        self::assertSame(1, $restarted->count);
        self::assertSame($clock + 100, $restarted->resetAt);
    }

    public function testPeekReportsEmptyWhenNoRecord(): void
    {
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => 10);

        $state = $limiter->peek('missing');
        self::assertSame(0, $state->count);
        self::assertSame(5, $state->remaining);
        self::assertSame(0, $state->resetAt);
        self::assertFalse($state->limited);
        self::assertSame(5, $state->limit);
    }

    public function testPeekReportsEmptyForExpiredWindowWithoutWriting(): void
    {
        $now = 1_000;
        $clock = $now;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 5, static function () use (&$clock): int {
            return $clock;
        });

        $limiter->hit('k');
        $clock = $now + 200; // past expiry
        $before = count($this->log); // isolate the peek's queries

        $state = $limiter->peek('k');
        self::assertSame(0, $state->count, 'Expired window reports empty.');
        self::assertFalse($state->limited);

        // peek is read-only: it must NOT write on the login hot path.
        foreach (array_slice($this->log, $before) as $entry) {
            self::assertStringStartsWith(
                'SELECT',
                ltrim($entry['sql']),
                'peek() must issue only reads, never a write.'
            );
        }
    }

    public function testResetClearsBucket(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $limiter->hit('k');
        $limiter->hit('k');
        self::assertSame(2, $limiter->peek('k')->count);

        $limiter->reset('k');
        self::assertSame(0, $limiter->peek('k')->count, 'reset() empties the bucket.');
        self::assertFalse($limiter->peek('k')->limited);
    }

    /**
     * S-hub-edge-14 law (request path pays for state, never for reclamation)
     * plus the S-edge-005 single-round-trip law: an in-window `hit()` issues
     * EXACTLY ONE statement — the atomic upsert, which now carries the
     * post-write window back on its own insert-id — and issues NO DELETE of any
     * kind. The bounded expired-row sweep lives on the maintenance worker's tick
     * ({@see \Phlix\Hub\Common\Container\Providers\HubServicesProvider::startDbMaintenanceTimers()});
     * a reintroduced inline sweep reddens this census, and a reintroduced
     * read-back SELECT reddens it too (that was the second statement this step
     * removed).
     */
    public function testHitIsOneStatementAndNeverSweeps(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);
        $limiter->hit('k');

        $upsert = array_filter(
            $this->log,
            static fn (array $e): bool => str_contains($e['sql'], 'INSERT')
                && str_contains($e['sql'], 'ON DUPLICATE KEY UPDATE')
        );
        self::assertNotEmpty($upsert, 'hit() must upsert the counter atomically.');

        $deletes = array_filter(
            $this->log,
            static fn (array $e): bool => str_contains($e['sql'], 'DELETE')
        );
        self::assertCount(0, $deletes, 'hit() must never sweep on the auth hot path (S-hub-edge-14).');

        self::assertCount(
            1,
            $this->log,
            'hit() is ONE statement: the upsert ships its own result on the wire '
            . '(S-edge-005 read-through) — no re-SELECT, no sweep.'
        );
    }

    /**
     * S-edge-005 (b), SQL-shape pin. The read-through leg must be present
     * VERBATIM, must come AFTER both adjudicated `IF()` legs (MySQL evaluates
     * the assignment list left-to-right, so a leg woven in front of the
     * `attempts` increment would pack the PRE-increment counter), and must be
     * the tail of the SAME statement — one `ON DUPLICATE KEY UPDATE` in the
     * whole string, since a second upsert would move the estate statement
     * census (UpsertSyntaxStatementLawTest pins 19).
     */
    public function testHitStatementCarriesTheReadThroughLegAfterTheIfLegs(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);
        $limiter->hit('k');

        $sql = self::upsertSql($this->log);

        self::assertStringContainsString(
            self::READ_THROUGH_LEG,
            $sql,
            'the read-through leg drifted from the server idiom it copies.'
        );
        self::assertStringEndsWith(
            self::READ_THROUGH_LEG,
            $sql,
            'the read-through leg must be the LAST assignment in the UPDATE list — an earlier '
            . 'leg packs the pre-increment attempts value (left-to-right evaluation).'
        );

        $ifAttempts = strpos($sql, 'attempts = IF(reset_at <= :nowCheck');
        $ifReset = strpos($sql, 'reset_at = IF(reset_at <= :nowReset');
        $pack = strpos($sql, 'LAST_INSERT_ID(');
        self::assertIsInt($ifAttempts);
        self::assertIsInt($ifReset);
        self::assertIsInt($pack);
        self::assertLessThan($ifReset, $ifAttempts, 'the attempts IF() leg stays first (it reads the OLD reset_at).');
        self::assertGreaterThan($ifAttempts, $pack, 'the pack leg stays after both IF legs.');

        self::assertSame(
            1,
            substr_count($sql, 'ON DUPLICATE KEY UPDATE'),
            'exactly one upsert statement — a second ON DUPLICATE would move the src/ census the '
            . 'estate upsert law pins at 19.'
        );

        // The leg binds NOTHING: the named-param set is unchanged by the append,
        // so the hub's no-reused-placeholder law still holds over the whole SQL.
        self::assertStringNotContainsString('?', $sql, 'hub rule: named params only.');
    }

    /**
     * S-edge-005 (b), count assertion: the whole hit path stays one statement
     * for an increment AND for a fresh insert (the fresh arm answers the
     * insert-id `0`, which means "this statement inserted the row" — provable
     * without a read-back), and the window it reports is the post-write one.
     */
    public function testSingleRoundTripReportsThePostWriteWindow(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $first = $limiter->hit('k');
        self::assertSame(1, $first->count, 'the fresh arm answers off the insert-id, not a re-SELECT');
        self::assertSame($now + 900, $first->resetAt);
        self::assertCount(1, $this->log, 'a fresh insert is ONE statement.');

        $this->log = [];
        $second = $limiter->hit('k');
        self::assertSame(2, $second->count);
        self::assertSame($now + 900, $second->resetAt, 'an active window keeps its reset_at');
        self::assertCount(1, $this->log, 'an increment is ONE statement — the read-through replaced the re-SELECT.');
    }

    /**
     * The pack leg is a WIRE protocol, so its arithmetic is pinned here as
     * decoded by the class under test: `attempts * 2^32 + reset_at` must
     * round-trip both halves, including a boundary window. This is the
     * unit-level half of the proof; the real-MySQL half is
     * {@see \Phlix\Hub\Tests\Integration\Common\RateLimit\DbRateLimiterReadThroughRealDbTest}.
     */
    public function testReadThroughPackRoundTripsAttemptsAndWindow(): void
    {
        $pack = 3 * self::PACK_BASE + 1_900;

        self::assertSame([3, 1_900], self::decodeSlot($pack), 'both halves must survive the pack');
        self::assertSame([1, 1], self::decodeSlot(1 * self::PACK_BASE + 1), 'the lowest legal pack');
        self::assertNull(self::decodeSlot(0), 'the fresh-insert zero is OFF-protocol by design');
        self::assertNull(self::decodeSlot('0'), 'in either shape the driver can hand it back');
        self::assertNull(self::decodeSlot(self::PACK_BASE - 1), 'a low-32-only value is not a pack');
        self::assertNull(self::decodeSlot('not-a-digit-string'), 'an unreadable driver shape decodes to nothing');
        self::assertNull(self::decodeSlot(null), 'null (the zero-row INSERT shape) decodes to nothing');
        self::assertNull(
            self::decodeSlot('18446744073709551615'),
            'a pack beyond PHP_INT_MAX saturates on cast and must be refused, not trusted'
        );
    }

    /**
     * Off-protocol slots that are NOT the fresh-insert zero must fall back to
     * the READ-BACK, not to an assumed single hit: under-reporting a login
     * counter is the one error this limiter must not make. (This is the hub
     * half of the divergence from phlix-server, which assumes `(1, :reset)` for
     * every off-protocol shape.)
     */
    public function testOffProtocolSlotFallsBackToTheReadBackNotAnAssumedCount(): void
    {
        $now = 1_000;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             * @return list<array<string,int>>|string
             */
            static function (string $sql, ?array $params = null) use ($now): array|string {
                if (str_contains($sql, 'ON DUPLICATE')) {
                    return '12345'; // a real value that carries no legal pack
                }

                return [['attempts' => 9, 'reset_at' => $now + 900]];
            }
        );

        $limiter = new DbRateLimiter($db, 900, 5, static fn (): int => $now);
        $state = $limiter->hit('k');

        self::assertSame(9, $state->count, 'the shared store says 9 — report 9, never an assumed 1');
        self::assertTrue($state->limited, 'and honour the limit the store actually reached');
    }

    /**
     * The tick-driven sweep (S-hub-edge-14): reclaims expired rows and keeps
     * live ones. Drives the fake table directly — a row survives in
     * `$this->table` only if the DELETE logic did not remove it.
     */
    public function testSweepExpiredReclaimsStaleRowsAndKeepsLiveOnes(): void
    {
        $clock = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 5, static function () use (&$clock): int {
            return $clock;
        });

        $limiter->hit('stale'); // window resets at 1_100
        $clock = 3_000;
        $limiter->hit('live');  // window resets at 3_100

        self::assertSame(['stale', 'live'], array_keys($this->table), 'Both rows exist pre-sweep.');

        $limiter->sweepExpired();

        self::assertArrayNotHasKey('stale', $this->table, 'Expired row must be reclaimed by the tick sweep.');
        self::assertArrayHasKey('live', $this->table, 'The sweep must never touch a live row (reset_at > now).');
        self::assertSame(1, $limiter->peek('live')->count, 'Live bucket survives intact.');
    }

    /**
     * S-edge-005 (a): ONE batch is one PASS, not the whole drain. A double that
     * reports a FULL batch twice and then a short one must be swept THREE times
     * — a full batch is proof there is more backlog behind it, and the single
     * `LIMIT` DELETE this class used to issue would leave that backlog growing
     * one batch per tick no matter how deep it was.
     */
    public function testSweepDrainsTheBacklogWithASecondPassAfterAFullBatch(): void
    {
        $limiter = new DbRateLimiter($this->makeScriptedSweepDb([100, 100, 40]), 900, 5, static fn (): int => 1_000);

        $limiter->sweepExpired();

        self::assertCount(
            3,
            $this->deletePasses(),
            'a full batch must be followed by another pass, and a short batch must end the drain.'
        );
    }

    /**
     * The drain stops on its own once a pass comes back short — it must NOT
     * keep hammering the database looking for rows it has already been told are
     * gone (the shape that turns a healthy tick into a query storm).
     */
    public function testSweepStopsAtTheFirstShortBatch(): void
    {
        $limiter = new DbRateLimiter($this->makeScriptedSweepDb([7]), 900, 5, static fn (): int => 1_000);

        $limiter->sweepExpired();

        self::assertCount(1, $this->deletePasses(), 'a short batch means the expired set is drained.');
    }

    /**
     * The wall budget is a REAL gate, not decoration: with a zero budget the
     * drain must stop after exactly one pass however deep the backlog is (every
     * pass reports a full batch here). `0.0` is the deterministic form of the
     * assertion — a pin that slept to prove a timeout would be the estate's
     * banned box-clock flake class.
     */
    public function testSweepHonoursTheWallBudgetAndYieldsTheRestToTheNextTick(): void
    {
        $limiter = new DbRateLimiter(
            $this->makeScriptedSweepDb(array_fill(0, 10, 100)),
            900,
            5,
            static fn (): int => 1_000,
        );

        $limiter->sweepExpired(0.0);

        self::assertCount(
            1,
            $this->deletePasses(),
            'a spent budget must cut the drain at one pass — the arm yields to the next tick.'
        );
    }

    /**
     * The work ceiling, and the reason both bounds exist: an always-full double
     * (a table with more expired rows than any budget of passes can drain) must
     * terminate on the pass cap rather than on the clock. Unbounded, this loop
     * is a maintenance-worker stall; the wall budget alone would not prove a
     * COUNT bound exists.
     */
    public function testSweepIsBoundedByAPassCeiling(): void
    {
        $ceiling = (new ReflectionClass(DbRateLimiter::class))->getConstant('SWEEP_MAX_PASSES');
        self::assertIsInt($ceiling, 'the sweep must carry a pass ceiling at all');

        $limiter = new DbRateLimiter(
            $this->makeScriptedSweepDb(array_fill(0, $ceiling + 5, 100)),
            900,
            5,
            static fn (): int => 1_000,
        );

        // A budget wide enough that only the pass ceiling can stop the drain.
        $limiter->sweepExpired(60_000.0);

        self::assertCount(
            $ceiling,
            $this->deletePasses(),
            'the drain stops at the pass ceiling, never at an unbounded backlog.'
        );
    }

    /**
     * The budget must not be paid for by reading the clock per pass: one
     * threshold for the whole drain is what keeps every pass deleting the SAME
     * expired set (a re-read threshold could chase rows that expired mid-drain
     * and never converge).
     */
    public function testEveryDrainPassReusesOneThreshold(): void
    {
        $clockCalls = 0;
        $limiter = new DbRateLimiter(
            $this->makeScriptedSweepDb([100, 3]),
            900,
            5,
            static function () use (&$clockCalls): int {
                $clockCalls++;

                return 1_000;
            },
        );

        $limiter->sweepExpired();

        $thresholds = array_values(array_unique(array_map(
            /** @param array<string, mixed> $pass */
            static fn (array $pass): int => self::paramInt($pass, 'threshold'),
            $this->deletePasses(),
        )));
        self::assertCount(1, $thresholds, 'all passes of one drain sweep one expired set.');
        self::assertSame(1, $clockCalls, 'the drain reads the clock once, not once per pass.');
    }

    /**
     * The drain keeps the hub's INT-binding law on EVERY pass, not just the
     * first: a re-issued DELETE that stringifies its LIMIT reaches MySQL 1064 on
     * the second round trip only, which is the worst possible place to find it.
     */
    public function testEveryDrainPassBindsBatchAndThresholdAsInt(): void
    {
        $limiter = new DbRateLimiter($this->makeScriptedSweepDb([100, 100, 2]), 900, 5, static fn (): int => 1_000);

        $limiter->sweepExpired();

        $passes = $this->deletePasses();
        self::assertCount(3, $passes);
        foreach ($passes as $index => $params) {
            self::assertIsInt($params['batch'], "pass {$index} must bind LIMIT as an int.");
            self::assertIsInt($params['threshold'], "pass {$index} must bind the threshold as an int.");
        }
    }

    /**
     * @param list<int> $removedPerPass rows the double reports as deleted per call
     */
    private function makeScriptedSweepDb(array $removedPerPass): Connection
    {
        $db = $this->createMock(Connection::class);
        $pass = 0;
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             */
            function (string $sql, ?array $params = null) use (&$pass, $removedPerPass): int {
                self::assertIsArray($params, 'the sweep must always bind its threshold and batch');
                $this->log[] = ['sql' => $sql, 'params' => $params];

                return $removedPerPass[$pass++] ?? 0;
            }
        );

        return $db;
    }

    /**
     * The DELETE passes the drain actually issued, with their bound params.
     *
     * @return list<array<string, mixed>>
     */
    private function deletePasses(): array
    {
        return array_values(array_map(
            static fn (array $e): array => $e['params'],
            array_filter(
                $this->log,
                static fn (array $e): bool => str_contains($e['sql'], 'DELETE')
            ),
        ));
    }

    /**
     * Regression guard for the phlix-server 1064 bug: under emulated prepares a
     * string-bound LIMIT renders `LIMIT '100'` → MySQL 1064. The sweep MUST bind
     * both numeric params as ints. A future `(string)` cast turns this red.
     * (S-hub-edge-14: the sweep is now the tick's — invoked directly here.)
     */
    /**
     * The tick default is a pinned number shared with the maintenance wiring —
     * a silent drift there changes reclaim latency unnoticed.
     */
    public function testDefaultSweepIntervalIsPinnedToSixtySeconds(): void
    {
        self::assertSame(60, DbRateLimiter::DEFAULT_SWEEP_INTERVAL_SECONDS);
    }

    public function testSweepBindsNumericParamsAsInt(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);
        $limiter->sweepExpired();

        $sweep = null;
        foreach ($this->log as $entry) {
            if (str_contains($entry['sql'], 'DELETE') && str_contains($entry['sql'], 'LIMIT')) {
                $sweep = $entry['params'];
            }
        }

        self::assertNotNull($sweep, 'Expected a bounded DELETE ... LIMIT sweep.');
        self::assertArrayHasKey('batch', $sweep);
        self::assertArrayHasKey('threshold', $sweep);
        self::assertIsInt($sweep['batch'], 'LIMIT must be an int (PARAM_STR would quote it → 1064).');
        self::assertIsInt($sweep['threshold'], 'reset_at threshold must be an int (INT UNSIGNED column).');
        self::assertSame($now, $sweep['threshold'], 'The tick sweep reads the clock itself.');
    }

    /**
     * Hub DB rule: named `:param` placeholders only (positional `?` breaks
     * bindMore()) and every param key must be COLON-FREE (workerman's bind()
     * prepends the colon itself).
     */
    public function testEveryQueryUsesNamedColonFreeParams(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $limiter->hit('k');
        $limiter->peek('k');
        $limiter->reset('k');
        $limiter->sweepExpired(); // the tick path must obey the same param law

        self::assertNotEmpty($this->log);
        foreach ($this->log as $entry) {
            self::assertStringNotContainsString(
                '?',
                $entry['sql'],
                'No positional placeholders — hub requires named :params.'
            );
            foreach (array_keys($entry['params']) as $paramKey) {
                self::assertIsString($paramKey);
                self::assertStringStartsNotWith(':', $paramKey, 'Param keys must be colon-free.');
                self::assertStringContainsString(
                    ':' . $paramKey,
                    $entry['sql'],
                    "Every bound param must have a matching :placeholder in the SQL ({$paramKey})."
                );
            }
        }
    }

    /**
     * Non-positive window/max clamp to 1 (never a divide-by-zero / never-limited
     * bucket), mirroring the in-memory {@see \Phlix\Hub\Common\RateLimit\RateLimiter}.
     */
    public function testNonPositiveThresholdsClampToOne(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 0, 0, static fn (): int => $now);

        $state = $limiter->hit('k');
        self::assertSame(1, $state->limit, 'maxAttempts clamps to 1.');
        self::assertTrue($state->limited, 'A single hit trips a max-of-1 bucket.');
        self::assertSame($now + 1, $state->resetAt, 'window clamps to 1 second.');
    }

    /**
     * A mock {@see Connection} whose `query()` models the `login_rate_limit`
     * table well enough to exercise the real hit/peek/reset/expiry semantics.
     *
     * The upsert arm answers with the SAME shape the real driver hands back for
     * the read-through protocol: the digit-string `'0'` when the statement took
     * the INSERT arm (no AUTO_INCREMENT column exists on this table, and the
     * UPDATE clause — the only caller of `LAST_INSERT_ID(expr)` — never ran),
     * and the `attempts * 2^32 + reset_at` pack when it took the UPDATE arm.
     * That is a MODEL of the protocol, not its proof: only a real MySQL answers
     * the real statement, which is what
     * {@see \Phlix\Hub\Tests\Integration\Common\RateLimit\DbRateLimiterReadThroughRealDbTest}
     * is for.
     */
    private function makeFakeDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             * @return list<array<string, int>>|bool|int|string
             */
            function (string $sql, ?array $params = null): array|bool|int|string {
                $params ??= [];
                /** @var array<string, mixed> $params */
                $this->log[] = ['sql' => $sql, 'params' => $params];

                if (str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
                    return $this->applyUpsert($params);
                }
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return $this->applySelect($params);
                }
                if (str_contains($sql, 'DELETE') && str_contains($sql, 'reset_at')) {
                    return $this->applySweep($params);
                }
                if (str_contains($sql, 'DELETE') && str_contains($sql, 'rate_key')) {
                    unset($this->table[self::paramStr($params, 'rateKey')]);
                    return true;
                }

                return true;
            }
        );

        return $db;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function applyUpsert(array $params): string
    {
        $key = self::paramStr($params, 'rateKey');
        $now = self::paramInt($params, 'nowCheck');
        $fresh = self::paramInt($params, 'freshReset');

        $existing = $this->table[$key] ?? null;
        if ($existing === null) {
            $this->table[$key] = ['attempts' => 1, 'reset_at' => $fresh];

            return '0';
        }

        if ($existing['reset_at'] <= $now) {
            $this->table[$key] = ['attempts' => 1, 'reset_at' => $fresh];
        } else {
            $this->table[$key]['attempts']++;
        }

        $row = $this->table[$key];

        return (string) ($row['attempts'] * self::PACK_BASE + $row['reset_at']);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{attempts: int, reset_at: int}>
     */
    private function applySelect(array $params): array
    {
        $key = self::paramStr($params, 'rateKey');
        $row = $this->table[$key] ?? null;

        return $row === null ? [] : [$row];
    }

    /**
     * @param array<string, mixed> $params
     * @return int rows removed by THIS pass (the driver's rowCount shape the
     *             bounded drain reads to decide whether a backlog remains)
     */
    private function applySweep(array $params): int
    {
        $threshold = self::paramInt($params, 'threshold');
        $batch = self::paramInt($params, 'batch');

        $removed = 0;
        foreach ($this->table as $key => $row) {
            if ($removed >= $batch) {
                break;
            }
            if ($row['reset_at'] <= $threshold) {
                unset($this->table[$key]);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * The single upsert statement the limiter issued, verbatim.
     *
     * @param list<array{sql: string, params: array<string, mixed>}> $log
     */
    private static function upsertSql(array $log): string
    {
        $statements = array_values(array_filter(
            $log,
            static fn (array $e): bool => str_contains($e['sql'], 'ON DUPLICATE KEY UPDATE'),
        ));

        self::assertCount(1, $statements, 'the limiter must issue exactly one upsert statement');

        return $statements[0]['sql'];
    }

    /**
     * Call the class under test's own decoder — the pack arithmetic is pinned
     * against the shipped implementation, not against a copy of it.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function decodeSlot(mixed $slot): ?array
    {
        $method = new ReflectionMethod(DbRateLimiter::class, 'decodeSlot');

        /** @var array{0: int, 1: int}|null $decoded */
        $decoded = $method->invoke(null, $slot);

        return $decoded;
    }

    /**
     * Coerce a bound param (typed `mixed`) to a string for the fake table.
     *
     * @param array<string, mixed> $params
     */
    private static function paramStr(array $params, string $key): string
    {
        $value = $params[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Coerce a bound param (typed `mixed`) to an int for the fake table.
     *
     * @param array<string, mixed> $params
     */
    private static function paramInt(array $params, string $key): int
    {
        $value = $params[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * MUST-NOT-THROW contract (hub-tunnel-032, S-tunnel-042), on the
     * backend the contract was written for: a DEAD DB POOL mid-query —
     * the ordinary production shape the F-R3-1 sweep chased through three
     * worker-level try/catches. hit() must contain it: one named error
     * line on the DATABASE channel, and the caller receives the fail-open
     * empty (unlimited) state, never an exception.
     */
    public function testHitWithDeadPoolFailsOpenNeverThrows(): void
    {
        $logger = $this->injectDatabaseLogger();
        $logger->expects(self::once())
            ->method('error')
            ->with(
                self::stringContains('hit() threw — failing open (unlimited)'),
                self::callback(
                    static fn (array $ctx): bool => ($ctx['key'] ?? null) === 'auth:login:1.2.3.4'
                        && str_contains((string) ($ctx['error'] ?? ''), 'dead pool')
                ),
            );

        $db = $this->createMock(Connection::class);
        $db->method('query')->willThrowException(new RuntimeException('dead pool'));

        $limiter = new DbRateLimiter($db, 900, 5, static fn (): int => 1_000);

        $state = $limiter->hit('auth:login:1.2.3.4');

        self::assertFalse($state->limited, 'a dead pool must degrade to UNLIMITED, never to a login denial');
        self::assertSame(0, $state->count);
        self::assertSame(5, $state->remaining);
        self::assertSame(0, $state->resetAt);
        self::assertSame(5, $state->limit);
    }

    /**
     * S-edge-005 (c) — THE DEAD-DB POLICY, PINNED BY NAME.
     *
     * The policy is RATIFIED, not open: when the store is unreachable a login
     * attempt FAILS OPEN (unthrottled) with one named line on the DATABASE
     * channel. The rejected alternative was a defined 503 frame, and the reason
     * for rejecting it is the substance of this test — refusing every login
     * because the database is down converts a degraded throttle into a total
     * authentication outage, so the degraded state must be the one that keeps
     * users able to sign in.
     *
     * What is asserted is therefore the whole posture, not just "no throw":
     *  1. no exception escapes the probe, on EITHER statement leg (the upsert or
     *     the read-back) — the containment wraps the probe, not one line;
     *  2. the caller receives the same state an empty bucket reports, i.e. it is
     *     structurally impossible to derive a refusal from it (`limited` false,
     *     `remaining` at the full allowance);
     *  3. exactly ONE log line records it, naming the posture, on the DATABASE
     *     channel — a silent fail-open is the failure mode this pins against.
     *
     * Changing this posture is a designed decision requiring this test to be
     * rewritten in the same commit, never a drive-by edit to a catch block.
     */
    public function testDeadDbPolicyIsRatifiedFailOpenNotADefinedFrame(): void
    {
        $logger = $this->injectDatabaseLogger();
        $logger->expects(self::exactly(2))
            ->method('error')
            ->with(
                self::stringContains('failing open (unlimited)'),
                self::arrayHasKey('error'),
            );

        $max = 5;
        foreach (self::throwingPoolLegs() as $label => $throwOn) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturnCallback(
                /**
                 * @param array<string, mixed>|null $params
                 * @return list<array<string, int>>
                 */
                function (string $sql, ?array $params = null) use ($throwOn, $label): array {
                    $isUpsert = str_contains($sql, 'ON DUPLICATE');
                    if ($isUpsert === $throwOn) {
                        throw new RuntimeException("dead pool on the {$label} leg");
                    }

                    return [];
                }
            );

            $limiter = new DbRateLimiter($db, 900, $max, static fn (): int => 1_000);

            $state = $limiter->hit('auth:login:203.0.113.9');

            self::assertFalse(
                $state->limited,
                "a dead store must never refuse a login (fail-open, ratified) — {$label} leg",
            );
            self::assertSame(
                $max,
                $state->remaining,
                "the degraded state carries the FULL allowance, so no caller can derive a "
                . "refusal from it - {$label} leg",
            );
            self::assertSame(0, $state->count, "no attempt is invented against a store we cannot read — {$label}");
        }
    }

    /**
     * The two statement legs of the hit probe: `true` = the upsert throws,
     * `false` = the read-back throws. Both must be contained by the same wrap.
     *
     * @return array<string, bool>
     */
    private static function throwingPoolLegs(): array
    {
        return ['upsert' => true, 'read-back' => false];
    }

    /**
     * Memoise a mock into the DATABASE channel — the one hit() degrades
     * on (house idiom, FederationWorkerRateLimitTest::injectRelayLogger).
     */
    private function injectDatabaseLogger(): MockObject&StructuredLogger
    {
        $logger = $this->createMock(StructuredLogger::class);
        LoggerFactory::reset();

        $property = new ReflectionProperty(LoggerFactory::class, 'loggers');
        $property->setValue(null, [LogChannels::DATABASE => $logger]);

        return $logger;
    }
}
