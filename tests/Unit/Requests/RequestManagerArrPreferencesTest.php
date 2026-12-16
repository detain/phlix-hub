<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Requests;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Tests\Support\EmptyProfileArrTransport;
use Phlix\Hub\Tests\Support\StubArrTransport;
use Phlix\Shared\Arr\ArrClientFactory;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-hub-edge-37 (finding phlix-hub-edge-046) enforcement tests: the *arr add
 * targets — root folder and quality profile — are EXPLICIT CONFIG first,
 * logged fallbacks second.
 *
 * The law under test:
 *  - a configured root_folder / quality_profile_id rides the add VERBATIM and
 *    the inference probes (getMovies/getSeries for a dirname, the profile
 *    listing) are NEVER dialed;
 *  - with nothing configured, each fallback taken (infer-from-library, first
 *    advertised profile, the documented defaults) logs a NOTICE naming the
 *    fallback and the config key that would silence it;
 *  - 0 / negative / junk ids and '' folders mean NOT configured (never a
 *    silently-cast value), while the historical silent refusal on an empty
 *    profile list stands.
 *
 * @package Phlix\Hub\Tests\Unit\Requests
 */
final class RequestManagerArrPreferencesTest extends TestCase
{
    private Connection&MockObject $db;

    /** @var list<array{sql: string, params: array<string, mixed>}> */
    private array $statements = [];

    /** @var list<array{message: string, context: array<string, mixed>}> */
    private array $notices = [];

    /** @var list<array{message: string, context: array<string, mixed>}> */
    private array $warnings = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->statements = [];
        $this->notices    = [];
        $this->warnings   = [];
        $this->db         = $this->createMock(Connection::class);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function scriptDb(array $overrides = []): void
    {
        $selects = 0;
        $this->db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$selects, $overrides) {
                $this->statements[] = ['sql' => $sql, 'params' => (array) $params];
                if (str_contains($sql, 'INSERT INTO requests')) {
                    return [];
                }
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    $selects++;
                    $claimed = $this->saw('UPDATE requests SET status = :to', 'approved');

                    return [self::row($overrides + ['status' => $claimed && $selects >= 3 ? 'approved' : 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                // S-hub-edge-16 (b716da69) added the best-effort item-id persist;
                // the fake must answer it with the production success shape (1
                // affected row), else the captured-warnings pins below convict a
                // fake-DB artifact instead of product behavior.
                if (str_contains($sql, 'UPDATE requests SET arr_item_id')) {
                    return 1;
                }

                return [];
            },
        );
    }

    private function saw(string $sqlNeedle, string $withTo): bool
    {
        foreach ($this->statements as $entry) {
            if (str_contains($entry['sql'], $sqlNeedle) && ($entry['params']['to'] ?? null) === $withTo) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function row(array $overrides): array
    {
        return array_merge([
            'id'               => 'req-1',
            'user_id'          => 'user-1',
            'type'             => 'movie',
            'tmdb_id'          => 555,
            'title'            => 'Arr Movie',
            'poster_url'       => null,
            'season'           => null,
            'episode'          => null,
            'status'           => 'pending',
            'rejection_reason' => null,
            'created_at'       => '2026-01-01 00:00:00',
            'updated_at'       => '2026-01-01 00:00:00',
        ], $overrides);
    }

    /**
     * Captured-logger posture: notices AND warnings are recorded, nothing is
     * silently tolerated — an unexpected extra dial that logs would still show
     * up in the pinned arrays.
     */
    private function capturingLogger(): StructuredLogger
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('notice')->willReturnCallback(
            function (string $message, array $context = []): void {
                $this->notices[] = ['message' => $message, 'context' => $context];
            },
        );
        $logger->method('warning')->willReturnCallback(
            function (string $message, array $context = []): void {
                $this->warnings[] = ['message' => $message, 'context' => $context];
            },
        );

        return $logger;
    }

    private function manager(
        ?callable $autoApproveResolver,
        ?callable $arrConfigResolver = null,
        ?ArrClientFactory $factory = null,
        ?StructuredLogger $logger = null,
        ?ArrTransportInterface $transport = null,
    ): RequestManager {
        return new RequestManager(
            $this->db,
            $factory ?? new ArrClientFactory([]),
            $logger ?? $this->capturingLogger(),
            $autoApproveResolver,
            $arrConfigResolver,
            $transport,
        );
    }

    /**
     * @param array<string, mixed> $radarrSection
     * @param array<string, mixed> $sonarrSection
     *
     * @return callable(): array<array-key, mixed>
     */
    private static function arrResolver(array $radarrSection, array $sonarrSection): callable
    {
        return static fn (): array => [
            'radarr' => $radarrSection,
            'sonarr' => $sonarrSection,
        ];
    }

    /**
     * @param list<array{method: string, url: string, body: string|null}> $calls
     *
     * @return array<int, string> "METHOD url" fingerprints.
     */
    private static function fingerprints(array $calls): array
    {
        return array_map(
            static fn (array $call): string => $call['method'] . ' ' . $call['url'],
            $calls,
        );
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

    // ------------------------------------------------ configured: verbatim

    public function testConfiguredRadarrFolderAndProfileRideTheAddVerbatimWithZeroProbeDials(): void
    {
        $this->scriptDb([]);
        $transport = new StubArrTransport();

        $arrResolver = self::arrResolver(
            [
                'enabled' => true,
                'url' => 'http://stub.local',
                'api_key' => 'k',
                'root_folder' => '/data/movies-configured',
                'quality_profile_id' => 42,
            ],
            [],
        );

        $result = $this->manager(static fn (): bool => true, $arrResolver, transport: $transport)
            ->createRequest('user-1', 'movie', 555, 'Arr Movie');

        self::assertSame('approved', $result['status']);
        // S-hub-edge-16 (b716da69) grew the approved path from read+claim to read+claim+
        // persist: the guarded 'UPDATE requests SET arr_item_id = :arr_item_id WHERE
        // id = :id AND arr_item_id IS NULL' is the sixth statement, and it lands on the
        // CONFIGURED path too (the id persist is not a preferences-leg dial - the pins
        // below still prove zero probe calls and zero fallback notices).
        self::assertSame(
            6,
            count($this->statements),
            'statement set unchanged by the preferences leg (5 baseline intake+approve statements'
                . ' + the S-hub-edge-16 guarded arr_item_id persist)',
        );

        // The acceptance core: EXACTLY one transport call — the add itself.
        // Neither /qualityprofile nor the movie listing was dialed, and no
        // notice was logged because nothing was guessed.
        self::assertSame(
            ['POST http://stub.local/api/v3/movie'],
            self::fingerprints($transport->calls),
            'configured targets must not dial any probe',
        );
        $body = self::decodedBody($transport->calls[0]);
        self::assertSame('/data/movies-configured', $body['rootFolderPath']);
        self::assertSame(42, $body['qualityProfileId']);

        self::assertSame([], $this->notices, 'verbatim config logs no fallback');
        self::assertSame([], $this->warnings);
    }

    public function testConfiguredSonarrFolderAndProfileRideTheAddVerbatimWithZeroProbeDials(): void
    {
        $this->scriptDb(['type' => 'series']);
        $transport = new StubArrTransport();

        $arrResolver = self::arrResolver(
            [],
            [
                'enabled' => true,
                'url' => 'http://stub.local',
                'api_key' => 'k',
                'root_folder' => '/volume2/TV-Wanted',
                'quality_profile_id' => 21,
            ],
        );

        $result = $this->manager(
            static fn (): bool => true,
            $arrResolver,
            transport: $transport,
        )->createRequest('user-1', 'series', 556, 'Arr Series');

        self::assertSame('approved', $result['status']);
        self::assertSame(
            ['POST http://stub.local/api/v3/series'],
            self::fingerprints($transport->calls),
        );
        $body = self::decodedBody($transport->calls[0]);
        self::assertSame('/volume2/TV-Wanted', $body['rootFolderPath']);
        self::assertSame(21, $body['qualityProfileId']);
        self::assertSame([], $this->notices);
    }

    public function testConfiguredFolderWithUnconfiguredProfileDialsProfilesOnly(): void
    {
        // Split-ladder posture: the folder is configured, the profile is not.
        // Only the profile listing may be dialed; the movie listing must not.
        $this->scriptDb([]);
        $transport = new StubArrTransport();

        $arrResolver = self::arrResolver(
            [
                'enabled' => true,
                'url' => 'http://stub.local',
                'api_key' => 'k',
                'root_folder' => '/data/movies-configured',
            ],
            [],
        );

        $this->manager(static fn (): bool => true, $arrResolver, transport: $transport)
            ->createRequest('user-1', 'movie', 555, 'Arr Movie');

        self::assertSame(
            [
                'GET http://stub.local/api/v3/qualityprofile',
                'POST http://stub.local/api/v3/movie',
            ],
            self::fingerprints($transport->calls),
        );
        $body = self::decodedBody($transport->calls[1]);
        self::assertSame('/data/movies-configured', $body['rootFolderPath']);
        self::assertSame(7, $body['qualityProfileId'], 'stub advertises profile id 7');

        self::assertCount(1, $this->notices);
        self::assertSame('first-advertised-profile', $this->notices[0]['context']['fallback']);
    }

    // --------------------------------------------------- absent: logged

    public function testAbsentRadarrConfigLogsBothNamedFallbacks(): void
    {
        // Production wiring shape (resolver present) with no preference keys:
        // profile -> first advertised (stub id 7), folder -> listing empty
        // (stub '[]') -> documented default. Both notices name themselves and
        // the key that would silence them.
        $this->scriptDb([]);
        $transport = new StubArrTransport();

        $arrResolver = self::arrResolver(
            ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k'],
            [],
        );

        $this->manager(static fn (): bool => true, $arrResolver, transport: $transport)
            ->createRequest('user-1', 'movie', 555, 'Arr Movie');

        self::assertCount(2, $this->notices);

        [$profileNotice, $folderNotice] = $this->notices;
        self::assertSame('first-advertised-profile', $profileNotice['context']['fallback']);
        self::assertSame('server.arr.radarr.quality_profile_id', $profileNotice['context']['config_key']);
        self::assertSame(7, $profileNotice['context']['quality_profile_id']);
        self::assertSame('req-1', $profileNotice['context']['request_id']);

        self::assertSame('documented-default', $folderNotice['context']['fallback']);
        self::assertSame('server.arr.radarr.root_folder', $folderNotice['context']['config_key']);
        self::assertSame(RequestManager::DEFAULT_RADARR_ROOT_FOLDER, $folderNotice['context']['root_folder']);
        self::assertSame('/movies', RequestManager::DEFAULT_RADARR_ROOT_FOLDER);

        $add = self::decodedBody($transport->calls[2]);
        self::assertSame(7, $add['qualityProfileId']);
        self::assertSame('/movies', $add['rootFolderPath']);
    }

    public function testBootOnlyPostureLogsTheSameNamedFallbacks(): void
    {
        // No arrConfigResolver at all (boot factory only): preferences are
        // absent by construction, so the identical logged ladder must run —
        // the notices are a property of the fallbacks, not of the resolver.
        $this->scriptDb(['type' => 'series']);
        $transport = new StubArrTransport();
        $factory   = new ArrClientFactory(
            ['sonarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );

        $this->manager(static fn (): bool => true, factory: $factory, transport: $transport)
            ->createRequest('user-1', 'series', 556, 'Arr Series');

        self::assertCount(2, $this->notices);
        self::assertSame('first-advertised-profile', $this->notices[0]['context']['fallback']);
        self::assertSame('server.arr.sonarr.quality_profile_id', $this->notices[0]['context']['config_key']);
        self::assertSame('documented-default', $this->notices[1]['context']['fallback']);
        self::assertSame('server.arr.sonarr.root_folder', $this->notices[1]['context']['config_key']);
        self::assertSame(RequestManager::DEFAULT_SONARR_ROOT_FOLDER, $this->notices[1]['context']['root_folder']);
        self::assertSame('/tv', RequestManager::DEFAULT_SONARR_ROOT_FOLDER);

        self::assertSame(
            [
                'GET http://stub.local/api/v3/qualityprofile',
                'GET http://stub.local/api/v3/series',
                'POST http://stub.local/api/v3/series',
            ],
            self::fingerprints($transport->calls),
        );
        $add = self::decodedBody($transport->calls[2]);
        self::assertSame(7, $add['qualityProfileId']);
        self::assertSame('/tv', $add['rootFolderPath']);
    }

    public function testInferredLibraryFolderIsAlsoANamedFallback(): void
    {
        // Nothing configured, library has one series: the dirname-inference
        // arm runs AND logs (an inference is a guess too — it just usually
        // guesses right).
        $client = $this->createMock(\Phlix\Shared\Arr\SonarrClient::class);
        $client->method('getSeries')->willReturn([['path' => '/data/tv/Some Show']]);

        $method = new \ReflectionMethod(RequestManager::class, 'getSonarrRootFolder');
        $actual = $method->invoke($this->manager(null), $client, null, 'req-x');

        self::assertSame('/data/tv', $actual);
        self::assertCount(1, $this->notices);
        self::assertSame('inferred-path', $this->notices[0]['context']['fallback']);
        self::assertSame('/data/tv', $this->notices[0]['context']['root_folder']);
        self::assertSame('server.arr.sonarr.root_folder', $this->notices[0]['context']['config_key']);
    }

    // --------------------------------------- invalid config = NOT configured

    public function testZeroProfileIdIsNotConfigured(): void
    {
        // The silent-cast hazard: (int) false / (int) 'x' land on 0, and a
        // 0-valued profile would have been POSTed as if it were real. 0 must
        // route through the logged ladder instead.
        $this->scriptDb([]);
        $transport = new StubArrTransport();

        $arrResolver = self::arrResolver(
            [
                'enabled' => true,
                'url' => 'http://stub.local',
                'api_key' => 'k',
                'root_folder' => '/data/movies-configured',
                'quality_profile_id' => 0,
            ],
            [],
        );

        $this->manager(static fn (): bool => true, $arrResolver, transport: $transport)
            ->createRequest('user-1', 'movie', 555, 'Arr Movie');

        self::assertSame(
            [
                'GET http://stub.local/api/v3/qualityprofile',
                'POST http://stub.local/api/v3/movie',
            ],
            self::fingerprints($transport->calls),
        );
        self::assertCount(1, $this->notices);
        self::assertSame('first-advertised-profile', $this->notices[0]['context']['fallback']);

        $add = self::decodedBody($transport->calls[1]);
        self::assertSame(7, $add['qualityProfileId'], 'fell back instead of POSTing id 0');
        self::assertSame('/data/movies-configured', $add['rootFolderPath'], 'valid folder still verbatim');
    }

    public function testNegativeJunkIdsAndEmptyFolderAreNotConfigured(): void
    {
        $this->scriptDb([]);
        $transport = new StubArrTransport();

        $arrResolver = self::arrResolver(
            [
                'enabled' => true,
                'url' => 'http://stub.local',
                'api_key' => 'k',
                'root_folder' => '',
                'quality_profile_id' => -3,
            ],
            [],
        );

        $this->manager(static fn (): bool => true, $arrResolver, transport: $transport)
            ->createRequest('user-1', 'movie', 555, 'Arr Movie');

        self::assertCount(2, $this->notices);
        self::assertSame('first-advertised-profile', $this->notices[0]['context']['fallback']);
        self::assertSame('documented-default', $this->notices[1]['context']['fallback']);

        $add = self::decodedBody($transport->calls[2]);
        self::assertSame(7, $add['qualityProfileId']);
        self::assertSame('/movies', $add['rootFolderPath'], "'' folder is NOT a configured path");
    }

    // ---------------------------------------------------- historical arms

    public function testEmptyAdvertisedProfilesWithoutConfigStillRefuseSilently(): void
    {
        // The historical refusal stands: no config AND no advertised profiles
        // means NOTHING is guessed onto an unknown profile — best-effort
        // approve fails, row reverts to pending, and the only log is the
        // existing add-failure surface (never a silent profile 1).
        $this->scriptDb([]);
        $emptyProfileTransport = new EmptyProfileArrTransport(new StubArrTransport());

        $arrResolver = self::arrResolver(
            ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k'],
            [],
        );

        $result = $this->manager(static fn (): bool => true, $arrResolver, transport: $emptyProfileTransport)
            ->createRequest('user-1', 'movie', 555, 'Arr Movie');

        self::assertSame('pending', $result['status'], 'no profile known and none configured: refuse');
        self::assertSame([], $this->notices, 'the refusal arm invents nothing and therefore names nothing');
        foreach ($emptyProfileTransport->calls as $call) {
            self::assertFalse(
                $call['method'] === 'POST' && str_contains($call['url'], '/api/v3/movie'),
                'the add must never be dialed past an empty profile list',
            );
        }
    }

    public function testConfiguredProfileSurvivesAnEmptyAdvertisedList(): void
    {
        // The converse law: an empty advertised list is ONLY a refusal while
        // the operator has said nothing. Configured id 42 + configured folder:
        // the add rides verbatim even though the list probe is empty — the
        // probe is not even dialed.
        $this->scriptDb([]);
        $emptyProfileTransport = new EmptyProfileArrTransport(new StubArrTransport());

        $arrResolver = self::arrResolver(
            [
                'enabled' => true,
                'url' => 'http://stub.local',
                'api_key' => 'k',
                'root_folder' => '/data/movies-configured',
                'quality_profile_id' => 42,
            ],
            [],
        );

        $result = $this->manager(static fn (): bool => true, $arrResolver, transport: $emptyProfileTransport)
            ->createRequest('user-1', 'movie', 555, 'Arr Movie');

        self::assertSame('approved', $result['status']);
        self::assertCount(1, $emptyProfileTransport->calls);
        $add = self::decodedBody($emptyProfileTransport->calls[0]);
        self::assertSame(42, $add['qualityProfileId']);
        self::assertSame('/data/movies-configured', $add['rootFolderPath']);
        self::assertSame([], $this->notices);
    }
}
