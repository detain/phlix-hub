<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Middleware;

use Phlix\Hub\Alexa\CertChainFetcherInterface;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Http\Middleware\AlexaSignatureMiddleware;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Tests\Support\Alexa\AlexaCertificateFixture;
use Phlix\Hub\Tests\Support\Alexa\AsyncRecordingCertChainFetcher;
use Phlix\Hub\Tests\Support\Alexa\RecordingAlexaRejectionAuditor;
use Phlix\Hub\Tests\Support\Alexa\RecordingCertChainFetcher;
use Phlix\Hub\Tests\Support\CountingStructuredLogger;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

use function extension_loaded;
use function function_exists;

/**
 * S-identity-019 (finding hub-identity-022) — the sync-fetch branch of the Alexa
 * cert-chain cache must REFUSE under a live coroutine instead of performing the
 * blocking call.
 *
 * ## The hazard
 *
 * {@see AlexaSignatureMiddleware} keeps a legacy leg: a fetcher that implements
 * only {@see CertChainFetcherInterface} is called inline. Outside a coroutine
 * that is survivable — the fetcher's own timeouts bound it. Inside one it is
 * not: the hub's HTTP workers run on the Swoole event loop, and a plain https
 * fetch there is a blocking syscall that freezes EVERY coroutine on the process
 * for the fetch's whole timeout window. One cold-cache Alexa challenge therefore
 * stalls every request that worker is serving. That is the exact whole-worker
 * stall S-hub-edge-20 moved the production fetch off the request path to
 * prevent — reintroducible by any future wiring of a sync-only transport.
 *
 * ## What each leg proves
 *
 *  - {@see testASyncOnlyFetcherIsRefusedInsideACoroutine()} is the headline: the
 *    challenge is answered with the existing `ALEXA_CERT_FETCH_FAILED` refusal
 *    AND `$fetcher->calls === []`, so the blocking call provably never
 *    happened. The response code alone cannot tell "refused before the fetch"
 *    from "fetched, then refused" — the call log can, the same
 *    observe-that-it-never-happened discipline the SSRF gate pins.
 *  - {@see testTheSameSyncFetcherStillWorksOutsideACoroutine()} is the
 *    non-vacuity control on the other side of the fork. A blanket refusal would
 *    pass the headline test while deleting the pinned legacy behaviour, so this
 *    asserts the identical fetcher and identical request are ACCEPTED when no
 *    coroutine is live. Together the two legs prove the refusal tracks the
 *    coroutine context and nothing else.
 *  - {@see testTheAsyncWiringStillDefersInsideACoroutine()} pins that
 *    production's posture is unchanged: an async-capable fetcher inside a
 *    coroutine still gets the 429 retry frame, never a 400 refusal. The cure
 *    must not quietly convert the deferred cold cache into a rejection.
 *  - {@see testTheWiringFaultIsLoggedExactlyOncePerWorker()} pins the
 *    no-silent-recurrence half. The refusal repeats on every request (it is the
 *    security verdict) but the error log does not: one wiring fault is one
 *    shout, so a flood of refused challenges cannot become a log flood.
 *
 * @package Phlix\Hub\Tests\Unit\Http\Middleware
 */
final class AlexaSignatureCoroutineSyncRefusalTest extends TestCase
{
    private const VALID_URL = 'https://s3.amazonaws.com/echo.api/echo-api-cert-12.pem';

    /**
     * The headline: inside a coroutine a sync-only fetcher is refused and the
     * blocking fetch is never issued.
     */
    public function testASyncOnlyFetcherIsRefusedInsideACoroutine(): void
    {
        $this->requireSwoole();

        $fixture = AlexaCertificateFixture::shared();
        $body    = self::body();
        $fetcher = new RecordingCertChainFetcher($fixture->chain('valid'));

        $verdict = null;
        Coroutine\run(function () use ($fetcher, $body, $fixture, &$verdict): void {
            $verdict = $this->middleware($fetcher)(self::request($body, $fixture->sign($body)));
        });

        Assert::assertInstanceOf(
            Response::class,
            $verdict,
            'a sync-only fetch under a live coroutine must be refused, never attempted',
        );
        Assert::assertSame(400, $verdict->statusCode);
        Assert::assertSame(
            'ALEXA_CERT_FETCH_FAILED',
            self::decode($verdict)['error'] ?? null,
            'the refusal rides the already-registered fetch-failure arm',
        );
        Assert::assertSame(
            [],
            $fetcher->calls,
            'the whole point of the cure: the blocking fetch was never attempted',
        );
    }

    /**
     * Non-vacuity control on the other side of the fork: with no coroutine
     * live, the same sync-only fetcher and the same request are ACCEPTED.
     * Without this leg the headline test would pass just as happily if the
     * sync branch had been deleted outright — the pinned legacy path must
     * survive where a blocking call stalls nothing.
     */
    public function testTheSameSyncFetcherStillWorksOutsideACoroutine(): void
    {
        $fixture = AlexaCertificateFixture::shared();
        $body    = self::body();
        $fetcher = new RecordingCertChainFetcher($fixture->chain('valid'));

        $verdict = $this->middleware($fetcher)(self::request($body, $fixture->sign($body)));

        self::assertNull($verdict, 'outside a coroutine the pinned legacy sync path must still verify');
        self::assertSame([self::VALID_URL], $fetcher->calls, 'and the fetch it pins really happened');
    }

    /**
     * Production posture is untouched: an async-capable fetcher inside a
     * coroutine still DEFERS with the 429 retry frame rather than refusing,
     * and still never touches the sync leg.
     */
    public function testTheAsyncWiringStillDefersInsideACoroutine(): void
    {
        $this->requireSwoole();

        $fixture = AlexaCertificateFixture::shared();
        $body    = self::body();
        $fetcher = new AsyncRecordingCertChainFetcher($fixture->chain('valid'), defer: true);

        $verdict = null;
        Coroutine\run(function () use ($fetcher, $body, $fixture, &$verdict): void {
            $verdict = $this->middleware($fetcher)(self::request($body, $fixture->sign($body)));
        });

        Assert::assertInstanceOf(
            Response::class,
            $verdict,
            'a cold async cache must answer with the retry frame, not an allow',
        );
        Assert::assertSame(
            429,
            $verdict->statusCode,
            'the async leg must stay a deferral, never the new 400 refusal',
        );
        Assert::assertSame([], $fetcher->calls, 'the sync leg is never touched by an async-capable fetcher');
        Assert::assertSame(
            [self::VALID_URL],
            $fetcher->started,
            'the chain fetch was started on the event loop',
        );
    }

    /**
     * The stall cannot recur silently: the wiring fault behind a refused sync
     * fetch is shouted about EXACTLY once per worker, however many challenges
     * the same instance refuses.
     */
    public function testTheWiringFaultIsLoggedExactlyOncePerWorker(): void
    {
        $this->requireSwoole();

        $fixture = AlexaCertificateFixture::shared();
        $body    = self::body();
        $logger  = new CountingStructuredLogger();

        // ONE middleware instance stands in for the per-worker singleton the
        // container builds (pinned by AlexaSignatureMiddlewareWiringTest): the
        // once-per-worker law is a property of one instance's lifetime.
        $middleware = $this->middleware(new RecordingCertChainFetcher($fixture->chain('valid')), $logger);
        $refused    = 0;

        Coroutine\run(function () use ($middleware, $body, $fixture, &$refused): void {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $verdict = $middleware(self::request($body, $fixture->sign($body)));
                if ($verdict instanceof Response && $verdict->statusCode === 400) {
                    $refused++;
                }
            }
        });

        self::assertSame(3, $refused, 'every challenge against the broken wiring is refused');
        self::assertSame(
            1,
            $logger->errorCount,
            'the refusal repeats, the error log must not: one wiring fault, one shout',
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function requireSwoole(): void
    {
        if (
            !extension_loaded('swoole')
            || !class_exists(Coroutine::class)
            || !function_exists('Swoole\\Coroutine\\run')
        ) {
            self::markTestSkipped('this cure is about the Swoole coroutine runtime; no ext-swoole here.');
        }
    }

    private function middleware(
        CertChainFetcherInterface $fetcher,
        ?StructuredLogger $logger = null,
    ): AlexaSignatureMiddleware {
        return new AlexaSignatureMiddleware(
            $fetcher,
            $logger ?? new CountingStructuredLogger(),
            // A REAL limiter with a budget this suite cannot reach: every
            // request here shares the default peer address, so the shipped
            // threshold would answer 429 partway through and the verification
            // assertions would stop being reached (same generousLimiter shape
            // as AlexaSignatureMiddlewareTest).
            new RateLimiter(60, 100000, 1000),
            new RecordingAlexaRejectionAuditor(),
            AlexaCertificateFixture::shared()->trustedCaBundle(),
            AlexaSignatureMiddleware::CACHE_TTL_SECONDS,
        );
    }

    /**
     * An Alexa-shaped request envelope, same shape as the signature suite's.
     */
    private static function body(): string
    {
        return (string) json_encode([
            'version' => '1.0',
            'session' => ['sessionId' => 'amzn1.echo-api.session.s-identity-019'],
            'request' => [
                'type' => 'IntentRequest',
                'requestId' => 'amzn1.echo-api.request.s-identity-019',
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                'locale' => 'en-US',
                'intent' => ['name' => 'PhlixTitleRuntimeIntent'],
            ],
        ]);
    }

    private static function request(string $body, string $signature): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/alexa/skill';
        $request->rawBody = $body;
        $request->headers = [
            'CONTENT-TYPE' => 'application/json',
            'SIGNATURECERTCHAINURL' => self::VALID_URL,
            'SIGNATURE-256' => $signature,
        ];

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
