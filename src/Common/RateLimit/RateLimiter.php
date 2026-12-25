<?php

/**
 * Phlix hub component: RateLimit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\RateLimit;

use Closure;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Throwable;

/**
 * Worker-local, TTL-windowed rate limiter backed by a BOUNDED array with
 * active eviction.
 *
 * Each key tracks an attempt count and a window-reset timestamp. When the
 * window expires the bucket restarts; over the configured maximum the
 * bucket reports {@see RateLimitState::$limited}. The backing array is
 * capped (`$cap`, default 10k keys): inserting a brand-new key at the cap
 * first reclaims fully-expired buckets via an amortized head-sweep of the
 * reset_at-ordered map — never a full scan — and only if every bucket is
 * still live does it drop one, the LEAST-RECENTLY-HIT, never the soonest-
 * resetting (phlix-hub-edge-010/028). This is the fix for finding B1 —
 * the previous
 * `private static array $rateLimitStore` in {@see \Phlix\Hub\Auth\AuthManager}
 * grew without bound (one entry per distinct IP, never reclaimed in a
 * resident-memory worker), a slow memory leak. There is no `static`
 * state here; the map is an instance field with a hard size ceiling.
 *
 * SCOPE / CAVEAT: state is held in THIS worker process only. Under
 * `workers > 1` (or multiple boxes) each worker keeps an independent
 * count, so the effective limit is per-worker, not global. That is
 * acceptable for the single-box hub deployment. A cluster-safe backend
 * (shared DB table / shared memory) can be substituted later (Feature #6)
 * by binding a different {@see RateLimiterInterface} implementation — call
 * sites are unaffected.
 *
 * NOT thread-safe in the OS-thread sense, but Workerman + Swoole coroutine
 * workers are single-threaded per process and array mutations here contain
 * no coroutine yield points, so concurrent coroutines cannot interleave
 * mid-update.
 *
 * @package Phlix\Hub\Common\RateLimit
 */
final class RateLimiter implements RateLimiterInterface
{
    /**
     * Minor 38 — the per-worker dilution of the HTTP-side in-memory profiles
     * is DOCUMENTED-AS-SPEC (class SCOPE note; {@see DbRateLimiter} exists
     * only for login/signup), but it must never be news to an operator at the
     * moment the pool fans out. Returns the boot notice when an HTTP pool of
     * $httpWorkers > 1 arms these profiles (effective budget = max × workers),
     * and null for a single-worker pool where the local counter IS the global
     * one. Pure function: the emission point lives in Application's HTTP
     * worker setup; tests pin the law here.
     */
    public static function multiWorkerNotice(int $httpWorkers): ?string
    {
        if ($httpWorkers <= 1) {
            return null;
        }

        return '[phlix-hub] NOTE: ' . $httpWorkers . ' HTTP workers — the in-memory rate-limit '
            . 'profiles (every surface except the DB-backed login/signup) count PER WORKER, so '
            . 'their effective budget is max x ' . $httpWorkers . '. Deliberate as-spec; the four '
            . 'count=1 WebSocket surfaces (:8802-:8805) are unaffected. See README rate-limit '
            . 'section and CommonServicesProvider scope notes.';
    }

    /**
     * Bucket map keyed by the caller's opaque key, maintained in non-
     * decreasing reset_at order: fresh and rolled windows are written at
     * the tail, so fully-expired buckets always occupy the head run the
     * eviction sweep reclaims.
     *
     * @var array<array-key, array{count: int, reset_at: int}>
     */
    private array $buckets = [];

    /**
     * Recency index: the same key set as {@see $buckets}, ordered by last
     * hit (every hit unsets and re-appends the key), so the least-
     * recently-hit bucket is always the head — LRU eviction without
     * scanning.
     *
     * @var array<array-key, true>
     */
    private array $lruIndex = [];

    /**
     * Head-inspections performed by the eviction sweep across its
     * lifetime. Exposed for tests/observability; the phlix-hub-edge-010
     * pins use it to keep the retired O(cap) scans from coming back.
     */
    private int $evictionInspections = 0;

    /** Validated window length in seconds (>= 1). */
    private readonly int $windowSeconds;

    /** Validated maximum attempts per window (>= 1). */
    private readonly int $maxAttempts;

    /** Validated key-count ceiling (>= 1). */
    private readonly int $cap;

    /**
     * Monotonic-enough clock returning a unix timestamp. Injectable so
     * tests can advance time deterministically; defaults to {@see time()}.
     *
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param int                    $windowSeconds length of the counting window in seconds
     * @param int                    $maxAttempts   attempts allowed within a window before `limited`
     * @param int                    $cap           maximum number of distinct keys retained in memory
     * @param (callable(): int)|null $clock         unix-timestamp source (defaults to {@see time()})
     */
    public function __construct(
        int $windowSeconds = 900,
        int $maxAttempts = 5,
        int $cap = 10000,
        ?callable $clock = null,
    ) {
        $this->windowSeconds = $windowSeconds > 0 ? $windowSeconds : 1;
        $this->maxAttempts = $maxAttempts > 0 ? $maxAttempts : 1;
        $this->cap = $cap > 0 ? $cap : 1;

        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): int => time();
    }

    /**
     * @inheritDoc
     *
     * MUST-NOT-THROW (hub-tunnel-032): the whole body is contained. The
     * only throw sources here are the injected clock and an unforeseen
     * array failure; either way one named error line records the degraded
     * posture and the caller receives the fail-open empty state —
     * unthrottled, per the interface contract.
     */
    #[\Override]
    public function hit(string $key): RateLimitState
    {
        try {
            $now = ($this->clock)();

            $bucket = $this->buckets[$key] ?? null;
            if ($bucket === null || $bucket['reset_at'] <= $now) {
                // Fresh window. Make room before inserting a brand-new key.
                if ($bucket === null) {
                    $this->evictIfNeeded($now);
                } else {
                    // Rolling an expired bucket: drop the stale slot first so
                    // the re-write lands at the tail and the map keeps its
                    // reset_at ordering. The key already holds its slot, so no
                    // eviction is needed.
                    unset($this->buckets[$key]);
                }
                $bucket = ['count' => 1, 'reset_at' => $now + $this->windowSeconds];
            } else {
                $bucket['count']++;
            }

            $this->buckets[$key] = $bucket;

            // Recency bump: re-append keeps the LRU index in last-hit order.
            unset($this->lruIndex[$key]);
            $this->lruIndex[$key] = true;

            return $this->stateFor($bucket);
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'RateLimiter: hit() threw — failing open (unlimited)',
                ['key' => $key, 'error' => $e->getMessage()],
            );

            return $this->emptyState();
        }
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function reset(string $key): void
    {
        unset($this->buckets[$key], $this->lruIndex[$key]);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function peek(string $key): RateLimitState
    {
        $now = ($this->clock)();
        $bucket = $this->buckets[$key] ?? null;

        if ($bucket === null || $bucket['reset_at'] <= $now) {
            return $this->emptyState();
        }

        return $this->stateFor($bucket);
    }

    /**
     * Number of buckets currently retained. Exposed for tests/observability;
     * never exceeds the configured cap.
     */
    public function size(): int
    {
        return count($this->buckets);
    }

    /**
     * Head-inspections the amortized expired sweep has performed across its
     * lifetime. The retired eviction arm scanned every bucket twice per
     * at-cap insert (phlix-hub-edge-010); tests pin this seam to keep the
     * scan cost amortized rather than per-insert.
     */
    public function evictionBucketsInspected(): int
    {
        return $this->evictionInspections;
    }

    /**
     * Build a state snapshot from a live bucket.
     *
     * @param array{count: int, reset_at: int} $bucket
     */
    private function stateFor(array $bucket): RateLimitState
    {
        $count = $bucket['count'];
        $remaining = $this->maxAttempts - $count;

        return new RateLimitState(
            count: $count,
            remaining: $remaining > 0 ? $remaining : 0,
            resetAt: $bucket['reset_at'],
            limited: $count >= $this->maxAttempts,
            limit: $this->maxAttempts,
        );
    }

    /**
     * The empty (unlimited, full-remaining) state: what {@see peek()}
     * reports for an absent/expired window, and what {@see hit()} returns
     * when its own backend threw — the fail-open degradation arm of the
     * MUST-NOT-THROW contract (hub-tunnel-032, S-tunnel-042).
     */
    private function emptyState(): RateLimitState
    {
        return new RateLimitState(
            count: 0,
            remaining: $this->maxAttempts,
            resetAt: 0,
            limited: false,
            limit: $this->maxAttempts,
        );
    }

    /**
     * Active eviction, amortized O(1): reclaim the expired head run first
     * (the map is reset_at-ordered, so fully-expired buckets sit
     * contiguous at the front and each is inspected exactly once as it
     * dies), and only if the map is STILL at the cap drop a live bucket —
     * the least-recently-hit one, read off the recency index head. The
     * choice is never by soonest reset: under a fresh-key flood an
     * actively-used victim bucket survives until its own recency actually
     * lags behind the flood (phlix-hub-edge-028). Keeps the map bounded by
     * `$cap` without the retired full-map scans (phlix-hub-edge-010).
     *
     * Assumes a non-decreasing clock, as the window semantics themselves
     * already do; a clock that jumps backwards costs reclamation rounds,
     * never correctness.
     */
    private function evictIfNeeded(int $now): void
    {
        if (count($this->buckets) < $this->cap) {
            return;
        }

        // Expired-first: peel the head run of dead windows. One failing
        // head check per at-cap insert; every pop reclaims a slot.
        while (($expired = array_key_first($this->buckets)) !== null) {
            $this->evictionInspections++;
            if ($this->buckets[$expired]['reset_at'] > $now) {
                break;
            }
            unset($this->buckets[$expired], $this->lruIndex[$expired]);
        }

        // Still at the cap of live buckets: drop the LRU head. Both
        // indexes share one key set, so the recency head names a bucket.
        while (count($this->buckets) >= $this->cap) {
            $lruKey = array_key_first($this->lruIndex);
            if ($lruKey === null) {
                break;
            }
            unset($this->buckets[$lruKey], $this->lruIndex[$lruKey]);
        }
    }
}
