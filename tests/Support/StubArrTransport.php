<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Phlix\Shared\Arr\Transport\ArrTransportInterface;

/**
 * Scripted in-memory *arr transport for unit tests (W5 auto-approve).
 *
 * Answers the calls {@see \Phlix\Hub\Requests\RequestManager}'s movie AND
 * series approval make — qualityprofile, the library listing, the add POST —
 * with canned responses so both approve paths are exercised end-to-end
 * without any network I/O. S-hub-edge-19 added the explicit series arms
 * (finding phlix-hub-edge-021: before them the Sonarr path fell into the
 * '{}' catch-all and no series approval had a live transport pin).
 * Every call is recorded for assertions.
 *
 * @package Phlix\Hub\Tests\Support
 */
final class StubArrTransport implements ArrTransportInterface
{
    /** @var list<array{method: string, url: string, body: string|null}> */
    public array $calls = [];

    public bool $failAddMovie = false;

    public bool $failAddSeries = false;

    /**
     * Edge-018 arms: throw AFTER the call is recorded, mirroring a raw
     * transport death (cURL error 28 with no HTTP status anywhere) — the
     * "did the add even land?" vector the approval protocol must bank as
     * unknown instead of reverting.
     */
    public bool $throwOnAddMovie = false;

    public bool $throwOnAddSeries = false;

    /**
     * S-hub-edge-16 r1 pin arm: answer the movie add with a 2xx whose body
     * cannot be decoded — the backend ACCEPTED the add but the item id is
     * unreadable. The classifier must land the approval without persisting
     * a dedup key (never a revert, never an unknown bank).
     */
    public bool $invalidJsonOnAddMovie = false;

    /**
     * @param string                       $method HTTP verb.
     * @param string                       $url    Absolute URL.
     * @param array<string>                $headers Raw headers (ignored).
     * @param string|null                  $body   Request body.
     *
     * @return array{status: int, body: string}
     */
    #[\Override]
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];

        if (str_contains($url, '/qualityprofile')) {
            return ['status' => 200, 'body' => '[{"id":7,"name":"Any"}]'];
        }

        if (str_contains($url, '/api/v3/movie') && $method === 'POST') {
            if ($this->throwOnAddMovie) {
                throw new \RuntimeException('cURL error: Operation timed out after 5000 milliseconds', 28);
            }

            if ($this->failAddMovie) {
                return ['status' => 500, 'body' => 'boom'];
            }

            if ($this->invalidJsonOnAddMovie) {
                return ['status' => 201, 'body' => 'not-json{'];
            }

            return ['status' => 201, 'body' => '{"id":42,"title":"Added"}'];
        }

        if (str_contains($url, '/api/v3/movie')) {
            return ['status' => 200, 'body' => '[]'];
        }

        if (str_contains($url, '/api/v3/series') && $method === 'POST') {
            if ($this->throwOnAddSeries) {
                throw new \RuntimeException('cURL error: Operation timed out after 5000 milliseconds', 28);
            }

            if ($this->failAddSeries) {
                return ['status' => 500, 'body' => 'boom'];
            }

            return ['status' => 201, 'body' => '{"id":42,"title":"Added"}'];
        }

        if (str_contains($url, '/api/v3/series')) {
            return ['status' => 200, 'body' => '[]'];
        }

        return ['status' => 200, 'body' => '{}'];
    }

    public function addMovieCalled(): bool
    {
        foreach ($this->calls as $call) {
            if ($call['method'] === 'POST' && str_contains($call['url'], '/api/v3/movie')) {
                return true;
            }
        }

        return false;
    }

    public function addSeriesCalled(): bool
    {
        foreach ($this->calls as $call) {
            if ($call['method'] === 'POST' && str_contains($call['url'], '/api/v3/series')) {
                return true;
            }
        }

        return false;
    }
}
