<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Application;
use Phlix\Hub\Auth\RateLimitException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see Application::rateLimitResponse()} — the central HTTP
 * 429 mapping invoked by the outer request catch when a limiter trip bubbles
 * out of dispatch (proxy/jwks throw rather than mapping locally, so they land
 * here). Proves the 429 + `Retry-After` + `code:'rate_limited'` envelope,
 * i.e. the surfaces that rely on the central catch return 429, NOT 500.
 *
 * @package Phlix\Hub\Tests\Unit
 */
final class ApplicationRateLimitResponseTest extends TestCase
{
    public function testRateLimitResponseMapsExceptionTo429Envelope(): void
    {
        $response = Application::rateLimitResponse(
            new RateLimitException(resetAt: time() + 30, remaining: 0),
        );

        self::assertSame(429, $response->statusCode);
        self::assertArrayHasKey('Retry-After', $response->headers);
        $retryAfter = (int) $response->headers['Retry-After'];
        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(30, $retryAfter);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true);
        self::assertSame('Too Many Requests', $decoded['error']);
        self::assertSame('rate_limited', $decoded['code']);
    }

    public function testRateLimitResponseRetryAfterNeverNegative(): void
    {
        // A window already in the past yields a non-negative Retry-After.
        $response = Application::rateLimitResponse(
            new RateLimitException(resetAt: 1, remaining: 0),
        );

        self::assertSame(429, $response->statusCode);
        self::assertSame('0', $response->headers['Retry-After']);
    }

    /**
     * hub-once-067: when the `logger.http` channel is absent (container
     * outage at resolve time) the 500 backstops must STILL emit their trace via
     * the SAPI error_log — a null channel logger must never swallow the only
     * record of a 500. The onMessage closure has no per-request test seam and
     * this step's lock forbade helper extraction, so the law is pinned by
     * source shape (the repo's established static-extraction convention, cf.
     * the token_get_all pins in SyncPlayRelayWorkerTest): both catch sites
     * carry an explicit null branch that calls error_log(), and the null-
     * swallowing `$logger?->error(` chain is gone.
     */
    public function testFiftyZeroBackstopFallsBackToTheSapiErrorLogWhenTheChannelLoggerIsNull(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application.php');

        self::assertSame(
            0,
            substr_count($src, '$logger?->error('),
            'the null-swallow chain must be retired at every 500 backstop',
        );
        self::assertSame(
            2,
            substr_count($src, "->error('Unhandled exception"),
            'both 500 backstops (buffered + streaming) keep the channel logger path',
        );
        self::assertSame(
            2,
            substr_count($src, 'no http logger channel'),
            'both 500 backstops carry the error_log() fallback',
        );
    }
}
