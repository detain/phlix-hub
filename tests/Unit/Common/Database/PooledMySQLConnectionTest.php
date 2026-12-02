<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Database;

use Phlix\Hub\Common\Database\PooledMySQLConnection;
use Phlix\Hub\Tests\Support\SwooleFixtureProcess;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit coverage for the parts of {@see PooledMySQLConnection} that DON'T need a
 * live coroutine scheduler: the non-coroutine (CLI) lease path, delegation of
 * every public method to the leased connection, and the injected raw-connection
 * factory seam. The in-coroutine pool path (idle channel, per-coroutine lease,
 * defer-release) requires the Swoole runtime and is validated separately on a
 * live restart — see the class docblock.
 */
final class PooledMySQLConnectionTest extends TestCase
{
    /**
     * Build a pool whose raw connections come from the given factory, so tests
     * never open a real socket.
     *
     * @param callable():Connection $factory
     */
    private function pool(callable $factory, int $maxSize = 4): PooledMySQLConnection
    {
        return new PooledMySQLConnection('h', 3306, 'u', 'p', 'db', $maxSize, 'utf8mb4', $factory);
    }

    public function testQueryDelegatesToLeasedConnection(): void
    {
        $raw = $this->createMock(Connection::class);
        $raw->expects($this->once())
            ->method('query')
            ->with('SELECT 1', [1, 2])
            ->willReturn([['ok' => 1]]);

        $pool = $this->pool(static fn (): Connection => $raw);

        $this->assertSame([['ok' => 1]], $pool->query('SELECT 1', [1, 2]));
    }

    public function testNonCoroutineReusesASingleConnection(): void
    {
        $calls = 0;
        $raw = $this->createMock(Connection::class);
        $raw->method('query')->willReturn([]);

        // Outside a coroutine every call must reuse the one CLI connection, so
        // the factory is invoked exactly once across many queries.
        $pool = $this->pool(static function () use (&$calls, $raw): Connection {
            $calls++;
            return $raw;
        });

        $pool->query('SELECT 1');
        $pool->query('SELECT 2');
        $pool->query('SELECT 3');

        $this->assertSame(1, $calls, 'CLI path should open exactly one connection');
    }

    public function testRowSingleAndColumnDelegateToLeasedConnection(): void
    {
        // S9: the pool front is now the DEFAULT connection, so it must be a
        // faithful drop-in for the row-returning literal-SQL read helpers too —
        // not just query(). row() in particular is the only primitive that
        // fetches a row for statements query() doesn't special-case (e.g.
        // EXPLAIN); before this delegation existed, a caller hitting the pooled
        // connection's un-constructed parent row() crashed with a socket connect
        // (SQLSTATE[HY000] [2002]) instead of running the query.
        $raw = $this->createMock(Connection::class);
        $raw->expects($this->once())
            ->method('row')
            ->with('EXPLAIN SELECT 1', [7])
            ->willReturn(['id' => 1, 'type' => 'ref']);
        $raw->expects($this->once())
            ->method('single')
            ->with('SELECT COUNT(*) FROM t WHERE x = ?', [3])
            ->willReturn('5');
        $raw->expects($this->once())
            ->method('column')
            ->with('SELECT name FROM t', null)
            ->willReturn(['a', 'b']);

        $pool = $this->pool(static fn (): Connection => $raw);

        $this->assertSame(['id' => 1, 'type' => 'ref'], $pool->row('EXPLAIN SELECT 1', [7]));
        $this->assertSame('5', $pool->single('SELECT COUNT(*) FROM t WHERE x = ?', [3]));
        $this->assertSame(['a', 'b'], $pool->column('SELECT name FROM t'));
    }

    public function testTransactionMethodsDelegate(): void
    {
        $raw = $this->createMock(Connection::class);
        $raw->expects($this->once())->method('beginTrans')->willReturn(true);
        $raw->expects($this->once())->method('commitTrans')->willReturn(true);
        $raw->expects($this->once())->method('rollBackTrans')->willReturn(true);
        $raw->expects($this->once())->method('lastInsertId')->willReturn('42');

        $pool = $this->pool(static fn (): Connection => $raw);

        $this->assertTrue($pool->beginTrans());
        $this->assertTrue($pool->commitTrans());
        $this->assertTrue($pool->rollBackTrans());
        $this->assertSame('42', $pool->lastInsertId());
    }

    public function testCloseConnectionClosesTheCliConnection(): void
    {
        $raw = $this->createMock(Connection::class);
        $raw->method('query')->willReturn([]);
        $raw->expects($this->once())->method('closeConnection');

        $pool = $this->pool(static fn (): Connection => $raw);
        $pool->query('SELECT 1'); // opens the CLI connection
        $pool->closeConnection();
    }

    public function testIsTypeCompatibleWithWorkermanConnection(): void
    {
        // Every Phlix service type-hints Workerman\MySQL\Connection; the pool
        // front MUST satisfy that hint.
        $pool = $this->pool(fn (): Connection => $this->createMock(Connection::class));
        $this->assertInstanceOf(Connection::class, $pool);
    }

    // ---------------------------------------------------------------------
    // Coroutine-runtime harness tests. The in-coroutine pool path (idle
    // channel, per-cid lease, Coroutine::defer release, exhaustion, dirty-tx
    // rollback, dead-connection eviction) IS the fix for the cross-coroutine
    // result-crossing incident, but it needs the real Swoole scheduler. Each
    // is driven in a CHILD php process (nested Swoole coroutines in the PHPUnit
    // runner can segfault — same rationale as PhlixMySQLConnectionTest's
    // serialisation smoke) against socket-free RecordingConnection doubles, so
    // lease/release/rollback/close bookkeeping is asserted without a live MySQL.
    // ---------------------------------------------------------------------

    /**
     * Run one scenario from tests/.../Fixtures/pool_harness.php in a child
     * process and return its stdout marker lines.
     *
     * ⚠ S179 — the child's exit status is ASSERTED by
     * {@see SwooleFixtureProcess}, not discarded. This used to be
     * `shell_exec('… 2>/dev/null')`: it returned stdout only, so every harness
     * test below passed on a process that printed its markers and then died of
     * SIGSEGV in PHP's request shutdown under CI's `coverage: xdebug` shape
     * (measured exit 139 for `distinct`, `exhaust_handoff` and `exhaust_throw`
     * on master). The fixture now SIGKILLs itself before shutdown and this
     * helper fails the test unless that is exactly how the child died — which
     * also makes a removed terminator red on the pcov dev box, where the
     * segfault itself cannot happen.
     */
    private function runHarness(string $scenario): string
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('ext-swoole required for the pool coroutine harness.');
        }

        $script = __DIR__ . '/Fixtures/pool_harness.php';
        self::assertFileExists($script);

        return SwooleFixtureProcess::run($script, [$scenario])['stdout'];
    }

    /**
     * Distinct per-cid lease: two coroutines holding a lease at the same time
     * must each get a DIFFERENT physical connection (the whole point of the
     * pool — never multiplex one socket).
     */
    public function testConcurrentCoroutinesGetDistinctConnections(): void
    {
        $out = $this->runHarness('distinct');

        self::assertMatchesRegularExpression('/^idxA=(\d+)$/m', $out, "harness output:\n{$out}");
        if (preg_match('/^idxA=(\d+)$/m', $out, $a) !== 1) {
            self::fail("harness output:\n{$out}");
        }
        preg_match('/^idxB=(\d+)$/m', $out, $b);
        self::assertNotSame('', $a[1], "harness output:\n{$out}");
        self::assertNotSame(
            $a[1],
            $b[1] ?? '',
            "the two coroutines must lease DIFFERENT connections\n{$out}",
        );
        self::assertStringContainsString('conns=2', $out, "harness output:\n{$out}");
    }

    /**
     * Defer-release: a lease is returned to the idle pool when the coroutine
     * ends and reused by the next coroutine — exactly ONE physical connection
     * across two sequential leases. And per phlix-hub-edge-014 the hand-off is
     * FRESH (idle age < the 1.0 s default gate), so it SKIPS the SELECT 1
     * liveness probe the historic pool paid on every reuse. The aged side of
     * the law is {@see testAgedLeaseStillProbesBeforeHandOff()}.
     */
    public function testLeaseIsReturnedToIdleAndReusedAfterCoroutineEnds(): void
    {
        $out = $this->runHarness('reuse');

        self::assertStringContainsString('conns=1', $out, "expected a single reused connection\n{$out}");
        self::assertStringContainsString('query:SELECT A|query:SELECT B', $out, $out);
        self::assertStringNotContainsString(
            'probe',
            $out,
            "a freshly-returned lease must not pay the liveness round-trip\n{$out}"
        );
    }

    /**
     * Defer-release also fires when the leasing code path RAISES: the
     * connection is still returned (no leak / starvation) and reused.
     */
    public function testLeaseIsReleasedEvenWhenLeasingCodeThrows(): void
    {
        $out = $this->runHarness('reuse_throw');

        self::assertStringContainsString(
            'conns=1',
            $out,
            "a throwing coroutine must still release its lease for reuse\n{$out}",
        );
        // Fresh hand-off (edge-014): released 0.02 s before the borrow, under
        // the 1.0 s default gate → reused WITHOUT the liveness probe.
        self::assertStringContainsString('query:SELECT A|query:SELECT B', $out, $out);
        self::assertStringNotContainsString('probe', $out, $out);
    }

    /**
     * Pool-exhaustion (bound holds, no deadlock): with maxSize=1, while A holds
     * the only connection B blocks in acquire() and is handed the SAME
     * connection the instant A releases — no second socket opened.
     */
    public function testExhaustedPoolBlocksThenHandsOffTheFreedConnection(): void
    {
        $out = $this->runHarness('exhaust_handoff');

        self::assertStringContainsString('idxB=0', $out, "B must reuse A's freed connection (index 0)\n{$out}");
        self::assertStringContainsString('conns=1', $out, "pool must NOT exceed maxSize=1\n{$out}");
        // The connection is handed over FRESH (A's release stamps it, B pops
        // the instant A frees) — so the blocking borrow skips the probe under
        // the same age law as the non-blocking arm (edge-014). An AGED blocking
        // hand-off still probes: testExhaustedPoolBlocksThenRetiresADeadHandedConnection.
        self::assertStringContainsString('query:SELECT A|query:SELECT B', $out, $out);
        self::assertStringNotContainsString('probe', $out, $out);
    }

    /**
     * Pool-exhaustion (liveness parity): the connection parked in the idle
     * channel can die WHILE a coroutine blocks on idle->pop() (DB idle-timeout
     * or failover during the wait). The blocking arm must run the SAME liveness
     * probe the non-blocking borrow runs — retire the corpse (close + freed
     * slot) and hand the waiter a FRESH connection, never lease a dead socket
     * for a cryptic "server has gone away" on the first real query.
     */
    public function testExhaustedPoolBlocksThenRetiresADeadHandedConnection(): void
    {
        $out = $this->runHarness('exhaust_dead');

        self::assertStringContainsString(
            'idxB=1',
            $out,
            "B must land on a FRESH connection after the corpse is retired\n{$out}"
        );
        self::assertStringContainsString(
            'conns=2',
            $out,
            "retiring the dead hand-off must open exactly one replacement\n{$out}"
        );
        self::assertStringContainsString(
            'probe|close',
            $out,
            "the blocking borrow must PROBE before retiring, and close the corpse\n{$out}"
        );
    }

    /**
     * Pool-exhaustion (anti-hang guard): when the only connection is never
     * released, acquire() blocks then THROWS a bounded "pool exhausted"
     * RuntimeException instead of deadlocking. ~10 s (the DEFAULT acquireTimeout
     * knob feeding idle->pop) — grouped 'slow' so it can be excluded. The knob
     * itself is pinned at ~0.4 s by
     * {@see testAcquireTimeoutKnobBoundsTheWaitAndNamesTheConfiguredValue}.
     */
    #[Group('slow')]
    public function testExhaustedPoolThrowsBoundedInsteadOfHanging(): void
    {
        $out = $this->runHarness('exhaust_throw');

        self::assertStringContainsString('B:threw:', $out, "acquisition must throw, not hang\n{$out}");
        self::assertStringContainsString('pool exhausted', $out, "harness output:\n{$out}");
    }

    /**
     * Txn-rollback-on-dirty-release: a connection returned with an open,
     * uncommitted transaction is rolled back BEFORE it re-enters idle, so the
     * next lessee starts clean (an interrupted coroutine can't poison it).
     */
    public function testDirtyTransactionIsRolledBackOnRelease(): void
    {
        $out = $this->runHarness('txn_rollback');

        self::assertStringContainsString('conns=1', $out, $out);
        // begin (A) → rollback (on dirty release) → query (B reuses it; the
        // hand-off is fresh, so edge-014 skips the probe here too).
        self::assertStringContainsString('begin|query:SELECT A|rollback|query:SELECT B', $out, $out);
        self::assertStringNotContainsString(
            'probe',
            $out,
            "a rolled-back fresh lease must not pay the probe on reuse\n{$out}"
        );
    }

    /**
     * HUB-S13 leak-counter pin: a ROLLBACK that throws during the defer release
     * retires the connection (closed once, not re-pooled) and frees its slot —
     * the next lessee on a maxSize=1 pool gets a fresh conn instead of a leaked
     * counter / 10 s exhaustion.
     */
    public function testFailedRollbackOnReleaseRetiresConnectionAndFreesSlot(): void
    {
        $out = $this->runHarness('rollback_fail');

        self::assertStringContainsString('conns=2', $out, "replacement connection must open\n{$out}");
        self::assertStringContainsString('idxB=1', $out, "lessee must get the fresh conn\n{$out}");
        self::assertStringContainsString('conn0_closes=1', $out, "failed-rollback conn must be closed\n{$out}");
        self::assertStringNotContainsString('pool exhausted', $out, $out);
    }

    /**
     * Dead-connection eviction: a pooled connection that fails its SELECT 1
     * liveness probe is CLOSED (FD released) and evicted, and a fresh
     * connection is opened for the lessee — never handing out a dead socket.
     * The `conn0_closes=1` assertion also pins the FD-churn fix (the evicted
     * dead connection must be closeConnection()'d, not merely dropped).
     */
    public function testDeadConnectionIsClosedAndEvictedNotHandedOut(): void
    {
        $out = $this->runHarness('dead_evict');

        self::assertStringContainsString('conns=2', $out, "a replacement connection must be opened\n{$out}");
        self::assertStringContainsString('idxB=1', $out, "lessee must get the fresh conn, not the dead one\n{$out}");
        self::assertStringContainsString(
            'conn0_closes=1',
            $out,
            "the evicted dead connection must be closeConnection()'d (FD-churn fix)\n{$out}",
        );
    }

    /**
     * phlix-hub-edge-014, the aged side of the ledger: the fresh-skip is gated
     * by IDLE AGE, not unconditional. A lease that sat idle past the pool's
     * probeIdleAfter gate is still SELECT 1-probed before hand-off — long-idle
     * sockets are exactly the ones MySQL's wait_timeout reaps. The fixture
     * builds the pool with a 10 ms gate and sleeps past it, then proves the
     * probe fired AND the (alive) connection was still reused: conns=1.
     */
    public function testAgedLeaseStillProbesBeforeHandOff(): void
    {
        $out = $this->runHarness('probe_aged_probes');

        self::assertStringContainsString(
            'conns=1',
            $out,
            "an aged ALIVE lease must be reused, not replaced\n{$out}"
        );
        self::assertStringContainsString(
            'query:SELECT A|probe|query:SELECT B',
            $out,
            "an aged hand-off must still pay the liveness probe\n{$out}"
        );
    }

    /**
     * phlix-hub-edge-014's disclosed trade, pinned at the pool layer: when the
     * fresh window lets a corpse through, the failure surfaces on the caller's
     * FIRST REAL query — not on a probe (there is none: that is the whole
     * saving), not swallowed, and without the pool re-looping or swapping a
     * socket at its layer (idxB=0/conns=1). Recovery stays exactly one replay
     * deep in the raw PhlixMySQLConnection::execute() gone-away path; this pin
     * proves the pool front neither hides the corpse nor multiplies attempts.
     */
    public function testFreshCorpseSurfacesOnFirstRealQueryNotAProbe(): void
    {
        $out = $this->runHarness('corpse_rides_retry');

        self::assertStringContainsString(
            'threw=yes',
            $out,
            "the corpse failure must reach the caller, never silently\n{$out}"
        );
        self::assertStringContainsString('idxB=0', $out, "the pool must not swap in a replacement socket\n{$out}");
        self::assertStringContainsString('conns=1', $out, $out);
        self::assertStringNotContainsString('probe', $out, "fresh hand-off means NO probe round-trip\n{$out}");
        self::assertStringContainsString(
            'query:SELECT A|query:SELECT B',
            $out,
            "exactly one real-query attempt was recorded on the lease\n{$out}"
        );
    }

    /**
     * In-process knob pin (mirrors the acquireTimeout clamp law): the fresh
     * window defaults to 1.0 s, and a negative gate clamps to 0.0 = probe
     * every hand-off (the pre-edge-014 shape, kept selectable).
     */
    public function testProbeIdleAfterDefaultsToOneSecondAndClampsBelowZero(): void
    {
        $pool = $this->pool(fn (): Connection => $this->createMock(Connection::class));
        $property = new \ReflectionProperty(PooledMySQLConnection::class, 'probeIdleAfter');

        self::assertSame(1.0, $property->getValue($pool), 'the default fresh window is 1.0 s');

        $alwaysProbe = new PooledMySQLConnection(
            'h',
            3306,
            'u',
            'p',
            'db',
            4,
            'utf8mb4',
            fn (): Connection => $this->createMock(Connection::class),
            10.0,
            -5.0
        );
        self::assertSame(
            0.0,
            $property->getValue($alwaysProbe),
            'a negative gate clamps to always-probe, never negative'
        );
    }

    /**
     * The stamp law itself, branch for branch — the harness reaches the two
     * timestamped branches only with sleeps, and never the fail-safe: an
     * UNSTAMPED connection reads as AGED (probe when we cannot tell); a fresh
     * stamp inside the window skips; the stamp is CONSUMED on read (one
     * consult per hand-off, which is also what bounds the idleSince map); a
     * stamp older than the gate probes again.
     */
    public function testIdleStampLawFailsSafeAgedAndConsumesOnRead(): void
    {
        $pool = $this->pool(fn (): Connection => $this->createMock(Connection::class));
        $method = new \ReflectionMethod(PooledMySQLConnection::class, 'shouldProbeIdleConnection');
        $stamps = new \ReflectionProperty(PooledMySQLConnection::class, 'idleSince');
        $conn = $this->createStub(Connection::class);
        $now = hrtime(true) / 1_000_000_000;

        self::assertTrue(
            $method->invoke($pool, $conn),
            'no stamp → treated as aged → probe (fail-safe)'
        );

        $stamps->setValue($pool, [spl_object_id($conn) => $now]);
        self::assertFalse(
            $method->invoke($pool, $conn),
            'fresh stamp inside the 1.0 s window → skip the probe'
        );
        self::assertTrue(
            $method->invoke($pool, $conn),
            'the stamp is consumed on read: a second borrow sees no stamp and probes'
        );

        $stamps->setValue($pool, [spl_object_id($conn) => $now - 60.0]);
        self::assertTrue(
            $method->invoke($pool, $conn),
            'a stamp aged past the gate → probe'
        );
    }

    /**
     * S188 — both branches of `currentCoroutineId()`'s coroutine-id narrowing.
     *
     * The method returns `int` but reads `\Swoole\Coroutine::getCid()`, which
     * PHPStan types as `mixed` (its bundled phpstorm-stubs entry says
     * `@return mixed`), so the value is narrowed with an `is_int()` guard. The
     * narrowing must not flatten the two outcomes into one: a lease keyed by a
     * wrong id silently reintroduces the cross-coroutine result-crossing this
     * class exists to prevent.
     *
     * ⚠ Why this runs in a CHILD process rather than here. PHPUnit never
     * executes inside a coroutine, so in the runner `getCid()` is **-1**, and a
     * `-1` observed here cannot be told apart from the no-extension branch or
     * from a hardcoded `return -1;`. Only a real scheduler produces a positive
     * cid, so the in-coroutine half is unreachable in-process by construction —
     * not merely inconvenient. The fixture therefore reports the id it read AND
     * whether it equals the scheduler's own `Coroutine::getCid()`, so no constant
     * can satisfy the assertion.
     */
    public function testCoroutineIdNarrowingKeepsBothBranchesDistinct(): void
    {
        $out = $this->runHarness('cid_narrowing');

        // Branch A — no coroutine on the stack: the documented -1 sentinel,
        // typed int (a `mixed` leak would surface here as a different type).
        self::assertStringContainsString('outside_type=int', $out, "harness output:\n{$out}");
        self::assertStringContainsString('outside=-1', $out, "outside a coroutine the id must be -1\n{$out}");

        // Branch B — inside a live coroutine: the REAL cid, still typed int.
        self::assertStringContainsString('inside_type=int', $out, "harness output:\n{$out}");
        self::assertStringContainsString(
            'inside_matches_scheduler=yes',
            $out,
            "in-coroutine id must equal Swoole's own getCid(), not a substitute\n{$out}",
        );

        // The two branches must not collapse: a positive cid is what makes the
        // per-coroutine lease (and its defer release) addressable at all.
        self::assertMatchesRegularExpression('/^inside=(\d+)$/m', $out, "harness output:\n{$out}");
        preg_match('/^inside=(\d+)$/m', $out, $inside);
        self::assertGreaterThan(
            0,
            (int) ($inside[1] ?? 0),
            "the in-coroutine id must be a positive cid, not the -1 sentinel\n{$out}",
        );
    }

    // -----------------------------------------------------------------
    // v0.59 T6 pool-drift cells (DECISIONS bank): the hub's two remaining
    // pool-side divergences from the server are folded — acquireTimeout is a
    // constructor knob on both hosts, and poolStats() mirrors the server's
    // ledger shape. These are the bank-mandated behavior pins.
    // -----------------------------------------------------------------

    /**
     * In-process shape pin: exactly the server's four ledger keys, the
     * maxSize clamp stays visible, and the lazily-made CLI connection is
     * outside the ledger on BOTH hosts — a docblock-disclosed parity, so the
     * mirror must not "improve" it here.
     */
    public function testPoolStatsMirrorsTheServerLedgerShapeInProcess(): void
    {
        $raw = $this->createMock(Connection::class);
        $raw->method('query')->willReturn([]);
        $pool = $this->pool(static fn (): Connection => $raw, 4);

        $this->assertSame(
            ['maxSize' => 4, 'created' => 0, 'leased' => 0, 'idle' => 0],
            $pool->poolStats(),
            'fresh pool: the server key set and zeros'
        );

        $pool->query('SELECT 1'); // arms the CLI connection

        $this->assertSame(
            ['maxSize' => 4, 'created' => 0, 'leased' => 0, 'idle' => 0],
            $pool->poolStats(),
            'the CLI lease path is outside the ledger exactly like the server'
        );

        $clamped = $this->pool(static fn (): Connection => $raw, -5);
        $this->assertSame(1, $clamped->poolStats()['maxSize'], 'the ≥1 clamp surfaces in the stats');
    }

    /**
     * Live-ledger mirror: with two concurrent leases the sample reads
     * leased=2/created=2/idle=0; after both coroutines end and the defer
     * releases park both connections, the derived-idle law reads
     * leased=0/created=2/idle=2.
     */
    public function testPoolStatsLedgerTracksRealLeaseAndReleaseTraffic(): void
    {
        $out = $this->runHarness('stats');

        self::assertStringContainsString('mid_leased=2 mid_created=2 mid_idle=0', $out, $out);
        self::assertStringContainsString('after_leased=0 after_created=2 after_idle=2', $out, $out);
    }

    /**
     * The knob bound: a 0.4 s pool must name 0.4 s in its refusal and wait
     * about that long, not the historic hardcoded 10 s. Reverting the
     * constructor arm to a literal reddens BOTH the message and the bound.
     */
    public function testAcquireTimeoutKnobBoundsTheWaitAndNamesTheConfiguredValue(): void
    {
        $out = $this->runHarness('timeout_config');

        self::assertStringContainsString(
            'B:threw:pool exhausted: no idle connection available after 0.4 s',
            $out,
            "the refusal must carry the configured timeout\n{$out}"
        );
        if (preg_match('/elapsed_ms=(\d+)/', $out, $m) !== 1) {
            self::fail("elapsed_ms marker missing from harness output\n{$out}");
        }
        $elapsedMs = (int) $m[1];
        $this->assertLessThan(
            5_000,
            $elapsedMs,
            "a 0.4 s timeout must not wait the historic 10 s (measured {$elapsedMs} ms)\n{$out}"
        );
        $this->assertGreaterThanOrEqual(
            200,
            $elapsedMs,
            "the wait must actually be bounded BY the knob, not skipped (measured {$elapsedMs} ms)\n{$out}"
        );
    }
}
