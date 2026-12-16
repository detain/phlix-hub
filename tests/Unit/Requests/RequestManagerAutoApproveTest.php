<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Requests;

use Closure;
use DI\ContainerBuilder;
use DI\Definition\FactoryDefinition;
use DI\Definition\Helper\FactoryDefinitionHelper;
use DI\Definition\Reference;
use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\Http\CoroutineArrTransport;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Tests\Support\StubArrTransport;
use Phlix\Shared\Arr\ArrClientFactory;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * W5 enforcement tests for `requests.auto_approve` at
 * {@see RequestManager::createRequest()}.
 *
 * The law under test: the row ALWAYS lands 'pending' first and auto-approve
 * rides the existing claim/arr/revert machinery on top — best-effort, never
 * failing the create. With no resolver wired the statement set is byte-for-byte
 * the pre-W5 pair (INSERT + re-read).
 *
 * @package Phlix\Hub\Tests\Unit\Requests
 */
final class RequestManagerAutoApproveTest extends TestCase
{
    private Connection&MockObject $db;

    /** @var list<array{sql: string, params: array<string, mixed>}> */
    private array $statements = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->statements = [];
        $this->db         = $this->createMock(Connection::class);
    }

    /**
     * @param array<string, mixed> $overrides Row fields for the stored request.
     * @param callable(string, array<string, mixed>, int): mixed|null $extra
     */
    private function scriptDb(array $overrides = [], ?callable $extra = null): void
    {
        $selects = 0;
        $this->db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$selects, $overrides, $extra) {
                $this->statements[] = ['sql' => $sql, 'params' => (array) $params];
                $index = count($this->statements);
                if ($extra !== null) {
                    $verdict = $extra($sql, (array) $params, $index);
                    if ($verdict !== null) {
                        return $verdict;
                    }
                }
                if (str_contains($sql, 'INSERT INTO requests')) {
                    return [];
                }
                if (str_contains($sql, 'FROM requests WHERE id')) {
                    $selects++;
                    // Status flips to approved once the claim UPDATE has run.
                    $claimed = $this->saw('UPDATE requests SET status = :to', 'approved');
                    // edge-016: once the approval banks the row as unknown, the row
                    // reads unknown — whatever else the overrides scripted.
                    if ($this->saw('UPDATE requests SET status = :to', 'unknown')) {
                        return [self::row($overrides + ['status' => 'unknown'])];
                    }

                    return [self::row($overrides + ['status' => $claimed && $selects >= 3 ? 'approved' : 'pending'])];
                }
                if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                    return 1;
                }
                if (str_contains($sql, 'UPDATE requests SET arr_item_id')) {
                    // edge-016: the accepted add response id persists as the dedup key.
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
            'title'            => 'Auto Movie',
            'poster_url'       => null,
            'season'           => null,
            'episode'          => null,
            'status'           => 'pending',
            'rejection_reason' => null,
            'arr_item_id'      => null,
            'created_at'       => '2026-01-01 00:00:00',
            'updated_at'       => '2026-01-01 00:00:00',
        ], $overrides);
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
            $logger ?? $this->createMock(StructuredLogger::class),
            $autoApproveResolver,
            $arrConfigResolver,
            $transport,
        );
    }

    /**
     * @return Closure(string): bool
     */
    private static function messageIs(string $expected): Closure
    {
        return static fn (string $message): bool => $message === $expected;
    }

    private function statementCount(): int
    {
        return count($this->statements);
    }

    // ------------------------------------------------------------- defaults

    public function testNoResolverKeepsThePreW5StatementPair(): void
    {
        $this->scriptDb([]);

        $result = $this->manager(null)->createRequest('user-1', 'movie', 555, 'Auto Movie');

        self::assertSame(2, $this->statementCount(), 'INSERT + re-read only — approve machinery untouched');
        self::assertSame('pending', $result['status']);
    }

    public function testResolverFalseKeepsThePreW5StatementPair(): void
    {
        $this->scriptDb([]);

        $result = $this->manager(static fn (): bool => false)->createRequest('user-1', 'movie', 555, 'Auto Movie');

        self::assertSame(2, $this->statementCount());
        self::assertSame('pending', $result['status']);
    }

    // -------------------------------------------------------- approve flows

    public function testResolverTrueApprovesAndResponseCarriesApprovedRow(): void
    {
        $this->scriptDb([]);
        $transport = new StubArrTransport();
        $factory   = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );

        $result = $this->manager(static fn (): bool => true, factory: $factory)
            ->createRequest('user-1', 'movie', 555, 'Auto Movie');

        self::assertTrue($transport->addMovieCalled(), 'approve rode the real arr path');
        self::assertSame('approved', $result['status'], 're-read makes the create response honest');

        // Statement set: INSERT, re-read(pending), getRequestById, claim UPDATE,
        // persist arr_item_id (edge-016 banks the accepted add id), final re-read.
        self::assertSame(6, $this->statementCount());
    }

    public function testApproveFailureLeavesRowPendingAndNeverThrows(): void
    {
        // Arr disabled at boot factory: claim lands, arr add can't run, revert
        // releases the claim, create still succeeds with the pending row.
        $this->scriptDb([]);
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::callback(self::messageIs('Cannot approve movie request: Radarr not configured')));

        $result = $this->manager(static fn (): bool => true, logger: $logger)
            ->createRequest('user-1', 'movie', 555, 'Auto Movie');

        self::assertSame('pending', $result['status']);

        $transitions = array_values(array_filter(
            $this->statements,
            static fn (array $e): bool => str_contains($e['sql'], 'UPDATE requests SET status = :to'),
        ));
        self::assertCount(2, $transitions, 'claim pending->approved then revert approved->pending');
        self::assertSame('approved', $transitions[0]['params']['to']);
        self::assertSame('pending', $transitions[1]['params']['to']);
    }

    public function testApprovalThrowingMidFlightStillCreates(): void
    {
        // The claim UPDATE explodes: approveRequest propagates, createRequest's
        // catch keeps the create honest — pending row + warning.
        $this->scriptDb([], static function (string $sql): mixed {
            if (str_contains($sql, 'UPDATE requests SET status = :to')) {
                throw new RuntimeException('dead lock');
            }

            return null;
        });

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::callback(self::messageIs('Auto-approve failed; request stays pending')));

        $result = $this->manager(static fn (): bool => true, logger: $logger)
            ->createRequest('user-1', 'movie', 555, 'Auto Movie');

        self::assertSame('pending', $result['status']);
    }

    // ------------------------------------------------------- arr override

    public function testArrConfigResolverGovernsTheApproval(): void
    {
        // Boot factory WOULD approve (stub transport, radarr enabled); the
        // effective resolver answers 'disabled' — proving the live override,
        // not the boot config, drives this approval.
        $this->scriptDb([]);
        $transport = new StubArrTransport();
        $factory   = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );

        $resolverCalls = 0;
        $arrResolver   = static function () use (&$resolverCalls): array {
            $resolverCalls++;

            return ['radarr' => ['enabled' => false, 'url' => 'http://stub.local', 'api_key' => 'k']];
        };

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::callback(self::messageIs('Cannot approve movie request: Radarr not configured')));

        $result = $this->manager(static fn (): bool => true, $arrResolver, $factory, $logger)
            ->createRequest('user-1', 'movie', 555, 'Auto Movie');

        self::assertGreaterThan(0, $resolverCalls, 'effective arr config read per approval');
        self::assertFalse($transport->addMovieCalled(), 'resolver-disabled arr must not be dialed');
        self::assertSame('pending', $result['status']);
    }

    public function testAutoApproveResolverIsLivePerCreate(): void
    {
        $this->scriptDb([]);

        $calls = 0;
        $manager = $this->manager(static function () use (&$calls): bool {
            $calls++;

            return $calls >= 2;
        });

        $manager->createRequest('user-1', 'movie', 555, 'First');
        self::assertSame(2, $this->statementCount(), 'first create: flag off, pre-W5 pair');

        $manager->createRequest('user-1', 'movie', 556, 'Second');
        self::assertGreaterThan(4, $this->statementCount(), 'second create observes the flipped flag immediately');
    }

    // ------------------------------------------- S-hub-edge-02 transport law

    /**
     * The wiring pin. With a live arrConfigResolver the manager REBUILDS the
     * factory from effective config — the rebuild must carry the injected
     * transport. Strip the seam forwarding and this is the single pin that
     * reddens: the rebuild falls back to clients whose credentials never dial
     * the stub (the blocking-curl default the cure exists to retire), the
     * approve fails best-effort, and the row stays pending.
     */
    public function testTransportSurvivesTheEffectiveFactoryRebuild(): void
    {
        $this->scriptDb([]);
        $transport = new StubArrTransport();
        $factory   = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );

        $arrResolver = static fn (): array => [
            'radarr' => ['enabled' => true, 'url' => 'http://127.0.0.1:9', 'api_key' => 'k'],
        ];

        $result = $this->manager(static fn (): bool => true, $arrResolver, $factory, null, $transport)
            ->createRequest('user-1', 'movie', 555, 'Auto Movie');

        self::assertTrue(
            $transport->addMovieCalled(),
            'the rebuild must dial the injected transport, never a fresh curl client',
        );
        self::assertSame('approved', $result['status']);
        // edge-016: the rebuilt factory still dials the injected stub, whose accepted
        // add id is persisted — six statements (the sixth banks the dedup key).
        self::assertSame(6, $this->statementCount());
    }

    public function testAutoApproveWithDyingTransportBanksUnknownAndStillCreates(): void
    {
        // edge-016 (finding edge-018): when the add is issued and the transport dies
        // before any answer, the approval banks the row as unknown INSTEAD of
        // reverting it to pending — and creating still succeeds.
        $this->scriptDb([]);
        $transport = new StubArrTransport();
        $transport->throwOnAddMovie = true;
        $factory   = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );

        $result = $this->manager(static fn (): bool => true, factory: $factory)
            ->createRequest('user-1', 'movie', 555, 'Auto Movie');

        // createRequest() is statically declared to return the RequestRow
        // shape — an assertIsArray here would be a tautology the gate rightly
        // refuses; the keyed read below carries the runtime teeth.
        self::assertSame('req-1', $result['id'], 'a dying transport never loses the created row');
        self::assertTrue($transport->addMovieCalled(), 'the add is issued exactly once');

        $transitions = array_values(array_filter(
            $this->statements,
            static fn (array $e): bool => str_contains($e['sql'], 'UPDATE requests SET status = :to'),
        ));
        self::assertCount(2, $transitions);
        self::assertSame('approved', $transitions[0]['params']['to']);
        self::assertSame('unknown', $transitions[1]['params']['to'], 'edge-016: the row banks as unknown');
        foreach ($transitions as $entry) {
            self::assertFalse(
                $entry['params']['from'] === 'approved' && $entry['params']['to'] === 'pending',
                'edge-016: a transport-uncertain add must never revert the claim to pending',
            );
        }
    }

    public function testAutoApproveSkipsTheArrAddWhenTheRowAlreadyCarriesAnItem(): void
    {
        // edge-016 dedup door: a pending row that already carries an arr item id
        // approves as an idempotent no-op — zero dials, no re-issued add.
        $this->scriptDb(['arr_item_id' => 42]);
        $transport = new StubArrTransport();
        $factory   = new ArrClientFactory(
            ['radarr' => ['enabled' => true, 'url' => 'http://stub.local', 'api_key' => 'k']],
            $transport,
        );

        $result = $this->manager(static fn (): bool => true, factory: $factory)
            ->createRequest('user-1', 'movie', 555, 'Auto Movie');

        // (see note above: the RequestRow shape is statically guaranteed;
        // the transport-call assertions are what this test proves.)
        self::assertSame([], $transport->calls, 'the dedup door dials nothing at all');
        // No add, so no id to bank: the statement set stays at five (INSERT,
        // re-read, getRequestById, claim, final re-read) — the no-op issues none.
        self::assertSame(5, $this->statementCount());
    }

    /**
     * DI-shape guard (server-twin law): the provider must wire ONE memoized
     * CoroutineArrTransport into BOTH arr surfaces — the boot ArrClientFactory
     * and the RequestManager rebuild seam. A hand-wired unit test passing with
     * the provider line deleted is exactly the S62 trap this pattern exists
     * for, so the check reads the real definitions without building anything.
     */
    public function testProviderWiresTheCoroutineTransportIntoBothArrSurfaces(): void
    {
        $factoryParams = self::factoryParametersFor(ArrClientFactory::class);
        self::assertArrayHasKey(
            'arrTransport',
            $factoryParams,
            'ArrClientFactory must receive the coroutine transport — without it the boot clients fall '
                . 'back to blocking curl under the curated (curl-off) hook mask and stall the worker',
        );

        $managerParams = self::factoryParametersFor(RequestManager::class);
        self::assertArrayHasKey(
            'arrTransport',
            $managerParams,
            'RequestManager must receive the transport to forward into every effective-config rebuild — '
                . 'this is the exact leak S-hub-edge-02 cures (the rebuild dropped it)',
        );

        foreach (
            [
                'arrTransport (boot factory)' => $factoryParams['arrTransport'],
                'arrTransport (manager)' => $managerParams['arrTransport'],
            ] as $label => $ref
        ) {
            self::assertInstanceOf(
                Reference::class,
                $ref,
                $label . ' must be a get() reference to the single memoized instance, not a per-entry copy',
            );
            self::assertSame(
                CoroutineArrTransport::class,
                $ref->getTargetEntryName(),
                $label . ' must target the hub-local CoroutineArrTransport',
            );
        }

        $sources = self::definitionSources();
        self::assertArrayHasKey(
            CoroutineArrTransport::class,
            $sources,
            'the transport must be a registered container entry so PHP-DI memoizes one shared instance',
        );
    }

    /**
     * The stale-premise pin: the S425 note that swore start.php enabled
     * SWOOLE_HOOK_ALL was FALSE against the curated-mask runtime and is dead
     * prose. It must never come back.
     */
    public function testStaleHookAllPremiseIsGoneFromProviderSource(): void
    {
        $providerSrc = file_get_contents(
            dirname(__DIR__, 3) . '/src/Common/Container/Providers/HubServicesProvider.php',
        );
        self::assertIsString($providerSrc);
        self::assertStringNotContainsString('enableCoroutine(SWOOLE_HOOK_ALL)', $providerSrc);
        self::assertStringContainsString('CoroutineArrTransport::class', $providerSrc);
    }

    /**
     * @return array<string, mixed> entry id => raw definition helper.
     */
    private static function definitionSources(): array
    {
        $builder = new ContainerBuilder();
        (new HubServicesProvider())->register($builder, []);

        $property = new ReflectionProperty(ContainerBuilder::class, 'definitionSources');
        /** @var mixed $rawSources */
        $rawSources = $property->getValue($builder);

        if (!is_array($rawSources)) {
            return [];
        }

        $merged = [];
        foreach ($rawSources as $source) {
            if (is_array($source)) {
                $merged += $source;
            }
        }

        return $merged;
    }

    /**
     * @return array<string, mixed> Parameter name => raw definition value.
     */
    private static function factoryParametersFor(string $id): array
    {
        foreach (self::definitionSources() as $key => $helper) {
            if ($key !== $id || !$helper instanceof FactoryDefinitionHelper) {
                continue;
            }

            $definition = $helper->getDefinition($id);
            self::assertInstanceOf(FactoryDefinition::class, $definition);

            return $definition->getParameters();
        }

        return [];
    }
}
