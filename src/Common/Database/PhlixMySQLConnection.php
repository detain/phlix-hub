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
use Phlix\Shared\Database\MysqlError;
use Phlix\Shared\Database\MysqlRetryPolicy;
use Phlix\Shared\Database\MysqlTxLockState;
use Phlix\Shared\Database\TxEnd;
use Phlix\Shared\Database\UpsertSyntax;
use Workerman\MySQL\Connection;

/**
 * Workerman MySQL Connection with the Phlix bug-fixes applied.
 *
 * ## 1. Positional-binding re-key (`bindMore()`)
 *
 * `workerman/mysql` v1.0.9 (the latest tagged release as of writing)
 * has a `bindMore()` implementation that calls `array_keys($parray)`
 * and feeds the raw integer keys (0, 1, 2, …) straight into PDO::bindParam.
 * PHP 8.x's PDO is strict: param-index zero throws
 * "PDOStatement::bindParam(): Argument #1 ($param) must be greater than
 *  or equal to 1".
 *
 * The hub's queries use the natural `$db->query($sql, [$a, $b])` pattern
 * (positional arrays), which exercises that buggy path on every call
 * (e.g. saving hub settings). Rather than re-key every call site to
 * named placeholders or `[1 => $a, 2 => $b]`, we normalise here once.
 *
 * Associative (named) arrays pass through untouched — but their keys must be
 * colon-free (`['id' => $id]`, never `[':id' => $id]`): workerman's `bind()`
 * prepends the `':'` itself, so a leading colon produces the placeholder
 * `'::id'`, which PDO rejects with `SQLSTATE[HY093] Invalid parameter number:
 * parameter was not defined`. Mirrors phlix-server's identical fix.
 *
 * ## 2. utf8mb4 charset default
 *
 * The parent defaults to the legacy 'utf8' alias (= utf8mb3). The schema is
 * utf8mb4 / utf8mb4_unicode_ci, and the parent connects with native prepared
 * statements (`PDO::ATTR_EMULATE_PREPARES = false`) plus a `SET NAMES` init
 * command. On a utf8mb3 connection MySQL 8 tags every bound string parameter
 * utf8mb3_general_ci and then REFUSES to widen it into a utf8mb4_unicode_ci
 * column on INSERT/UPDATE ("SQLSTATE[HY000] 3988: Conversion from collation
 * utf8mb3_general_ci into utf8mb4_unicode_ci impossible for parameter").
 * Connecting as utf8mb4 keeps parameters and columns in the same character
 * set so that conversion never happens.
 *
 * ## 3. Per-connection coroutine mutex (`query()`)
 *
 * Under the Swoole event loop every HTTP request runs in its own coroutine,
 * but the DI container shares ONE Connection instance across all of them.
 * `workerman/mysql` wraps a single PDO socket, and Swoole's runtime hook
 * yields the coroutine while a query waits on that socket — so without a guard
 * a second coroutine can start a query on the same socket mid-flight. That
 * corrupts the shared socket and produces fatals like "Socket#N has already
 * been bound to another coroutine", "2014 Cannot execute queries while other
 * unbuffered queries are active", a `prepare()` that silently returns `false`
 * ("Call to a member function bindParam() on false") and "fetchAll() on null"
 * — exactly what the hub's parallel My-Servers / dashboard widget fetches
 * triggered (→ worker crash → 500). Serialising every query on a per-
 * connection coroutine mutex makes each query atomic w.r.t. other coroutines.
 *
 * ## 4. Emulated + buffered prepared statements (`connect()`)
 *
 * Even with the mutex serialising queries, NATIVE prepares (the parent's
 * default) keep per-statement state on the coroutine-hooked MySQL socket that
 * leaks across coroutine yields, wedging the connection so the next
 * `prepare()` returns `false` / params desync (HY093). {@see connect()} forces
 * emulated + fully-buffered prepares so `prepare()` is client-side only and
 * every result is consumed immediately — no socket state survives a yield.
 * This is the fix that actually eliminated the pairing/login 500s (#3's mutex
 * alone did not).
 *
 * ## 5. Transaction-scoped coroutine mutex (`beginTrans()`/`commitTrans()`/`rollBackTrans()`)
 *
 * The #3 mutex makes a SINGLE `query()` atomic w.r.t. other coroutines, but
 * an explicit multi-statement transaction (`beginTrans()` … several queries …
 * `commitTrans()`) — or a `SELECT … FOR UPDATE` immediately followed by an
 * `UPDATE` — releases the mutex BETWEEN statements. On the shared socket a
 * second coroutine's query can then interleave INTO THE MIDDLE of the first
 * coroutine's open transaction: it runs on the same PDO/socket, so its
 * statement executes inside the first coroutine's transaction (and its own
 * `commitTrans()`/autocommit can commit or roll back the first coroutine's
 * uncommitted work), corrupting transaction and row-lock semantics
 * (e.g. defeating the `FOR UPDATE` double-claim guard).
 *
 * {@see beginTrans()} therefore acquires the #3 mutex for the WHOLE
 * transaction and {@see commitTrans()}/{@see rollBackTrans()} release it —
 * always, including on exception paths (try/finally). While one coroutine
 * holds the transaction, any other coroutine's `query()`/`beginTrans()`
 * blocks on the same Channel until the holder commits or rolls back.
 *
 * Re-entrancy: the transaction holder is tracked in the SAME
 * {@see $queryLockHolder} field the per-query mutex uses, so a `query()`
 * issued BY the transaction-holding coroutine sees `queryLockHolder === cid`
 * and runs reentrantly without re-acquiring (it would otherwise deadlock
 * against its own transaction). The shared machine's open-transaction flag
 * ({@see MysqlTxLockState} nesting — the retired `$inTransaction` bool) marks
 * so per-`query()` release leaves the transaction lock intact and only
 * `commitTrans()`/`rollBackTrans()` releases it. Outside a coroutine (CLI
 * migrations, cron; coroutine id `< 0`) there is no concurrency, so
 * transactions run directly with no Channel — exactly like {@see query()}.
 *
 * @psalm-suppress PropertyNotSetInConstructor
 *   The parent Connection declares untyped query-builder properties
 *   (e.g. `$table`) it only initialises lazily; our constructor just forwards
 *   to the parent, so Psalm's not-set-in-constructor check is a parent concern.
 */
final class PhlixMySQLConnection extends Connection
{
    /**
     * Binary semaphore that serialises socket access across coroutines.
     *
     * Created lazily on first use because a Swoole\Coroutine\Channel can only
     * exist inside the coroutine runtime (not at construction / CLI time).
     *
     * @var \Swoole\Coroutine\Channel|null
     */
    private ?\Swoole\Coroutine\Channel $queryLock = null;

    /** @var int Coroutine id currently holding {@see $queryLock}, or -1 when free. */
    private int $queryLockHolder = -1;

    /**
     * The shared transaction-mutex state machine (TXMUTEX-B retrofit). One
     * ledger object per connection; it carries what the retired
     * `$inTransaction` and `$txPoisoned` bools used to hold: the holder
     * identity of the whole-transaction claim (an open transaction reads as
     * `nestingLevel() > 0`), the one-shot poison mark, and the release
     * ordering laws (§1.5 push-last). Lazily minted — the machine performs no
     * I/O and holds no Swoole type, so unlike the Channel above it needs no
     * coroutine runtime to come into existence.
     *
     * The per-QUERY holder/latch fields (`$queryLockHolder`, the channel)
     * stay consumer-side on purpose: the machine models the transaction
     * ledger, and this repo deliberately shares one channel between the two
     * claims. The `$queryLockHolder === $cid` guards keep reading the local
     * shadow (it is what per-query release decisions act on); the machine
     * holder is the transaction's source of truth — the two are aliases
     * during every reachable transaction lifetime (the consumer installs the
     * machine holder at acquisition and frees it at release; a per-query
     * hold of the same cid never coexists with its own beginTrans — register
     * row A-LAW).
     */
    private ?MysqlTxLockState $txState = null;

    /**
     * True from a successful {@see beginTrans()} until commit/rollback, in or
     * out of a coroutine. This is the transaction-liveness marker that
     * {@see execute()} consults: a "server has gone away" reconnect inside an
     * open transaction silently loses it (MySQL rolls back on disconnect), so
     * auto-retrying would run the statement OUTSIDE the transaction. Kept
     * consumer-side at the retrofit: the server equivalent is a live
     * `PDO::inTransaction()` read, and vendor-plumbing liveness is repo glue,
     * not ledger state (register row D-4).
     */
    private bool $txOpen = false;

    /**
     * Force emulated + fully-buffered prepared statements.
     *
     * The parent connects with NATIVE prepares (`PDO::ATTR_EMULATE_PREPARES =
     * false`). Under the Swoole event loop the MySQL socket is coroutine-hooked
     * (mysqlnd uses PHP streams), so a query yields the coroutine while it waits
     * on the socket. With native prepares each statement keeps per-statement
     * server-side state on that socket, and that state leaks across coroutine
     * switches — even when queries are otherwise serialised — leaving the
     * connection wedged so the next `prepare()` silently returns `false`
     * ("Call to a member function bindParam() on false") or the bound params
     * desync ("HY093 Invalid parameter number"). This is exactly what 500'd the
     * server↔hub pairing/claim flow and the parallel dashboard fetches.
     *
     * Emulated prepares keep `prepare()` purely client-side (no socket round
     * trip, so it cannot fail at the socket), and buffered queries fetch every
     * result row immediately, so no pending unbuffered result survives a yield.
     * Verified: 150 concurrent claim POSTs with zero connection corruption
     * (was ~5-10% before). Parameterisation stays injection-safe (PDO still
     * escapes every bound value); the connection charset is utf8mb4 (see above).
     *
     * NOTE: emulated prepares send bound params as STRINGS by default, which
     * makes MySQL reject `LIMIT '50'` / `OFFSET '0'` with a 1064 syntax error.
     * {@see execute()} is overridden to bind each value with its natural PDO
     * type (int → PARAM_INT, …) so integer placeholders stay unquoted.
     *
     * @psalm-suppress RedundantConditionGivenDocblockType
     *   Psalm types the parent's `$pdo` as `\PDO` so it deems the instanceof
     *   redundant; PHPStan sees the parent's untyped property as `mixed` and
     *   needs the guard to call `setAttribute()` safely. Keep the guard for
     *   PHPStan; suppress Psalm.
     *
     * @return void
     */
    #[\Override]
    protected function connect()
    {
        parent::connect();
        if ($this->pdo instanceof \PDO) {
            $this->pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
            // PHP 8.5 deprecated the PDO::MYSQL_ATTR_* constants in favour of the
            // identically valued Pdo\Mysql::ATTR_* class constants (added in 8.4).
            // The version guard is load-bearing twice over: reading the old
            // constant emits a deprecation on 8.5, and Pdo\Mysql does not exist
            // before 8.4, so the arm must not evaluate there. Measured: phpstan
            // level 9 and psalm errorLevel 1 stay clean on 8.3/8.4/8.5 with this
            // shape (no suppression needed).
            $bufferedQueryAttribute = PHP_VERSION_ID >= 80400
                ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY
                : \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
            $this->pdo->setAttribute($bufferedQueryAttribute, true);
            // HUB-S14: detect MySQL vs MariaDB so UpsertSyntax::adapt() picks the
            // row-alias or VALUES() upsert form. Failure keeps the prior flavor
            // (default: row alias), which is WRONG on MariaDB — so it is logged.
            try {
                $stmt = $this->pdo->query('SELECT VERSION()');
                /** @var mixed $version */
                $version = $stmt !== false ? $stmt->fetchColumn() : false;
                if (is_string($version)) {
                    UpsertSyntax::detect($version);
                }
            } catch (\Throwable $e) {
                $this->warnFlavorDetectionFailed($e);
            }
        }
    }

    /**
     * Log (never throw) a failed `SELECT VERSION()` flavor probe: the connection
     * is still usable, but upserts keep the previously detected flavor.
     */
    private function warnFlavorDetectionFailed(\Throwable $e): void
    {
        try {
            LoggerFactory::get(LogChannels::HUB)->warning(
                'Database flavor detection (SELECT VERSION()) failed; keeping the prior upsert syntax flavor',
                ['error' => $e->getMessage()],
            );
        } catch (\Throwable) {
            // Logging must never turn a usable connection into a failed one.
        }
    }

    /**
     * Prepare + bind + execute with TYPE-AWARE binding.
     *
     * Mirrors the parent's `execute()` (including the one-shot reconnect on
     * MySQL "server has gone away" 2006/2013) but binds each parameter with its
     * natural PDO type via {@see pdoParamType()} instead of the parent's
     * untyped `bindParam()` (which is `PARAM_STR`). Under emulated prepares
     * (see {@see connect()}) a `PARAM_STR` integer is emitted quoted, so
     * `LIMIT ?`/`OFFSET ?` become `LIMIT '50'` and MySQL 1064-errors; binding
     * ints as `PARAM_INT` keeps them unquoted. The parent's `clearSQuery()` is
     * private, so we inline its one line (`$this->sQuery = null`).
     *
     * @param string $query
     * @param mixed  $parameters
     * @return void
     */
    #[\Override]
    protected function execute($query, $parameters = '')
    {
        try {
            $this->prepareAndBind($query, $parameters);
            $this->success = $this->sQuery instanceof \PDOStatement && $this->sQuery->execute();
        } catch (\PDOException $e) {
            // D-16 (refactor): canonical driver-code read + TXMUTEX-B
            // retrofit: the gone/deadlock/timeout decision TABLE forwards the
            // shared MysqlRetryPolicy (classify is now the single place that
            // names 2006/2013 and splits them by transaction-liveness). The
            // blanket else-arm deliberately does NOT consult
            // rollsBackWholeTransaction(): the landed shape rolls back every
            // non-gone failure (1205/1213 included); the surgical Q-A change
            // was ratified 2026-11-21 (DECISIONS.md entry 11) — the else-arm
            // stays non-consulting, not a retrofit smuggle.
            $verdict = MysqlRetryPolicy::classify(MysqlError::driverCode($e->errorInfo) ?? 0, $this->txOpen);
            if ($verdict->marksPoisoned()) {
                // Gone away INSIDE a transaction: the server already rolled it
                // back, so a reconnect+retry would execute outside it. Drop the
                // dead socket, release the lock, poison the commit and fail.
                $this->closeConnection();
                $this->rollBackTrans();
                $this->txState()->markPoisoned();
                $suffix = $verdict->lostInTransactionSuffix();
                throw new \PDOException(
                    'SQL:' . $this->lastSQL() . ' ' . $e->getMessage() . ($suffix ?? ''),
                    (int) $e->getCode()
                );
            }
            if ($verdict->replaysStatement()) {
                // "MySQL server has gone away" — drop the dead socket and retry once.
                $this->closeConnection();
                try {
                    $this->prepareAndBind($query, $parameters);
                    $this->success = $this->sQuery instanceof \PDOStatement && $this->sQuery->execute();
                } catch (\PDOException $ex) {
                    $this->rollBackTrans();
                    throw $ex;
                }
            } else {
                $this->rollBackTrans();
                // TXMUTEX-A A7 (design §P2.5-1.7): this wrapper used to drop
                // the driver evidence — no previous, and `errorInfo` left
                // empty — so `MysqlError::driverCode()` was blind on our own
                // throw and callers fell back to message parsing. Carry both;
                // the rendered message and the SQLSTATE-as-int code are
                // unchanged.
                $wrapped = new \PDOException(
                    'SQL:' . $this->lastSQL() . ' ' . $e->getMessage(),
                    (int) $e->getCode(),
                    $e
                );
                $wrapped->errorInfo = $e->errorInfo;
                throw $wrapped;
            }
        }
        $this->parameters = [];
    }

    /**
     * Prepare $query and bind the accumulated parameters with their natural PDO
     * type. Reconnects if the PDO handle is missing. Replaces the parent's
     * private clearSQuery() with an inline `$this->sQuery = null`.
     *
     * @param mixed $parameters
     */
    private function prepareAndBind(string $query, mixed $parameters): void
    {
        if (!$this->pdo instanceof \PDO) {
            $this->connect();
        }
        if (!$this->pdo instanceof \PDO) {
            throw new \PDOException('PDO connection is not available.');
        }
        $this->sQuery = null;
        $statement = $this->pdo->prepare($query);
        if (!$statement instanceof \PDOStatement) {
            throw new \PDOException('Failed to prepare SQL statement.');
        }
        $this->sQuery = $statement;
        $this->bindMore($parameters);
        /** @var mixed $param */
        foreach ($this->parameters as $param) {
            if (!is_array($param)) {
                continue;
            }
            $placeholder = $param[0] ?? null;
            if (!is_int($placeholder) && !is_string($placeholder)) {
                continue;
            }
            /** @var mixed $value */
            $value = $param[1] ?? null;
            $statement->bindValue($placeholder, $value, $this->pdoParamType($value));
        }
    }

    /**
     * Map a PHP value to the PDO bind type that keeps it correctly typed under
     * emulated prepares (integers stay unquoted so `LIMIT ?`/`OFFSET ?` work).
     *
     * @param mixed $value
     */
    private function pdoParamType(mixed $value): int
    {
        return match (true) {
            is_int($value)  => \PDO::PARAM_INT,
            is_bool($value) => \PDO::PARAM_BOOL,
            $value === null => \PDO::PARAM_NULL,
            default         => \PDO::PARAM_STR,
        };
    }

    /**
     * Default the connection charset to utf8mb4 (the parent defaults to the
     * legacy 'utf8' alias = utf8mb3). Callers may still override. See the
     * class docblock (#2) for why this matters.
     *
     * @param string $host
     * @param int    $port
     * @param string $user
     * @param string $password
     * @param string $db_name
     * @param string $charset
     */
    public function __construct($host, $port, $user, $password, $db_name, $charset = 'utf8mb4')
    {
        parent::__construct($host, $port, $user, $password, $db_name, $charset);
    }

    /**
     * Run a query under the per-connection coroutine mutex so the shared
     * socket is never used by two coroutines at once. `query()` performs the
     * full prepare→execute→fetch internally, so holding the lock across it
     * makes each query atomic with respect to every other coroutine.
     *
     * Outside a coroutine (CLI migrations, cron) there is no concurrency, so
     * we run directly. The lock is reentrant per coroutine, so a query issued
     * while this coroutine already holds it (nested call) cannot deadlock.
     *
     * @param string                        $query
     * @param array<int|string, mixed>|null $params
     * @param int                           $fetchmode
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        $cid = $this->currentCoroutineId();
        if ($cid < 0) {
            return parent::query($query, $params, $fetchmode);
        }

        $acquired = $this->acquireQueryLock($cid);
        try {
            return parent::query($query, $params, $fetchmode);
        } finally {
            if ($acquired) {
                $this->releaseQueryLock();
            }
        }
    }

    /**
     * Current Swoole coroutine id, or -1 when not running inside a coroutine
     * (e.g. CLI scripts) or when the extension is absent.
     *
     * @psalm-suppress RedundantCondition,TypeDoesNotContainType
     *   ext-swoole's reflected `getCid()` return type is `int`, so Psalm (which
     *   loads swoole in CI) treats the `is_int()` guard as redundant — but
     *   PHPStan runs WITHOUT swoole, sees the call as `mixed`, and REQUIRES the
     *   guard to narrow the `int` return. The guard stays for PHPStan; we
     *   suppress Psalm's redundancy complaint rather than drop a guard that a
     *   sibling tool needs.
     */
    private function currentCoroutineId(): int
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            return -1;
        }
        $cid = \Swoole\Coroutine::getCid();
        return is_int($cid) ? $cid : -1;
    }

    /**
     * Lazily mint the single-token coroutine mutex and return it. One source
     * for the mint shared by {@see acquireQueryLock()} and the checked
     * transaction acquisition in {@see beginTrans()} (TXMUTEX-A A3) — the
     * behavior is byte-identical to the two inline mints it replaces.
     */
    private function mutex(): \Swoole\Coroutine\Channel
    {
        if ($this->queryLock === null) {
            $this->queryLock = new \Swoole\Coroutine\Channel(1);
            $this->queryLock->push(true);
        }

        return $this->queryLock;
    }

    /**
     * The shared transaction-mutex state machine (TXMUTEX-B retrofit). One
     * ledger per connection, lazily minted outside any coroutine — the
     * machine performs no I/O and holds no Swoole type, so unlike the
     * Channel above it needs no coroutine runtime to come into existence.
     */
    private function txState(): MysqlTxLockState
    {
        if ($this->txState === null) {
            $this->txState = new MysqlTxLockState();
        }

        return $this->txState;
    }

    /**
     * Acquire the query mutex for the given coroutine. Returns true when this
     * call took the lock (caller must release), false when the coroutine
     * already held it (reentrant — caller must NOT release).
     */
    private function acquireQueryLock(int $cid): bool
    {
        if ($this->queryLockHolder === $cid) {
            return false;
        }

        $mutex = $this->mutex();
        // Blocks (yields the coroutine) until the single token is available.
        $mutex->pop();
        $this->queryLockHolder = $cid;
        return true;
    }

    /** Release the query mutex, waking the next waiting coroutine. */
    private function releaseQueryLock(): void
    {
        $this->queryLockHolder = -1;
        if ($this->queryLock !== null) {
            $this->queryLock->push(true);
        }
    }

    /**
     * Begin an explicit transaction, holding the per-connection coroutine
     * mutex for its WHOLE duration so no other coroutine can interleave a
     * query onto the shared socket mid-transaction. See class docblock (#5).
     *
     * The mutex is acquired BEFORE `parent::beginTrans()` so the lock spans
     * the `START TRANSACTION` itself. A cancelled wait and a falsy (non-
     * throwing) parent answer both release the mutex instead of stranding it,
     * and neither leaves the machine's transaction claim installed (TXMUTEX-A
     * A3). If the parent throws (e.g. a connection error it cannot recover), the lock is
     * released again so the connection is not wedged. On success
     * The machine's open flag is set (markOpen), which makes the holder's subsequent
     * {@see query()} calls reentrant (they do not re-acquire) and their
     * per-query release a no-op — the lock survives until
     * {@see commitTrans()}/{@see rollBackTrans()}.
     *
     * Outside a coroutine (cid `< 0`: CLI migrations, cron) there is no
     * concurrency and no Channel, so the parent runs directly.
     *
     * v0.59 item-4 adjudication (KEEP, not consumed): the shared
     * {@see \Phlix\Shared\Database\TxLease::begin()} unifies the
     * acquire/start/fold sequence, but this ceremony carries hub-local
     * ordering the cid-bound lease cannot express, and the mission allows
     * adoption only behind a zero-behavior differential:
     *  1. the `$this->queryLockHolder = $cid` shadow install sits BETWEEN
     *     acquire and start — begin() has no hook there, and smuggling the
     *     install into the start callable reorders it against a vendor
     *     START that may await under swoole hooks (unzeroable on host);
     *  2. the falsy arm must clear the local `txOpen` flag BEFORE the
     *     token leaves (§1.5 push-last), while begin() fires the
     *     construction-time push INSIDE `abandon()`; re-pointing the push
     *     closure to write `txOpen` would leak transaction-flag semantics
     *     into the per-query release seam shared with the pop-drain paths;
     *  3. the reentrant arm gates on the local shadow read (register
     *     A-LAW, extinction-pinned) and forwards to the parent's own
     *     already-in-transaction throw identity, where begin() presumes an
     *     `isHolder()` (machine-holder) gate and throws machine wording.
     * The Q-A KEEP precedent (the else-arm never consults
     * MysqlRetryPolicy::rollsBackWholeTransaction) already ratified the
     * same shape: the machine owns the ledger, this method owns the hub
     * shadow and flag around it.
     *
     * @return bool The parent's PDO::beginTransaction() result.
     */
    #[\Override]
    public function beginTrans()
    {
        $cid = $this->currentCoroutineId();
        if ($cid < 0) {
            $opened = (bool) parent::beginTrans();
            $this->txOpen = $opened;
            // TXMUTEX-A A1 (hub Q-B): opening a transaction clears the poison.
            $this->txState()->clearPoison();
            return $opened;
        }

        // Reentrant begin (already inside this coroutine's transaction): do
        // NOT re-acquire — the parent's nested PDO::beginTransaction() would
        // throw, and re-acquiring our own held lock would deadlock. Forward
        // to the parent so its own "already in transaction" semantics apply.
        // The predicate reads the local shadow holder (register A-LAW): the
        // machine holder is its alias for every reachable transaction.
        if ($this->queryLockHolder === $cid) {
            $reopened = (bool) parent::beginTrans();
            if ($reopened) {
                // Vendor-conformant drivers cannot take this branch (a second
                // BEGIN throws). markOpen() records the FIRST open only and
                // throws LogicException on any repeat — this arm is therefore
                // first-open-only bookkeeping behind a fail-loud, not a
                // nesting counter (the machine has no nesting-increment).
                $this->txState()->markOpen();
            }

            return $reopened;
        }

        // Take the transaction-scoped mutex with a CHECKED pop (server's
        // beginTrans() shape; TXMUTEX-A A3, 2026-11-21). A cancelled
        // Channel::pop() returns false — pre-cure the unchecked
        // acquireQueryLock() read that as "acquired": the cancelled waiter
        // declared itself the new holder, and its doomed parent call's
        // error path then released a mutex it never legitimately owned
        // (steal + release theatre over MAIN's live transaction). The
        // machine's acquire() owns the cancel wording + the pre-bookkeeping
        // order (TXMUTEX-B retrofit).
        $this->txState()->acquire($cid, fn(): bool => $this->mutex()->pop() !== false);

        $this->queryLockHolder = $cid;
        try {
            $result = (bool) parent::beginTrans();
        } catch (\Throwable $e) {
            // The transaction never opened — drop the lock we just took so the
            // shared socket is not held hostage by a half-started transaction.
            // clearPoison:false: the landed arm released WITHOUT spending the
            // one-shot refusal budget (register A-1/F-3; both consumers agree).
            $this->txState()->abandonIfHeld($cid, $this->releaseQueryLock(...), clearPoison: false);
            throw $e;
        }

        if ($result) {
            $this->txState()->markOpen();
            $this->txOpen = true;
        } else {
            // The parent DECLINED without throwing (falsy result): there is no
            // transaction, so this coroutine must not claim one — and the
            // mutex goes straight back, never stranded (server's else-arm
            // shape; TXMUTEX-A A3 Q-C fold). Pre-cure the transaction claim
            // was recorded regardless: every later lock decision acted on a
            // transaction that never existed, and the token stayed consumed
            // until the connection was re-made. txOpen is cleared BEFORE the
            // release write: the landed arm wrote every field before the push,
            // and swoole resumes a parked waiter synchronously inside push() —
            // nothing may be written to the ledger or flags after the token
            // leaves (§1.5 push-last).
            $this->txOpen = false;
            $this->txState()->abandonIfHeld($cid, $this->releaseQueryLock(...));
        }

        return $result;
    }

    /**
     * Commit the explicit transaction and ALWAYS release the transaction-scoped
     * mutex afterwards (try/finally), including if the commit itself throws —
     * a wedged lock would block every other coroutine on this connection.
     *
     * Idempotent w.r.t. the lock: if this coroutine no longer holds the
     * transaction lock (e.g. a prior error path already released it via
     * {@see rollBackTrans()}), the release is a guarded no-op.
     *
     * Outside a coroutine the parent runs directly (no lock to release).
     *
     * @return bool The parent's PDO::commit() result.
     */
    #[\Override]
    public function commitTrans()
    {
        $cid = $this->currentCoroutineId();

        // Not the holder: this coroutine has no transaction of its own here.
        // Touching the shared PDO would commit (or interleave with) ANOTHER
        // coroutine's open transaction, and the finally-block bookkeeping
        // would clear the holder's liveness/poison markers — the stranger
        // must be fully inert (server's guards at commitTrans/rollBackTrans
        // have carried this shape all along; the hub mirrored it at
        // TXMUTEX-A A2, 2026-11-21, closing §1.2's destructive half). The
        // predicate reads the local shadow holder (register A-LAW).
        if ($cid >= 0 && $this->queryLockHolder !== $cid) {
            return true;
        }

        try {
            // TXMUTEX-B retrofit: the poison test + one-shot consumption is
            // the shared machine's claimCommit(); POISON_REFUSED is the only
            // arm this method branches on (the hub ends the ledger
            // unconditionally in its finally — the landed shape, kept). The
            // refusal still RELEASES here, unlike the server (register F-1:
            // a real per-repo divergence honored per-repo, never harmonized).
            if ($this->txState()->claimCommit($cid) === TxEnd::POISON_REFUSED) {
                throw new \PDOException(MysqlTxLockState::POISONED_COMMIT_MESSAGE);
            }
            return (bool) parent::commitTrans();
        } finally {
            $this->txOpen = false;
            $this->txState()->clearPoison();
            if ($cid >= 0) {
                $this->releaseTransactionIfHeld($cid);
            }
        }
    }

    /**
     * Roll back the explicit transaction and ALWAYS release the
     * transaction-scoped mutex afterwards (try/finally), including on the
     * exception path. Must stay idempotent: our own {@see execute()} override
     * (and the parent's) call `rollBackTrans()` from inside a failing
     * `query()` that runs reentrantly within a transaction, and the caller's
     * own `catch` block then calls it AGAIN — the second call (and any call
     * when no transaction lock is held) is a guarded no-op for the lock. The
     * parent already guards the PDO rollback with `inTransaction()`.
     *
     * Outside a coroutine the parent runs directly (no lock to release).
     *
     * @psalm-suppress RedundantConditionGivenDocblockType
     *   Parent types `$pdo` as `\PDO`; the guard is for a dropped connection
     *   (PHPStan sees the untyped property) — same rationale as connect().
     *
     * @return bool The parent's PDO::rollBack() result (true when no tx open).
     */
    #[\Override]
    public function rollBackTrans()
    {
        $cid = $this->currentCoroutineId();

        // Not the holder: a STALE releaser (see the docblock above — the
        // reentrant query path calls this AFTER execute()'s override already
        // rolled back) must not end another coroutine's transaction by
        // rolling it back, nor clear its liveness/poison markers. Fully
        // inert, mirroring commitTrans() and the server's guards (TXMUTEX-A
        // A2, 2026-11-21). Local shadow-holder read (register A-LAW).
        if ($cid >= 0 && $this->queryLockHolder !== $cid) {
            return true;
        }

        try {
            // TXMUTEX-B retrofit: claimRollback walks the ledger (its CLI arm
            // consumes the poison exactly like the landed finally did); the
            // hub's unconditionally-clearing finally shape is KEPT — the two
            // nets are identical on every reachable state (differential rows
            // R-B1..; register §9).
            $this->txState()->claimRollback($cid);
            // A dropped connection leaves no PDO handle to roll back.
            return $this->pdo instanceof \PDO ? (bool) parent::rollBackTrans() : true;
        } finally {
            $this->txOpen = false;
            $this->txState()->clearPoison();
            if ($cid >= 0) {
                $this->releaseTransactionIfHeld($cid);
            }
        }
    }

    /**
     * Release the transaction-scoped mutex held by {@see beginTrans()} for the
     * given coroutine, if (and only if) the machine records it as the holder.
     * Replaces the retired `endTransaction()` guard pair: transaction scope is
     * implied by a minted non-free holder, and the token push stays
     * consumer-side and LAST (swoole resumes a parked waiter synchronously
     * inside push() — writing anything after it forks the mutex, §1.5).
     * Guarded so duplicate commit/rollback calls — or a rollback triggered
     * from inside a reentrant query before the caller's own rollback —
     * release the lock exactly once and never touch a lock held by a
     * different coroutine or by a plain (non-transaction) query.
     */
    private function releaseTransactionIfHeld(int $cid): void
    {
        $this->txState()->abandonIfHeld($cid, $this->releaseQueryLock(...));
    }

    /**
     * Signature matches the parent's declared docblock (`@param array`).
     * Workerman's execute() defaults `$parameters = ""` and forwards the
     * string straight into bindMore(); the parent then no-ops on
     * non-array input. We mirror that escape hatch here so the
     * `is_array()` guard below stays meaningful (hence `mixed`, not
     * `array`, which both PHPStan and Psalm accept).
     *
     * @param mixed $parray
     */
    #[\Override]
    public function bindMore($parray): void
    {
        if (!is_array($parray)) {
            // Defensive: keep the no-op behaviour the parent has when
            // execute() forwards its empty-string default.
            return;
        }
        if ($parray !== [] && array_is_list($parray)) {
            // re-key [0=>'a', 1=>'b'] → [1=>'a', 2=>'b']
            $parray = array_combine(range(1, count($parray)), $parray);
        }
        parent::bindMore($parray);
    }
}
