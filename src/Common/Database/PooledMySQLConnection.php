<?php

/**
 * Phlix hub component: Database.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Database;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Workerman\MySQL\Connection;

/**
 * Coroutine-aware MySQL connection POOL front.
 *
 * The default {@see PhlixMySQLConnection} is ONE socket shared by every
 * coroutine, serialised by a per-connection mutex (correct, but DB access is
 * effectively sequential within a worker). This front gives each coroutine its
 * OWN leased connection drawn from a bounded pool, so up to `maxSize` queries
 * run truly in parallel within a single worker — true async DB.
 *
 * Design — per-coroutine lease (NOT per-query borrow):
 *  - A coroutine leases a raw {@see PhlixMySQLConnection} on its first DB call
 *    and keeps it for the coroutine's whole lifetime, so a multi-statement
 *    transaction (`beginTrans … commitTrans`) is automatically affine to one
 *    connection. The lease is returned to the idle pool via
 *    {@see \Swoole\Coroutine::defer()} when the coroutine finishes.
 *  - Acquire creates a new connection on demand up to `maxSize`, then blocks
 *    (channel pop) until another coroutine releases one. `maxSize = 1`
 *    therefore degrades to fully-serialised single-connection behaviour.
 *  - Outside a coroutine (CLI migrations, cron) there is no concurrency, so a
 *    single dedicated connection is reused directly.
 *
 * This front never opens its own socket: it deliberately does NOT call the
 * parent constructor (which would `connect()`); it only ever delegates the
 * literal-SQL methods Phlix uses — `query()` plus the row-returning read
 * helpers `row()`/`single()`/`column()`, the `*Trans()` family and
 * `lastInsertId()` — to a leased raw connection. It intentionally does NOT
 * delegate the fluent query-builder (`select()`/`from()`/`where()`/…): that API
 * accumulates state on a single connection instance across calls, which is
 * incompatible with per-coroutine leasing; Phlix never uses it (always the
 * `query($sql, $params)` form).
 *
 * NOTE: selected when `connections.mysql.pool_enabled` is true, which is now the
 * DEFAULT (Track S / S9) after this front was validated against the live coroutine
 * runtime under load. Setting `DB_POOL_ENABLED=0` (`pool_enabled=false`) is the
 * documented fallback: it restores the proven single {@see PhlixMySQLConnection}
 * socket serialised by its per-connection coroutine mutex.
 *
 * @since 1.7
 * @psalm-suppress PropertyNotSetInConstructor The front intentionally does not
 *        call the parent constructor (which would open a socket). It delegates
 *        all queries to leased connections from the pool.
 */
final class PooledMySQLConnection extends Connection
{
    /** @var \Closure(): Connection Factory that opens one raw connection. */
    private \Closure $rawFactory;

    /** @var int Maximum number of raw connections the pool may open. */
    private int $maxSize;

    /** @var \Swoole\Coroutine\Channel|null Idle (released) connections, lazily created in-coroutine. */
    private ?\Swoole\Coroutine\Channel $idle = null;

    /** @var int How many raw connections have been opened (≤ maxSize). */
    private int $created = 0;

    /** @var float Seconds to wait for a connection before throwing "pool exhausted" (clamped to ≥ 0; 0 = fail immediately). */
    private float $acquireTimeout;

    /**
     * Minimum idle age (seconds) a released lease must reach before the next
     * borrow pays the `SELECT 1` liveness probe again (clamped to ≥ 0; 0 =
     * probe every hand-off, the historic behaviour). Freshly-returned sockets
     * demonstrably served a query moments ago — re-probing them added one
     * round-trip to EVERY pool hand-off (phlix-hub-edge-014).
     *
     * @var float
     */
    private float $probeIdleAfter;

    /**
     * When each currently-idle connection was pushed back, in hrtime seconds,
     * keyed by spl_object_id. Written by the defer-release in {@see lease()},
     * consumed (removed) by {@see shouldProbeIdleConnection()} on borrow.
     * Cleared wholesale in {@see closeConnection()}.
     *
     * @var array<int, float>
     */
    private array $idleSince = [];

    /** @var array<int, Connection> Active leases: coroutine id → its connection. */
    private array $leases = [];

    /** @var Connection|null The single connection used on the non-coroutine (CLI) path. */
    private ?Connection $cliConn = null;

    /**
     * Tracks whether the current leased connection has an uncommitted transaction.
     * This is needed because the parent Workerman\MySQL\Connection does not expose
     * inTransaction() publicly, so we track it ourselves.
     *
     * @var array<int, bool> coroutine id → tx-pending flag
     */
    private array $txPending = [];

    /**
     * @param string                              $host
     * @param int                                 $port
     * @param string                              $user
     * @param string                              $password
     * @param string                              $database
     * @param int                                 $maxSize    Pool ceiling (clamped to ≥ 1).
     * @param string                              $charset
     * @param (callable():Connection)|null $rawFactory Override for tests; defaults
     *        to opening a real {@see PhlixMySQLConnection}.
     * @param float                               $acquireTimeout Seconds to wait for a
     *        connection before throwing "pool exhausted" (clamped to ≥ 0; 0 = fail
     *        immediately). Default 10.0 preserves the historic behaviour.
     * @param float                               $probeIdleAfter Minimum idle age in
     *        seconds before a returned lease is liveness-probed again (clamped to ≥ 0;
     *        0 = probe every hand-off). Default 1.0 skips the extra SELECT 1 round-trip
     *        on the hottest reuse path (phlix-hub-edge-014).
     *
     * @psalm-suppress MissingParentConstructorCall Intentional: the front must
     *        not open a socket of its own; every query is delegated to a lease.
     */
    public function __construct(
        string $host,
        int $port,
        string $user,
        string $password,
        string $database,
        int $maxSize = 8,
        string $charset = 'utf8mb4',
        ?callable $rawFactory = null,
        float $acquireTimeout = 10.0,
        float $probeIdleAfter = 1.0
    ) {
        // Deliberately NOT calling parent::__construct() — see class docblock.
        $this->maxSize = max(1, $maxSize);
        $this->acquireTimeout = max(0.0, $acquireTimeout);
        $this->probeIdleAfter = max(0.0, $probeIdleAfter);
        $this->rawFactory = \Closure::fromCallable($rawFactory ?? static function () use (
            $host,
            $port,
            $user,
            $password,
            $database,
            $charset
        ): Connection {
            return new PhlixMySQLConnection($host, $port, $user, $password, $database, $charset);
        });
    }

    /**
     * @param string                          $query
     * @param array<int|string, mixed>|null    $params
     * @param int                              $fetchmode
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        return $this->lease()->query($query, $params, $fetchmode);
    }

    /**
     * Fetch a single row for a literal SQL string.
     *
     * Unlike {@see query()}, the parent's {@see Connection::row()} always fetches
     * a row regardless of the leading keyword, so it is the correct primitive for
     * a row-returning statement `query()` doesn't special-case (e.g. `EXPLAIN`).
     * Delegated like {@see query()} because it is stateless w.r.t. the fluent
     * builder when called with an explicit `$query`.
     *
     * @param string                        $query
     * @param array<int|string, mixed>|null  $params
     * @param int                            $fetchmode
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function row($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        return $this->lease()->row($query, $params, $fetchmode);
    }

    /**
     * Fetch a single scalar value for a literal SQL string. Delegated like
     * {@see query()}.
     *
     * @param string                        $query
     * @param array<int|string, mixed>|null  $params
     * @return string
     */
    #[\Override]
    public function single($query = '', $params = null)
    {
        return $this->lease()->single($query, $params);
    }

    /**
     * Fetch a single column (list of values) for a literal SQL string.
     * Delegated like {@see query()}.
     *
     * @param string                        $query
     * @param array<int|string, mixed>|null  $params
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function column($query = '', $params = null)
    {
        return $this->lease()->column($query, $params);
    }

    #[\Override]
    public function beginTrans(): bool
    {
        $conn = $this->lease();
        $cid = $this->currentCoroutineId();
        /** @var bool $result */
        $result = $conn->beginTrans();
        if ($result && $cid >= 0) {
            $this->txPending[$cid] = true;
        }
        return $result;
    }

    #[\Override]
    public function commitTrans(): bool
    {
        $conn = $this->lease();
        $cid = $this->currentCoroutineId();
        /** @var bool $result */
        $result = $conn->commitTrans();
        if ($cid >= 0) {
            unset($this->txPending[$cid]);
        }
        return $result;
    }

    #[\Override]
    public function rollBackTrans(): bool
    {
        $conn = $this->lease();
        $cid = $this->currentCoroutineId();
        /** @var bool $result */
        $result = $conn->rollBackTrans();
        if ($cid >= 0) {
            unset($this->txPending[$cid]);
        }
        return $result;
    }

    /**
     * @return string
     */
    #[\Override]
    public function lastInsertId()
    {
        return $this->lease()->lastInsertId();
    }

    /**
     * Close every connection the pool owns (CLI, idle and leased). Best-effort;
     * called on graceful worker shutdown.
     *
     * Guards Swoole Channel operations with a coroutine context check because
     * this may be called from signal handlers or destructors during worker
     * shutdown when no coroutine context is active.
     */
    #[\Override]
    public function closeConnection(): void
    {
        if ($this->cliConn !== null) {
            $this->cliConn->closeConnection();
            $this->cliConn = null;
        }
        // Only access Swoole Channel APIs when inside a coroutine context.
        // Calling Channel::isEmpty()/pop() outside a coroutine fatals with
        // "API must be called in the coroutine" during SIGTERM shutdown.
        if ($this->idle !== null && $this->currentCoroutineId() >= 0) {
            while (!$this->idle->isEmpty()) {
                /** @var Connection|false $conn */
                $conn = $this->idle->pop(0.001);
                if ($conn instanceof Connection) {
                    $conn->closeConnection();
                }
            }
        }
        foreach ($this->leases as $conn) {
            $conn->closeConnection();
        }
        $this->leases = [];
        $this->idleSince = [];
        $this->created = 0;
    }

    /**
     * Resolve the connection this caller should use: the coroutine's existing
     * lease, a freshly-acquired one (registered for return on coroutine end),
     * or the shared CLI connection when not inside a coroutine.
     */
    private function lease(): Connection
    {
        $cid = $this->currentCoroutineId();
        if ($cid < 0) {
            return $this->cliConn ??= ($this->rawFactory)();
        }

        if (isset($this->leases[$cid])) {
            return $this->leases[$cid];
        }

        $conn = $this->acquire();
        $this->leases[$cid] = $conn;
        \Swoole\Coroutine::defer(function () use ($cid): void {
            $released = $this->leases[$cid] ?? null;
            $hadPendingTx = isset($this->txPending[$cid]) && $this->txPending[$cid];
            unset($this->leases[$cid], $this->txPending[$cid]);
            if ($released === null || $this->idle === null) {
                return;
            }
            // Never return a dirty (open-transaction) connection to the pool.
            // Rollback any uncommitted transaction before reuse — an interrupted
            // coroutine must not poison the next lessee.
            // A rollback that fails or throws means the connection's transaction
            // state is unknown: RETIRE it (close, free the slot, log) and never
            // push it back idle, mirroring acquire()'s dead-connection arms. The
            // try/catch also guarantees the defer cannot abort before the slot
            // is either returned or released (no leaked `created` count).
            if ($hadPendingTx) {
                $rolledBack = false;
                try {
                    $rolledBack = $released->rollBackTrans() !== false;
                } catch (\Throwable $e) {
                    // Logging is best-effort: an uninitialised/unwritable logger
                    // must never abort the defer before the slot is released.
                    try {
                        LoggerFactory::get(LogChannels::DATABASE)->warning(
                            'PooledMySQLConnection: rollback on release threw; retiring connection: '
                            . $e->getMessage(),
                        );
                    } catch (\Throwable) {
                        // Fall through to retire the connection.
                    }
                }
                if (!$rolledBack) {
                    try {
                        $released->closeConnection();
                    } catch (\Throwable) {
                        // Best-effort: the slot is released regardless.
                    }
                    $this->created--;
                    return;
                }
            }
            // Age the connection on return (phlix-hub-edge-014): the borrow
            // side compares this stamp against probeIdleAfter to decide
            // whether the lease is fresh enough to skip the SELECT 1 probe.
            $this->idleSince[spl_object_id($released)] = hrtime(true) / 1_000_000_000;
            $this->idle->push($released);
        });

        return $conn;
    }

    /**
     * Take an idle connection, open a new one while under the ceiling, or block
     * until another coroutine releases one.
     */
    private function acquire(): Connection
    {
        $this->idle ??= new \Swoole\Coroutine\Channel($this->maxSize);

        // Guard: Skip Channel access if not in a coroutine (SIGTERM shutdown)
        if ($this->currentCoroutineId() < 0) {
            // Non-coroutine path: bounded poll loop (no recursion, no stack growth).
            // CLI/cron never has true parallelism, so polling is acceptable.
            $deadline = hrtime(true) + (int) ($this->acquireTimeout * 1_000_000_000.0);
            while (hrtime(true) < $deadline) {
                if ($this->created < $this->maxSize) {
                    $this->created++;
                    try {
                        return ($this->rawFactory)();
                    } catch (\Throwable $e) {
                        $this->created--;
                        throw $e;
                    }
                }
                usleep(100_000); // 100 ms between polls
            }
            throw new \RuntimeException(sprintf(
                'pool exhausted: could not acquire a connection within %g s',
                $this->acquireTimeout
            ));
        }

        if (!$this->idle->isEmpty()) {
            /** @var Connection $conn */
            $conn = $this->idle->pop();
            // Age-gated liveness (phlix-hub-edge-014): a lease returned moments
            // ago demonstrably worked and skips the probe; one that has aged
            // past probeIdleAfter still pays it. A rare corpse inside the fresh
            // window rides the raw connection's bounded one-shot query retry
            // (see isConnectionAlive() docs) instead of costing every reuse an
            // extra round-trip.
            if (!$this->shouldProbeIdleConnection($conn) || $this->isConnectionAlive($conn)) {
                return $conn;
            }
            // Dead connection removed from pool — not added back. Close it
            // first so its (possibly not-fully-dead) socket FD is released
            // immediately instead of lingering until GC; otherwise a burst
            // of DB-side connection drops (idle timeout/failover) churns FDs.
            $conn->closeConnection();
            $this->created--;
            return $this->acquire();
        }

        if ($this->created < $this->maxSize) {
            // Reserve the slot BEFORE the connect yields, so concurrent
            // acquirers can't collectively exceed maxSize.
            $this->created++;
            try {
                return ($this->rawFactory)();
            } catch (\Throwable $e) {
                $this->created--;
                throw $e;
            }
        }

        // Pool exhausted — block-wait with timeout. Swoole yields to the
        // scheduler while waiting, so other coroutines remain runnable.
        // pop() returns false on timeout (Swoole 4.x) or throws (Swoole 5+).
        /** @var Connection|false $conn */
        $conn = $this->idle->pop($this->acquireTimeout);
        if ($conn === false) {
            throw new \RuntimeException(sprintf(
                'pool exhausted: no idle connection available after %g s',
                $this->acquireTimeout
            ));
        }
        // Liveness parity with the non-blocking arm above, by the same age law:
        // the risk window is how long THIS connection sat idle since its holder
        // released it (the stamp), not how long the waiter was parked — the DB
        // reaps idle sockets (wait_timeout / failover), so an aged hand-off is
        // probed and retired-and-retried (bounded: each retirement frees a
        // created-slot, so the recursion ends at a live or fresh connection, or
        // at the throw above), while a freshly-returned one rides the raw
        // connection's bounded query retry like the non-blocking arm.
        if (!$this->shouldProbeIdleConnection($conn) || $this->isConnectionAlive($conn)) {
            return $conn;
        }
        $conn->closeConnection();
        $this->created--;
        return $this->acquire();
    }

    /**
     * Snapshot of the pool's own counters, for observability and the
     * exhaustion reproduction. Best-effort: the coroutine scheduler can
     * interleave between the individual reads, so treat the values as a
     * point-in-time sample, not a lock.
     *
     * `idle` is derived as `created − leased` rather than read from the Swoole
     * Channel, because every created connection is either leased, sitting in
     * the idle channel, or transiently being liveness-probed by acquire() —
     * so the arithmetic (clamped at 0) is the channel contents plus the probe,
     * and it is readable outside a coroutine too (Channel methods are not).
     * The lazily-made CLI connection of {@see lease()} never enters `created`
     * on either host, so it is deliberately invisible here as well — the
     * ledger mirrors the server shape exactly (v0.59 T6 pool-drift cells).
     *
     * @return array{maxSize: int, created: int, leased: int, idle: int}
     */
    public function poolStats(): array
    {
        $leased = count($this->leases);
        return [
            'maxSize' => $this->maxSize,
            'created' => $this->created,
            'leased' => $leased,
            'idle' => max(0, $this->created - $leased),
        ];
    }

    /**
     * Quick sanity-check that a pooled connection is still usable.
     *
     * A connection can go dead if the DB server closed it (idle timeout, OOM,
     * failover) while it sat in the idle pool. Returning a dead connection to
     * the next lessee would cause a cryptic "server has gone away" on the first
     * query. Running a cheap SELECT 1 round-trip detects this without requiring
     * a full reconnect.
     *
     * Post phlix-hub-edge-014 this probe is paid only by leases that have been
     * idle at least {@see $probeIdleAfter} seconds (see
     * {@see shouldProbeIdleConnection()}). A corpse inside the fresh window
     * instead surfaces on its first real query and rides the bounded one-shot
     * statement replay the raw {@see PhlixMySQLConnection::execute()} performs
     * on a gone-away socket (reconnect + replay once, rethrow otherwise) —
     * one rare recovery round-trip traded against an extra RTT on EVERY
     * hot-path hand-off. The pool front itself never re-loops a failed query:
     * the retry stays exactly one deep at the raw layer.
     */
    private function isConnectionAlive(Connection $conn): bool
    {
        try {
            $conn->query('SELECT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Must a popped idle connection pay the SELECT 1 liveness probe?
     *
     * Fresh (idle age < probeIdleAfter) → skip it: the socket demonstrably
     * served a query moments ago. Aged out → probe it. A connection with no
     * recorded stamp is treated as AGED (fail-safe: probe whenever we cannot
     * tell — every real defer-release writes the stamp before the push, so an
     * unstamped borrow means an unexpected shape, not a fresh lease).
     *
     * The stamp is consumed on read: each hand-off consults it exactly once,
     * which is also what keeps the map from growing across re-pools.
     */
    private function shouldProbeIdleConnection(Connection $conn): bool
    {
        $releasedAt = $this->idleSince[spl_object_id($conn)] ?? null;
        unset($this->idleSince[spl_object_id($conn)]);
        if ($releasedAt === null) {
            return true;
        }
        return ((float) hrtime(true) / 1_000_000_000.0) - $releasedAt >= $this->probeIdleAfter;
    }

    /**
     * Current Swoole coroutine id, or -1 when not in a coroutine / no Swoole.
     *
     * ⚠ S188 — the `is_int()` guard is load-bearing for STATIC ANALYSIS and must
     * not be removed. PHPStan bundles jetbrains/phpstorm-stubs, whose
     * `swoole/Swoole/Coroutine.stub` annotates `getCid()` as `@return mixed`, and
     * that stub takes precedence over ext-swoole's real `int` return type — so
     * PHPStan infers `mixed` whether or not the extension is loaded (measured
     * both ways; the phpstan CI job installs `json, pcntl, posix` only). Handing
     * that value straight back from an `int` method was the single `return.type`
     * error that had kept hub master's PHPStan check red, which is worse than a
     * missing gate: a genuinely new error arrives as "still 1 failure".
     *
     * Psalm reflects the REAL extension (its CI job installs swoole on purpose,
     * for `\Swoole\Coroutine\Channel`), so to Psalm the guard reads as redundant
     * — hence the suppression rather than dropping a guard a sibling tool needs.
     * Identical construct and rationale to
     * {@see PhlixMySQLConnection::currentCoroutineId()}.
     *
     * Falling back to -1 (rather than 0) keeps the failure direction safe: a
     * caller that cannot learn its coroutine id takes the shared non-coroutine
     * connection instead of colliding with cid 0's lease.
     *
     * @psalm-suppress RedundantCondition,TypeDoesNotContainType
     */
    private function currentCoroutineId(): int
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            return -1;
        }
        $cid = \Swoole\Coroutine::getCid();
        return is_int($cid) ? $cid : -1;
    }
}
