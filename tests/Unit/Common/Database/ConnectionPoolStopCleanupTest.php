<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Database;

use Closure;
use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Tests\Support\ConnectionPoolTestControl;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Workerman\Connection\TcpConnection;
use Workerman\MySQL\Connection;
use Workerman\Worker;

/**
 * phlix-hub-edge-004 — the ORDERING LAWS of the worker-stop DB cleanup.
 *
 * `ConnectionPool::armWorkerStopCleanup()` chains three legs onto one hook in a
 * fixed order: the `onWorkerStop` that was already installed runs FIRST, then
 * every client connection on the worker is closed, then the pool is drained.
 * The order is not cosmetic. Under the Swoole runtime a client connection's
 * onClose handler may write to the DB (relay-session teardown), and such a
 * write re-memoises a coroutine-hooked PDO socket. If the pool had already been
 * drained, that socket is still open when the process reaches RSHUTDOWN and
 * fatals the worker on every SIGTERM/SIGINT. `Worker::stop()` closes
 * connections only AFTER `onWorkerStop`, so the hook has to close them itself,
 * before calling `closeAll()`.
 *
 * Nothing pinned any of this before: the method had no test at all, so swapping
 * the two closes was a silent edit. Every ordering assertion here is
 * position-sensitive — move `self::closeAll()` above the
 * `foreach ($w->connections …)` loop in src/Common/Database/ConnectionPool.php
 * and the legs redden on the recorded order, not on a count that a swap
 * preserves.
 *
 * The doubles are socket-free by construction: neither fake calls its parent
 * constructor, so no MySQL handshake and no stream is ever opened. The pool memo
 * is primed through the reflection seam the repo already documents (the same
 * one ConnectionPoolTestControl snapshots), and that trait restores every
 * static afterwards — executionOrder is "random", and a leaked drain would hand
 * the next suite an empty pool.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Database
 */
final class ConnectionPoolStopCleanupTest extends TestCase
{
    use ConnectionPoolTestControl;

    /** @var list<string> Event log shared by every fake built inside one test. */
    private array $stopLog = [];

    /**
     * Law 1: whatever `onWorkerStop` already held is chained, and chained FIRST.
     *
     * Arming must not starve the hook that was there before it — the relay and
     * federation workers install their own stop handling, and the DB cleanup is
     * bolted on after theirs.
     */
    public function testThePreviousHookRunsBeforeAnythingIsClosed(): void
    {
        $worker = new Worker();
        $worker->onWorkerStop = $this->previousHook();
        $this->primeMemo(['mysql' => $this->poolConnection('mysql')]);
        $worker->connections = [$this->clientConnection('relay')];

        $this->arm($worker)($worker);

        self::assertSame(['previous', 'client:relay', 'pool:mysql'], $this->stopLog);
    }

    /**
     * Law 2: every client connection closes before ANY pool connection does.
     *
     * This is the mutation the finding is about: moving `self::closeAll()` above
     * the `foreach` keeps the same events in the log and still fatals the worker
     * in production, so the relative ORDER is the only thing a test can see —
     * and it is the whole contract.
     */
    public function testClientConnectionsAreClosedBeforeThePoolDrain(): void
    {
        $worker = new Worker();
        $this->primeMemo([
            'mysql'   => $this->poolConnection('mysql'),
            'metrics' => $this->poolConnection('metrics'),
        ]);
        $worker->connections = [
            $this->clientConnection('server'),
            $this->clientConnection('client'),
        ];

        $this->arm($worker)($worker);

        $lastClientClose = null;
        $firstPoolClose = null;
        foreach ($this->stopLog as $index => $event) {
            if (str_starts_with($event, 'client:')) {
                $lastClientClose = $index;
            } elseif ($firstPoolClose === null && str_starts_with($event, 'pool:')) {
                $firstPoolClose = $index;
            }
        }

        self::assertNotNull($lastClientClose, 'the stop hook must close the worker connections');
        self::assertNotNull($firstPoolClose, 'the stop hook must drain the pool');
        self::assertLessThan(
            $firstPoolClose,
            $lastClientClose,
            'a client onClose may write to the DB; draining the pool first leaves that '
                . 'socket open into RSHUTDOWN, which fatals the worker on every stop'
        );
        self::assertSame(
            ['client:server', 'client:client', 'pool:mysql', 'pool:metrics'],
            $this->stopLog
        );
    }

    /**
     * Law 3: the drain empties the memo, not just the sockets.
     *
     * A closed-but-still-memoised entry would hand the next request in a
     * restarting worker a dead connection instead of a fresh one.
     */
    public function testTheHookEmptiesThePoolMemo(): void
    {
        $worker = new Worker();
        $this->primeMemo([
            'mysql'   => $this->poolConnection('mysql'),
            'metrics' => $this->poolConnection('metrics'),
            'txn'     => $this->poolConnection('txn'),
        ]);

        $this->arm($worker)($worker);

        self::assertSame(['pool:mysql', 'pool:metrics', 'pool:txn'], $this->stopLog);
        self::assertSame([], $this->memo(), 'closeAll() must leave no memoised socket behind');
    }

    /**
     * The `is_callable($previous)` guard: a worker that never had a stop hook
     * must still be cleaned up — arming is what lets an unhooked worker exit
     * cleanly, and it is the common case for a freshly built relay worker.
     */
    public function testTheHookDrainsEvenWhenNoPreviousHookWasInstalled(): void
    {
        $worker = new Worker();
        self::assertNull($worker->onWorkerStop);
        $this->primeMemo(['mysql' => $this->poolConnection('mysql')]);
        $worker->connections = [$this->clientConnection('relay')];

        $this->arm($worker)($worker);

        self::assertSame(['client:relay', 'pool:mysql'], $this->stopLog);
        self::assertSame([], $this->memo());
    }

    /**
     * The chained hook is invoked with the SAME worker Workerman passes to the
     * stop callback — a previous hook that tears down per-worker state cannot
     * do that against null or a different instance.
     */
    public function testThePreviousHookReceivesTheWorkerBeingStopped(): void
    {
        $worker = new Worker();
        $record = $this->recorder();
        $seen = null;
        $worker->onWorkerStop = static function (Worker $w) use ($record, &$seen): void {
            $seen = $w;
            $record('previous');
        };
        $this->primeMemo(['mysql' => $this->poolConnection('mysql')]);

        $this->arm($worker)($worker);

        self::assertSame($worker, $seen);
        self::assertSame(['previous', 'pool:mysql'], $this->stopLog);
    }

    /**
     * The drain follows the worker handed to the callback, not the one that was
     * armed. `Worker::stop()` calls the hook as `($cb)($this)`, so the two are
     * the same object in production — but the implementation reads `$w`, and a
     * refactor that captured the armed worker instead would close the wrong set
     * the moment a worker is armed on behalf of another.
     */
    public function testTheDrainClosesTheConnectionsOfTheWorkerPassedInAtCallTime(): void
    {
        $armed = new Worker();
        $armed->connections = [$this->clientConnection('armed')];
        $stopping = new Worker();
        $stopping->connections = [$this->clientConnection('stopping')];
        $this->primeMemo(['mysql' => $this->poolConnection('mysql')]);

        $this->arm($armed)($stopping);

        self::assertSame(
            ['client:stopping', 'pool:mysql'],
            $this->stopLog,
            'the hook must close the connections of the worker it was invoked with'
        );
    }

    /**
     * Every client connection is closed exactly once, and no pool socket is
     * closed twice — a double drain would be a second mutation the ordering
     * laws could otherwise hide behind.
     */
    public function testNothingIsClosedTwice(): void
    {
        $worker = new Worker();
        $this->primeMemo([
            'mysql' => $this->poolConnection('mysql'),
            'txn'   => $this->poolConnection('txn'),
        ]);
        $worker->connections = [
            $this->clientConnection('a'),
            $this->clientConnection('b'),
            $this->clientConnection('c'),
        ];

        $this->arm($worker)($worker);

        self::assertSame(
            ['client:a', 'client:b', 'client:c', 'pool:mysql', 'pool:txn'],
            $this->stopLog,
            'each connection must be closed once, clients first, pool second'
        );
    }

    /**
     * Arm the cleanup on $worker and hand back the hook it installed.
     *
     * The instanceof guard restates what the method guarantees (a Closure left
     * on onWorkerStop) and re-types the untyped public property for both
     * analysers; an assertion-style callable check would not, because psalm
     * intersects its narrowing onto the property's modeled type.
     */
    private function arm(Worker $worker): Closure
    {
        ConnectionPool::armWorkerStopCleanup($worker);

        $hook = $worker->onWorkerStop;
        if (!$hook instanceof Closure) {
            self::fail('armWorkerStopCleanup() must leave a Closure on $worker->onWorkerStop');
        }

        return $hook;
    }

    /**
     * @return Closure(string): void Appends one event to this test's log.
     */
    private function recorder(): Closure
    {
        return function (string $event): void {
            $this->stopLog[] = $event;
        };
    }

    /**
     * A stand-in for whatever `onWorkerStop` held before arming.
     *
     * @return Closure(Worker): void
     */
    private function previousHook(): Closure
    {
        $record = $this->recorder();

        return static function (Worker $w) use ($record): void {
            $record('previous');
        };
    }

    /**
     * A worker client connection that logs its close() instead of touching a
     * stream. Only close() is overridden — that is the single member the code
     * under test reaches for on `$w->connections`.
     */
    private function clientConnection(string $label): TcpConnection
    {
        return new class ($label, $this->recorder()) extends TcpConnection {
            /**
             * @psalm-suppress MissingParentConstructorCall Intentional: no socket in tests.
             *
             * @param Closure(string): void $record
             */
            public function __construct(
                private readonly string $label,
                private readonly Closure $record
            ) {
                // The parent constructor is what increments
                // TcpConnection::$statistics['connection_count'] and registers the
                // instance in the static connection table, so the inherited
                // destructor has to be disarmed: run against a double that never
                // incremented the tally it would decrement somebody else's count
                // and, at zero, call Worker::stopAll() in the middle of the suite.
                $this->isSafe = false;
            }

            #[\Override]
            public function close(mixed $data = null, bool $raw = false): void
            {
                ($this->record)('client:' . $this->label);
            }
        };
    }

    /**
     * A memoised pool connection that logs its closeConnection() and never
     * dials: the vendored constructor opens a PDO socket, so it is not called.
     */
    private function poolConnection(string $poolName): Connection
    {
        return new class ($poolName, $this->recorder()) extends Connection {
            /**
             * @psalm-suppress MissingParentConstructorCall Intentional: no socket in tests.
             *
             * @param Closure(string): void $record
             */
            public function __construct(
                private readonly string $poolName,
                private readonly Closure $record
            ) {
            }

            /**
             * @return void
             */
            #[\Override]
            public function closeConnection()
            {
                ($this->record)('pool:' . $this->poolName);
            }
        };
    }

    /**
     * Replace the pool memo (the private static the seam exists for).
     *
     * @param array<string, Connection> $entries
     */
    private function primeMemo(array $entries): void
    {
        self::poolMemo()->setValue(null, $entries);
    }

    /**
     * @return array<string, Connection> The memo as it stands right now.
     */
    private function memo(): array
    {
        /** @var array<string, Connection> $memo */
        $memo = self::poolMemo()->getValue();

        return $memo;
    }

    private static function poolMemo(): ReflectionProperty
    {
        return new ReflectionProperty(ConnectionPool::class, 'connections');
    }
}
