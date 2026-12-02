<?php

/**
 * Process-isolated end-to-end smoke for the B4 transaction-scoped coroutine
 * mutex on {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection}.
 *
 * Run by `PhlixMySQLConnectionTest::testConcurrentTransactionSerialisesSecondCoroutine()`
 * ({@see \Phlix\Hub\Tests\Unit\Common\Database\PhlixMySQLConnectionTest})
 * in a CHILD php process: nested Swoole coroutines inside the PHPUnit runner
 * can segfault (exit 139) — the exact runtime fragility this mutex guards
 * against — so the real cross-coroutine Channel hand-off is proven here, out
 * of process, where a crash cannot take the suite down with it.
 *
 * Two coroutines share ONE connection (SQLite-backed PDO, no MySQL server):
 *   - A opens a transaction, causally releases B onto the mutex and polls
 *     until B is parked on it, all while holding the lock.
 *   - B (started after A) tries to open a transaction on the SAME connection.
 *
 * B must block on the per-connection mutex until A commits. On success the
 * markers print in the order: A:begin, B:try-begin, A:commit, B:begin.
 *
 * Emits ONLY those markers on stdout (swoole trace/debug noise is silenced via
 * the log level) so the parent can assert the ordering deterministically.
 *
 * ⚠ S179 — this script MUST end by SIGKILLing itself via
 * {@see \Phlix\Hub\Tests\Support\SwooleShutdownIsolation::terminateWithoutRequestShutdown()}.
 * Under CI's `coverage: xdebug` shape PHP's request shutdown segfaults on the
 * coroutine stacks Swoole already freed (exit 139, measured; exit 0 without
 * xdebug), and the crash used to be invisible because the parent launched this
 * script with `shell_exec('… 2>/dev/null')`, which discards the exit status.
 * Removing the terminator fails
 * `PhlixMySQLConnectionTest::testConcurrentTransactionSerialisesSecondCoroutine()`
 * on BOTH coverage drivers.
 */

declare(strict_types=1);

// Silence swoole's reactor/coroutine TRACE/DEBUG chatter so stdout is clean.
if (\function_exists('swoole_async_set')) {
    \swoole_async_set(['log_level' => 5 /* SWOOLE_LOG_ERROR */, 'trace_flags' => 0]);
}

require __DIR__ . '/../../../../../vendor/autoload.php';

use Phlix\Hub\Tests\Support\SwooleShutdownIsolation;
use Phlix\Hub\Tests\Support\TransactionLockConnection;

/** @var list<string> $order */
$order = [];

// phlix-hub-edge-020: the poll tick for the bounded wait below — the wait
// loops a deadline, it never sleeps a fixed settle duration.
const LOCK_SMOKE_POLL_TICK_SECONDS = 0.0025;

/**
 * phlix-hub-edge-020: bounded deadline+poll wait, fail-loud on expiry. A
 * pinned hang reddens the parent test (RuntimeException -> non-SIGKILL exit)
 * instead of racing — or silently losing — a fixed settle sleep.
 *
 * @param callable():bool $condition
 */
$waitLock = static function (callable $condition, string $what, float $timeoutSeconds = 5.0): void {
    $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);
    while ($condition() !== true) {
        if (hrtime(true) >= $deadline) {
            throw new \RuntimeException("smoke hang: [{$what}] not met within {$timeoutSeconds}s");
        }
        \Swoole\Coroutine::sleep(LOCK_SMOKE_POLL_TICK_SECONDS);
    }
};

\Swoole\Coroutine\run(static function () use (&$order, $waitLock): void {
    $conn = TransactionLockConnection::create();
    $done = new \Swoole\Coroutine\Channel(2);
    $bMay = new \Swoole\Coroutine\Channel(1);

    // Coroutine A: hold the transaction, hand B the go-signal, and poll until
    // B is parked on the mutex (edge-020: causal + bounded, no fixed sleeps).
    \Swoole\Coroutine::create(static function () use ($conn, $bMay, $waitLock, &$order, $done): void {
        $conn->beginTrans();
        $order[] = 'A:begin';
        $bMay->push(true); // hand B permission to reach the mutex while A holds it
        // edge-020: was a fixed 0.05 s yield sleep — poll the causal marker with
        // a bounded, fail-loud deadline instead.
        $waitLock(
            static function () use (&$order): bool {
                return in_array('B:try-begin', $order, true);
            },
            'B attempted beginTrans while A held the mutex'
        );
        $order[] = 'A:commit';
        $conn->commitTrans();
        $done->push(true);
    });

    // Coroutine B: start only after A's hand-off (A holds the mutex already),
    // then begin a transaction on the SAME connection — it must wait for A.
    \Swoole\Coroutine::create(static function () use ($conn, $bMay, &$order, $done): void {
        $bMay->pop(); // CAUSAL start gate: A already holds the tx mutex (was a fixed sleep)
        $order[] = 'B:try-begin';
        $conn->beginTrans(); // blocks until A commits
        $order[] = 'B:begin';
        $conn->commitTrans();
        $done->push(true);
    });

    $done->pop();
    $done->pop();
});

echo implode("\n", $order) . "\n";

// S179: flush the markers, then die by SIGKILL so PHP's request shutdown never
// runs in a process that used Swoole coroutines. Never returns.
SwooleShutdownIsolation::terminateWithoutRequestShutdown();
