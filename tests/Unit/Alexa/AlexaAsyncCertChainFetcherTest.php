<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Alexa;

use Phlix\Hub\Alexa\AsyncCertChainFetcherInterface;
use Phlix\Hub\Alexa\CertChainFetcherInterface;
use Phlix\Hub\Alexa\CurlCertChainFetcher;
use Phlix\Hub\Tests\Support\Alexa\RecordingCertChainHttpClient;
use Phlix\Hub\Tests\Support\WorkermanTimerRuntimeControl;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Workerman\Http\Client;
use Workerman\Timer;

/**
 * Pins for the ASYNC leg of {@see CurlCertChainFetcher} (S-hub-edge-20,
 * finding phlix-hub-edge-022): the cert-chain fetch moved from a blocking
 * https call on the HTTP worker to a workerman/http-client fetch that answers
 * on a later loop tick.
 *
 * Modelled — mechanics and all — on the estate-proven
 * {@see \Phlix\Hub\Tests\Unit\Hub\Updates\AsyncVersionMarkerFetcherTest}
 * template: a recording {@see Client} double owns every outcome, so NO test
 * here ever opens a socket, and the Workerman statics are snapshotted and
 * restored by {@see WorkermanTimerRuntimeControl} (process-global state; with
 * `executionOrder="random"` an unrestored registry would make other suites
 * order-dependent, and the trait exists precisely to prevent that).
 *
 * The sync leg keeps its own suites ({@see CurlCertChainFetcherTimeoutTest},
 * CertFetcherBoundsPinTest) byte-untouched: this file adds the async half of
 * the contract, nothing else.
 */
final class AlexaAsyncCertChainFetcherTest extends TestCase
{
    // Workerman's Timer statics and Worker registry are process-global; the
    // trait snapshots them before setUp() and restores them after tearDown().
    use WorkermanTimerRuntimeControl;

    private const URL = 'https://s3.amazonaws.com/echo.api/echo-api-cert-12.pem';

    /**
     * A PSR-7-ish response double: body plus the 200 the fetcher demands.
     *
     * @param int $status Override only for the non-200 refusal pins.
     */
    private function response(string $body, int $status = 200): object
    {
        return new class ($body, $status) {
            public function __construct(
                private readonly string $body,
                private readonly int $status,
            ) {
            }

            public function getBody(): string
            {
                return $this->body;
            }

            public function getStatusCode(): int
            {
                return $this->status;
            }
        };
    }

    public function testTheFetcherImplementsBothTransportContracts(): void
    {
        $fetcher = new CurlCertChainFetcher();

        self::assertInstanceOf(CertChainFetcherInterface::class, $fetcher);
        self::assertInstanceOf(AsyncCertChainFetcherInterface::class, $fetcher);
    }

    /**
     * THE acceptance headline: a real round-trip means the completion arrives
     * AFTER startFetch returns. If startFetch ever blocked on I/O, the
     * callback would have fired before the assert below — the middleware's
     * deferral would then be dead code and the worker frozen, which is exactly
     * the bug class this step cures.
     */
    public function testTheCallbackMustNotFireBeforeTheClientAnswers(): void
    {
        $fetcher = new CurlCertChainFetcher(client: new RecordingCertChainHttpClient());

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        self::assertSame(
            [],
            $seen,
            'the async leg must not complete synchronously — no blocking call',
        );
    }

    public function testASuccessfulResponseCompletesWithTheBody(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        self::assertSame(self::URL, $client->url);
        self::assertSame(['GET'], $client->methods, 'the chain must be fetched with GET');
        self::assertSame([], $seen);

        // Supplying BOTH callbacks is what keeps Client::request() out of its
        // coroutine-suspending branch — i.e. what makes this non-blocking with
        // no `inCoroutine()` fork (vendor Client.php:78).
        self::assertIsCallable($client->success, 'a success callback must always be supplied');
        self::assertIsCallable($client->error, 'an error callback must always be supplied');

        // The sync leg pins its UA through CURLOPT_USERAGENT; the async leg must
        // carry the same identity through the transport's header option.
        self::assertSame(
            ['User-Agent' => 'phlix-hub-alexa-cert-fetch/1'],
            $client->optionsOf(0)['headers'] ?? null,
        );

        $client->successOf(0)($this->response("-----BEGIN CERTIFICATE-----\nabc\n"));

        self::assertSame(["-----BEGIN CERTIFICATE-----\nabc\n"], $seen, 'exactly one completion');
    }

    public function testANonSuccessStatusCompletesWithNull(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        // The sync leg refuses every non-200; the async leg mirrors the law.
        // (No FOLLOWLOCATION on this transport at all — a redirect never
        // happens, and if the vendor ever learns the option, 302 still fails.)
        $client->successOf(0)($this->response('any bytes', 302));

        self::assertSame([null], $seen);
    }

    public function testATransportErrorCompletesWithNull(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        $client->errorOf(0)(new RuntimeException('connection refused'));

        self::assertSame([null], $seen);
    }

    public function testANonThrowableErrorArgumentStillCompletesOnceWithNull(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        $client->errorOf(0)('some plain error string');

        self::assertSame([null], $seen);
    }

    public function testAnOversizedBodyCompletesWithNull(): void
    {
        $max     = CurlCertChainFetcher::MAX_CHAIN_BYTES;
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(maxBytes: $max, client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        $client->successOf(0)($this->response(str_repeat('A', $max + 1)));

        self::assertSame([null], $seen, 'the MAX_CHAIN_BYTES reader bound must hold on the async leg');
    }

    public function testABodyOfExactlyTheCapIsAccepted(): void
    {
        $max     = CurlCertChainFetcher::MAX_CHAIN_BYTES;
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(maxBytes: $max, client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        $client->successOf(0)($this->response(str_repeat('A', $max)));

        self::assertSame([str_repeat('A', $max)], $seen);
    }

    public function testAnEmptyBodyCompletesWithNull(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        $client->successOf(0)($this->response(''));

        self::assertSame([null], $seen, 'the sync leg pins empty-to-null; the async leg mirrors it');
    }

    public function testAResponseWithoutPSR7AccessorsCompletesWithNull(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        // No getBody, no getStatusCode — a body we cannot trust is no body.
        $client->successOf(0)(new \stdClass());

        self::assertSame([null], $seen);
    }

    /**
     * The defensive scheme gate: a non-https URL must never reach the socket.
     * (The middleware SSRF-gates before calling; the transport refusing twice
     * is the point.)
     */
    public function testANonHttpsUrlCompletesWithNullWithoutTouchingTheClient(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $plainUrl = 'http://s3.amazonaws.com/echo.api/echo-api-cert.pem';

        $fetcher->startFetch($plainUrl, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        self::assertSame([null], $seen);
        self::assertSame(0, $client->requestCount(), 'a refused URL must never be dialled');
    }

    /**
     * Single-shot latch: whatever combination of callbacks the transport
     * invokes (the real client can drive both after a mid-stream failure),
     * the caller's completion runs at most once.
     */
    public function testTheCompletionFiresAtMostOnce(): void
    {
        $client  = new RecordingCertChainHttpClient();
        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        $good = $this->response('good bytes');
        $client->successOf(0)($good);
        $client->errorOf(0)(new RuntimeException('late error'));
        $client->successOf(0)($good);

        self::assertSame(['good bytes'], $seen, 'exactly one completion, the first one wins');
    }

    public function testASynchronousThrowFromTheClientCompletesOnceWithNull(): void
    {
        $client = new RecordingCertChainHttpClient();
        $client->throwOnGet = new RuntimeException('the socket failed to open');

        $fetcher = new CurlCertChainFetcher(client: $client);

        $seen = [];
        $fetcher->startFetch(self::URL, static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        self::assertSame([null], $seen, 'a start-up failure must complete through the callback, never throw out');
    }

    /**
     * The lazily built shared transport: no client before the first fetch, a
     * real one after, and REUSED thereafter (one pool + timer per worker, not
     * per challenge). Mirrors the template's pin exactly.
     */
    public function testTheClientIsCreatedLazilyAndReused(): void
    {
        $fetcher  = new CurlCertChainFetcher();
        $property = new ReflectionProperty(CurlCertChainFetcher::class, 'client');
        $property->setAccessible(true);

        self::assertNull($property->getValue($fetcher), 'no client may exist before the first fetch');

        $noop = static function (?string $pem): void {
        };

        // 'not-a-url' would die at OUR scheme gate before the transport is
        // built, so use an https URL the VENDOR rejects synchronously (invalid
        // octets — no DNS is ever attempted for a literal that fails
        // filter_var). The construction side effect is what this test observes.
        $fetcher->startFetch('https://999.999.999.999/x.pem', $noop);
        $first = $property->getValue($fetcher);
        self::assertInstanceOf(Client::class, $first);

        $fetcher->startFetch('https://999.999.999.999/x.pem', $noop);
        self::assertSame($first, $property->getValue($fetcher), 'the client must be reused, not rebuilt');
    }

    /**
     * The lazily built client must carry a STRICT ssl context, which the vendor
     * pool merges over its permissive (verify_peer=false) default — the exact
     * HUB-11 pin from the template, re-anchored on this fetcher.
     */
    public function testTheLazyClientCarriesAStrictTlsContext(): void
    {
        $fetcher  = new CurlCertChainFetcher();
        $property = new ReflectionProperty(CurlCertChainFetcher::class, 'client');
        $property->setAccessible(true);
        $fetcher->startFetch('https://999.999.999.999/x.pem', static function (?string $pem): void {
        });
        $client = $property->getValue($fetcher);
        self::assertInstanceOf(Client::class, $client);

        $clientRef = new ReflectionClass(Client::class);
        $pool      = $clientRef->getProperty('_connectionPool')->getValue($client);
        self::assertIsObject($pool);
        $options = (new ReflectionClass($pool))->getProperty('options')->getValue($pool);
        self::assertIsArray($options);
        self::assertIsArray($options['context'] ?? null);

        // Mirror ConnectionPool::create(): array_merge(default, options['context']).
        $default = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        $merged  = array_merge($default, $options['context']);

        $ssl = $merged['ssl'];
        self::assertIsArray($ssl);
        self::assertTrue($ssl['verify_peer']);
        self::assertTrue($ssl['verify_peer_name']);
        self::assertFalse($ssl['allow_self_signed']);
    }

    /**
     * THE REAL vendor error path against the real client, exactly as the
     * template measured it: Client::request() catches a synchronous failure in
     * callback mode, DEFERS the error onto Timer::add(0.000001, ...) (vendor
     * Client.php:393-405) and returns null — so the failure reports on a LATER
     * tick, never inside startFetch(). This is the async proof that a doomed
     * fetch cannot block the request path even at the start-up moment.
     *
     * Without the seeded Worker registry, Timer::add() itself throws
     * (Timer.php:155) and the failure would surface through our own catch
     * instead — hence forceWorkermanRuntime() first, so the PRODUCTION (deferred)
     * arm is what runs, and the task is invoked explicitly rather than waited for.
     */
    public function testTheVendorDefersASynchronousFailureThroughATimer(): void
    {
        $this->forceWorkermanRuntime();

        $fetcher = new CurlCertChainFetcher();

        $seen = [];
        $fetcher->startFetch('https://999.999.999.999/x.pem', static function (?string $pem) use (&$seen): void {
            $seen[] = $pem;
        });

        self::assertCount(0, $seen, 'the vendor defers the error — it must not arrive inside startFetch()');

        $tasks = $this->pendingTimerTasks();
        self::assertNotSame([], $tasks, 'the vendor must have deferred an error callback onto a timer');

        foreach ($tasks as $task) {
            ($task[0])(...$task[1]);
        }

        self::assertSame([null], $seen, 'exactly one completion (null), on the deferred tick');
    }

    /**
     * Every `[callable, args, persistent, interval]` tuple currently queued in
     * `Timer::$tasks`.
     *
     * @return list<array{0: callable, 1: array<int, mixed>, 2: bool, 3: float|int}>
     */
    private function pendingTimerTasks(): array
    {
        $property = (new ReflectionClass(Timer::class))->getProperty('tasks');
        $property->setAccessible(true);
        /** @var array<int, array<int, array{0: callable, 1: array<int, mixed>, 2: bool, 3: float|int}>> $tasks */
        $tasks = $property->getValue();

        $out = [];
        foreach ($tasks as $bucket) {
            foreach ($bucket as $task) {
                $out[] = $task;
            }
        }

        return $out;
    }
}
