<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Stats\Metrics;

use Phlix\Hub\Stats\Metrics\MetricsCollector;
use Phlix\Hub\Stats\Metrics\MetricsFlushService;
use Phlix\Hub\Stats\Metrics\MetricsRegistry;
use Phlix\Hub\Tests\Support\BindingContractConnection;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see MetricsFlushService}, which drains a registry into MySQL.
 *
 * The Workerman MySQL {@see Connection} is mocked and every `query()` call is
 * captured (SQL + bindings) so we can assert the UPSERT / DELETE SQL fragments.
 */
final class MetricsFlushServiceTest extends TestCase
{
    use DecodedJsonAssertions;

    /**
     * @var array<int, array{sql: string, params: array<string, mixed>}>
     */
    private array $queries = [];

    private function mockConnection(): Connection
    {
        $mock = $this->createMock(Connection::class);
        $mock->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []): array {
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        return $mock;
    }

    /**
     * Recording connection with a programmable responder — the batched prune
     * arms ([H-E35]) need the phase-1 SELECT to hand back PK rows and the
     * DELETE waves to report numeric rowCount results, which the plain
     * empty-result mock above cannot speak.
     *
     * @param callable(string, array<array-key, mixed>): mixed $responder
     */
    private function mockConnectionResponding(callable $responder): Connection
    {
        $mock = $this->createMock(Connection::class);
        $mock->method('query')->willReturnCallback(
            /** @param array<array-key, mixed>|string|null $bindings */
            function (string $sql, $bindings = []) use ($responder): mixed {
                $params = (array) $bindings;
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return $responder($sql, $params);
            }
        );
        return $mock;
    }

    /**
     * @param array<string, mixed> $configOverrides
     */
    private function service(MetricsCollector $collector, array $configOverrides = []): MetricsFlushService
    {
        $config = array_merge([
            'retention_days'         => 7,
            'connection_ttl_seconds' => 15,
            'flush_interval_seconds' => 5,
        ], $configOverrides);

        return new MetricsFlushService($collector, $config);
    }

    /**
     * @return array<int, array{sql: string, params: array<string, mixed>}>
     */
    private function queriesMatching(string $needle): array
    {
        return array_values(array_filter(
            $this->queries,
            static fn (array $q): bool => str_contains($q['sql'], $needle)
        ));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->queries = [];
    }

    public function testFlushNoopsWhenCollectorDisabled(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, false);
        $this->mockConnectionPool($this->mockConnection());

        $registry->recordRequest('GET', '/a', 200, 5.0, 0, 0, 1000);

        $this->service($collector)->flush(3, 1000);

        $this->assertSame([], $this->queries);
    }

    public function testFlushUpsertsOverallRollupWithHistogramColumns(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        $registry->recordRequest('GET', '/a', 200, 5.0, 100, 900, 1000);
        $registry->recordRequest('GET', '/a', 500, 600.0, 50, 50, 1000);

        $this->service($collector)->flush(3, 1000);

        $overall = $this->queriesMatching('INSERT INTO metrics_rollup');
        $this->assertCount(1, $overall);

        $q = $overall[0];
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        $this->assertStringContainsString(
            'request_count   = metrics_rollup.request_count + new_row.request_count',
            $q['sql'],
        );
        $this->assertStringContainsString(
            'duration_ms_max = GREATEST(metrics_rollup.duration_ms_max, new_row.duration_ms_max)',
            $q['sql']
        );

        $p = $q['params'];
        $this->assertSame(date('Y-m-d H:i:s', 1000), $p['bucket']);
        $this->assertSame('hub-relay', $p['worker_id']);
        $this->assertSame(2, $p['request_count']);
        $this->assertSame(1, $p['error_count']);
        $this->assertSame(605, $p['duration_ms_sum']);
        $this->assertSame(600, $p['duration_ms_max']);
        $this->assertSame(150, $p['bytes_in']);
        $this->assertSame(950, $p['bytes_out']);
        // Histogram bind placeholders are :h0..:h8 (prefix-collision-safe); the
        // COLUMNS keep their h_le_* names. :h0 = <=10ms bucket, :h5 = <=1000ms,
        // :h8 = >5000ms overflow.
        $this->assertSame(1, $p['h0']);
        $this->assertSame(1, $p['h5']);
        $this->assertSame(0, $p['h8']);
    }

    public function testFlushUpsertsRouteRollup(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        $registry->recordRequest('POST', '/api/v1/media', 201, 12.0, 0, 0, 1000);

        $this->service($collector)->flush(2, 1000);

        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(1, $routes);

        // Single-row chunk: the batched shape binds fixed-width `_00`-suffixed
        // placeholders (S-edge-012); the ODKU accumulate law is unchanged.
        $p = $routes[0]['params'];
        $this->assertSame(date('Y-m-d H:i:s', 1000), $p['bucket_00']);
        $this->assertSame('hub-relay', $p['worker_id_00']);
        $this->assertSame('POST', $p['method_00']);
        $this->assertSame('/api/v1/media', $p['route_00']);
        $this->assertSame(1, $p['request_count_00']);
    }

    public function testRouteFlushChunksIntoCeilOverFiftyStatements(): void
    {
        // [H-edge-012] acceptance: >50 route buckets must ride ceil(n/50)
        // multi-VALUES statements, not n per-bucket round trips — with the
        // accumulate-ODKU expressions byte-identical on every chunk.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        // 51 distinct routes in ONE bucket (bucketSeconds=10, ts=1000).
        for ($i = 1; $i <= 51; $i++) {
            $registry->recordRequest('GET', '/r/' . $i, 200, 5.0, 1, 2, 1000);
        }

        $this->service($collector)->flush(1, 1000);

        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(2, $routes, '51 route rows at 50/chunk -> ceil(51/50) = 2 statements');

        // Chunk sizes: 50 rows then 1. Each row contributes 8 named binds.
        $this->assertCount(50 * 8, $routes[0]['params']);
        $this->assertCount(8, $routes[1]['params']);

        // Identical accumulate-ODKU semantics on every chunk statement.
        foreach ($routes as $q) {
            $this->assertStringContainsString(
                'request_count   = metrics_route_rollup.request_count + new_row.request_count',
                $q['sql'],
            );
            $this->assertStringContainsString(
                'duration_ms_max = GREATEST(metrics_route_rollup.duration_ms_max, new_row.duration_ms_max)',
                $q['sql'],
            );
        }

        // Row 0 of chunk 1 and the tail row of chunk 2 carry the right data.
        $this->assertSame('/r/1', $routes[0]['params']['route_00']);
        $this->assertSame('/r/50', $routes[0]['params']['route_49']);
        $this->assertSame('/r/51', $routes[1]['params']['route_00']);
        $this->assertSame(
            date('Y-m-d H:i:s', 1000),
            $routes[0]['params']['bucket_00'],
        );
    }

    public function testNoSuffixedRouteBindNameIsAPrefixOfAnother(): void
    {
        // The fixed-width zero-padded suffix law, pinned mechanically: with
        // >10 rows in one chunk, unpadded names would give :route_1 ⊂ :route_10
        // — the HY093 emulated-prepares trap this file's guard family exists
        // for. Drive 11 rows and run the pairwise prefix scan over the chunk.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        for ($i = 1; $i <= 11; $i++) {
            $registry->recordRequest('GET', '/p/' . $i, 200, 5.0, 0, 0, 1000);
        }

        $this->service($collector)->flush(1, 1000);

        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(1, $routes);

        $keys = array_keys($routes[0]['params']);
        foreach ($keys as $a) {
            foreach ($keys as $b) {
                if ($a !== $b) {
                    if ($a === '' || $b === '') {
                        $this->fail('bind param names must be non-empty');
                    }
                    $this->assertStringStartsNotWith(
                        $a,
                        $b,
                        "bind param '$a' is a prefix of '$b' — breaks emulated prepares"
                    );
                }
            }
        }
    }

    public function testFailedRouteChunkRedeliversWholeBatchExactlyOnce(): void
    {
        // Merge-back law under batching: the chunk is spliced out only AFTER
        // its statement returns, so a throw on the FIRST chunk hands the whole
        // 51-row set back; the retry re-sends it in ceil(51/50) statements and
        // no route row is redelivered twice.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $registry->recordRequest('GET', '/r/1', 200, 5.0, 3, 4, 1000);
        for ($i = 2; $i <= 51; $i++) {
            $registry->recordRequest('GET', '/r/' . $i, 200, 5.0, 0, 0, 1000);
        }

        $state = new \stdClass();
        $state->fail = true;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use ($state): array {
                if ($state->fail && str_contains($sql, 'metrics_route_rollup')) {
                    throw new \RuntimeException('route batch failed');
                }
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        $this->mockConnectionPool($db);
        $svc = $this->service($collector);

        try {
            $svc->flush(1, 1000);
            $this->fail('flush must rethrow so the worker flush-timer barrier can log');
        } catch (\RuntimeException $e) {
            $this->assertSame('route batch failed', $e->getMessage());
        }

        $state->fail = false;
        $svc->flush(1, 1005);

        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        // The failed tick recorded nothing (it threw before recording); the
        // retry delivers all 51 rows in exactly two chunk statements.
        $this->assertCount(2, $routes);
        $this->assertCount(50 * 8, $routes[0]['params']);
        $this->assertCount(8, $routes[1]['params']);
        $this->assertSame('/r/1', $routes[0]['params']['route_00']);
        $this->assertSame(1, $routes[0]['params']['request_count_00']);
        $this->assertSame('/r/51', $routes[1]['params']['route_00']);
    }

    public function testConnectionRateIsZeroOnFirstFlushAndDeltaOnSecond(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $conn = $this->mockConnection();
        $this->mockConnectionPool($conn);
        $service = $this->service($collector, ['flush_interval_seconds' => 5]);

        $registry->openConnection('0-1', 'stream', 'user-1', '9.9.9.9', null, 'media-1', 1000);
        $registry->touchConnection('0-1', 1000, 5000, 1004);
        $service->flush(1, 1005);

        $first = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $first);
        $this->assertSame(0, $first[0]['params']['bytes_in_rate']);
        $this->assertSame(0, $first[0]['params']['bytes_out_rate']);

        // Second flush 5s later.
        $this->queries = [];
        $registry->touchConnection('0-1', 3500, 15000, 1009);
        $service->flush(1, 1010);

        $second = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $second);
        $this->assertSame(500, $second[0]['params']['bytes_in_rate']);
        $this->assertSame(2000, $second[0]['params']['bytes_out_rate']);
        $this->assertSame(3500, $second[0]['params']['bytes_in_val']);
        $this->assertSame(15000, $second[0]['params']['bytes_out_val']);
    }

    public function testConnectionRateNeverNegative(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector);

        $registry->openConnection('0-1', 'http', null, null, null, null, 1000);
        $registry->touchConnection('0-1', 5000, 5000, 1004);
        $service->flush(1, 1005);

        $this->queries = [];
        $registry->touchConnection('0-1', 10, 10, 1009);
        $service->flush(1, 1010);

        $conn = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertGreaterThanOrEqual(0, $conn[0]['params']['bytes_in_rate']);
        $this->assertGreaterThanOrEqual(0, $conn[0]['params']['bytes_out_rate']);
    }

    public function testPruneEmitsBatchedArmsWithCutoffs(): void
    {
        // [H-E35] Every prune arm is batched: metrics_connections rides the
        // KeySweeper two-phase shape (bounded PK SELECT, then DELETE by PK IN
        // list) and both rollup arms are LIMIT-bounded waves. Cutoff laws are
        // unchanged: the connection arm keys on the boot TTL window (stale
        // last_seen_at rows reaped even though ODKU touches can move it
        // backwards), rollups on retention_days.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $conn = $this->mockConnectionResponding(
            function (string $sql): mixed {
                if (str_starts_with($sql, 'SELECT connection_id FROM metrics_connections')) {
                    return [['connection_id' => 'c-1'], ['connection_id' => 'c-2']];
                }

                return 2;
            }
        );
        $this->mockConnectionPool($conn);
        $service = $this->service($collector, [
            'retention_days'         => 7,
            'connection_ttl_seconds' => 15,
        ]);

        $now = 1_000_000;
        $service->prune($now);

        $selects = $this->queriesMatching('SELECT connection_id FROM metrics_connections');
        $this->assertCount(1, $selects);
        $this->assertSame(
            'SELECT connection_id FROM metrics_connections WHERE last_seen_at < :cutoff'
                . ' ORDER BY connection_id LIMIT 1000',
            $selects[0]['sql'],
        );
        $this->assertSame(date('Y-m-d H:i:s', $now - 15), $selects[0]['params']['cutoff']);

        $connDeletes = $this->queriesMatching('DELETE FROM metrics_connections');
        $this->assertCount(1, $connDeletes);
        $this->assertSame(
            'DELETE FROM metrics_connections WHERE connection_id IN (:id_0, :id_1)',
            $connDeletes[0]['sql'],
        );
        $this->assertSame('c-1', $connDeletes[0]['params']['id_0']);
        $this->assertSame('c-2', $connDeletes[0]['params']['id_1']);

        $rollupDeletes = $this->queriesMatching('DELETE FROM metrics_rollup');
        $routeDeletes  = $this->queriesMatching('DELETE FROM metrics_route_rollup');
        $this->assertCount(1, $rollupDeletes);
        $this->assertCount(1, $routeDeletes);
        $this->assertSame(
            'DELETE FROM metrics_rollup WHERE bucket_started_at < :cutoff LIMIT 1000',
            $rollupDeletes[0]['sql'],
        );
        $this->assertSame(
            'DELETE FROM metrics_route_rollup WHERE bucket_started_at < :cutoff LIMIT 1000',
            $routeDeletes[0]['sql'],
        );
        $this->assertSame(date('Y-m-d H:i:s', $now - 7 * 86400), $rollupDeletes[0]['params']['cutoff']);
        $this->assertSame(date('Y-m-d H:i:s', $now - 7 * 86400), $routeDeletes[0]['params']['cutoff']);
    }

    public function testNoPruneArmIsAnUnbatchedWideDelete(): void
    {
        // [H-E35] Statement-shape law on the recording connection: every DELETE
        // prune emits is bounded — a PK IN-list (KeySweeper phase 2) or an
        // explicit LIMIT wave. Re-widening any arm to the old bare range DELETE
        // reddens this pin from both directions.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $conn = $this->mockConnectionResponding(
            function (string $sql): mixed {
                if (str_starts_with($sql, 'SELECT connection_id FROM metrics_connections')) {
                    return [['connection_id' => 'c-1']];
                }

                return 1;
            }
        );
        $this->mockConnectionPool($conn);
        $service = $this->service($collector);

        $service->prune(1_000_000);

        $deletes = array_values(array_filter(
            $this->queries,
            static fn (array $q): bool => str_starts_with($q['sql'], 'DELETE'),
        ));
        $this->assertNotEmpty($deletes, 'prune must still delete — a never-deleting arm is not "batched"');
        foreach ($deletes as $q) {
            $this->assertTrue(
                str_contains($q['sql'], 'IN (') || str_contains($q['sql'], ' LIMIT '),
                "unbatched wide DELETE shape re-emerged: {$q['sql']}",
            );
        }

        // The connections arm's cutoff predicate lives ONLY in its phase-1
        // SELECT; a DELETE still carrying `last_seen_at < :cutoff` would mean
        // the sweep regressed to the wide form.
        $wideConn = array_filter(
            $deletes,
            static fn (array $q): bool => str_contains($q['sql'], 'last_seen_at < :cutoff'),
        );
        $this->assertSame([], $wideConn);
    }

    public function testPruneDrainsFullBatchesUntilAShortWave(): void
    {
        // Both loop shapes keep sweeping while a wave returns exactly the batch
        // size (1000) and stop on a short/empty wave — the tick drains the whole
        // backlog while every single statement stays lock-bounded.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $connSelects  = 0;
        $rollupWaves  = 0;
        $routeWaves   = 0;
        $conn = $this->mockConnectionResponding(
            function (string $sql) use (&$connSelects, &$rollupWaves, &$routeWaves): mixed {
                if (str_starts_with($sql, 'SELECT connection_id FROM metrics_connections')) {
                    $connSelects++;

                    return $connSelects === 1
                        ? array_map(
                            static fn (int $i): array => ['connection_id' => sprintf('c-%04d', $i)],
                            range(1, 1000),
                        )
                        : [['connection_id' => 'c-tail']];
                }

                if (str_starts_with($sql, 'DELETE FROM metrics_connections')) {
                    return $connSelects === 1 ? 1000 : 1;
                }

                if (str_starts_with($sql, 'DELETE FROM metrics_rollup')) {
                    $rollupWaves++;

                    return $rollupWaves === 1 ? 1000 : 7;
                }

                if (str_starts_with($sql, 'DELETE FROM metrics_route_rollup')) {
                    $routeWaves++;

                    return 0;
                }

                return [];
            }
        );
        $this->mockConnectionPool($conn);
        $service = $this->service($collector);

        $service->prune(1_000_000);

        // Connections: full 1000-row batch → another sweep → short wave → stop.
        $this->assertCount(2, $this->queriesMatching('SELECT connection_id FROM metrics_connections'));
        $this->assertCount(2, $this->queriesMatching('DELETE FROM metrics_connections'));
        // Rollup: one full wave then a short one → two DELETEs, no third.
        $this->assertCount(2, $this->queriesMatching('DELETE FROM metrics_rollup'));
        // Route: first wave already short → exactly one DELETE.
        $this->assertCount(1, $this->queriesMatching('DELETE FROM metrics_route_rollup'));
    }

    public function testPruneIsThrottledAcrossFlushes(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector, ['flush_interval_seconds' => 5]);

        // Pruning worker ($shouldPrune=true): the retention DELETEs are still
        // throttled to ~once/minute (the 12th flush), not run on every tick.
        for ($i = 1; $i <= 11; $i++) {
            $service->flush(1, 1000 + $i, true);
        }
        $this->assertCount(0, $this->queriesMatching('DELETE FROM metrics_rollup'));

        $service->flush(1, 1012, true);
        $this->assertCount(1, $this->queriesMatching('DELETE FROM metrics_rollup'));
    }

    public function testFlushDoesNotPruneWhenShouldPruneIsFalse(): void
    {
        // [H-W3] single-pruner gate — the NON-pruning worker (an HTTP or the
        // client-relay worker). It still flushes its own registry every tick,
        // but must NEVER issue the shared-table retention DELETEs. Cross the
        // once-a-minute prune tick (12 flushes at the 5s cadence) with real
        // request activity and assert: rollups are persisted, but NO DELETE ever
        // fires on this worker (that is what was multiplying churn ~4×).
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector, ['flush_interval_seconds' => 5]);

        for ($i = 1; $i <= 12; $i++) {
            $registry->recordRequest('GET', '/a', 200, 5.0, 1, 1, 1000 + $i);
            // Default $shouldPrune=false is the non-pruning-worker contract.
            $service->flush(0, 1000 + $i);
        }

        // The registry WAS flushed (per-worker metrics persisted) ...
        $this->assertNotEmpty(
            $this->queriesMatching('INSERT INTO metrics_rollup'),
            'a non-pruning worker must still flush its own registry',
        );
        // ... but the single-pruner gate held: no retention DELETE on this worker.
        $this->assertCount(0, $this->queriesMatching('DELETE FROM metrics_connections'));
        $this->assertCount(0, $this->queriesMatching('DELETE FROM metrics_rollup'));
        $this->assertCount(0, $this->queriesMatching('DELETE FROM metrics_route_rollup'));
    }

    public function testFlushPrunesOnlyOnTheDesignatedPruningWorker(): void
    {
        // The single designated pruner (the count=1 relay worker) passes
        // $shouldPrune=true, so on the throttled prune tick it — and only it —
        // runs the batched retention wave, exactly once per arm.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector, ['flush_interval_seconds' => 5]);

        for ($i = 1; $i <= 12; $i++) {
            $service->flush(0, 1000 + $i, true);
        }

        // [H-E35] The connections arm now sweeps via KeySweeper — with the
        // plain mock its phase-1 SELECT finds no rows and no DELETE follows;
        // the one-SELECT / one-DELETE-per-rollup counts prove the whole
        // batched wave ran EXACTLY once on this worker.
        $this->assertCount(1, $this->queriesMatching('SELECT connection_id FROM metrics_connections'));
        $this->assertCount(0, $this->queriesMatching('DELETE FROM metrics_connections'));
        $this->assertCount(1, $this->queriesMatching('DELETE FROM metrics_rollup'));
        $this->assertCount(1, $this->queriesMatching('DELETE FROM metrics_route_rollup'));
    }

    public function testInRamConnectionEvictionRunsEvenWhenPruneIsGatedOff(): void
    {
        // Decoupling proof: the per-worker in-RAM registry eviction is NOT gated
        // by $shouldPrune — it must keep every worker's connection map bounded
        // (else the client-relay worker leaks). With $shouldPrune=false and thus
        // NO DB prune, an idle connection is still evicted from the in-RAM map on
        // the prune tick.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector, [
            'flush_interval_seconds' => 5,
            'connection_ttl_seconds' => 15,
        ]);

        // Idle connection, last seen at t=900, never touched again.
        $registry->openConnection('stale-1', 'websocket', null, null, null, null, 900);

        for ($i = 1; $i <= 12; $i++) {
            $service->flush(0, 1000 + $i, false);
        }

        // Evicted from RAM (bounded) ...
        $this->assertArrayNotHasKey('stale-1', $registry->snapshotConnections());
        // ... without any shared-table DELETE (prune gated off on this worker).
        $this->assertCount(0, $this->queriesMatching('DELETE FROM metrics_connections'));
    }

    public function testFlushForgetsRateStateForDepartedConnections(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector);

        $registry->openConnection('0-1', 'http', null, null, null, null, 1000);
        $registry->touchConnection('0-1', 100, 100, 1004);
        $service->flush(1, 1005);

        $registry->closeConnection('0-1');
        $this->queries = [];
        $service->flush(1, 1010);

        $this->assertCount(0, $this->queriesMatching('INSERT INTO metrics_connections'));

        // Re-open -> fresh rate baseline (rate 0 again).
        $registry->openConnection('0-1', 'http', null, null, null, null, 1015);
        $registry->touchConnection('0-1', 100, 100, 1016);
        $this->queries = [];
        $service->flush(1, 1017);

        $conn = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $conn);
        $this->assertSame(0, $conn[0]['params']['bytes_in_rate']);
        $this->assertSame(0, $conn[0]['params']['bytes_out_rate']);
    }

    public function testNoMetricsInsertHasPrefixCollidingBindParams(): void
    {
        // Regression: under emulated prepares (which PhlixMySQLConnection requires)
        // a named placeholder that is a strict PREFIX of another in the same
        // statement makes PDO rewrite the wrong token and throw SQLSTATE[HY093]
        // "parameter was not defined". This crash-looped the workers once the
        // producers were wired — :bytes_in ⊂ :bytes_in_rate (connections) AND
        // :h_le_10 ⊂ :h_le_100 ⊂ :h_le_1000 … (rollup). Guard EVERY metrics UPSERT
        // against ever reintroducing such a pair.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        $registry->recordRequest('GET', '/api/v1/x', 200, 5.0, 10, 20, 1000);   // -> rollup + route_rollup
        $registry->openConnection('c-1', 'websocket', null, '1.2.3.4', null, null, 1000);
        $registry->touchConnection('c-1', 100, 200, 1004);                       // -> connections
        $this->service($collector)->flush(1, 1005);

        $inserts = $this->queriesMatching('INSERT INTO');
        $this->assertNotEmpty($inserts, 'expected rollup + route + connection INSERTs');

        foreach ($inserts as $q) {
            $keys = array_keys($q['params']);
            foreach ($keys as $a) {
                foreach ($keys as $b) {
                    if ($a !== $b) {
                        if ($a === '' || $b === '') {
                            $this->fail('bind param names must be non-empty');
                        }
                        $this->assertStringStartsNotWith(
                            $a,
                            $b,
                            "bind param '$a' is a prefix of '$b' — breaks emulated prepares"
                        );
                    }
                }
            }
        }
    }

    public function testFlushQueriesHonourTheWorkermanBindingContract(): void
    {
        // The real proof: BindingContractConnection replays workerman's bind()
        // rule — every :placeholder must have a colon-FREE key, and a ':'-prefixed
        // key throws SQLSTATE[HY093] (the double-colon bug that crash-looped the
        // relay + HTTP workers in production). Drive a full flush (rollup + route +
        // connection UPSERTs) AND a prune tick (the batched [H-E35] arms: the
        // KeySweeper SELECT + PK IN-list DELETE, the LIMIT rollup waves) through
        // it: any mis-keyed query would throw here. The canned SELECT row makes
        // phase 2 actually emit, so the :id_0 bind name is contract-checked too.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $conn      = new BindingContractConnection([
            'SELECT connection_id FROM metrics_connections' => [['connection_id' => 'c-1']],
        ]);
        $this->mockConnectionPool($conn);

        $registry->recordRequest('GET', '/api/v1/x', 200, 5.0, 10, 20, 1000);
        $registry->openConnection('c-1', 'websocket', null, '1.2.3.4', null, null, 1000);
        $registry->touchConnection('c-1', 100, 200, 1004);

        // 12 flushes at the 5s cadence trip the once-a-minute prune tick. Pass
        // $shouldPrune=true so the batched prune arms are driven through the
        // binding contract too (only the single pruning worker runs them in
        // production).
        $service = $this->service($collector, ['flush_interval_seconds' => 5]);
        for ($i = 1; $i <= 12; $i++) {
            $service->flush(1, 1000 + $i, true);
        }

        // Reaching here means no HY093 was thrown; assert the writes + prune ran.
        $sqls = array_map(static fn (array $c): string => $c['sql'], $conn->calls);
        $has  = static fn (string $needle): bool
            => $sqls !== [] && array_filter($sqls, static fn (string $s): bool => str_contains($s, $needle)) !== [];
        $this->assertTrue($has('INSERT INTO metrics_rollup'));
        $this->assertTrue($has('INSERT INTO metrics_route_rollup'));
        $this->assertTrue($has('INSERT INTO metrics_connections'));
        $this->assertTrue($has('DELETE FROM metrics_connections'));
    }

    public function testFlushIntervalSecondsExposesConfiguredCadence(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);

        $this->assertSame(5, $this->service($collector)->flushIntervalSeconds());
        $this->assertSame(
            10,
            $this->service($collector, ['flush_interval_seconds' => 10])->flushIntervalSeconds()
        );
        // Clamped to a 1s minimum (rate denominator must never be zero).
        $this->assertSame(
            1,
            $this->service($collector, ['flush_interval_seconds' => 0])->flushIntervalSeconds()
        );
    }

    public function testPruneTickEvictsStaleRegistryConnections(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector, [
            'flush_interval_seconds' => 5,
            'connection_ttl_seconds' => 15,
        ]);

        // Idle connection, last seen at t=900, never touched again.
        $registry->openConnection('stale-1', 'websocket', null, null, null, null, 900);

        // 12 flushes at the 5s cadence trip the once-a-minute prune tick. At the
        // 12th flush (nowTs=1012) the registry cutoff is 1012-15=997 > 900, so
        // the idle connection is evicted from the in-RAM map — not merely DELETEd
        // from the table (which the pre-existing prune() already did).
        for ($i = 1; $i <= 12; $i++) {
            $service->flush(1, 1000 + $i);
        }

        $this->assertArrayNotHasKey('stale-1', $registry->snapshotConnections());
    }

    public function testPruneTickKeepsLiveRegistryConnections(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector, [
            'flush_interval_seconds' => 5,
            'connection_ttl_seconds' => 15,
        ]);

        $registry->openConnection('live-1', 'websocket', null, null, null, null, 900);

        // Touched forward every cycle so its last_seen stays inside the TTL
        // window — it must survive the prune tick.
        for ($i = 1; $i <= 12; $i++) {
            $registry->touchConnection('live-1', $i * 10, $i * 20, 1000 + $i);
            $service->flush(1, 1000 + $i);
        }

        $this->assertArrayHasKey('live-1', $registry->snapshotConnections());
    }

    public function testFlushDrainsAndPersistsRelayMetricsIntoRollupColumns(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        // Populate every relay counter/gauge the migration-036 columns hold.
        $registry->setRelayPendingRequests(4);
        $registry->recordRelayReplyDrop();
        $registry->recordRelayReplyDrop();
        $registry->recordRelayError(503);
        $registry->recordRelayError(504);
        $registry->recordRelayError(504);
        $registry->setRelayDecodeBufferSize(9000);
        $registry->recordRelayCancel();
        $registry->recordRelayCancel();
        $registry->recordRelayCancel();
        $registry->recordRelayLatency(5.0, 1000);    // -> <=10ms bucket (rl0)
        $registry->recordRelayLatency(300.0, 1000);  // -> <=500ms bucket (rl4)

        $this->service($collector)->flush(1, 1000);

        // The relay row is the only metrics_rollup INSERT (no request/route/conn
        // activity here). Distinguish it by its relay column list.
        $relay = $this->queriesMatching('relay_pending_requests');
        $this->assertCount(1, $relay);

        $q = $relay[0];
        $this->assertStringContainsString('INSERT INTO metrics_rollup', $q['sql']);
        $this->assertStringContainsString(
            'relay_reply_drops         = metrics_rollup.relay_reply_drops + new_row.relay_reply_drops',
            $q['sql'],
        );
        $this->assertMatchesRegularExpression(
            '/relay_pending_requests =\s+GREATEST\(metrics_rollup\.relay_pending_requests, '
            . 'new_row\.relay_pending_requests\)/',
            $q['sql'],
        );

        $p = $q['params'];
        $this->assertSame(date('Y-m-d H:i:s', 1000), $p['bucket']);
        $this->assertSame('hub-relay', $p['worker_id']);
        $this->assertSame(4, $p['rpending']);
        $this->assertSame(2, $p['rdrops']);
        $this->assertSame(1, $p['re503']);
        $this->assertSame(2, $p['re504']);
        $this->assertSame(9000, $p['rbuffer']);
        $this->assertSame(3, $p['rcancels']);
        $this->assertStringContainsString(
            'relay_cancels             = metrics_rollup.relay_cancels + new_row.relay_cancels',
            $q['sql'],
        );
        // The two latency observations land in the <=10ms (rl0) and <=500ms (rl4)
        // histogram buckets.
        $this->assertSame(1, $p['rl0']);
        $this->assertSame(1, $p['rl4']);
        $this->assertSame(0, $p['rl8']);
    }

    public function testRelayFlushSkipsAnIdleAllZeroWindow(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        // No relay activity at all → no relay row is written.
        $this->service($collector)->flush(1, 1000);

        $this->assertCount(0, $this->queriesMatching('relay_pending_requests'));
    }

    public function testRelayMetricsAreDrainedSoASecondFlushWritesNothing(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());
        $service = $this->service($collector);

        $registry->recordRelayError(503);
        $registry->recordRelayLatency(20.0, 1000);
        $service->flush(1, 1000);
        $this->assertCount(1, $this->queriesMatching('relay_pending_requests'));

        // drainRelayMetrics() reset the accumulators — a second flush with no new
        // activity writes no relay row.
        $this->queries = [];
        $service->flush(1, 1005);
        $this->assertCount(0, $this->queriesMatching('relay_pending_requests'));
    }

    public function testRelayInsertHasNoPrefixCollidingBindParams(): void
    {
        // Same emulated-prepares guard as test_no_metrics_insert_has_prefix_...
        // but for the relay UPSERT: :rl0..:rl8 / :re503 / :re504 / :rpending etc.
        // must have no name that is a strict prefix of another.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        $registry->setRelayPendingRequests(3);
        $registry->recordRelayReplyDrop();
        $registry->recordRelayError(503);
        $registry->recordRelayError(504);
        $registry->setRelayDecodeBufferSize(1000);
        $registry->recordRelayLatency(42.0, 1000);
        $this->service($collector)->flush(1, 1000);

        $relay = $this->queriesMatching('relay_pending_requests');
        $this->assertCount(1, $relay);

        $keys = array_keys($relay[0]['params']);
        foreach ($keys as $a) {
            foreach ($keys as $b) {
                if ($a !== $b) {
                    if ($a === '' || $b === '') {
                        $this->fail('bind param names must be non-empty');
                    }
                    $this->assertStringStartsNotWith(
                        $a,
                        $b,
                        "bind param '$a' is a prefix of '$b' — breaks emulated prepares"
                    );
                }
            }
        }
    }

    public function testRelayFlushHonoursTheWorkermanBindingContract(): void
    {
        // Drive the relay UPSERT through BindingContractConnection: any colon-in-
        // key or double-colon mis-keying would throw HY093 here.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $conn      = new BindingContractConnection();
        $this->mockConnectionPool($conn);

        $registry->setRelayPendingRequests(2);
        $registry->recordRelayError(504);
        $registry->recordRelayLatency(75.0, 1000);
        $this->service($collector)->flush(1, 1000);

        $sqls = array_map(static fn (array $c): string => $c['sql'], $conn->calls);
        $has  = static fn (string $needle): bool
            => $sqls !== [] && array_filter($sqls, static fn (string $s): bool => str_contains($s, $needle)) !== [];
        $this->assertTrue($has('relay_pending_requests'), 'the relay UPSERT must have run without an HY093');
    }

    public function testRelayLatencyHistogramBucketingWritesItsOwnBucket(): void
    {
        // A latency observed in an EARLIER bucket than the flush's scalar bucket
        // is written into that earlier bucket's row (the histogram is
        // time-bucketed), while the scalar counters go into the flush bucket.
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $this->mockConnectionPool($this->mockConnection());

        $registry->recordRelayLatency(5.0, 1000);   // bucket 1000
        $registry->setRelayPendingRequests(1);      // scalar -> flush bucket 1020
        $this->service($collector)->flush(1, 1025);

        $relay = $this->queriesMatching('relay_pending_requests');
        // Two rows: bucket 1000 (histogram only) + bucket 1020 (scalars).
        $this->assertCount(2, $relay);

        $byBucket = [];
        foreach ($relay as $q) {
            $bucket = self::stringNode($q['params']['bucket']);
            $byBucket[$bucket] = $q['params'];
        }
        $this->assertArrayHasKey(date('Y-m-d H:i:s', 1000), $byBucket);
        $this->assertArrayHasKey(date('Y-m-d H:i:s', 1020), $byBucket);
        // Histogram bucket carries the observation but no pending gauge.
        $this->assertSame(1, $byBucket[date('Y-m-d H:i:s', 1000)]['rl0']);
        $this->assertSame(0, $byBucket[date('Y-m-d H:i:s', 1000)]['rpending']);
        // Scalar bucket carries the pending gauge.
        $this->assertSame(1, $byBucket[date('Y-m-d H:i:s', 1020)]['rpending']);
    }

    /**
     * HUB-S14: every metrics upsert (overall rollup, route rollup, connections,
     * relay row) must be rewritten to the VALUES() form on MariaDB — no row
     * alias may reach the wire there — and stay in alias form on MySQL.
     */
    public function testEveryMetricsUpsertIsRewrittenPerServerFlavor(): void
    {
        foreach (['10.6.18-MariaDB' => false, '8.0.46' => true] as $version => $alias) {
            \Phlix\Shared\Database\UpsertSyntax::detect($version);
            $this->queries = [];
            $registry  = new MetricsRegistry(10);
            $collector = new MetricsCollector($registry, true);
            $this->mockConnectionPool($this->mockConnection());

            $registry->recordRequest('GET', '/api/v1/x', 200, 5.0, 10, 20, 1000);
            $registry->openConnection('c-1', 'websocket', null, '1.2.3.4', null, null, 1000);
            $registry->touchConnection('c-1', 100, 200, 1004);
            $registry->recordRelayError(503);
            try {
                $this->service($collector)->flush(1, 1005);
            } finally {
                \Phlix\Shared\Database\UpsertSyntax::reset();
            }

            $upserts = $this->queriesMatching('ON DUPLICATE KEY UPDATE');
            $tables = array_map(
                static fn (array $q): string => preg_match('/INSERT INTO (\w+)/', $q['sql'], $m) === 1 ? $m[1] : '?',
                $upserts,
            );
            foreach (['metrics_rollup', 'metrics_route_rollup', 'metrics_connections'] as $table) {
                $this->assertContains($table, $tables, "{$version}: no {$table} upsert was issued");
            }
            // The relay flush also writes metrics_rollup: at least 2 of those.
            $this->assertGreaterThanOrEqual(2, count(array_keys($tables, 'metrics_rollup', true)));
            foreach ($upserts as $q) {
                if ($alias) {
                    $this->assertStringContainsString('AS new_row', $q['sql'], $version);
                    $this->assertStringNotContainsString('VALUES(', $q['sql'], $version);
                } else {
                    $this->assertStringNotContainsString('new_row', $q['sql'], $version);
                    $this->assertDoesNotMatchRegularExpression('/\sAS\s+new_row/i', $q['sql'], $version);
                    $this->assertStringContainsString('VALUES(', $q['sql'], $version);
                }
            }
        }
    }

    /**
     * Mock ConnectionPool::getConnection() to return our mock connection.
     */
    private function mockConnectionPool(Connection $conn): void
    {
        $reflPool = new \ReflectionClass(\Phlix\Hub\Common\Database\ConnectionPool::class);
        $connProp = $reflPool->getProperty('connections');
        // The flush uses the dedicated 'metrics' connection (see
        // MetricsFlushService::CONNECTION); register the mock under both so the
        // test exercises the same handle the flush resolves.
        $connProp->setValue(null, ['mysql' => $conn, 'metrics' => $conn]);
    }

    /**
     * S-hub-once-07 review MAJOR-1/MINOR-1 (server-parity pins, modelled on
     * the server's MetricsFlushServiceTest): a failed persist must hand back
     * EXACTLY the undelivered rows — retried on the next tick, never
     * re-sending an ODKU section that already accumulated additively.
     */
    public function testFailedOverallWriteRestoresDrainedRollupsForRetry(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $registry->recordRequest('GET', '/a', 200, 5.0, 10, 20, 1000);
        $registry->recordRequest('GET', '/a', 500, 600.0, 1, 2, 1000);

        $state = new \stdClass();
        $state->fail = true;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use ($state): array {
                if ($state->fail) {
                    throw new \RuntimeException('db down');
                }
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        $this->mockConnectionPool($db);
        $svc = $this->service($collector);

        try {
            $svc->flush(3, 1000);
            $this->fail('flush must rethrow so the worker flush-timer barrier can log');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }

        $state->fail = false;
        $svc->flush(3, 1005);

        $overall = $this->queriesMatching('INSERT INTO metrics_rollup');
        $this->assertCount(1, $overall, 'the failed window rides the next flush exactly once');
        $p = $overall[0]['params'];
        $this->assertSame(2, $p['request_count'], 'counters survived the failed tick');
        $this->assertSame(1, $p['error_count']);
        $this->assertSame(605, $p['duration_ms_sum']);
        $this->assertSame(600, $p['duration_ms_max']);
        $this->assertSame(11, $p['bytes_in']);
        $this->assertSame(22, $p['bytes_out']);
        $this->assertSame(1, $p['h0']);
        $this->assertSame(1, $p['h5']);
        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(1, $routes, 'the same window\'s route rows are retried too');
    }

    public function testRouteFailureDoesNotRedeliverWrittenOverallRows(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $registry->recordRequest('GET', '/a', 200, 5.0, 0, 0, 1000);

        $state = new \stdClass();
        $state->failRoutes = true;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use ($state): array {
                if ($state->failRoutes && str_contains($sql, 'metrics_route_rollup')) {
                    throw new \RuntimeException('route write failed');
                }
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        $this->mockConnectionPool($db);
        $svc = $this->service($collector);

        try {
            $svc->flush(3, 1000);
            $this->fail('flush must rethrow so the worker flush-timer barrier can log');
        } catch (\RuntimeException $e) {
            $this->assertSame('route write failed', $e->getMessage());
        }

        $state->failRoutes = false;
        $svc->flush(3, 1005);

        // The overall section PERSISTED before the route failure, so it stays
        // acked. A whole-window hand-back (the caller-level shape this fix
        // replaced) would re-add its additive ODKU columns on every retry.
        $this->assertCount(1, $this->queriesMatching('INSERT INTO metrics_rollup'));
        // The failed section itself IS redelivered.
        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(1, $routes);
        // Batched bind names carry the fixed-width row suffix (S-edge-012).
        $this->assertSame('/a', $routes[0]['params']['route_00']);
    }

    public function testPartialOverallFailureRedeliversOnlyUndeliveredBuckets(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $registry->recordRequest('GET', '/a', 200, 5.0, 0, 0, 1000);
        $registry->recordRequest('GET', '/b', 200, 5.0, 0, 0, 1010);

        $state = new \stdClass();
        $state->overallAttempts = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use ($state): array {
                if (str_contains($sql, 'INSERT INTO metrics_rollup')) {
                    $state->overallAttempts++;
                    if ($state->overallAttempts === 2) {
                        throw new \RuntimeException('second bucket write failed');
                    }
                }
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        $this->mockConnectionPool($db);
        $svc = $this->service($collector);

        try {
            $svc->flush(3, 1000);
            $this->fail('flush must rethrow so the worker flush-timer barrier can log');
        } catch (\RuntimeException $e) {
            $this->assertSame('second bucket write failed', $e->getMessage());
        }

        $svc->flush(3, 1015);

        $overall = $this->queriesMatching('INSERT INTO metrics_rollup');
        $this->assertCount(2, $overall);
        // Bucket 1000 was WRITTEN by the failed tick and must not come back;
        // by-reference consumption means only the undelivered bucket 1010 was
        // handed back for retry.
        $this->assertSame(date('Y-m-d H:i:s', 1000), $overall[0]['params']['bucket']);
        $this->assertSame(date('Y-m-d H:i:s', 1010), $overall[1]['params']['bucket']);
        // S-edge-012: both undelivered route rows ride ONE batched statement
        // (2 rows <= ROUTE_BATCH_ROWS); the redelivery law is unchanged, only
        // the statement count is no longer per-row.
        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(1, $routes);
        $this->assertSame('/a', $routes[0]['params']['route_00']);
        $this->assertSame('/b', $routes[0]['params']['route_01']);
    }
}
