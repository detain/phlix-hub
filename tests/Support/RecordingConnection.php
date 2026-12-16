<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Workerman\MySQL\Connection;

/**
 * Socket-free {@see Connection} test double for the {@see \Phlix\Hub\Common\Database\PooledMySQLConnection}
 * coroutine-harness fixtures.
 *
 * It deliberately does NOT call the parent constructor (which would open a real
 * MySQL socket); instead every method the pool front delegates to is overridden
 * to RECORD the call so a fixture can prove the pool's lease/release/rollback/
 * eviction bookkeeping without a live server. Each instance carries a unique
 * {@see $id} so a fixture can assert whether two coroutines got the SAME or
 * DIFFERENT physical connection.
 *
 * Liveness: {@see query()} treats the bareword `SELECT 1` probe specially — it
 * throws when {@see $alive} is false, so the pool's dead-connection eviction
 * path (`isConnectionAlive()` → false) can be driven deterministically.
 */
final class RecordingConnection extends Connection
{
    /** @var int Monotonic id so fixtures can tell distinct physical connections apart. */
    public int $id;

    /** @var list<string> Ordered log of every delegated call. */
    public array $calls = [];

    /** @var bool When false, the `SELECT 1` liveness probe throws (simulates a dead socket). */
    public bool $alive = true;

    /** @var bool When true, {@see rollBackTrans()} throws (simulates a failed ROLLBACK on a broken socket). */
    public bool $rollbackThrows = false;

    /**
     * When true, the FIRST real (non-probe) query throws once — "server has
     * gone away" — and the next real query succeeds. Mirrors the bounded
     * one-shot gone-away recovery the raw {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection}
     * performs in production, so a harness can prove the pool's fresh-lease
     * probe-skip keeps the recovery exactly one attempt deep (no pool-level
     * re-loop) — the corpse-then-first-query leg of phlix-hub-edge-014.
     * Default false: existing consumers (pool harness, SyncPlay suites) are
     * unaffected.
     */
    public bool $firstQueryDies = false;

    /** @var bool Internal latch: the once-only {@see $firstQueryDies} failure has been served. */
    private bool $firstQueryFailureServed = false;

    /** @var int Times {@see closeConnection()} was invoked (FD-release accounting). */
    public int $closes = 0;

    /**
     * @param int $id Caller-assigned instance id (see the factory in each fixture).
     *
     * @psalm-suppress MissingParentConstructorCall Intentional: never open a socket.
     */
    public function __construct(int $id)
    {
        // Deliberately NOT calling parent::__construct() — no socket in tests.
        $this->id = $id;
    }

    /**
     * @param string                        $query
     * @param array<int|string, mixed>|null  $params
     * @param int                            $fetchmode
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        if ($query === 'SELECT 1') {
            $this->calls[] = 'probe';
            if (!$this->alive) {
                throw new \RuntimeException('server has gone away');
            }
            return [['1' => 1]];
        }
        $this->calls[] = 'query:' . $query;
        if ($this->firstQueryDies && !$this->firstQueryFailureServed) {
            $this->firstQueryFailureServed = true;
            throw new \RuntimeException('server has gone away');
        }
        return [];
    }

    /**
     * @param string                        $query
     * @param array<int|string, mixed>|null  $params
     * @param int                            $fetchmode
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function row($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        $this->calls[] = 'row:' . $query;
        return [];
    }

    /**
     * @param string                        $query
     * @param array<int|string, mixed>|null  $params
     * @return string
     */
    #[\Override]
    public function single($query = '', $params = null): string
    {
        $this->calls[] = 'single:' . $query;
        return '';
    }

    /**
     * @param string                        $query
     * @param array<int|string, mixed>|null  $params
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function column($query = '', $params = null)
    {
        $this->calls[] = 'column:' . $query;
        return [];
    }

    #[\Override]
    public function beginTrans(): bool
    {
        $this->calls[] = 'begin';
        return true;
    }

    #[\Override]
    public function commitTrans(): bool
    {
        $this->calls[] = 'commit';
        return true;
    }

    #[\Override]
    public function rollBackTrans(): bool
    {
        $this->calls[] = 'rollback';
        if ($this->rollbackThrows) {
            throw new \RuntimeException('server has gone away');
        }
        return true;
    }

    /**
     * @return string
     */
    #[\Override]
    public function lastInsertId()
    {
        $this->calls[] = 'lastInsertId';
        return (string) $this->id;
    }

    #[\Override]
    public function closeConnection(): void
    {
        $this->closes++;
        $this->calls[] = 'close';
    }
}
