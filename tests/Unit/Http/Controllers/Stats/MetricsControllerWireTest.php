<?php

/**
 * Phlix hub component: Stats.
 *
 * Wire-shape pins for the four MetricsController envelopes (S-hub-edge-42,
 * finding phlix-hub-edge-053): the byte-exact JSON the admin metrics routes
 * emit — label maps, time-bucket lists, null fields, unescaped slashes, the
 * success/data envelope grammar, compact framing, and the Content-Type /
 * Cache-Control headers — plus the parameter-fallback arm.
 *
 * Two design facts this file records (FOLLOW-UP FINDING ROWS):
 * 1. There is no 4xx arm on bad params. Every query value funnels through
 *    the controller's private parseInt()/max(1, ) clamp and falls back
 *    silently to the endpoint default, answering 200 — the same law
 *    MetricsControllerParamSourceCharacterizationTest pins upstream of the
 *    envelope. The plan wording "400 on bad params" is false-to-code on both
 *    hosts (the server twin clamps via queryBoundedInt/MAX_* consts and has
 *    no 400 either); the 401/403/429 arms on these routes belong to
 *    AuthMiddleware/AdminMiddleware per the openapi x-phlix-middleware list.
 *    A malformed param is therefore indistinguishable on the wire from an
 *    absent one — testMalformedParamsTakeTheSilentFallbackArm pins that.
 * 2. The controller's connections() docblock advertises rows shaped
 *    {id, kind, user_id, remote_ip, opened_at, last_seen_at} while the
 *    repository contract emits twelve-key rows (connection_id, session_id,
 *    media_item_id, byte counters...). The body is pure pass-through, so the
 *    stale prose never appeared on the wire; testConnectionsNullFieldsRide
 *    TheWireAsJsonNull pins the REAL shape. Docblock currency is a separate
 *    src change (this step is tests-only) and is left as a follow-up row.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers\Stats;

use Phlix\Hub\Http\Controllers\Stats\MetricsController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Stats\Metrics\MetricsRepositoryInterface;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Byte-pin the metrics JSON frames; characterise the silent-fallback arm.
 */
final class MetricsControllerWireTest extends TestCase
{
    use DecodedJsonAssertions;

    /**
     * One snapshot map in the interface's eight-label order. The float arms
     * are chosen to have exact decimal representations so the byte pin below
     * cannot drift with serialization precision.
     *
     * @var array<string, float|int>
     */
    private const SNAPSHOT_WIRE = [
        'bytes_in_per_sec' => 1024.5,
        'bytes_out_per_sec' => 2048.25,
        'active_connections' => 3,
        'requests_per_sec' => 12.5,
        'error_rate' => 0.25,
        'p50_ms' => 40,
        'p95_ms' => 180,
        'p99_ms' => 420,
    ];

    /**
     * Bucket rows: FROM_UNIXTIME strings from the repository, one zero-error
     * row and one non-zero row so the `errors` label is exercised both ways.
     *
     * @var list<array<string, int|string>>
     */
    private const HISTORY_ROWS = [
        [
            'bucket' => '2026-12-02 09:00:00',
            'bytes_in' => 11,
            'bytes_out' => 22,
            'requests' => 33,
            'errors' => 0,
            'p50_ms' => 44,
            'p95_ms' => 55,
        ],
        [
            'bucket' => '2026-12-02 09:01:00',
            'bytes_in' => 111,
            'bytes_out' => 222,
            'requests' => 333,
            'errors' => 4,
            'p50_ms' => 444,
            'p95_ms' => 555,
        ],
    ];

    /**
     * The repository's real twelve-key row (connection_id/session_id/
     * media_item_id present) with null optional fields, disproving the
     * controller docblock's stale {id,...} subset — see file header note 2.
     *
     * @var list<array<string, int|string|null>>
     */
    private const CONNECTIONS_ROWS = [
        [
            'connection_id' => 'c-1',
            'kind' => 'server',
            'user_id' => null,
            'remote_ip' => '203.0.113.7',
            'session_id' => null,
            'media_item_id' => null,
            'bytes_in' => 9,
            'bytes_out' => 10,
            'bytes_in_rate' => 11,
            'bytes_out_rate' => 12,
            'opened_at' => '2026-12-02 08:59:00',
            'last_seen_at' => '2026-12-02 09:00:30',
        ],
    ];

    /**
     * Route labels carry slashes; the envelope must keep them unescaped
     * (JSON_UNESCAPED_SLASHES) because route strings are the payload.
     *
     * @var list<array<string, int|string>>
     */
    private const ROUTES_ROWS = [
        [
            'method' => 'GET',
            'route' => '/api/v1/media/{id}/stream',
            'request_count' => 7,
            'error_count' => 1,
            'avg_ms' => 33,
            'max_ms' => 99,
        ],
    ];

    /**
     * The whole byte-identical snapshot frame: success/data envelope, eight
     * labels in interface order, compact framing.
     */
    public function testSnapshotLabelMapSerializesByteExact(): void
    {
        $controller = $this->controller($this->mockRepoReturningSnapshot(self::SNAPSHOT_WIRE));

        $response = $controller->snapshot($this->request(), []);

        self::assertSame(
            '{"success":true,"data":{'
            . '"bytes_in_per_sec":1024.5,"bytes_out_per_sec":2048.25,'
            . '"active_connections":3,"requests_per_sec":12.5,'
            . '"error_rate":0.25,"p50_ms":40,"p95_ms":180,"p99_ms":420}}',
            $response->body,
        );
    }

    public function testSnapshotLabelKeysSurviveRoundTrip(): void
    {
        $controller = $this->controller($this->mockRepoReturningSnapshot(self::SNAPSHOT_WIRE));

        $envelope = self::arrayNode(json_decode($controller->snapshot($this->request(), [])->body, true));

        self::assertSame(['success', 'data'], array_keys($envelope));
        self::assertTrue($envelope['success']);
        self::assertSame(
            ['bytes_in_per_sec', 'bytes_out_per_sec', 'active_connections', 'requests_per_sec',
                'error_rate', 'p50_ms', 'p95_ms', 'p99_ms'],
            array_keys(self::arrayNode($envelope['data'])),
        );
    }

    public function testHistoryBucketsSerializeAsJsonListByteExact(): void
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('history')->willReturn(self::HISTORY_ROWS);

        $response = $this->controller($repo)->history($this->request(), []);

        self::assertSame(
            '{"success":true,"data":[{"bucket":"2026-12-02 09:00:00","bytes_in":11,'
            . '"bytes_out":22,"requests":33,"errors":0,"p50_ms":44,"p95_ms":55},'
            . '{"bucket":"2026-12-02 09:01:00","bytes_in":111,"bytes_out":222,'
            . '"requests":333,"errors":4,"p50_ms":444,"p95_ms":555}]}',
            $response->body,
        );
    }

    public function testEmptyRepoListsSerializeAsEmptyJsonArrays(): void
    {
        $emptyHistory = $this->mockRepo();
        $emptyHistory->expects(self::once())->method('history')->willReturn([]);
        $emptySnapshot = $this->mockRepo();
        $emptySnapshot->expects(self::once())->method('snapshot')->willReturn([]);

        self::assertSame(
            '{"success":true,"data":[]}',
            $this->controller($emptyHistory)->history($this->request(), [])->body
        );
        // The typed snapshot map is still an empty PHP array on a cold
        // start, so json_encode renders [] not {} — honest pass-through,
        // consumers must tolerate both frames from the same route.
        self::assertSame(
            '{"success":true,"data":[]}',
            $this->controller($emptySnapshot)->snapshot($this->request(), [])->body
        );
    }

    public function testConnectionsNullFieldsRideTheWireAsJsonNull(): void
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('liveConnections')->willReturn(self::CONNECTIONS_ROWS);

        $response = $this->controller($repo)->connections($this->request(), []);

        self::assertSame(
            '{"success":true,"data":[{"connection_id":"c-1","kind":"server","user_id":null,'
            . '"remote_ip":"203.0.113.7","session_id":null,"media_item_id":null,'
            . '"bytes_in":9,"bytes_out":10,"bytes_in_rate":11,"bytes_out_rate":12,'
            . '"opened_at":"2026-12-02 08:59:00","last_seen_at":"2026-12-02 09:00:30"}]}',
            $response->body,
        );
    }

    public function testRoutesSlashesAreUnescapedOnTheWire(): void
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('topRoutes')->willReturn(self::ROUTES_ROWS);

        $response = $this->controller($repo)->routes($this->request(), []);

        self::assertSame(
            '{"success":true,"data":[{"method":"GET","route":"/api/v1/media/{id}/stream",'
            . '"request_count":7,"error_count":1,"avg_ms":33,"max_ms":99}]}',
            $response->body,
        );
        self::assertStringNotContainsString('\\/', $response->body);
    }

    public function testCompactFramingOnEveryEndpoint(): void
    {
        $responses = [
            $this->controller($this->mockRepoReturningSnapshot(self::SNAPSHOT_WIRE))
                ->snapshot($this->request(), []),
            $this->respondHistory(),
            $this->respondConnections(),
            $this->respondRoutes(),
        ];

        foreach ($responses as $response) {
            self::assertStringNotContainsString("\n", $response->body);
            self::assertStringNotContainsString(': ', $response->body);
        }
    }

    public function testDataPassesThroughTheEnvelopeUnaltered(): void
    {
        $snapshot = $this->controller($this->mockRepoReturningSnapshot(self::SNAPSHOT_WIRE))
            ->snapshot($this->request(), []);
        $history = $this->respondHistory();
        $connections = $this->respondConnections();
        $routes = $this->respondRoutes();

        self::assertSame(
            self::SNAPSHOT_WIRE,
            self::arrayNode(json_decode($snapshot->body, true))['data'] ?? null
        );
        self::assertSame(
            self::HISTORY_ROWS,
            self::arrayNode(json_decode($history->body, true))['data'] ?? null
        );
        self::assertSame(
            self::CONNECTIONS_ROWS,
            self::arrayNode(json_decode($connections->body, true))['data'] ?? null
        );
        self::assertSame(
            self::ROUTES_ROWS,
            self::arrayNode(json_decode($routes->body, true))['data'] ?? null
        );
    }

    public function testContentTypeAndFreshnessDirectivePinnedOnEveryEndpoint(): void
    {
        $responses = [
            $this->controller($this->mockRepoReturningSnapshot(self::SNAPSHOT_WIRE))
                ->snapshot($this->request(), []),
            $this->respondHistory(),
            $this->respondConnections(),
            $this->respondRoutes(),
        ];

        foreach ($responses as $response) {
            self::assertSame(200, $response->statusCode);
            self::assertSame(
                ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
                $response->headers,
            );
        }
    }

    /**
     * Parity with MetricsControllerParamSourceCharacterizationTest: every
     * malformed query value takes the silent-fallback-to-default arm (200,
     * success/data) — never an error frame. See file header note 1.
     */
    public function testMalformedParamsTakeTheSilentFallbackArm(): void
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('snapshot')->with(60)->willReturn([]);
        $repo->expects(self::once())->method('history')->with(60, 60)->willReturn([]);
        $repo->expects(self::once())->method('liveConnections')->with(1)->willReturn([]);
        $repo->expects(self::once())->method('topRoutes')->with(15, 20)->willReturn([]);
        $controller = $this->controller($repo);

        $responses = [
            $controller->snapshot($this->request(['window' => 'abc']), []),
            $controller->history($this->request(['minutes' => [], 'resolution' => '1e3']), []),
            $controller->connections($this->request(['ttl' => '-5']), []),
            $controller->routes($this->request(['minutes' => '12.5', 'limit' => 'NaN']), []),
        ];

        foreach ($responses as $response) {
            self::assertSame(200, $response->statusCode);
            self::assertStringStartsWith('{"success":true', $response->body);
            $decoded = self::arrayNode(json_decode($response->body, true));
            self::assertSame(['success', 'data'], array_keys($decoded));
            self::assertStringNotContainsString('"error"', $response->body);
            self::assertStringNotContainsString('"code"', $response->body);
        }
    }

    private function respondHistory(): Response
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('history')->willReturn(self::HISTORY_ROWS);

        return $this->controller($repo)->history($this->request(), []);
    }

    private function respondConnections(): Response
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('liveConnections')->willReturn(self::CONNECTIONS_ROWS);

        return $this->controller($repo)->connections($this->request(), []);
    }

    private function respondRoutes(): Response
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('topRoutes')->willReturn(self::ROUTES_ROWS);

        return $this->controller($repo)->routes($this->request(), []);
    }

    /**
     * @param array<string, float|int> $snapshot
     */
    private function mockRepoReturningSnapshot(array $snapshot): MetricsRepositoryInterface
    {
        $repo = $this->mockRepo();
        $repo->expects(self::once())->method('snapshot')->willReturn($snapshot);

        return $repo;
    }

    /**
     * @return MetricsRepositoryInterface&MockObject
     */
    private function mockRepo(): MetricsRepositoryInterface
    {
        return $this->createMock(MetricsRepositoryInterface::class);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function request(array $query = []): Request
    {
        $request = new Request();
        $request->query = $query;

        return $request;
    }

    private function controller(MetricsRepositoryInterface $repo): MetricsController
    {
        return new MetricsController($repo);
    }
}
