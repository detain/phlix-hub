<?php

/**
 * Phlix hub component: Time.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Time;

use RuntimeException;

use function hrtime;
use function is_int;
use function microtime;

/**
 * The hub's process-shared monotonic interval clock (S-tunnel-13).
 *
 * {@see now()} returns current time in SECONDS, expressed in the epoch domain
 * but advancing ONLY with the nanosecond monotonic clock: the world time is
 * captured once per process (wall anchor against hrtime at the same instant)
 * and every later read extrapolates from that anchor via the monotonic delta,
 * so a reading can never step backward.
 *
 * Why not raw wall reads for interval accounting: an NTP step BACKWARD froze
 * relay interval math silently — a TokenBucket refills ONLY when the clock
 * advances past its last update (refill() no-ops on $now <= $updatedAt), and
 * the proxy stream sweep's age comparisons misread live streams as stale (or
 * stale ones as fresh); a step FORWARD gifted burst tokens the caller never
 * earned and skewed time-to-first-byte samples negative.
 *
 * Why not raw hrtime()/1e9: production buckets
 * (TokenBucket::fromThrottleBps, ClientConnection) carry epoch-domain
 * updatedAt values (~1.7e9). A since-boot reading is permanently BELOW that
 * anchor — the step-backward stall, forever. The anchored form keeps every
 * read epoch-comparable while advancing only with the monotonic clock.
 *
 * One anchor for the WHOLE process: every interval consumer in the relay
 * stack reads this single clock, so bucket seeding, drain checks, staleness
 * stamps and the sweep never disagree across anchors. Mirrors the shape of
 * ConnectionResponseSink::monotonicEpochClock() (S-hub-edge-07), which keeps
 * its own private copy for the sink's injectable-clock contract.
 */
final class MonotonicClock
{
    /**
     * Process-wide hrtime anchor (nanoseconds), captured on first read.
     */
    private static ?int $anchorNanos = null;

    /**
     * Process-wide world anchor in seconds, captured with $anchorNanos.
     */
    private static ?float $anchorSeconds = null;

    /**
     * Current time in seconds: epoch-comparable and monotonic.
     *
     * @return float Seconds since the Unix epoch, advanced by the monotonic clock only.
     */
    public static function now(): float
    {
        if (self::$anchorNanos === null || self::$anchorSeconds === null) {
            $nanos = hrtime(true);
            if (! is_int($nanos)) {
                throw new RuntimeException('hrtime() is unavailable; cannot anchor the hub monotonic clock.');
            }
            // Legit wall-clock: read exactly once per process to anchor the
            // clock in the epoch domain; later reads never consult it again.
            self::$anchorNanos = $nanos;
            self::$anchorSeconds = microtime(true);
        }

        $nanos = hrtime(true);
        if (! is_int($nanos)) {
            throw new RuntimeException('hrtime() is unavailable; cannot read the hub monotonic clock.');
        }

        return self::$anchorSeconds + ((float) ($nanos - self::$anchorNanos) / 1_000_000_000.0);
    }
}
