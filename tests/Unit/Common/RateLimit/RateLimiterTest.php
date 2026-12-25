<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\RateLimit;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimitState;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Unit tests for {@see RateLimiter}.
 *
 * Exercises the three behaviours that matter for finding B1: TTL window
 * expiry (a stale window restarts rather than accumulating forever),
 * cap-bounded active eviction (the map never grows past the configured
 * ceiling, fixing the unbounded-static-map leak), and {@see RateLimiter::reset()}.
 * Time is driven by an injected clock so windows advance deterministically
 * with no real sleeps. The at-cap eviction policy itself — reclaim the
 * expired head run first, then drop the LEAST-RECENTLY-HIT live bucket,
 * never the soonest-resetting one — is pinned by phlix-hub-edge-010/028.
 */
final class RateLimiterTest extends TestCase
{
    use LoggerFactoryIsolation;

    public function testHitIncrementsAndTripsLimitWithinWindow(): void
    {
        $now = 1_000;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 3, cap: 10, clock: static fn (): int => $now);

        $first = $limiter->hit('ip-1');
        self::assertSame(1, $first->count);
        self::assertSame(2, $first->remaining);
        self::assertFalse($first->limited);
        self::assertSame(3, $first->limit);
        self::assertSame(1_100, $first->resetAt);

        $limiter->hit('ip-1');
        $third = $limiter->hit('ip-1');
        self::assertSame(3, $third->count);
        self::assertSame(0, $third->remaining);
        self::assertTrue($third->limited, 'Reaching maxAttempts must trip the limit.');

        // Further hits stay limited and remaining clamps at 0.
        $fourth = $limiter->hit('ip-1');
        self::assertSame(4, $fourth->count);
        self::assertSame(0, $fourth->remaining);
        self::assertTrue($fourth->limited);
    }

    public function testDistinctKeysHaveIndependentBuckets(): void
    {
        $now = 500;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 2, cap: 10, clock: static fn (): int => $now);

        $limiter->hit('ip-a');
        $limiter->hit('ip-a');
        $a = $limiter->peek('ip-a');
        $b = $limiter->peek('ip-b');

        self::assertTrue($a->limited);
        self::assertFalse($b->limited);
        self::assertSame(0, $b->count);
    }

    public function testWindowExpiryRestartsTheCounter(): void
    {
        $now = 0;
        // Clock advances by reference so we can step time forward.
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $limiter = new RateLimiter(windowSeconds: 60, maxAttempts: 2, cap: 10, clock: $clock);

        $now = 100;
        $limiter->hit('ip-1');
        $limiter->hit('ip-1');
        self::assertTrue($limiter->peek('ip-1')->limited, 'Two hits should trip a max of 2.');

        // Advance past the window (reset_at = 100 + 60 = 160).
        $now = 161;
        $afterExpiry = $limiter->peek('ip-1');
        self::assertFalse($afterExpiry->limited, 'Expired window must report unlimited.');
        self::assertSame(0, $afterExpiry->count);

        // A hit after expiry starts a brand-new window at count 1.
        $fresh = $limiter->hit('ip-1');
        self::assertSame(1, $fresh->count);
        self::assertFalse($fresh->limited);
        self::assertSame(161 + 60, $fresh->resetAt);
    }

    public function testCapBoundsTheMapWithActiveEviction(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $cap = 5;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 10, cap: $cap, clock: $clock);

        // Insert well past the cap; the map must never exceed it.
        $now = 1_000;
        for ($i = 0; $i < 50; $i++) {
            $limiter->hit('key-' . $i);
            self::assertLessThanOrEqual($cap, $limiter->size(), 'Map must stay bounded by the cap.');
        }

        self::assertSame($cap, $limiter->size());
    }

    public function testExpiredEntriesAreReclaimedBeforeEvictingLiveOnes(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $cap = 3;
        $limiter = new RateLimiter(windowSeconds: 10, maxAttempts: 5, cap: $cap, clock: $clock);

        // Fill the map at t=100 (these windows reset at 110).
        $now = 100;
        $limiter->hit('old-1');
        $limiter->hit('old-2');
        $limiter->hit('old-3');
        self::assertSame($cap, $limiter->size());

        // Advance past their windows so they are all expired, then insert a
        // new key: the sweep should reclaim the expired ones, NOT evict a
        // live entry, and the new key is present.
        $now = 200;
        $limiter->hit('new-1');
        self::assertLessThanOrEqual($cap, $limiter->size());
        self::assertSame(1, $limiter->peek('new-1')->count);
        self::assertFalse($limiter->peek('old-1')->limited);
    }

    public function testResetClearsBucket(): void
    {
        $now = 42;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 2, cap: 10, clock: static fn (): int => $now);

        $limiter->hit('ip-1');
        $limiter->hit('ip-1');
        self::assertTrue($limiter->peek('ip-1')->limited);

        $limiter->reset('ip-1');

        $state = $limiter->peek('ip-1');
        self::assertSame(0, $state->count);
        self::assertFalse($state->limited);
        self::assertSame(0, $limiter->size());

        // Resetting an unknown key is a no-op.
        $limiter->reset('never-seen');
        self::assertSame(0, $limiter->size());
    }

    public function testPeekDoesNotRecordAnAttempt(): void
    {
        $now = 7;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 3, cap: 10, clock: static fn (): int => $now);

        $limiter->peek('ip-1');
        $limiter->peek('ip-1');
        self::assertSame(0, $limiter->size(), 'peek() must not create a bucket.');

        $state = $limiter->hit('ip-1');
        self::assertSame(1, $state->count, 'First hit after peeks must be count 1.');
    }

    public function testRetryAfterReportsSecondsUntilReset(): void
    {
        $state = new RateLimitState(count: 5, remaining: 0, resetAt: 1_160, limited: true, limit: 5);

        self::assertSame(60, $state->retryAfter(1_100));
        self::assertSame(0, $state->retryAfter(1_160));
        self::assertSame(0, $state->retryAfter(2_000), 'retryAfter must never be negative.');
    }

    public function testNonPositiveConstructorArgsAreClampedToSaneMinimums(): void
    {
        $now = 0;
        $limiter = new RateLimiter(windowSeconds: 0, maxAttempts: 0, cap: 0, clock: static fn (): int => $now);

        $state = $limiter->hit('ip-1');
        // max clamps to >=1, so the very first hit is already limited.
        self::assertTrue($state->limited);
        self::assertSame(1, $limiter->size());
    }

    public function testAtCapEvictionIsLruByLastHitNotSoonestReset(): void
    {
        $now = 1_000;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 10, cap: 3, clock: $clock);

        $limiter->hit('victim');
        $now = 1_001;
        $limiter->hit('stale');
        $now = 1_002;
        $limiter->hit('mid');
        // Re-hit the victim: it now carries the freshest last-hit but still
        // the SOONEST reset — the two policies disagree on who must die.
        $now = 1_050;
        $limiter->hit('victim');
        $now = 1_060;
        $limiter->hit('new');

        self::assertSame(3, $limiter->size());
        self::assertSame(
            2,
            $limiter->peek('victim')->count,
            'LRU eviction must spare the freshest last-hit bucket even when its reset is soonest.'
        );
        self::assertSame(1_100, $limiter->peek('victim')->resetAt);
        self::assertSame(
            0,
            $limiter->peek('stale')->count,
            'The least-recently-hit live bucket is the eviction victim, not the soonest-resetting one.'
        );
        self::assertSame(1, $limiter->peek('mid')->count);
        self::assertSame(1, $limiter->peek('new')->count);
    }

    public function testFreshKeyFloodPreservesNearlyElapsedVictimBucket(): void
    {
        $now = 1_000;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $cap = 8;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 100, cap: $cap, clock: $clock);

        // A bucket throttled early: its window (reset 1_100) is the SOONEST
        // in the map — the soonest-reset policy evicted exactly this kind of
        // nearly-elapsed victim whenever an attacker pushed fresh keys.
        $limiter->hit('victim');
        for ($f = 1; $f <= 6; $f++) {
            $now = 1_000 + $f;
            $limiter->hit('filler-' . $f);
        }
        $now = 1_090;
        $limiter->hit('victim');

        // Flood round: the throttled client keeps retrying while 16 fresh
        // keys arrive under it. A retried victim must never be the victim.
        for ($i = 1; $i <= 16; $i++) {
            $now = 1_095;
            $limiter->hit('victim');
            $limiter->hit('flood-' . $i);
        }

        $survivor = $limiter->peek('victim');
        self::assertSame(18, $survivor->count, 'A retried victim bucket must not be flood-evicted.');
        self::assertSame(1_100, $survivor->resetAt, 'Its window must not restart under flood pressure.');
        self::assertSame($cap, $limiter->size());
    }

    public function testAtCapEvictionDoesNotScanTheWholeMap(): void
    {
        $now = 100;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $cap = 50;
        $limiter = new RateLimiter(windowSeconds: 1_000, maxAttempts: 100, cap: $cap, clock: $clock);

        for ($i = 0; $i < $cap; $i++) {
            $limiter->hit('k' . $i);
        }

        // Nothing expires in this window; each at-cap insert may inspect
        // exactly one head bucket (the failing sweep check), then evict
        // the LRU head in O(1). The retired arm scanned all 50 twice per
        // insert (5,000 inspections for these 50 inserts).
        $now = 200;
        for ($i = 0; $i < $cap; $i++) {
            $limiter->hit('flood-' . $i);
        }

        self::assertSame(
            $cap,
            $limiter->evictionBucketsInspected(),
            'One failing head-check per at-cap insert, never a full scan.'
        );
        self::assertSame($cap, $limiter->size());
    }

    public function testRolledWindowReinsertsAtTailSoSweepStaysExhaustive(): void
    {
        $now = 1_000;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $limiter = new RateLimiter(windowSeconds: 10, maxAttempts: 5, cap: 3, clock: $clock);

        $limiter->hit('a');
        $now = 1_001;
        $limiter->hit('b');
        $now = 1_002;
        $limiter->hit('c');

        // 'a' expires and rolls to a NEW window — it must land at the tail
        // of the reset_at-ordered map, never in the head run.
        $now = 1_050;
        $limiter->hit('a');
        $now = 1_055;
        $limiter->hit('d');

        // The sweep popped the expired b and c (contiguous at the head),
        // stopped at the live rolled 'a', and needed no LRU eviction.
        self::assertSame(2, $limiter->size());
        self::assertSame(1, $limiter->peek('a')->count, 'The rolled bucket must survive at the tail.');
        self::assertSame(1_060, $limiter->peek('a')->resetAt);
        self::assertSame(0, $limiter->peek('b')->count);
        self::assertSame(0, $limiter->peek('c')->count);
        self::assertSame(1, $limiter->peek('d')->count);
        self::assertSame(3, $limiter->evictionBucketsInspected());
    }

    // ------------------------------------------- MUST-NOT-THROW contract (S-tunnel-042)

    /**
     * hub-tunnel-032, decision RECORDED: the fail-open posture is PINNED,
     * not refused. These buckets are cost caps, not authz, and a limiter
     * outage that denies the surface is the self-DoS the :8802-:8805 gates
     * already refuse for an UNRESOLVABLE limiter — the contract makes the
     * same law true for a limiter whose BACKEND throws. A throwing clock
     * (the reachable in-process throw source for this backend) must not
     * escape hit(): the caller gets the unlimited empty state and the
     * degraded posture is named on the log with one error line.
     */
    public function testHitWithThrowingClockFailsOpenNeverThrows(): void
    {
        $logger = $this->injectApplicationLogger();
        $logger->expects(self::once())
            ->method('error')
            ->with(
                self::stringContains('hit() threw — failing open (unlimited)'),
                self::callback(
                    static fn (array $ctx): bool => ($ctx['key'] ?? null) === 'ip-1'
                        && str_contains((string) ($ctx['error'] ?? ''), 'clock backend exploded')
                ),
            );

        $limiter = new RateLimiter(
            windowSeconds: 100,
            maxAttempts: 5,
            clock: static function (): int {
                throw new RuntimeException('clock backend exploded mid-probe');
            },
        );

        $state = $limiter->hit('ip-1');

        self::assertFalse($state->limited, 'a throwing backend must degrade to UNLIMITED, never to a refusal');
        self::assertSame(0, $state->count);
        self::assertSame(5, $state->remaining);
        self::assertSame(0, $state->resetAt);
        self::assertSame(5, $state->limit);
        self::assertSame(0, $limiter->size(), 'the failed hit must not record a bucket');
    }

    /**
     * The contract arm a limiter MUST keep honest: an ordinary hit before
     * and after a failed one. The failed probe must leave the bucket map
     * exactly as it found it — the next good hit starts a fresh window at
     * count 1, not a corrupted half-mutated entry — so one backend
     * explosion cannot poison later decisions.
     */
    public function testFailedHitLeavesBucketStateUncorrupted(): void
    {
        $this->injectApplicationLogger();

        $now = 1_000;
        $limiter = new RateLimiter(
            windowSeconds: 100,
            maxAttempts: 5,
            clock: static function () use (&$now): int {
                /** @var int $now */
                if ($now === 1_000) {
                    throw new RuntimeException('transient backend blip');
                }

                return $now;
            },
        );

        $degraded = $limiter->hit('ip-1');
        self::assertFalse($degraded->limited);

        $now = 1_001;
        $good = $limiter->hit('ip-1');
        self::assertSame(1, $good->count, 'the post-blip hit restarts clean: a failed probe records nothing.');
        self::assertSame(1_101, $good->resetAt);
        self::assertSame(1, $limiter->size());
    }

    /**
     * Memoise a mock into the APPLICATION channel — the one hit() degrades
     * on. The factory memoises by channel, so seeding it before the call
     * under test is enough (house idiom, FederationWorkerRateLimitTest).
     */
    private function injectApplicationLogger(): MockObject&StructuredLogger
    {
        $logger = $this->createMock(StructuredLogger::class);
        LoggerFactory::reset();

        $property = new ReflectionProperty(LoggerFactory::class, 'loggers');
        $property->setValue(null, [LogChannels::APPLICATION => $logger]);

        return $logger;
    }
}
