<?php

/**
 * Phlix hub component: tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\RateLimit;

use PDO;
use LogicException;
use Workerman\MySQL\Connection;

/**
 * A REAL {@see Connection} (it forwards its constructor, so it opens a real
 * socket) with a recording tap on `query()` that keeps every
 * `INSERT … ON DUPLICATE KEY UPDATE` the code under test actually sent.
 *
 * Why this exists instead of a hand-written SQL fixture: the point of the
 * read-through differential
 * ({@see \Phlix\Hub\Tests\Integration\Common\RateLimit\DbRateLimiterReadThroughRealDbTest})
 * is to compare the SHIPPED statement against the same statement minus one leg.
 * Retyping the shipped half into the test would let the fixture and production
 * disagree by a byte and the differential would prove nothing, so the shorter
 * arm is DERIVED from the captured bytes here.
 *
 * The tap records and delegates: it changes nothing about how the statement
 * runs, and it is a named class rather than an anonymous one so the recorder's
 * own methods are statically checkable (phpstan 9 / psalm over tests/).
 */
final class TappingMySQLConnection extends Connection
{
    /** @var list<array{0: string, 1: array<string, mixed>}> every upsert sent, in order */
    private array $upserts = [];

    /**
     * @param string $query
     * @param array<int|string, mixed>|null $params
     * @param int $fetchmode
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        if (str_contains($query, 'ON DUPLICATE KEY UPDATE')) {
            /** @var array<string, mixed> $binds */
            $binds = is_array($params) ? $params : [];
            $this->upserts[] = [$query, $binds];
        }

        /** @var mixed $result */
        $result = parent::query($query, $params, $fetchmode);

        return $result;
    }

    /**
     * Every upsert this tap saw, as `[sql, params]` pairs in send order.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    public function sentUpserts(): array
    {
        return $this->upserts;
    }

    /**
     * The LAST upsert sent — the statement the code under test is currently
     * running against this connection.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function lastUpsert(): array
    {
        $last = $this->upserts === [] ? null : $this->upserts[array_key_last($this->upserts)];
        if ($last === null) {
            throw new LogicException('no upsert has been sent through this tap yet');
        }

        return $last;
    }
}
