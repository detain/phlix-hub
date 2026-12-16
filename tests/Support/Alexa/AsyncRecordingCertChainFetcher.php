<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Alexa;

use Phlix\Hub\Alexa\AsyncCertChainFetcherInterface;
use Phlix\Hub\Alexa\CertChainFetcherInterface;
use Throwable;

/**
 * An ASYNC-capable fetcher double that opens no socket and records everything.
 *
 * The point of the class is observability of the two halves of the
 * S-hub-edge-20 contract:
 *
 *  - `$calls` — the SYNC leg's call log. For an async-capable fetcher the
 *    middleware must NEVER touch it, so `calls === []` on a cold-cache
 *    challenge is the direct pin that no blocking https call happens on the
 *    request path (the same "observe that the fetch never happened" discipline
 *    {@see RecordingCertChainFetcher} applies to the SSRF gate).
 *  - `$started` / `$pending` — the async leg. `defer: true` queues each
 *    completion instead of firing it inline, which is what a real network
 *    round-trip does; the test then calls {@see fire()} to simulate the event
 *    loop resolving (success, or `null` for failure) whenever it wants the
 *    cache to settle. `defer: false` completes inline — the documented test
 *    seam — and lets the whole verification pipeline be exercised end-to-end
 *    without a loop at all.
 *
 * `throwOnStart` models a fetcher that BREAKS its exactly-once contract by
 * throwing; the middleware must fail closed AND not strand the URL in
 * permanent deferral.
 */
final class AsyncRecordingCertChainFetcher implements CertChainFetcherInterface, AsyncCertChainFetcherInterface
{
    /** @var list<string> Every URL passed to the SYNC {@see fetch()} — must stay empty on the async path. */
    public array $calls = [];

    /** @var list<string> Every URL passed to {@see startFetch()}, in order. */
    public array $started = [];

    /** @var array<int, callable(string|null):void|null> Queued completions (defer mode), in start order; nulled once fired. */
    public array $pending = [];

    /** @var Throwable|null When set, startFetch() throws it (a contract break). */
    public ?Throwable $throwOnStart = null;

    /**
     * @param string|null $pem  What every completion delivers — null simulates a fetch failure.
     * @param bool        $defer True queues the completion (in flight); false completes inline.
     */
    public function __construct(public ?string $pem = null, public bool $defer = false)
    {
    }

    #[\Override]
    public function fetch(string $url): ?string
    {
        $this->calls[] = $url;

        return $this->pem;
    }

    #[\Override]
    public function startFetch(string $url, callable $onComplete): void
    {
        if ($this->throwOnStart !== null) {
            throw $this->throwOnStart;
        }

        $this->started[] = $url;

        if ($this->defer) {
            $this->pending[] = $onComplete;

            return;
        }

        $onComplete($this->pem);
    }

    /**
     * Resolve queued completion `$index` with `$pem` (null = the fetch failed).
     */
    public function fire(int $index, ?string $pem): void
    {
        if (!isset($this->pending[$index])) {
            throw new \LogicException("no queued completion at index $index");
        }

        $completion = $this->pending[$index];
        if (!is_callable($completion)) {
            throw new \LogicException("queued completion $index was already fired");
        }

        $this->pending[$index] = null;
        $completion($pem);
    }

    public function startCount(): int
    {
        return count($this->started);
    }
}
