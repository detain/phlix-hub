<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Requests;

use Closure;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Http\Controllers\RequestController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Requests\RequestNotification;
use Phlix\Shared\Arr\ArrClientFactory;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use Workerman\MySQL\Connection;

/**
 * S-edge-031 (finding phlix-hub-edge-038): every request list arm and the
 * periodic availability sweep are bounded.
 *
 * ## What was wrong
 *
 * `listPendingRequests()`, `listAvailableRequests()`, `listRequestsByStatus()`
 * (including its `all` arm, which carried no predicate at all) and
 * `listUserRequests()` each ended in `ORDER BY … DESC` with no `LIMIT`, and
 * `checkAvailableRequests()` reused that unbounded approved read. Every admin
 * queue click and every sweep therefore loaded the whole `requests` table into
 * PHP — a table whose row count only grows.
 *
 * The cure already existed next door: {@see \Phlix\Hub\Hub\AuditLogRepository::find()}
 * clamps its page to at most 200 rows and emits `LIMIT %d OFFSET %d` over two
 * clamped ints, a law that file pins with
 * `testLimitAndOffsetAreIntLiteralsOnly()`. This step adopts the same ceiling
 * (200) and the same int-literal-only tail, so one figure governs every
 * truncated hub list instead of each surface inventing its own.
 *
 * ## What these tests pin
 *
 *  1. SQL SHAPE — each arm's statement ends in an integer `LIMIT`/`OFFSET`
 *     pair, and the page the caller asked for is the page the SQL addresses;
 *  2. the UNBOUNDED ARMS ARE GONE — a behavioural census executes every list
 *     surface plus the sweep and reddens if any ordered read of `requests`
 *     reached the driver without a LIMIT. It is behavioural rather than a text
 *     scan because a tail assembled by concatenation (`self::pageClause()`) is
 *     invisible to a literal-by-literal reading, and a census that cannot see
 *     the real shape cannot convict its absence either;
 *  3. the CLAMPS — an over-ceiling page size, a negative page and a
 *     non-numeric wire value each resolve to a legal integer, and junk never
 *     becomes SQL text;
 *  4. the SWEEP WALK — the batch fetch is capped and keyed by `id > :after_id`
 *     (not by OFFSET: the sweep promotes rows out of `approved` as it walks, so
 *     a count-based window shifts under it), a full batch provokes exactly one
 *     follow-up fetch, a short batch ends the walk, and the arr snapshot is
 *     dialed once per run rather than once per batch.
 *
 * @package Phlix\Hub\Tests\Unit\Requests
 */
final class RequestListBoundedTest extends TestCase
{
    private const SWEEP_BATCH_SIZE = 200;

    /** @var Connection&\PHPUnit\Framework\MockObject\MockObject */
    private Connection $db;

    /** @var StructuredLogger&\PHPUnit\Framework\MockObject\MockObject */
    private StructuredLogger $logger;

    private RequestManager $manager;

    /** @var list<array{sql: string, params: array<array-key, mixed>}> */
    private array $seen = [];

    /**
     * Optional row-answerer behind the recorder, so a test can feed rows
     * WITHOUT losing the SQL log (a second `method('query')` would replace the
     * recorder and silently un-pin every shape assertion).
     */
    private ?Closure $responder = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->createMock(Connection::class);
        $this->logger = $this->createMock(StructuredLogger::class);
        $this->seen = [];
        $this->responder = null;

        $this->db->method('query')->willReturnCallback(
            /** @param array<array-key, mixed>|null $params */
            function (string $sql, mixed $params = []): array {
                $typed = is_array($params) ? $params : [];
                $this->seen[] = ['sql' => $sql, 'params' => $typed];

                $responder = $this->responder;

                return $responder === null ? [] : $responder($sql, $typed);
            },
        );

        $this->manager = new RequestManager($this->db, new ArrClientFactory([]), $this->logger);
    }

    /**
     * A tail is bounded only when it is an integer pair. `%d` over clamped
     * ints is the whole contract, mirroring the audit-repository pin.
     */
    private static function assertBoundedTail(string $sql, int $limit, int $offset, string $message = ''): void
    {
        self::assertMatchesRegularExpression(
            '/ LIMIT \d+ OFFSET \d+$/',
            $sql,
            $message !== '' ? $message : 'the arm ends in a bounded LIMIT/OFFSET tail',
        );
        self::assertStringEndsWith(sprintf(' LIMIT %d OFFSET %d', $limit, $offset), $sql);
    }

    // ------------------------------------------------- the four list arms

    public function testScopedPendingArmCarriesTheDefaultPage(): void
    {
        $this->manager->listPendingRequests('user-123');

        self::assertCount(1, $this->seen);
        self::assertStringContainsString("WHERE user_id = :user_id AND status = 'pending'", $this->seen[0]['sql']);
        self::assertBoundedTail($this->seen[0]['sql'], RequestManager::LIST_LIMIT_MAX, 0);
        self::assertSame(['user_id'], array_keys($this->seen[0]['params']));
    }

    public function testUnscopedPendingArmWalksPages(): void
    {
        $this->manager->listPendingRequests(null, 2, 50);

        self::assertCount(1, $this->seen);
        self::assertStringContainsString("WHERE status = 'pending'", $this->seen[0]['sql']);
        self::assertBoundedTail($this->seen[0]['sql'], 50, 100, 'page 2 at 50 rows is OFFSET 100');
    }

    public function testBothAvailableArmsAreBounded(): void
    {
        $this->manager->listAvailableRequests('user-123', 1, 25);
        $this->manager->listAvailableRequests(null, 0, 25);

        self::assertCount(2, $this->seen);
        self::assertStringContainsString("WHERE user_id = :user_id AND status = 'available'", $this->seen[0]['sql']);
        self::assertBoundedTail($this->seen[0]['sql'], 25, 25);
        self::assertStringContainsString("WHERE status = 'available'", $this->seen[1]['sql']);
        self::assertBoundedTail($this->seen[1]['sql'], 25, 0);
    }

    public function testStatusArmsIncludingTheUnfilteredAllArmAreBounded(): void
    {
        $this->manager->listRequestsByStatus('rejected', 3, 10);
        $this->manager->listRequestsByStatus('all', 0, 200);

        self::assertCount(2, $this->seen);
        self::assertStringContainsString("WHERE status = 'rejected'", $this->seen[0]['sql']);
        self::assertBoundedTail($this->seen[0]['sql'], 10, 30);

        // The `all` arm is the one that had no predicate at all: it must carry
        // the ceiling exactly like its filtered siblings, which is the whole
        // point of the finding.
        self::assertStringNotContainsString('WHERE', $this->seen[1]['sql']);
        self::assertStringEndsWith(' ORDER BY created_at DESC LIMIT 200 OFFSET 0', $this->seen[1]['sql']);
    }

    public function testUserArmIsBounded(): void
    {
        $this->manager->listUserRequests('user-1', 1, 20);

        self::assertCount(1, $this->seen);
        self::assertStringContainsString('WHERE user_id = :user_id', $this->seen[0]['sql']);
        self::assertBoundedTail($this->seen[0]['sql'], 20, 20);
        self::assertSame(['user_id'], array_keys($this->seen[0]['params']));
    }

    public function testTheStatusWhitelistStillRefusesAnUnknownFilterBeforeAnySql(): void
    {
        // The pre-existing parse-don't-validate law survives the pagination
        // rewrite: a junk status never reaches the driver, bounded or not.
        $this->expectException(\InvalidArgumentException::class);
        $this->manager->listRequestsByStatus("bogus' OR 1=1 --", 0, 10);
    }

    // ------------------------------------------------------- the clamps

    public function testLimitAndPageAreClampedIntoLegalIntegers(): void
    {
        self::assertSame(RequestManager::LIST_LIMIT_MAX, RequestManager::clampListLimit(99999));
        self::assertSame(1, RequestManager::clampListLimit(0));
        self::assertSame(1, RequestManager::clampListLimit(-500));
        self::assertSame(RequestManager::LIST_LIMIT_MAX, RequestManager::clampListLimit(null));

        self::assertSame(0, RequestManager::clampListPage(-1));
        self::assertSame(RequestManager::LIST_PAGE_MAX, RequestManager::clampListPage(PHP_INT_MAX));
        self::assertSame(0, RequestManager::clampListPage(null));
    }

    public function testExtremeKnobsCannotEscapeIntoTheSqlAsText(): void
    {
        // Both knobs at their extremes: the OFFSET is the product of two
        // clamped ints, so the largest number that can ever reach the
        // statement is a fixed literal and no caller-supplied bytes arrive as
        // SQL text at all.
        $this->manager->listRequestsByStatus('all', PHP_INT_MAX, PHP_INT_MAX);

        $sql = $this->seen[0]['sql'];
        self::assertMatchesRegularExpression(
            '/ LIMIT ' . RequestManager::LIST_LIMIT_MAX . ' OFFSET \d+$/',
            $sql,
        );
        self::assertStringNotContainsString('DROP', $sql);
        self::assertDoesNotMatchRegularExpression(
            '/ LIMIT \d+ OFFSET -\d+$/',
            $sql,
            'a negative page never reaches the SQL',
        );
    }

    // ------------------------------- the sweep: capped, keyed, one snapshot

    public function testSweepBatchFetchIsCappedAndCarriesNoCursorOnTheFirstPage(): void
    {
        $this->manager->listApprovedRequestsBatch(null, self::SWEEP_BATCH_SIZE);

        $sql = $this->seen[0]['sql'];
        self::assertStringContainsString("WHERE status = 'approved'", $sql);
        self::assertStringNotContainsString(':after_id', $sql);
        self::assertStringContainsString('ORDER BY id ASC', $sql);
        self::assertStringEndsWith(' LIMIT 200', $sql);
        self::assertSame([], $this->seen[0]['params']);
    }

    public function testSweepBatchCursorIsBoundRatherThanConcatenated(): void
    {
        $this->manager->listApprovedRequestsBatch('aaaaaaaa-0000-0000-0000-000000000000', 50);

        $sql = $this->seen[0]['sql'];
        self::assertStringContainsString('AND id > :after_id', $sql);
        self::assertStringEndsWith(' LIMIT 50', $sql);
        self::assertSame(
            ['after_id' => 'aaaaaaaa-0000-0000-0000-000000000000'],
            $this->seen[0]['params'],
            'the cursor leaves through the named binding, never as SQL text',
        );
    }

    /**
     * A keyset walk, not an OFFSET walk. The sweep promotes rows out of
     * `approved` as it goes, so a count-based window would shift under the
     * next batch; resuming at the last id read cannot.
     */
    public function testSweepWalksBatchesAndStopsOnAShortOne(): void
    {
        $vendorCalls = 0;
        $manager = $this->sweepManager($this->arrTransport($vendorCalls));

        $fullBatch = $this->approvedRows(self::SWEEP_BATCH_SIZE, 'b1-');
        $shortBatch = $this->approvedRows(3, 'b2-');

        $this->responder = static function (string $sql, array $params) use ($fullBatch, $shortBatch): array {
            if (!str_contains($sql, "status = 'approved'")) {
                return [];
            }

            return isset($params['after_id']) ? $shortBatch : $fullBatch;
        };

        self::assertSame(
            [],
            $manager->checkAvailableRequests(),
            'the canned import state matches nothing, so this test is about the fetches',
        );

        $batchCalls = array_values(array_filter(
            $this->seen,
            static fn (array $call): bool => str_contains($call['sql'], "status = 'approved'"),
        ));
        self::assertCount(
            2,
            $batchCalls,
            'a full batch provokes exactly one follow-up fetch, and a short one ends the walk',
        );
        self::assertStringNotContainsString(':after_id', $batchCalls[0]['sql']);
        self::assertStringContainsString('AND id > :after_id', $batchCalls[1]['sql']);
        self::assertSame(
            'b1-00000199',
            $batchCalls[1]['params']['after_id'],
            'the cursor is the LAST id of the previous batch',
        );
    }

    public function testSweepDialsTheVendorOncePerRunNotOncePerBatch(): void
    {
        $vendorCalls = 0;
        $manager = $this->sweepManager($this->arrTransport($vendorCalls));

        $fullBatch = $this->approvedRows(self::SWEEP_BATCH_SIZE, 'b1-');
        $shortBatch = $this->approvedRows(1, 'b2-');

        $this->responder = static function (string $sql, array $params) use ($fullBatch, $shortBatch): array {
            if (!str_contains($sql, "status = 'approved'")) {
                return [];
            }

            return isset($params['after_id']) ? $shortBatch : $fullBatch;
        };

        self::assertSame([], $manager->checkAvailableRequests());

        // Two batches walked, and still exactly one Radarr read + one Sonarr
        // read: re-dialing the vendors per page would turn a queue of N rows
        // into N/200 round trips.
        self::assertSame(2, $vendorCalls);
    }

    public function testSweepShortCircuitsWithoutTouchingTheVendor(): void
    {
        $vendorCalls = 0;
        $manager = $this->sweepManager($this->arrTransport($vendorCalls));

        self::assertSame([], $manager->checkAvailableRequests());
        self::assertSame(0, $vendorCalls, 'an empty first batch must still skip the arr dial');
    }

    // --------------------------- the wire surface: the knobs are honoured

    public function testAdminRoutePassesTheWindowThroughToTheManager(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->expects(self::once())
            ->method('listRequestsByStatus')
            ->with('all', 4, 30)
            ->willReturn([]);

        $response = $this->adminController($manager)->listAdminRequests(
            $this->wireRequest('GET', '/api/v1/admin/requests', 'u9', [
                'status' => 'all',
                'page' => '4',
                'limit' => '30',
            ]),
            [],
        );

        self::assertSame(200, $response->statusCode);
        $body = $this->decodeBody($response->body);
        self::assertSame(4, $body['page'] ?? null, 'the envelope states which page it holds');
        self::assertSame(30, $body['limit'] ?? null);
        self::assertSame(0, $body['count'] ?? null);
    }

    public function testJunkWireValuesFallToTheLegalDefaultsRatherThanIntoTheSql(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->expects(self::once())
            ->method('listRequestsByStatus')
            ->with('all', 0, RequestManager::LIST_LIMIT_MAX)
            ->willReturn([]);

        $response = $this->adminController($manager)->listAdminRequests(
            $this->wireRequest('GET', '/api/v1/admin/requests', 'u9', [
                'status' => 'all',
                'page' => '5; DROP TABLE requests',
                'limit' => '200; --',
            ]),
            [],
        );

        self::assertSame(200, $response->statusCode);
        $body = $this->decodeBody($response->body);
        self::assertSame(0, $body['page'] ?? null);
        self::assertSame(RequestManager::LIST_LIMIT_MAX, $body['limit'] ?? null);
    }

    public function testMemberRouteCarriesTheWindowOnEveryArm(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->expects(self::once())
            ->method('listPendingRequests')
            ->with('u1', 1, 10)
            ->willReturn([]);

        $controller = new RequestController(
            $manager,
            $this->createMock(RequestNotification::class),
            $this->createMock(UserRepository::class),
            $this->createMock(AuditLogger::class),
        );

        $response = $controller->listMyRequests(
            $this->wireRequest('GET', '/api/v1/me/requests', 'u1', [
                'status' => 'pending',
                'page' => '1',
                'limit' => '10',
            ]),
            [],
        );

        self::assertSame(200, $response->statusCode);
        $body = $this->decodeBody($response->body);
        self::assertSame(1, $body['page'] ?? null);
        self::assertSame(10, $body['limit'] ?? null);
    }

    // ----------------------------------------- the census: no unbounded reads

    /**
     * "The unbounded arms are gone", measured at the driver rather than on the
     * source text.
     *
     * Every ordered read of `requests` that any list surface or the sweep can
     * emit must carry a LIMIT. A fifth list method that forgets the ceiling
     * reddens here the moment it is reachable from this exercise. The rule is
     * scoped to ORDER BY statements on purpose: the single-row lookup by
     * primary key is bounded by the key itself and was never the finding.
     */
    public function testEveryOrderedReadOfTheRequestsTableReachesTheDriverBounded(): void
    {
        $this->manager->listPendingRequests('user-1');
        $this->manager->listPendingRequests();
        $this->manager->listAvailableRequests('user-1');
        $this->manager->listAvailableRequests();
        $this->manager->listRequestsByStatus('pending');
        $this->manager->listRequestsByStatus('approved', 1, 5);
        $this->manager->listRequestsByStatus('all');
        $this->manager->listUserRequests('user-1');
        $this->manager->listApprovedRequestsBatch(null, self::SWEEP_BATCH_SIZE);
        $this->manager->getRequestById('r1');

        // One approved row, so the sweep walks a single short batch and stops.
        $oneRow = $this->approvedRows(1, 'c-');
        $this->responder = static fn (string $sql, array $params): array =>
            str_contains($sql, "status = 'approved'") ? $oneRow : [];

        self::assertSame([], $this->manager->checkAvailableRequests());

        $unbounded = [];
        foreach ($this->seen as $call) {
            $sql = $call['sql'];
            if (!str_contains($sql, 'FROM requests') || !str_contains($sql, 'ORDER BY')) {
                continue;
            }

            if (!str_contains($sql, 'LIMIT')) {
                $unbounded[] = (string) preg_replace('/\s+/', ' ', $sql);
            }
        }

        self::assertSame([], $unbounded, 'unbounded ordered reads: ' . implode(' | ', $unbounded));
        self::assertGreaterThanOrEqual(11, count($this->seen), 'the census actually exercised the arms');
    }

    // ------------------------------------------------------------ fixtures

    /**
     * A controller wired for the admin surface (the admin gate passes).
     *
     * @param RequestManager&\PHPUnit\Framework\MockObject\MockObject $manager
     */
    private function adminController(RequestManager $manager): RequestController
    {
        $users = $this->createMock(UserRepository::class);
        $users->method('findAdminById')->willReturn(['id' => 'u9', 'is_admin' => 1]);

        return new RequestController(
            $manager,
            $this->createMock(RequestNotification::class),
            $users,
            $this->createMock(AuditLogger::class),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function row(array $overrides): array
    {
        return array_merge([
            'id' => 'default-id',
            'user_id' => 'default-user',
            'type' => 'movie',
            'tmdb_id' => 1,
            'title' => 'Default Title',
            'poster_url' => null,
            'season' => null,
            'episode' => null,
            'status' => 'pending',
            'rejection_reason' => null,
            'arr_item_id' => null,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ], $overrides);
    }

    /**
     * $count approved rows whose ids sort in build order, so a keyset cursor
     * can be asserted by literal value. The tmdb ids are out of every canned
     * import state, which keeps these tests about the FETCHES.
     *
     * @return list<array<string, mixed>>
     */
    private function approvedRows(int $count, string $prefix): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = self::row([
                'id' => sprintf('%s%08d', $prefix, $i),
                'type' => 'movie',
                'tmdb_id' => 900000 + $i,
                'status' => 'approved',
            ]);
        }

        return $rows;
    }

    /**
     * A transport that counts every dial and reports an EMPTY import state, so
     * the sweep transitions nothing and the assertions stay about the fetches.
     * No socket is opened: the arr clients run entirely over this stub.
     */
    private function arrTransport(int &$vendorCalls): ArrTransportInterface
    {
        $transport = $this->createMock(ArrTransportInterface::class);
        $transport->method('request')->willReturnCallback(
            static function (string $method, string $url) use (&$vendorCalls): array {
                $vendorCalls++;

                return ['status' => 200, 'body' => '[]'];
            },
        );

        return $transport;
    }

    /**
     * A manager whose arr backends are configured and dialed through $transport.
     */
    private function sweepManager(ArrTransportInterface $transport): RequestManager
    {
        $factory = new ArrClientFactory(
            [
                'radarr' => ['enabled' => true, 'url' => 'http://127.0.0.1:7878', 'api_key' => 'k'],
                'sonarr' => ['enabled' => true, 'url' => 'http://127.0.0.1:8989', 'api_key' => 'k'],
            ],
            $transport,
        );

        return new RequestManager(
            $this->db,
            $factory,
            $this->logger,
            null,
            null,
            null,
            $this->createMock(RequestNotification::class),
        );
    }

    /**
     * @param array<string, string> $query
     */
    private function wireRequest(string $method, string $path, ?string $userId, array $query): Request
    {
        $request = new Request();
        $request->method = $method;
        $request->path = $path;
        $request->userId = $userId;
        $request->query = $query;

        return $request;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodeBody(mixed $body): array
    {
        self::assertIsString($body);
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
