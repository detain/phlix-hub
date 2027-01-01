<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Requests;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Requests\PendingDuplicateException;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Requests\RequestNotification;
use Phlix\Hub\Requests\RequestTransitionResult;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use Phlix\Hub\Tests\Support\EmptyProfileArrTransport;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\StubArrTransport;
use Phlix\Shared\Arr\ArrClientFactory;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use Phlix\Shared\Database\WriteResult;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see RequestManager}.
 *
 * @package Phlix\Hub\Tests\Unit\Requests
 */
final class RequestManagerTest extends TestCase
{
    use DecodedJsonAssertions;

    private RequestManager $manager;
    /** @var Connection&\PHPUnit\Framework\MockObject\MockObject */
    private Connection $db;
    /** @var StructuredLogger&\PHPUnit\Framework\MockObject\MockObject */
    private StructuredLogger $logger;

    /** @var list<array{message: string, context: array<string, mixed>}> */
    private array $warnings = [];

    /** @var list<array{message: string, context: array<string, mixed>}> */
    private array $errors = [];

    /** @var list<array{message: string, context: array<string, mixed>}> */
    private array $info = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->createMock(Connection::class);
        $this->logger = $this->createMock(StructuredLogger::class);
        $this->warnings = [];
        $this->errors = [];
        $this->info = [];
        $this->manager = new RequestManager($this->db, new ArrClientFactory([]), $this->logger);
    }

    public function testCreateRequestStoresPending(): void
    {
        $this->db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'INSERT INTO requests')) {
                    return [];
                }
                return [self::row([
                    'id' => 'test-uuid',
                    'user_id' => 'user-123',
                    'type' => 'movie',
                    'tmdb_id' => 12345,
                    'title' => 'Test Movie',
                    'poster_url' => 'https://poster.url'
                ])];
            });

        $result = $this->manager->createRequest('user-123', 'movie', 12345, 'Test Movie', 'https://poster.url');

        self::assertSame('user-123', $result['user_id']);
        self::assertSame('movie', $result['type']);
        self::assertSame(12345, $result['tmdb_id']);
        self::assertSame('Test Movie', $result['title']);
        self::assertSame('pending', $result['status']);
    }

    public function testFindPendingDuplicateMatchesPendingScopedWithNullSentinels(): void
    {
        /** @var list<array{sql: string, params: array<string, mixed>}> $seen */
        $seen = [];
        $this->db->expects(self::once())
            ->method('query')
            ->willReturnCallback(static function (string $sql, mixed $params = []) use (&$seen): array {
                $seen[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                return [self::row(['id' => 'dup-1', 'user_id' => 'u1', 'season' => null, 'episode' => 3])];
            });

        $found = $this->manager->findPendingDuplicate('u1', 'series', 77, null, 3);

        self::assertNotNull($found);
        self::assertSame('dup-1', $found['id']);
        self::assertNull($found['season']);
        self::assertSame(3, $found['episode']);

        $sql = $seen[0]['sql'];
        $flat = (string) preg_replace('/\s+/', ' ', $sql);
        self::assertStringContainsString("status = 'pending'", str_replace("\n", ' ', $flat));
        self::assertStringContainsString('COALESCE(season, -2147483648) = COALESCE(:season, -2147483648)', $sql);
        self::assertStringContainsString('COALESCE(episode, -2147483648) = COALESCE(:episode, -2147483648)', $sql);
        self::assertStringContainsString('LIMIT 1', $sql);
        self::assertSame(
            ['user_id', 'type', 'tmdb_id', 'season', 'episode'],
            array_keys($seen[0]['params']),
            'the dedup probe binds exactly its five predicates — and each named'
            . ' placeholder appears ONCE (vendor forbids repeats)',
        );
        self::assertNull($seen[0]['params']['season']);
        self::assertSame(3, $seen[0]['params']['episode']);
    }

    public function testFindPendingDuplicateReturnsNullWhenNoRowMatches(): void
    {
        $this->db->method('query')->willReturn([]);
        self::assertNull($this->manager->findPendingDuplicate('u1', 'movie', 1, null, null));
    }

    public function testCountPendingForUserReadsThePendingCount(): void
    {
        $captured = '';
        $this->db->expects(self::once())
            ->method('query')
            ->willReturnCallback(static function (string $sql) use (&$captured): array {
                $captured = $sql;
                return [['cnt' => 7]];
            });

        self::assertSame(7, $this->manager->countPendingForUser('u1'));
        self::assertStringContainsString('COUNT(*) AS cnt', $captured);
        self::assertStringContainsString("status = 'pending'", (string) preg_replace('/\s+/', ' ', $captured));
    }

    public function testCountPendingForUserDegradesToZeroOnGarbageResult(): void
    {
        $this->db->method('query')->willReturn('not-a-result-set');
        self::assertSame(0, $this->manager->countPendingForUser('u1'));
    }

    public function testCreateSeriesRequestWithSeasonAndEpisode(): void
    {
        $this->db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'INSERT INTO requests')) {
                    return [];
                }
                return [self::row([
                    'id' => 'test-uuid',
                    'user_id' => 'user-456',
                    'type' => 'series',
                    'tmdb_id' => 54321,
                    'title' => 'Test Series',
                    'season' => 2,
                    'episode' => 5
                ])];
            });

        $result = $this->manager->createRequest('user-456', 'series', 54321, 'Test Series', null, 2, 5);

        self::assertSame('series', $result['type']);
        self::assertSame(2, $result['season']);
        self::assertSame(5, $result['episode']);
    }

    /**
     * S-edge-030: the INSERT lost the race to the pending-dedup UNIQUE
     * (migration 078). The manager must re-read the winner through the
     * probe and surface it as PendingDuplicateException — the race outcome
     * as data — not let a 1062 reach the wire as a 500.
     */
    public function testCreateRequestRaceSurfacesTheWinnerRow(): void
    {
        $winner = self::row(['id' => 'winner-1', 'user_id' => 'user-123', 'tmdb_id' => 12345, 'title' => 'Test Movie']);

        $this->db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(static function (string $sql) use ($winner) {
                if (str_contains($sql, 'INSERT INTO requests')) {
                    throw self::dupKeyRace();
                }
                self::assertStringContainsString("status = 'pending'", $sql, 'the loser re-reads through the probe');
                return [$winner];
            });

        try {
            $this->manager->createRequest('user-123', 'movie', 12345, 'Test Movie', 'https://poster.url');
            self::fail('expected PendingDuplicateException');
        } catch (PendingDuplicateException $e) {
            self::assertSame('winner-1', $e->request['id']);
            self::assertSame('pending', $e->request['status']);
            self::assertSame('Request already pending.', $e->getMessage());
        }
    }

    /**
     * A 1062 naming a DIFFERENT key is not this race — the raw driver
     * failure rethrows untouched and no probe re-read is spent.
     */
    public function testCreateRequestRethrowsForeignDuplicateKey(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->willReturnCallback(static function (string $sql): never {
                self::assertStringContainsString('INSERT INTO requests', $sql);
                $e = new \PDOException(
                    'SQL:INSERT INTO requests ... SQLSTATE[23000]: Integrity constraint violation: 1062'
                    . " Duplicate entry 'x' for key 'requests.PRIMARY'",
                    23000,
                );
                $e->errorInfo = ['23000', 1062, "Duplicate entry 'x' for key 'requests.PRIMARY'"];
                throw $e;
            });

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('requests.PRIMARY');

        $this->manager->createRequest('user-123', 'movie', 12345, 'Test Movie');
    }

    /**
     * Our key refused but the winner already left 'pending' (auto-approve
     * ran between its commit and our re-read): there is no pending row to
     * echo, so the honest answer stays the raw driver failure.
     */
    public function testCreateRequestRethrowsWhenWinnerVanishedFromPending(): void
    {
        $this->db->expects(self::exactly(2))
            ->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'INSERT INTO requests')) {
                    throw self::dupKeyRace();
                }
                return [];
            });

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('uk_requests_pending_dedup');

        $this->manager->createRequest('user-123', 'movie', 12345, 'Test Movie');
    }

    /**
     * A non-duplicate driver failure (lock wait timeout) is never the race
     * arm: rethrow untouched, no probe spent.
     */
    public function testCreateRequestRethrowsNonDuplicateDriverErrors(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->willReturnCallback(static function (string $sql): never {
                self::assertStringContainsString('INSERT INTO requests', $sql);
                $e = new \PDOException(
                    'SQL:INSERT INTO requests ... SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded',
                    23000,
                );
                $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
                throw $e;
            });

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('1205');

        $this->manager->createRequest('user-123', 'movie', 12345, 'Test Movie');
    }

    /**
     * A pending-dedup 1062 in the exact shape the hub connection layer
     * re-wraps: errorInfo intact, key name in the rendered message.
     */
    private static function dupKeyRace(): \PDOException
    {
        $e = new \PDOException(
            "SQL:INSERT INTO requests ... SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry"
            . " 'user-123:movie:12345:-2147483648:-2147483648' for key 'requests.uk_requests_pending_dedup'",
            23000,
        );
        $e->errorInfo = [
            '23000',
            1062,
            "Duplicate entry 'user-123:movie:12345:-2147483648:-2147483648'"
            . " for key 'requests.uk_requests_pending_dedup'",
        ];

        return $e;
    }

    public function testGetRequestByIdReturnsNullWhenNotFound(): void
    {
        $this->db->method('query')->willReturn([]);
        self::assertNull($this->manager->getRequestById('nope'));
    }

    public function testGetRequestByIdReturnsHydratedRequest(): void
    {
        $this->db->method('query')->willReturn([self::row(['id' => 'test-id', 'tmdb_id' => 12345])]);
        $result = $this->manager->getRequestById('test-id');
        self::assertIsArray($result);
        self::assertSame('test-id', $result['id']);
        self::assertSame(12345, $result['tmdb_id']);
    }

    public function testRejectRequestSetsStatusToRejected(): void
    {
        $this->db->expects(self::exactly(1))
            ->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (
                    str_contains($sql, "UPDATE requests SET status = 'rejected'")
                    && str_contains($sql, "AND status = 'pending'")
                ) {
                    return 1;
                }
                return [];
            });

        self::assertSame(
            RequestTransitionResult::Applied,
            $this->manager->rejectRequest('test-id', 'Too controversial'),
        );
    }

    /**
     * SH-075: losing the guarded UPDATE is a state conflict (the row left
     * `pending`), never a backend failure — and the re-read after the 0-row
     * UPDATE is what proves it. The mock answers every query with the same
     * approved row: affected-rows extraction from a non-numeric result gives 0
     * (the losing UPDATE), the re-read then names the state.
     */
    public function testRejectRequestReportsNotPendingForNonPending(): void
    {
        $this->db->method('query')->willReturn([self::row(['id' => 'test-id', 'status' => 'approved'])]);
        self::assertSame(RequestTransitionResult::NotPending, $this->manager->rejectRequest('test-id', 'reason'));
    }

    public function testRejectRequestReportsNotFoundForNonExistent(): void
    {
        $this->db->method('query')->willReturn([]);
        self::assertSame(RequestTransitionResult::NotFound, $this->manager->rejectRequest('nope', 'reason'));
    }

    public function testGetRequestStatusReturnsCorrectStatus(): void
    {
        $this->db->method('query')->willReturn([self::row(['id' => 'test-id', 'status' => 'approved'])]);
        self::assertSame('approved', $this->manager->getRequestStatus('test-id'));
    }

    public function testGetRequestStatusReturnsUnknownForNonExistent(): void
    {
        $this->db->method('query')->willReturn([]);
        self::assertSame('unknown', $this->manager->getRequestStatus('nope'));
    }

    public function testListPendingRequestsForUser(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains("WHERE user_id = :user_id AND status = 'pending'"),
                ['user_id' => 'user-123'],
            )
            ->willReturn([
                self::row([
                    'id' => 'req-1',
                    'user_id' => 'user-123',
                    'tmdb_id' => 111,
                    'title' => 'Movie 1',
                    'status' => 'pending'
                ]),
                self::row([
                    'id' => 'req-2',
                    'user_id' => 'user-123',
                    'type' => 'series',
                    'tmdb_id' => 222,
                    'title' => 'Series 1',
                    'season' => 1,
                    'status' => 'pending'
                ]),
            ]);

        $result = $this->manager->listPendingRequests('user-123');
        self::assertCount(2, $result);
        self::assertSame('Movie 1', $result[0]['title']);
        self::assertSame('Series 1', $result[1]['title']);
    }

    public function testListPendingRequestsAllUsers(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(self::stringContains("WHERE status = 'pending'"))
            ->willReturn([self::row(['id' => 'req-1', 'tmdb_id' => 111, 'title' => 'Movie 1', 'status' => 'pending'])]);
        self::assertCount(1, $this->manager->listPendingRequests());
    }

    public function testListAvailableRequests(): void
    {
        $this->db->method('query')->willReturn([self::row([
            'id' => 'req-1',
            'title' => 'Available',
            'status' => 'available'
        ])]);
        $result = $this->manager->listAvailableRequests();
        self::assertCount(1, $result);
        self::assertSame('available', $result[0]['status']);
    }

    public function testListUserRequests(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('WHERE user_id = :user_id ORDER BY created_at DESC'),
                ['user_id' => 'user-1'],
            )
            ->willReturn([self::row(['id' => 'r1', 'user_id' => 'user-1'])]);
        $result = $this->manager->listUserRequests('user-1');
        self::assertCount(1, $result);
    }

    public function testDeleteRequest(): void
    {
        $this->db->expects(self::exactly(1))
            ->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'DELETE FROM requests WHERE id')) {
                    return 1;
                }
                return [];
            });
        self::assertTrue($this->manager->deleteRequest('test-id'));
    }

    public function testDeleteRequestReturnsFalseForNonExistent(): void
    {
        $this->db->method('query')->willReturn([]);
        self::assertFalse($this->manager->deleteRequest('nope'));
    }

    /**
     * SH-075 with a wired claim: once the guarded UPDATE succeeds, the
     * unconfigured Radarr client is a REAL backend refusal — the Failed arm
     * (and its 500 arr-blame frame) is reserved for exactly this world.
     */
    public function testApproveMovieReportsFailedWhenRadarrNotConfigured(): void
    {
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'type' => 'movie', 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });
        self::assertSame(RequestTransitionResult::Failed, $this->manager->approveRequest('test-id'));
    }

    public function testApproveSeriesReportsFailedWhenSonarrNotConfigured(): void
    {
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'type' => 'series', 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });
        self::assertSame(RequestTransitionResult::Failed, $this->manager->approveRequest('test-id'));
    }

    public function testApproveRequestReportsNotPendingForNonPending(): void
    {
        $this->db->method('query')->willReturn([self::row(['id' => 'test-id', 'status' => 'approved'])]);
        self::assertSame(RequestTransitionResult::NotPending, $this->manager->approveRequest('test-id'));
    }

    /**
     * A row deleted between the controller's pre-read and the manager's read
     * is NotFound, not a backend failure — the 404 half of the SH-075 split.
     */
    public function testApproveRequestReportsNotFoundForVanishedRow(): void
    {
        $this->db->method('query')->willReturn([]);
        self::assertSame(RequestTransitionResult::NotFound, $this->manager->approveRequest('test-id'));
    }

    /**
     * HUB-S47: shared >= 0.55 takes the Sonarr root folder as a PATH string.
     * Pins the derivation: parent directory of the first series' path, with
     * `/tv` as the fallback for every shape that yields no usable parent.
     * S-hub-edge-37 widens the seam: the second argument is the CONFIGURED
     * folder (null here = nothing configured, so the ladder runs); the raw
     * '/tv' literals below are now the documented
     * {@see RequestManager::DEFAULT_SONARR_ROOT_FOLDER} constant, honored
     * only under a naming NOTICE (asserted in RequestManagerArrPreferencesTest).
     *
     * @param list<array<string, mixed>> $series
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sonarrRootFolderProvider')]
    public function testSonarrRootFolderIsAPathString(array $series, string $expected): void
    {
        $client = $this->createMock(\Phlix\Shared\Arr\SonarrClient::class);
        $client->method('getSeries')->willReturn($series);

        $method = new \ReflectionMethod(RequestManager::class, 'getSonarrRootFolder');
        $actual = $method->invoke($this->manager, $client, null, 'test-id');

        self::assertIsString($actual);
        self::assertSame($expected, $actual);
        self::assertSame(RequestManager::DEFAULT_SONARR_ROOT_FOLDER, '/tv');
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: string}> */
    public static function sonarrRootFolderProvider(): array
    {
        return [
            'parent of first series path' => [[['path' => '/data/tv/Some Show']], '/data/tv'],
            'only the first series counts' => [[['path' => '/a/Show'], ['path' => '/b/Other']], '/a'],
            'no series' => [[], '/tv'],
            'series without a path' => [[['title' => 'x']], '/tv'],
            'empty path' => [[['path' => '']], '/tv'],
            'non-string path' => [[['path' => 7]], '/tv'],
            'bare name has no parent' => [[['path' => 'Show']], '/tv'],
        ];
    }

    public function testSonarrRootFolderFallsBackWhenTheClientThrows(): void
    {
        $client = $this->createMock(\Phlix\Shared\Arr\SonarrClient::class);
        $client->method('getSeries')->willThrowException(new \RuntimeException('sonarr down'));

        $method = new \ReflectionMethod(RequestManager::class, 'getSonarrRootFolder');

        self::assertSame('/tv', $method->invoke($this->manager, $client, null, 'test-id'));
    }

    /**
     * S-hub-edge-37 acceptance core: a CONFIGURED folder wins VERBATIM and the
     * series listing is never dialed — the dirname-guessing inference must not
     * run (and not merely have its result discarded) when the operator said
     * where the shows live.
     */
    public function testConfiguredSonarrRootFolderWinsVerbatimWithoutDialingTheListing(): void
    {
        $client = $this->createMock(\Phlix\Shared\Arr\SonarrClient::class);
        $client->expects(self::never())->method('getSeries');

        $method = new \ReflectionMethod(RequestManager::class, 'getSonarrRootFolder');

        self::assertSame(
            '/volume2/TV-Wanted',
            $method->invoke($this->manager, $client, '/volume2/TV-Wanted', 'test-id'),
        );
    }

    /**
     * Radarr twin of the same law (S-hub-edge-37): configured folder verbatim,
     * getMovies() never dialed for its dirname.
     */
    public function testConfiguredRadarrRootFolderWinsVerbatimWithoutDialingTheListing(): void
    {
        $client = $this->createMock(\Phlix\Shared\Arr\RadarrClient::class);
        $client->expects(self::never())->method('getMovies');

        $method = new \ReflectionMethod(RequestManager::class, 'getRadarrRootFolder');

        self::assertSame(
            '/data/movies-configured',
            $method->invoke($this->manager, $client, '/data/movies-configured', 'test-id'),
        );
    }

    public function testMarkAvailable(): void
    {
        $this->db->expects(self::exactly(1))
            ->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (
                    str_contains($sql, "UPDATE requests SET status = :to")
                    && str_contains($sql, "AND status = :from")
                ) {
                    return 1;
                }
                return [];
            });
        self::assertTrue($this->manager->markAvailable('test-id'));
    }

    /**
     * F6: approval claims the row (pending -> approved) BEFORE the arr call, so
     * two concurrent approvals cannot both fire addMovie/addSeries. When the
     * (unconfigured here) arr path fails, the claim is released by reverting.
     */
    public function testApproveRequestClaimsThenRevertsWhenArrFails(): void
    {
        /** @var list<string> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use (&$executed) {
                $executed[] = $sql;
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'type' => 'movie', 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });

        // ArrClientFactory([]) has no Radarr configured -> approve FAILS after
        // the claim (the Failed arm), so the revert UPDATE must be the LAST
        // statement run.
        self::assertSame(RequestTransitionResult::Failed, $this->manager->approveRequest('test-id'));

        self::assertCount(3, $executed);
        self::assertStringContainsString('FROM requests WHERE id', $executed[0]);
        self::assertStringContainsString("WHERE id = :id AND status = :from", $executed[1]);
        self::assertStringContainsString('UPDATE requests SET status = :to', $executed[1]);
        self::assertStringContainsString('UPDATE requests SET status = :to', $executed[2]);
    }

    /**
     * SH-075: the concurrent loser of the claim sees NotPending — someone
     * already moved the row — which the controller must answer as a 409
     * conflict, not a 500 blaming the arr backend.
     */
    public function testApproveRequestReportsNotPendingWhenClaimLost(): void
    {
        $claimRan = false;
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use (&$claimRan) {
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'type' => 'movie', 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    $claimRan = true;
                    return 0; // another admin already claimed it
                }
                return [];
            });

        self::assertSame(RequestTransitionResult::NotPending, $this->manager->approveRequest('test-id'));
        self::assertTrue($claimRan);
    }

    /**
     * S-hub-edge-19 (finding phlix-hub-edge-021): the Sonarr approve path had
     * no live end-to-end pin — StubArrTransport answered only the movie arms
     * and series requests fell into the '{}' catch-all. This walks a series
     * row through approveRequest against the REAL shared SonarrClient on the
     * now-explicit /api/v3/series stub arms: profile probe, series listing,
     * add POST — in the historical order — and the row lands Applied with no
     * revert statement behind it.
     */
    public function testApproveSeriesRequestDialsTheSonarrStubArmsEndToEnd(): void
    {
        $transport = new StubArrTransport();
        $factory = new ArrClientFactory(
            ['sonarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        /** @var list<string> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use (&$executed) {
                $executed[] = $sql;
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row([
                        'id' => 'test-id',
                        'type' => 'series',
                        'tmdb_id' => 777,
                        'status' => 'pending',
                    ])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                if (str_contains($sql, 'UPDATE requests SET arr_item_id')) {
                    return 1;
                }
                return [];
            });

        self::assertSame(RequestTransitionResult::Applied, $manager->approveRequest('test-id'));

        self::assertSame(
            [
                'GET http://stub.local/api/v3/qualityprofile',
                'GET http://stub.local/api/v3/series',
                'POST http://stub.local/api/v3/series',
            ],
            $this->fingerprints($transport->calls),
            'Series approval must dial exactly the three Sonarr arms in the historical order.',
        );

        $add = self::decodedBody($transport->calls[2]);
        self::assertSame(
            777,
            $add['tvdbId'],
            'The row tmdb_id rides the Sonarr add as tvdbId (current wire shape).',
        );
        self::assertSame(7, $add['qualityProfileId'], 'The first advertised profile wins on the boot posture.');
        self::assertSame(
            '/tv',
            $add['rootFolderPath'],
            'An empty series listing falls back to the documented default folder.',
        );
        self::assertTrue($add['monitored']);
        self::assertSame('all', self::arrayNode($add['addOptions'])['monitor'] ?? null);
        self::assertTrue(self::arrayNode($add['addOptions'])['searchForMissingEpisodes'] ?? null);

        self::assertCount(
            3,
            $executed,
            'edge-016: read + claim + persist, no revert.',
        );
        self::assertStringContainsString('UPDATE requests SET status = :to', $executed[1]);
        self::assertStringContainsString(
            'UPDATE requests SET arr_item_id',
            $executed[2],
            'edge-016: the accepted add response id is persisted as the dedup key.',
        );
        self::assertSame([], $this->warnings, 'The Applied arm must not warn.');
    }

    /**
     * S-hub-edge-19: the series mirror of the F6 claim-then-revert law — a
     * 500 on POST /api/v3/series returns Failed, runs the revert as the LAST
     * statement, dials the add exactly once, and names the backend in the
     * one warning it logs.
     */
    public function testApproveSeriesRequestClaimsThenRevertsWhenSonarrAddFails(): void
    {
        $transport = new StubArrTransport();
        $transport->failAddSeries = true;
        $factory = new ArrClientFactory(
            ['sonarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        /** @var list<string> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use (&$executed) {
                $executed[] = $sql;
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'type' => 'series', 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });

        self::assertSame(RequestTransitionResult::Failed, $manager->approveRequest('test-id'));

        self::assertCount(3, $executed);
        self::assertStringContainsString('FROM requests WHERE id', $executed[0]);
        self::assertStringContainsString('WHERE id = :id AND status = :from', $executed[1]);
        self::assertStringContainsString(
            'UPDATE requests SET status = :to',
            $executed[2],
            'The claim must be reverted after the failed add.',
        );
        self::assertSame(
            [
                'GET http://stub.local/api/v3/qualityprofile',
                'GET http://stub.local/api/v3/series',
                'POST http://stub.local/api/v3/series',
            ],
            $this->fingerprints($transport->calls),
            'Exactly one add attempt — the arm must not retry.',
        );
        self::assertSame(
            [[
                'message' => 'Sonarr addSeries failed',
                'context' => ['request_id' => 'test-id', 'error' => 'Sonarr API error: HTTP 500 — boom'],
            ]],
            $this->warnings,
            'The add failure names the Sonarr backend (client-wrapped HTTP 500) and nothing else.',
        );
    }

    /**
     * Edge-016 acceptance (2): a transport death AFTER the add was issued —
     * the cURL-28 style throw carries no HTTP status anywhere, so the hub
     * cannot know whether Radarr took the add. The row must bank 'unknown'
     * (the claim never falls back to pending) instead of the historical
     * approved->pending revert that let a re-click re-issue the add. The
     * caller still receives the generic Failed frame — the wire gains no
     * new response state.
     */
    public function testApproveMovieRequestBanksUnknownWhenTheTransportDiesMidFlight(): void
    {
        $transport = new StubArrTransport();
        $transport->throwOnAddMovie = true;
        $factory = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        /** @var list<array{sql: string, params: array<string, mixed>}> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql, mixed $params = []) use (&$executed): mixed {
                $executed[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });

        self::assertSame(
            RequestTransitionResult::Failed,
            $manager->approveRequest('test-id'),
            'The caller still sees the generic Failed frame — unknown lives in the row, not the wire.',
        );

        $transitions = array_values(array_filter(
            $executed,
            static fn (array $write): bool => str_contains($write['sql'], 'UPDATE requests SET status = :to'),
        ));
        self::assertCount(2, $transitions, 'Exactly the claim and the unknown bank run — no third status write.');
        self::assertSame('approved', $transitions[0]['params']['to']);
        self::assertSame('pending', $transitions[0]['params']['from']);
        self::assertSame(
            'unknown',
            $transitions[1]['params']['to'],
            'edge-016: a dying transport banks unknown INSTEAD of reverting to pending.',
        );
        self::assertSame('approved', $transitions[1]['params']['from']);
        foreach ($transitions as $write) {
            self::assertFalse(
                ($write['params']['from'] ?? null) === 'approved' && ($write['params']['to'] ?? null) === 'pending',
                'The approved->pending revert must never run on the transport-uncertain path.',
            );
        }

        $posts = array_filter(
            $transport->calls,
            static fn (array $call): bool => $call['method'] === 'POST' && str_contains($call['url'], '/api/v3/movie'),
        );
        self::assertCount(1, $posts, 'The add is dialed exactly once — the arm must not retry.');
        self::assertSame([], $this->warnings, 'A transport death is not the definite addMovie-failed warning.');
        self::assertSame(
            [[
                'message' => 'Radarr addMovie transport-uncertain; request banked as unknown',
                'context' => [
                    'request_id' => 'test-id',
                    'error' => 'cURL error: Operation timed out after 5000 milliseconds',
                ],
            ]],
            $this->errors,
            'The only log is the one error naming the banked state.',
        );
        self::assertCount(3, $executed, 'read + claim + bank — no persist fires after a dead add.');
    }

    /**
     * Edge-016 series twin: the Sonarr arm must bank unknown with the exact
     * same protocol as the Radarr arm (the finding was symmetric; S19-era
     * pins made the series path a first-class exercised surface).
     */
    public function testApproveSeriesRequestBanksUnknownWhenTheTransportDiesMidFlight(): void
    {
        $transport = new StubArrTransport();
        $transport->throwOnAddSeries = true;
        $factory = new ArrClientFactory(
            ['sonarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        /** @var list<array{sql: string, params: array<string, mixed>}> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql, mixed $params = []) use (&$executed): mixed {
                $executed[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row([
                        'id' => 'test-id',
                        'type' => 'series',
                        'tmdb_id' => 777,
                        'status' => 'pending',
                    ])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });

        self::assertSame(RequestTransitionResult::Failed, $manager->approveRequest('test-id'));

        $transitions = array_values(array_filter(
            $executed,
            static fn (array $write): bool => str_contains($write['sql'], 'UPDATE requests SET status = :to'),
        ));
        self::assertCount(2, $transitions);
        self::assertSame('approved', $transitions[0]['params']['to']);
        self::assertSame(
            'unknown',
            $transitions[1]['params']['to'],
            'edge-016: the series arm banks unknown too — never a silent revert to pending.',
        );
        self::assertSame(
            [[
                'message' => 'Sonarr addSeries transport-uncertain; request banked as unknown',
                'context' => [
                    'request_id' => 'test-id',
                    'error' => 'cURL error: Operation timed out after 5000 milliseconds',
                ],
            ]],
            $this->errors,
        );
        self::assertSame([], $this->warnings);
    }

    /**
     * S-hub-edge-16 r1 MINOR cure (issues/S-hub-edge-16-r1.md): the single
     * classifier leg no pin reached — a 2xx answer whose body json_decode
     * cannot read. The add LANDED but the item id is unreadable: the
     * approval must stand APPLIED with no revert to pending, no unknown
     * bank, and no persist statement (there is nothing to write).
     */
    public function testApproveMovieRequestLandsAppliedWhenTheAcceptedAddBodyIsUndecodable(): void
    {
        $transport = new StubArrTransport();
        $transport->invalidJsonOnAddMovie = true;
        $factory = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        /** @var list<array{sql: string, params: array<string, mixed>}> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql, mixed $params = []) use (&$executed): mixed {
                $executed[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                if (str_contains($sql, 'UPDATE requests SET arr_item_id')) {
                    self::fail('An undecodable add body carries no id — nothing may be persisted.');
                }

                return [];
            });

        self::assertSame(
            RequestTransitionResult::Applied,
            $manager->approveRequest('test-id'),
            'A 2xx answer — unreadable or not — means the add landed; the row stays approved.',
        );

        $transitions = array_values(array_filter(
            $executed,
            static fn (array $entry): bool => str_contains($entry['sql'], 'UPDATE requests SET status = :to'),
        ));
        self::assertCount(1, $transitions, 'Only the claim fires: no revert to pending, no unknown bank.');
        self::assertSame('approved', $transitions[0]['params']['to']);
        self::assertSame('pending', $transitions[0]['params']['from']);
        self::assertSame([], $this->warnings, 'An accepted add is not a failure — no addMovie-failed warning.');
        self::assertSame([], $this->errors, 'An accepted add is not transport-uncertain — no banked-as-unknown error.');
        self::assertCount(1, $this->info, 'The undecodable-2xx arm logs exactly one info line.');
        self::assertSame(
            'Radarr addMovie accepted with an unreadable body',
            $this->info[0]['message'],
            'The verdict names the accepted-with-unreadable-body info line as the witness of this arm.',
        );
        self::assertSame(['request_id' => 'test-id'], $this->info[0]['context']);
        self::assertCount(2, $executed, 'read + claim only: the undecodable body banks no dedup key.');
    }

    /**
     * Edge-016 acceptance (3): a row already carrying a stored arr item id
     * must never re-dial the add. Approval becomes an idempotent no-op —
     * zero transport calls of ANY kind (probe, listing, or add), the claim
     * stands, and nothing is persisted twice.
     */
    public function testApproveRequestWithStoredArrItemIdIsAnIdempotentNoOp(): void
    {
        $transport = new StubArrTransport();
        $factory = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        /** @var list<string> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use (&$executed): mixed {
                $executed[] = $sql;
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'status' => 'pending', 'arr_item_id' => 42])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });

        self::assertSame(RequestTransitionResult::Applied, $manager->approveRequest('test-id'));
        self::assertSame([], $transport->calls, 'A row with a stored arr item id must never re-issue the Radarr add.');
        self::assertCount(2, $executed, 'read + claim only — no probe, no add, no duplicate persist.');
        self::assertSame([], $this->warnings);
        self::assertSame([], $this->errors);
    }

    /**
     * Edge-016 dedup series twin (finding symmetry: the Sonarr add is just as
     * non-idempotent server-side as the Radarr one).
     */
    public function testApproveSeriesRequestWithStoredArrItemIdIsAnIdempotentNoOp(): void
    {
        $transport = new StubArrTransport();
        $factory = new ArrClientFactory(
            ['sonarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        /** @var list<string> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use (&$executed): mixed {
                $executed[] = $sql;
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row([
                        'id' => 'test-id',
                        'type' => 'series',
                        'tmdb_id' => 777,
                        'status' => 'pending',
                        'arr_item_id' => 42,
                    ])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });

        self::assertSame(RequestTransitionResult::Applied, $manager->approveRequest('test-id'));
        self::assertSame([], $transport->calls, 'A row with a stored arr item id must never re-issue the Sonarr add.');
        self::assertFalse($transport->addSeriesCalled());
        self::assertCount(2, $executed);
    }

    /**
     * Edge-016 banked-state door: a second approve click on an 'unknown' row
     * answers with the historical NotPending frame (the controller's 409)
     * and issues NO claim, NO add, and NO second write — the banked row is
     * frozen for operator review until the backend truth is checked.
     */
    public function testApproveRequestReportsNotPendingForBankedUnknownRow(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->willReturn([self::row(['id' => 'test-id', 'status' => 'unknown'])]);

        self::assertSame(RequestTransitionResult::NotPending, $this->manager->approveRequest('test-id'));
    }

    /**
     * S-hub-edge-19 acceptance (profile-guard symmetry): the two null-profile
     * silent refusals — the movie arm (src/Requests/RequestManager.php:1019)
     * and its series twin (:1070) — must behave IDENTICALLY when the backend
     * advertises no quality profiles and none is configured (the
     * intentionally-absent profile the finding asks to pin): Failed, claim
     * reverted, the add endpoint never dialed, and NOT ONE warning logged —
     * "silent" is part of the historical contract the code comments name.
     */
    public function testApproveMovieRefusesSilentlyWhenRadarrAdvertisesNoProfiles(): void
    {
        $inner = new StubArrTransport();
        $transport = new EmptyProfileArrTransport($inner);
        $factory = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        $this->scriptPendingRow('movie');

        self::assertSame(RequestTransitionResult::Failed, $manager->approveRequest('test-id'));
        self::assertSame(
            ['GET http://stub.local/api/v3/qualityprofile'],
            $this->fingerprints($transport->calls),
            'An empty profile list stops the approval before the folder probe and the add POST.',
        );
        self::assertFalse($inner->addMovieCalled(), 'The movie add must never fire without a profile.');
        self::assertSame([], $this->warnings, 'The historical refusal is SILENT — no warning names it.');
    }

    public function testApproveSeriesRefusesSilentlyWhenSonarrAdvertisesNoProfiles(): void
    {
        $inner = new StubArrTransport();
        $transport = new EmptyProfileArrTransport($inner);
        $factory = new ArrClientFactory(
            ['sonarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        $this->scriptPendingRow('series');

        self::assertSame(RequestTransitionResult::Failed, $manager->approveRequest('test-id'));
        self::assertSame(
            ['GET http://stub.local/api/v3/qualityprofile'],
            $this->fingerprints($transport->calls),
            'The series arm must stop at the same probe the movie arm stops at (symmetry).',
        );
        self::assertFalse($inner->addSeriesCalled(), 'The series add must never fire without a profile.');
        self::assertSame([], $this->warnings, 'The series twin of the silent refusal stays silent.');
    }

    /**
     * S-edge-007 (finding phlix-hub-edge-060): a transport/vendor throw whose
     * message embeds the FULL arr URL must reach the hub log as origin only.
     * The vendor client lives in phlix-shared and is out of this repo's reach,
     * so the hub scrubs what it logs: userinfo credentials and an identifying
     * path can never persist into a log channel through an arr failure frame.
     */
    public function testArrFailureLogMasksFullUrlToOriginOnly(): void
    {
        $leaky = 'Radarr API request to '
            . 'https://svc:SECURED-SECRET@arr.example.com:8989/api/v1/private?apiKey=LEAKQUERY'
            . ' failed';

        $transport = new class ($leaky) implements ArrTransportInterface {
            public function __construct(private readonly string $throwMessage)
            {
            }

            /**
             * @param array<string> $headers
             *
             * @return array{status: int, body: string}
             */
            #[\Override]
            public function request(string $method, string $url, array $headers, ?string $body): array
            {
                throw new \RuntimeException($this->throwMessage);
            }
        };

        $factory = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'https://arr.example.com:8989', 'api_key' => 'k']],
            $transport,
        );
        $manager = new RequestManager($this->db, $factory, $this->capturingLogger());

        $this->scriptPendingRow('movie');

        self::assertSame(RequestTransitionResult::Failed, $manager->approveRequest('test-id'));
        self::assertCount(1, $this->warnings, 'the probe death logs exactly one warning');

        [$warning] = $this->warnings;

        // Positive shape: the origin SURVIVES the scrub, so an operator can
        // still tell which backend failed.
        $errorMessage = Narrow::string($warning['context']['error']);
        self::assertStringContainsString(
            'https://arr.example.com:8989',
            $errorMessage,
            'masking must reduce the URL to scheme://host:port, never delete the target',
        );

        // Absence law, read off the RECORDED LOG LINE (message + full context)
        // so no leaking leg can hide in a field the test never inspected.
        $contextJson  = json_encode($warning['context']);
        $recordedLine = $warning['message'] . ' ' . (is_string($contextJson) ? $contextJson : '');
        self::assertStringNotContainsString('SECURED-SECRET', $recordedLine, 'userinfo credential must not persist');
        self::assertStringNotContainsString('svc:', $recordedLine, 'the userinfo user leg must not persist');
        self::assertStringNotContainsString('/api/v1/private', $recordedLine, 'the path must not persist');
        self::assertStringNotContainsString('LEAKQUERY', $recordedLine, 'the query value must not persist');
    }

    /**
     * DB script shared by the silent-refusal pair: pending row of the given
     * type, guarded claim and its revert both succeed.
     */
    private function scriptPendingRow(string $type): void
    {
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use ($type) {
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    return [self::row(['id' => 'test-id', 'type' => $type, 'status' => 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                return [];
            });
    }

    /**
     * @param list<array{method: string, url: string, body: string|null}> $calls
     *
     * @return list<string>
     */
    private function fingerprints(array $calls): array
    {
        $fingerprints = [];
        foreach ($calls as $call) {
            $fingerprints[] = $call['method'] . ' ' . $call['url'];
        }

        return $fingerprints;
    }

    /**
     * @param array{method: string, url: string, body: string|null} $call
     *
     * @return array<string, mixed>
     */
    private static function decodedBody(array $call): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $call['body'], true);

        return $decoded;
    }

    /**
     * Captured-logger posture (mirrors RequestManagerArrPreferencesTest):
     * warnings, (edge-016) errors, and — for the S-hub-edge-16 fix1 pin — the
     * info channel are all recorded; nothing is silently tolerated. The
     * silent-refusal pins assert the capture stays empty while the
     * add-failure pins read the exact warning name, the transport-uncertain
     * pins the exact error name, and the undecodable-2xx pin the exact info
     * line its classifier arm emits.
     */
    private function capturingLogger(): StructuredLogger
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            function (string $message, array $context = []): void {
                $this->warnings[] = ['message' => $message, 'context' => $context];
            },
        );
        $logger->method('error')->willReturnCallback(
            function (string $message, array $context = []): void {
                $this->errors[] = ['message' => $message, 'context' => $context];
            },
        );
        $logger->method('info')->willReturnCallback(
            function (string $message, array $context = []): void {
                $this->info[] = ['message' => $message, 'context' => $context];
            },
        );

        return $logger;
    }

    public function testListRequestsByStatusBuildsWhitelistedQueries(): void
    {
        /** @var list<string> $executed */
        $executed = [];
        $this->db->method('query')
            ->willReturnCallback(static function (string $sql) use (&$executed) {
                $executed[] = $sql;
                return [];
            });

        self::assertSame([], $this->manager->listRequestsByStatus('rejected'));
        self::assertSame([], $this->manager->listRequestsByStatus('all'));
        self::assertSame([], $this->manager->listRequestsByStatus('unknown'));
        self::assertStringContainsString("WHERE status = 'rejected'", $executed[0]);
        self::assertStringNotContainsString('WHERE', $executed[1]);
        self::assertStringContainsString(
            "WHERE status = 'unknown'",
            $executed[2],
            'edge-016: the banked transport-uncertain state is a first-class listable status.',
        );
    }

    public function testListRequestsByStatusRejectsUnknownFilter(): void
    {
        $this->db->expects(self::never())->method('query');
        $this->expectException(\InvalidArgumentException::class);
        $this->manager->listRequestsByStatus("bogus' OR 1=1 --");
    }

    public function testMarkAvailableReturnsFalseForNonApproved(): void
    {
        $this->db->method('query')->willReturn([self::row(['id' => 'test-id', 'status' => 'pending'])]);
        self::assertFalse($this->manager->markAvailable('test-id'));
    }

    /**
     * S-hub-once-18: the availability funnel delivers through the
     * notification sink on a won transition, re-reading the row so the
     * notice carries user + title.
     */
    public function testMarkAvailableDeliversThroughTheNotificationSink(): void
    {
        $notification = $this->createMock(RequestNotification::class);
        $notification->expects(self::once())
            ->method('notifyAvailable')
            ->with('member-1', 'Dune', 'req-9');

        $manager = new RequestManager(
            $this->db,
            new ArrClientFactory([]),
            $this->logger,
            null,
            null,
            null,
            $notification,
        );

        $this->db->method('query')->willReturnCallback(static function (string $sql) {
            if (
                str_contains($sql, 'UPDATE requests SET status = :to')
                && str_contains($sql, 'AND status = :from')
            ) {
                return 1;
            }
            if (str_contains($sql, 'FROM requests WHERE id')) {
                return [self::row([
                    'id' => 'req-9',
                    'user_id' => 'member-1',
                    'title' => 'Dune',
                    'status' => 'available',
                ])];
            }
            return [];
        });

        self::assertTrue($manager->markAvailable('req-9'));
    }

    /**
     * A won CAS followed by a vanished row still returns true — the commit
     * happened; only the notice is skipped, with a warning.
     */
    public function testMarkAvailableStillSucceedsWhenRowVanishesBeforeNotice(): void
    {
        $notification = $this->createMock(RequestNotification::class);
        $notification->expects(self::never())->method('notifyAvailable');

        $this->logger->expects(self::once())
            ->method('warning')
            ->with(self::callback(static fn (string $message): bool => str_contains($message, 'vanished')));

        $manager = new RequestManager(
            $this->db,
            new ArrClientFactory([]),
            $this->logger,
            null,
            null,
            null,
            $notification,
        );

        $this->db->method('query')->willReturnCallback(static function (string $sql) {
            if (
                str_contains($sql, 'UPDATE requests SET status = :to')
                && str_contains($sql, 'AND status = :from')
            ) {
                return 1;
            }
            return [];
        });

        self::assertTrue($manager->markAvailable('req-9'));
    }

    /**
     * The whole reason this funnel wraps the notice in try/catch: a sink
     * failure must never undo the committed approved -> available write.
     */
    public function testMarkAvailableNoticeFailureDoesNotUndoTransition(): void
    {
        $notification = $this->createMock(RequestNotification::class);
        $notification->method('notifyAvailable')
            ->willThrowException(new \RuntimeException('sink down'));

        $this->logger->expects(self::once())
            ->method('warning')
            ->with(self::callback(static fn (string $message): bool => str_contains($message, 'notice failed')));

        $manager = new RequestManager(
            $this->db,
            new ArrClientFactory([]),
            $this->logger,
            null,
            null,
            null,
            $notification,
        );

        $this->db->method('query')->willReturnCallback(static function (string $sql) {
            if (
                str_contains($sql, 'UPDATE requests SET status = :to')
                && str_contains($sql, 'AND status = :from')
            ) {
                return 1;
            }
            if (str_contains($sql, 'FROM requests WHERE id')) {
                return [self::row(['id' => 'req-9', 'user_id' => 'member-1', 'title' => 'Dune'])];
            }
            return [];
        });

        self::assertTrue($manager->markAvailable('req-9'));
    }

    /**
     * The observation site: an approved title the arr backend reports as
     * imported is promoted (and notified); an unimported one is skipped.
     */
    public function testCheckAvailableRequestsPromotesImportedTitles(): void
    {
        /** @var list<string> $notified */
        $notified = [];
        $notification = $this->createMock(RequestNotification::class);
        $notification->method('notifyAvailable')
            ->willReturnCallback(
                static function (string $userId, string $title, string $requestId) use (&$notified): void {
                    $notified[] = $requestId;
                },
            );

        // ArrClientFactory is final (cannot be doubled) and the arr clients
        // are effectively final — so the seam below it is the seam under
        // test: a canned ArrTransportInterface feeding the REAL clients.
        $transport = $this->createMock(\Phlix\Shared\Arr\Transport\ArrTransportInterface::class);
        $transport->method('request')->willReturnCallback(
            static function (string $method, string $url): array {
                if (str_contains($url, '/api/v3/movie')) {
                    return [
                        'status' => 200,
                        'body' => json_encode([
                            ['tmdbId' => 601, 'movieFile' => ['path' => '/movies/Dune.mkv']],
                            ['tmdbId' => 602, 'movieFile' => null],
                        ], JSON_THROW_ON_ERROR),
                    ];
                }
                if (str_contains($url, '/api/v3/series')) {
                    return [
                        'status' => 200,
                        'body' => json_encode([
                            ['tmdbId' => 700, 'statistics' => ['episodesFileCount' => 5]],
                        ], JSON_THROW_ON_ERROR),
                    ];
                }
                return ['status' => 404, 'body' => 'unexpected url ' . $url];
            },
        );

        $factory = new ArrClientFactory(
            [
                'radarr' => ['enabled' => true, 'url' => 'http://127.0.0.1:7878', 'api_key' => 'k'],
                'sonarr' => ['enabled' => true, 'url' => 'http://127.0.0.1:8989', 'api_key' => 'k'],
            ],
            $transport,
        );

        $manager = new RequestManager(
            $this->db,
            $factory,
            $this->logger,
            null,
            null,
            null,
            $notification,
        );

        /** @var list<array<string, mixed>> $approvedRows */
        $approvedRows = [
            self::row(['id' => 'm601', 'type' => 'movie', 'tmdb_id' => 601, 'title' => 'Dune', 'status' => 'approved']),
            self::row(['id' => 'm602', 'type' => 'movie', 'tmdb_id' => 602, 'title' => 'Old', 'status' => 'approved']),
            self::row([
                'id' => 's700',
                'type' => 'series',
                'tmdb_id' => 700,
                'title' => 'Show',
                'status' => 'approved',
            ]),
        ];
        /** @var array<string, array<string, mixed>> $byId */
        $byId = [
            'm601' => $approvedRows[0],
            's700' => $approvedRows[2],
        ];

        $this->db->method('query')->willReturnCallback(
            static function (string $sql, mixed $params = []) use ($approvedRows, $byId) {
                if (str_contains($sql, "WHERE status = 'approved'")) {
                    return $approvedRows;
                }
                if (
                    str_contains($sql, 'UPDATE requests SET status = :to')
                    && str_contains($sql, 'AND status = :from')
                ) {
                    return 1;
                }
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    $raw = is_array($params) ? ($params['id'] ?? null) : null;
                    $id = is_scalar($raw) ? (string) $raw : '';
                    return isset($byId[$id]) ? [$byId[$id]] : [];
                }
                return [];
            },
        );

        $transitioned = $manager->checkAvailableRequests();

        self::assertSame(['m601', 's700'], $transitioned);
        self::assertContains('m601', $notified);
        self::assertContains('s700', $notified);
        self::assertNotContains('m602', $notified);
    }

    /**
     * When neither arr backend is configured the sweep promotes nothing and
     * leaves the approved rows untouched (it degrades rather than erroring).
     */
    public function testCheckAvailableRequestsSkipsWhenArrUnconfigured(): void
    {
        $notification = $this->createMock(RequestNotification::class);
        $notification->expects(self::never())->method('notifyAvailable');

        $manager = new RequestManager(
            $this->db,
            new ArrClientFactory([]),
            $this->logger,
            null,
            null,
            null,
            $notification,
        );

        $this->db->method('query')->willReturnCallback(static function (string $sql) {
            if (str_contains($sql, "WHERE status = 'approved'")) {
                return [self::row(['id' => 'm1', 'type' => 'movie', 'tmdb_id' => 601, 'status' => 'approved'])];
            }
            return [];
        });

        self::assertSame([], $manager->checkAvailableRequests());
    }

    /**
     * No approved rows means the sweep never touches the arr backends.
     */
    public function testCheckAvailableRequestsShortCircuitsWithNothingApproved(): void
    {
        // A factory with no configured backends proves the sweep never even
        // reaches for a client when nothing is approved (an attempted
        // construction would yield null clients, not a call — the short
        // circuit is the DB read, verified by the empty approved list).
        $factory = new ArrClientFactory([]);

        $manager = new RequestManager(
            $this->db,
            $factory,
            $this->logger,
            null,
            null,
            null,
            $this->createMock(RequestNotification::class),
        );

        $this->db->method('query')->willReturn([]);

        self::assertSame([], $manager->checkAvailableRequests());
    }

    /**
     * Build a row with sensible defaults so individual tests stay minimal.
     *
     * @param array<string, mixed> $overrides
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
     * Adoption pin (v0.57 wave-A, M-28): this class's private
     * `affectedRows()` twin was retired to the shared
     * {@see WriteResult::affectedRows()} narrowing. A resurrected twin would
     * silently re-open a second accept-set that can drift from the kernel it
     * replaced, so the method is pinned absent.
     */
    public function testTheAffectedRowsTwinIsRetiredToTheSharedKernel(): void
    {
        self::assertFalse(
            (new \ReflectionClass(RequestManager::class))->hasMethod('affectedRows'),
            'The retired RequestManager affectedRows twin has re-materialised; '
            . 'shared WriteResult::affectedRows is the sole narrowing.',
        );
    }

    /**
     * Differential pin of the shared narrowing against the retired twin's
     * FROZEN accept-set: every expected value below is what
     * `is_numeric($result) ? (int) $result : 0` — the retired private's
     * byte-identical body — answers for that input on PHP 8.3.
     *
     * The falsy-string arms ('0', '0.0', '-0') pin trap 2 (a successful
     * insert returning the string '0' is NOT a zero-write failure), and the
     * whitespace/scientific arms pin PHP 8's is_numeric accept-set on both
     * ends of the numeric-string law. If the shared kernel ever narrows
     * (is_int, for instance) these literals go red — deliberately.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('affectedRowsAcceptSetProvider')]
    public function testTheSharedNarrowKeepsTheRetiredTwinAcceptSet(mixed $input, int $expected): void
    {
        self::assertSame($expected, WriteResult::affectedRows($input));
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function affectedRowsAcceptSetProvider(): array
    {
        return [
            'int one' => [1, 1],
            'int zero' => [0, 0],
            'int negative' => [-1, -1],
            'false' => [false, 0],
            'null' => [null, 0],
            'true' => [true, 0],
            'empty string' => ['', 0],
            'falsy zero string' => ['0', 0],
            'negative zero string' => ['-0', 0],
            'numeric one string' => ['1', 1],
            'dup-key code string' => ['1062', 1062],
            'float-valued string' => ['1.0', 1],
            'negative truncation string' => ['-1.9', -1],
            'scientific string' => ['1e3', 1000],
            'leading space' => [' 1', 1],
            'leading newline' => ["\n1", 1],
            'trailing space' => ['1 ', 1],
            'trailing carriage return' => ["1\r", 1],
            'float zero string' => ['0.0', 0],
            'sub-one scientific string' => ['1.7e-3', 0],
            'float 1.7' => [1.7, 1],
            'negative float' => [-0.9, 0],
            'hex string' => ['0x1A', 0],
            'non-ascii digit string' => ['٣', 0],
            'int-max string' => ['9223372036854775807', PHP_INT_MAX],
            'overflow string saturates' => ['9223372036854775808', PHP_INT_MAX],
            'empty array' => [[], 0],
            'populated array' => [['x'], 0],
            'object' => [new \stdClass(), 0],
            'large scientific string' => ['12.5e2', 1250],
            'space after sign' => ['- 1', 0],
            'double sign' => ['--1', 0],
        ];
    }
}
