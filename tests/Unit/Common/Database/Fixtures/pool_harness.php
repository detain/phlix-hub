<?php

/**
 * Process-isolated coroutine harness for {@see \Phlix\Hub\Common\Database\PooledMySQLConnection}.
 *
 * Run by {@see \Phlix\Hub\Tests\Unit\Common\Database\PooledMySQLConnectionTest}
 * in a CHILD php process (see the sibling {@see transaction_lock_smoke.php} for
 * why: nested Swoole coroutines inside the PHPUnit runner can segfault). Each
 * scenario boots the real Swoole coroutine runtime and drives the pool's
 * concurrency machinery — per-coroutine lease, Coroutine::defer release,
 * pool-exhaustion, dirty-transaction rollback, dead-connection eviction —
 * against socket-free {@see \Phlix\Hub\Tests\Support\RecordingConnection}
 * doubles, then prints `key=value` marker lines the parent asserts on.
 *
 * Usage: php pool_harness.php <scenario>
 *
 * ⚠ S179 — this script MUST end by SIGKILLing itself via
 * {@see \Phlix\Hub\Tests\Support\SwooleShutdownIsolation::terminateWithoutRequestShutdown()}.
 * Under CI's `coverage: xdebug` shape PHP's request shutdown segfaults on the
 * coroutine stacks Swoole already freed — measured exit 139 for every scenario
 * that holds two coroutines at once (`distinct`, `exhaust_handoff`,
 * `exhaust_throw`) and exit 0 for the sequential ones, while all seven exit 0
 * without xdebug. The crash used to be invisible because the parent launched
 * this script with `shell_exec('… 2>/dev/null')`, which discards the exit
 * status. Removing the terminator fails every `PooledMySQLConnectionTest`
 * harness test on BOTH coverage drivers.
 */

declare(strict_types=1);

// PHPStan resolves `use` aliases only for statements that follow them, so the
// import block sits above the executable bootstrap, not after the require.
use Phlix\Hub\Common\Database\PooledMySQLConnection;
use Phlix\Hub\Tests\Support\RecordingConnection;
use Phlix\Hub\Tests\Support\SwooleShutdownIsolation;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Workerman\MySQL\Connection;

use function Swoole\Coroutine\run;

// Silence swoole's reactor/coroutine chatter so stdout carries only markers.
if (\function_exists('swoole_async_set')) {
    \swoole_async_set(['log_level' => 5 /* SWOOLE_LOG_ERROR */, 'trace_flags' => 0]);
}

require __DIR__ . '/../../../../../vendor/autoload.php';

$scenario = $argv[1] ?? '';

/**
 * Build a pool whose raw connections are RecordingConnection doubles. The
 * created instances are appended to $conns (by reference) so the caller can
 * inspect lease/release/probe/close bookkeeping after the run.
 *
 * @param list<RecordingConnection> $conns
 */
$makePool = static function (
    int $maxSize,
    array &$conns,
    ?float $acquireTimeout = null,
    ?float $probeIdleAfter = null
): PooledMySQLConnection {
    $next = 0;
    $factory = static function () use (&$conns, &$next): Connection {
        $conn = new RecordingConnection(++$next);
        $conns[] = $conn;
        return $conn;
    };
    return new PooledMySQLConnection(
        'h',
        3306,
        'u',
        'p',
        'db',
        $maxSize,
        'utf8mb4',
        $factory,
        $acquireTimeout ?? 10.0,
        $probeIdleAfter ?? 1.0
    );
};

/** @param list<RecordingConnection> $conns */
$dump = static function (array $conns): string {
    $out = 'conns=' . count($conns);
    foreach ($conns as $i => $c) {
        $out .= "\nconn{$i}=id:{$c->id};closes:{$c->closes};calls:" . implode('|', $c->calls);
    }
    return $out;
};

/** Which conn index recorded a given delegated call (-1 if none). */
$findCall = static function (array $conns, string $needle): int {
    foreach ($conns as $i => $c) {
        if (in_array($needle, $c->calls, true)) {
            return $i;
        }
    }
    return -1;
};

/**
 * phlix-hub-edge-020: bounded deadline+poll wait. Scenarios never sleep a FIXED
 * interval hoping the scheduler has settled — they poll a causal condition and
 * FAIL LOUD (RuntimeException, fatal to the child, red at the parent's exit-
 * shape assert) if it is not met before the deadline. A pinned hang therefore
 * becomes a test FAILURE instead of a silent green. The tick is a named
 * constant so no call site carries a fixed-duration sleep literal.
 */
const HARNESS_POLL_TICK_SECONDS = 0.0025;

/**
 * @param callable():bool $condition polled every tick until it returns true
 */
$waitFor = static function (callable $condition, string $what, float $timeoutSeconds = 5.0): void {
    $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);
    while ($condition() !== true) {
        if (hrtime(true) >= $deadline) {
            throw new \RuntimeException("harness hang: [{$what}] not met within {$timeoutSeconds}s");
        }
        Coroutine::sleep(HARNESS_POLL_TICK_SECONDS);
    }
};

switch ($scenario) {
    // Two concurrent coroutines, both holding a lease at once, must each get a
    // DIFFERENT physical connection (never multiplex one socket).
    case 'distinct':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $findCall, $waitFor, &$conns): void {
            $pool = $makePool(2, $conns);
            $bMay = new Channel(1);
            $done = new Channel(2);
            Coroutine::create(static function () use ($pool, $bMay, $done, $findCall, $waitFor, &$conns): void {
                $pool->query('SELECT A'); // A leases + HOLDS its lease
                $bMay->push(true);        // let B lease while A still holds
                $waitFor(
                    static function () use ($findCall, &$conns): bool {
                        return $findCall($conns, 'query:SELECT B') !== -1;
                    },
                    'B leased a second connection while A still holds'
                ); // edge-020: poll the causal marker, never a fixed settle
                $done->push(true);
            });
            Coroutine::create(static function () use ($pool, $bMay, $done): void {
                $bMay->pop();
                $pool->query('SELECT B');
                $done->push(true);
            });
            $done->pop();
            $done->pop();
            $idxA = $findCall($conns, 'query:SELECT A');
            $idxB = $findCall($conns, 'query:SELECT B');
            echo "idxA={$idxA}\nidxB={$idxB}\n";
        });
        echo $dump($conns) . "\n";
        break;

    // A lease is returned to the idle pool when the coroutine ends and reused by
    // the next coroutine (one physical connection across two sequential leases).
    case 'reuse':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $waitFor, &$conns): void {
            $pool = $makePool(4, $conns);
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $d): void {
                $pool->query('SELECT A');
                $d->push(true);
            });
            $d->pop();
            $waitFor(
                static fn(): bool => $pool->poolStats()['leased'] === 0,
                "A's defer release ran (lease returned to idle)"
            ); // edge-020: was a fixed 0.02 s settle sleep
            $d2 = new Channel(1);
            Coroutine::create(static function () use ($pool, $d2): void {
                $pool->query('SELECT B');
                $d2->push(true);
            });
            $d2->pop();
        });
        echo $dump($conns) . "\n";
        break;

    // Even when the leasing code path RAISES, the connection is still returned
    // to idle (the pool's Coroutine::defer release fires on coroutine end) and
    // reused — no leak, pool not starved. The exception is caught at the
    // coroutine boundary, mirroring the framework's per-request error boundary
    // (an uncaught throw is fatal to the worker under Swoole, so a released
    // lease could never be observed there); the point is that the pool does NOT
    // rely on explicit cleanup in the happy path — defer returns the lease even
    // when the body threw before reaching any manual release.
    case 'reuse_throw':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $waitFor, &$conns): void {
            $pool = $makePool(4, $conns);
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $d): void {
                try {
                    $pool->query('SELECT A'); // leases + registers the defer release
                    throw new \RuntimeException('boom'); // body raises after leasing
                } catch (\Throwable) {
                    // swallowed at the boundary, like the request error handler
                } finally {
                    $d->push(true);
                }
            });
            $d->pop();
            $waitFor(
                static fn(): bool => $pool->poolStats()['leased'] === 0,
                "A's defer release ran despite the thrown body"
            ); // edge-020: was a fixed 0.02 s settle sleep
            $d2 = new Channel(1);
            Coroutine::create(static function () use ($pool, $d2): void {
                $pool->query('SELECT B');
                $d2->push(true);
            });
            $d2->pop();
        });
        echo $dump($conns) . "\n";
        break;

    // maxSize=1: while A holds the only connection, B blocks in acquire() and is
    // handed the SAME connection the instant A releases — pool bound holds, no
    // second socket opened, no deadlock.
    case 'exhaust_handoff':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $findCall, &$conns): void {
            $pool = $makePool(1, $conns);
            $leased = new Channel(1);
            $hold = new Channel(1);
            $done = new Channel(2);
            $bParked = new Channel(1);
            Coroutine::create(static function () use ($pool, $leased, $hold, $done): void {
                $pool->query('SELECT A');
                $leased->push(true);
                $hold->pop();      // keep the lease until told to release
                $done->push(true); // coroutine ends here → defer frees the conn
            });
            $leased->pop();
            Coroutine::create(static function () use ($pool, $done, $bParked): void {
                $bParked->push(true);     // B reached the borrow path
                $pool->query('SELECT B'); // …blocks until A frees the conn
                $done->push(true);
            });
            $bParked->pop(); // CAUSAL: B is parked in idle->pop() (edge-020)
            $hold->push(true);      // release A → B unblocks with the same conn
            $done->pop();
            $done->pop();
            $idxB = $findCall($conns, 'query:SELECT B');
            echo "idxB={$idxB}\n";
        });
        echo $dump($conns) . "\n";
        break;

    // Same hand-off, but the connection parked in idle DIES before it is handed
    // over (DB idle-timeout/failover during B's wait). The blocking borrow must
    // run the SAME liveness probe the non-blocking arm runs, retire the corpse
    // (close + freed slot) and hand B a FRESH connection — never lease a corpse.
    case 'exhaust_dead':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $findCall, &$conns): void {
            // Same always-probe law as 'dead_evict': the blocking-arm corpse
            // must still be retired (see the test's 'probe|close' assertion).
            $pool = $makePool(1, $conns, null, 0.0);
            $leased = new Channel(1);
            $hold = new Channel(1);
            $done = new Channel(1);
            $bParked = new Channel(1);
            Coroutine::create(static function () use ($pool, $leased, $hold): void {
                $pool->query('SELECT A');
                $leased->push(true);
                $hold->pop();      // keep the lease until told to release
            });                   // ends here → defer parks the (soon dead) conn
            $leased->pop();
            Coroutine::create(static function () use ($pool, $done, $bParked): void {
                $bParked->push(true);     // B reached the borrow path
                $pool->query('SELECT B'); // blocks in idle->pop(10.0)
                $done->push(true);
            });
            $bParked->pop(); // CAUSAL: B is parked in idle->pop() (edge-020)
            $conns[0]->alive = false; // the DB end dies while B waits
            $hold->push(true);        // A releases the corpse → B unblocks
            $done->pop();
            $idxB = $findCall($conns, 'query:SELECT B');
            echo "idxB={$idxB}\n";
        });
        echo $dump($conns) . "\n";
        break;

    // maxSize=1: A never releases, so B's acquire() blocks then THROWS a bounded
    // "pool exhausted" RuntimeException rather than hanging forever. (~10 s: the
    // DEFAULT acquireTimeout knob feeding idle->pop — proves the anti-deadlock
    // guard fires.)
    case 'exhaust_throw':
        run(static function () use ($makePool): void {
            $conns = [];
            $pool = $makePool(1, $conns);
            $leased = new Channel(1);
            $hold = new Channel(1);
            $bDone = new Channel(1);
            Coroutine::create(static function () use ($pool, $leased, $hold): void {
                $pool->query('SELECT A');
                $leased->push(true);
                $hold->pop(); // hold the only connection for the whole test
            });
            $leased->pop();
            Coroutine::create(static function () use ($pool, $bDone): void {
                try {
                    $pool->query('SELECT B');
                    $bDone->push('B:no-throw');
                } catch (\Throwable $e) {
                    $bDone->push('B:threw:' . $e->getMessage());
                }
            });
            $result = $bDone->pop();
            if (!is_string($result)) {
                fwrite(STDERR, "harness: B arm returned a non-string marker\n");
                exit(1);
            }
            echo $result . "\n";
            $hold->push(true); // let A finish so run() can exit
        });
        break;

    // A connection returned with an OPEN transaction is rolled back before it
    // re-enters idle, so the next lessee starts clean.
    case 'txn_rollback':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $waitFor, &$conns): void {
            $pool = $makePool(1, $conns);
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $d): void {
                $pool->beginTrans();      // marks the lease tx-pending
                $pool->query('SELECT A');
                $d->push(true);           // ends WITHOUT commit → dirty release
            });
            $d->pop();
            $waitFor(
                static fn(): bool => isset($conns[0]) && in_array('rollback', $conns[0]->calls, true)
                    && $pool->poolStats()['leased'] === 0,
                'the defer rollback + re-pool ran'
            ); // edge-020: was a fixed 0.02 s settle sleep
            $d2 = new Channel(1);
            Coroutine::create(static function () use ($pool, $d2): void {
                $pool->query('SELECT B'); // reuses the (rolled-back, clean) conn
                $d2->push(true);
            });
            $d2->pop();
        });
        echo $dump($conns) . "\n";
        break;

    // Leak-counter pin: a dirty release whose ROLLBACK throws must RETIRE the
    // connection (closed, never pushed idle) and free its created-slot, so a
    // maxSize=1 pool can still lease a fresh connection to the next coroutine.
    case 'rollback_fail':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $findCall, $waitFor, &$conns): void {
            $pool = $makePool(1, $conns);
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $d, &$conns): void {
                $pool->beginTrans();
                $conns[0]->rollbackThrows = true;
                $d->push(true); // ends WITHOUT commit; defer rollback throws
            });
            $d->pop();
            $waitFor(
                static fn(): bool => isset($conns[0]) && $conns[0]->closes === 1
                    && $pool->poolStats()['leased'] === 0,
                'the failed-rollback defer retired conn0 and freed the slot'
            ); // edge-020: was a fixed 0.02 s settle sleep
            $d2 = new Channel(1);
            Coroutine::create(static function () use ($pool, $d2): void {
                $pool->query('SELECT B'); // must open conn1, not hang/exhaust
                $d2->push(true);
            });
            $d2->pop();
            echo 'idxB=' . $findCall($conns, 'query:SELECT B') . "\n";
            echo 'conn0_closes=' . $conns[0]->closes . "\n";
        });
        echo $dump($conns) . "\n";
        break;

    // A pooled connection that fails its SELECT 1 liveness probe is CLOSED and
    // evicted, and a fresh connection is opened for the lessee — never handing
    // out a dead socket.
    case 'dead_evict':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $findCall, $waitFor, &$conns): void {
            // probeIdleAfter=0.0 keeps the historic probe-every-hand-off shape
            // so the dead-eviction law stays observable despite the fresh-skip
            // default; the fresh-skip positive arm is 'reuse' (default 1.0).
            $pool = $makePool(1, $conns, null, 0.0);
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $d): void {
                $pool->query('SELECT A');
                $d->push(true); // ends → conn0 returned to idle
            });
            $d->pop();
            $waitFor(
                static fn(): bool => $pool->poolStats()['leased'] === 0,
                "A's defer release ran (lease returned to idle)"
            ); // edge-020: was a fixed 0.02 s settle sleep
            $conns[0]->alive = false; // DB dropped the idle connection
            $d2 = new Channel(1);
            Coroutine::create(static function () use ($pool, $d2): void {
                $pool->query('SELECT B'); // pops dead conn0 → evict → open conn1
                $d2->push(true);
            });
            $d2->pop();
            $idxB = $findCall($conns, 'query:SELECT B');
            echo "idxB={$idxB}\n";
            echo 'conn0_closes=' . $conns[0]->closes . "\n";
        });
        echo $dump($conns) . "\n";
        break;

    // S188: the coroutine-id narrowing itself. currentCoroutineId() must hand
    // back the REAL positive cid inside a coroutine and -1 outside one. This is
    // the only place that distinction can be observed: PHPUnit never runs inside
    // a coroutine, so in the runner `Coroutine::getCid()` is -1 and the
    // in-coroutine result is indistinguishable from the out-of-coroutine one.
    // Read by reflection because the method is private and its two callers
    // (lease(), and the defer registered from it) only expose it as a
    // pool-vs-CLI branch, which cannot tell "real cid" from "some other int".
    case 'cid_narrowing':
        $read = static function (PooledMySQLConnection $pool): mixed {
            $method = new \ReflectionMethod(PooledMySQLConnection::class, 'currentCoroutineId');
            return $method->invoke($pool);
        };
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        $pool = $makePool(2, $conns);
        // Branch 1: no coroutine on the stack at all.
        $outside = $read($pool);
        echo 'outside_type=' . get_debug_type($outside) . "\noutside=" . var_export($outside, true) . "\n";
        run(static function () use ($pool, $read): void {
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $read, $d): void {
                // Branch 2: a live coroutine, so getCid() is a positive int.
                $inside = $read($pool);
                $d->push([$inside, Coroutine::getCid()]);
            });
            $pair = $d->pop();
            if (!is_array($pair)) {
                fwrite(STDERR, "harness: cid arm returned a non-list marker\n");
                exit(1);
            }
            [$inside, $actualCid] = $pair;
            echo 'inside_type=' . get_debug_type($inside) . "\ninside=" . var_export($inside, true) . "\n";
            // Pinned against the scheduler's own answer, so the assertion cannot
            // be satisfied by any hardcoded constant.
            echo 'inside_matches_scheduler=' . ($inside === $actualCid ? 'yes' : 'no') . "\n";
        });
        break;

    // v0.59 T6 pool-drift cell pins for the stats mirror: a point-in-time
    // poolStats() sample taken WHILE two coroutines hold leases must read
    // leased=2/created=2/idle=0, and after both coroutines end (their defer
    // releases park both connections) it must read leased=0/created=2/idle=2 —
    // the derived-idle law (created − leased) observable through real
    // lease/release traffic, exactly the server's shape.
    case 'stats':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $waitFor, &$conns): void {
            $pool = $makePool(2, $conns);
            $bMay = new Channel(1);
            $bLeased = new Channel(1);
            $done = new Channel(2);
            /** @var array{maxSize: int, created: int, leased: int, idle: int}|null $mid */
            $mid = null;
            Coroutine::create(static function () use ($pool, $bMay, $bLeased, $done, &$mid): void {
                $pool->query('SELECT A'); // lease 1 (conn0)
                $bMay->push(true);        // B may lease while A holds
                $bLeased->pop();          // both leases now live
                $mid = $pool->poolStats();
                $done->push(true);        // A ends here → defer releases conn0
            });
            Coroutine::create(static function () use ($pool, $bMay, $bLeased, $done): void {
                $bMay->pop();
                $pool->query('SELECT B'); // lease 2 (conn1)
                $bLeased->push(true);
                $done->push(true);        // B ends here → defer releases conn1
            });
            $done->pop();
            $done->pop();
            // edge-020: was a fixed 0.05 s settle sleep — bounded poll-until
            // instead, fail-loud if a defer release never lands.
            $waitFor(
                static fn(): bool => $pool->poolStats()['leased'] === 0,
                'both defer releases parked into idle'
            );
            $after = $pool->poolStats();
            if ($mid === null) {
                fwrite(STDERR, "harness: mid sample never taken\n");
                exit(1);
            }
            printf(
                "mid_leased=%d mid_created=%d mid_idle=%d\nafter_leased=%d after_created=%d after_idle=%d\n",
                $mid['leased'],
                $mid['created'],
                $mid['idle'],
                $after['leased'],
                $after['created'],
                $after['idle']
            );
        });
        break;

    // v0.59 T6 pool-drift cell pins for the acquireTimeout knob: a pool built
    // with 0.4 s must fail the parked waiter with the CONFIGURED value named
    // in the message and a wait actually bounded by it — proving the historic
    // hardcoded 10 s is now a constructor law on both hosts.
    case 'timeout_config':
        run(static function () use ($makePool): void {
            $conns = [];
            $pool = $makePool(1, $conns, 0.4);
            $leased = new Channel(1);
            $hold = new Channel(1);
            $bDone = new Channel(1);
            Coroutine::create(static function () use ($pool, $leased, $hold): void {
                $pool->query('SELECT A');
                $leased->push(true);
                $hold->pop(); // hold the only connection for the whole test
            });
            $leased->pop();
            Coroutine::create(static function () use ($pool, $bDone): void {
                $t0 = hrtime(true);
                try {
                    $pool->query('SELECT B');
                    $bDone->push('B:no-throw');
                } catch (\Throwable $e) {
                    $ms = (int) round((hrtime(true) - $t0) / 1_000_000);
                    $bDone->push('B:threw:' . $e->getMessage() . '|elapsed_ms=' . $ms);
                }
            });
            $result = $bDone->pop();
            if (!is_string($result)) {
                fwrite(STDERR, "harness: B arm returned a non-string marker\n");
                exit(1);
            }
            echo $result . "\n";
            $hold->push(true); // let A finish so run() can exit
        });
        break;

    // phlix-hub-edge-014 positive arm: with a probeIdleAfter threshold, a lease
    // that has been idle LONGER than the threshold is STILL probed before it is
    // handed out (the fresh-skip only covers sub-threshold hand-offs). Built
    // with a tiny 0.01 s threshold so the aged case is reached without a slow
    // wall-clock wait: A releases, we poll until conn0 is observed idle and has
    // aged past the 0.01 s gate, B pops → probe fires → the alive
    // conn is reused (conns=1). Distinguishes the age gate from an unconditional
    // skip. Stripping the `>= probeIdleAfter` comparison (making it always fresh)
    // reddens this: the probe vanishes.
    case 'probe_aged_probes':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $waitFor, &$conns): void {
            $pool = $makePool(4, $conns, null, 0.01); // 10 ms age gate
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $d): void {
                $pool->query('SELECT A');
                $d->push(true); // ends → conn0 returned to idle (stamped now)
            });
            $d->pop();
            $waitFor(
                static fn(): bool => $pool->poolStats()['leased'] === 0,
                "A's defer release stamped conn0 idle"
            ); // edge-020: was a fixed 0.05 s settle sleep
            // edge-020: age the lease past the 10 ms gate with a bounded poll; the
            // idle stamp happened no later than the leased==0 observation, so time
            // measured from here is a LOWER bound on the lease's true idle age.
            $ageStart = hrtime(true);
            $waitFor(
                static fn(): bool => (hrtime(true) - $ageStart) >= 10_000_000,
                'conn0 aged past the 10 ms fresh gate'
            );
            $d2 = new Channel(1);
            Coroutine::create(static function () use ($pool, $d2): void {
                $pool->query('SELECT B'); // aged → must probe, then reuse
                $d2->push(true);
            });
            $d2->pop();
        });
        echo $dump($conns) . "\n";
        break;

    // phlix-hub-edge-014 risk arm: a freshly-returned lease SKIPS the probe, so
    // a connection the DB dropped inside that sub-threshold window is handed to
    // the lessee and only surfaces on its first REAL query. Records that the
    // pool front detected the failure by the caller's own query — NOT by a
    // probe (no 'probe' marker), and opened no replacement socket at its layer
    // (conns stays 1): the bounded retry lives one layer down in the raw
    // connection. Proves the fresh-skip does not silently swallow a corpse.
    case 'corpse_rides_retry':
        /** @var list<RecordingConnection> $conns */
        $conns = [];
        run(static function () use ($makePool, $findCall, $waitFor, &$conns): void {
            $pool = $makePool(4, $conns, null, 1.0); // default fresh gate
            $d = new Channel(1);
            Coroutine::create(static function () use ($pool, $d): void {
                $pool->query('SELECT A');
                $d->push(true); // ends → conn0 idle, FRESH
            });
            $d->pop();
            $waitFor(
                static fn(): bool => $pool->poolStats()['leased'] === 0,
                "A's defer release ran (lease returned to idle)",
                0.5 // edge-020: fail LOUD rather than drift past the 1.0 s fresh gate
            ); // was a fixed 0.02 s settle sleep; meeting this bound keeps B's
               // borrow inside the 1.0 s fresh window, so the probe stays skipped
            $conns[0]->firstQueryDies = true; // socket died in the fresh window
            $threw = 'no';
            $d2 = new Channel(1);
            Coroutine::create(static function () use ($pool, $d2, &$threw): void {
                try {
                    $pool->query('SELECT B'); // fresh-skip → corpse handed out
                } catch (\RuntimeException) {
                    $threw = 'yes'; // surfaced on the first REAL query, bounded
                }
                $d2->push(true);
            });
            $d2->pop();
            echo "threw={$threw}\n";
            echo 'idxB=' . $findCall($conns, 'query:SELECT B') . "\n";
        });
        echo $dump($conns) . "\n";
        break;

    default:
        // Deliberately NOT signal-terminated: an unknown scenario is a genuine
        // error, and SwooleFixtureProcess reports the exit code plus this
        // stderr line rather than reading it as a sanctioned exit.
        fwrite(STDERR, "unknown scenario: {$scenario}\n");
        exit(2);
}

// S179: flush the markers, then die by SIGKILL so PHP's request shutdown never
// runs in a process that used Swoole coroutines. Never returns.
SwooleShutdownIsolation::terminateWithoutRequestShutdown();
