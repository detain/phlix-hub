<?php

/**
 * Phlix hub component: RateLimit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\RateLimit;

/**
 * A TTL-windowed attempt counter / rate limiter keyed by an arbitrary
 * string (e.g. a client IP, a user id, or a composite `ip:action` key).
 *
 * The contract is deliberately backend-agnostic: the Phase-0 default
 * binding is the worker-local in-memory {@see RateLimiter}, but a
 * cluster-safe implementation (a shared DB table or shared memory) can be
 * swapped in later (Feature #6) without touching call sites — callers
 * depend only on this interface and the {@see RateLimitState} value
 * object.
 *
 * @package Phlix\Hub\Common\RateLimit
 */
interface RateLimiterInterface
{
    /**
     * Record one attempt against `$key` and return the resulting state.
     *
     * Starting (or restarting, once a window has expired) a window resets
     * the counter to 1. The returned {@see RateLimitState::$limited} flag
     * reflects whether the count has reached/exceeded the configured
     * maximum within the active window.
     *
     * ## MUST-NOT-THROW contract (hub-tunnel-032, S-tunnel-042)
     *
     * This method NEVER throws. An implementation contains its own backend
     * failures (a throwing clock, a dead DB pool, an external cache
     * exploding mid-probe) INTERNALLY: it names the degraded posture on
     * the log with one error line and returns the fail-open state — an
     * empty, unlimited bucket (`count 0`, `remaining = max`, `resetAt 0`,
     * `limited false`) — so the caller proceeds UNTHROTTLED. The posture
     * is a recorded decision, not an accident: these buckets are cost
     * caps, not authz, and fail-closed would turn a limiter outage into a
     * total denial of the very surface the limiter guards — the same law
     * the :8802-:8805 gates already state for a limiter that is
     * UNRESOLVABLE, made true here for a limiter that THROWS. Callers may
     * therefore invoke hit() BARE; no local try/catch is required to rely
     * on it.
     *
     * @param string $key opaque bucket key
     */
    public function hit(string $key): RateLimitState;

    /**
     * Clear any recorded attempts for `$key` (e.g. after a successful
     * login). A subsequent {@see peek()} reports an empty bucket.
     *
     * @param string $key opaque bucket key
     */
    public function reset(string $key): void;

    /**
     * Inspect the current state for `$key` WITHOUT recording an attempt.
     *
     * Returns an empty (unlimited, full-remaining) state when no window is
     * active for the key.
     *
     * @param string $key opaque bucket key
     */
    public function peek(string $key): RateLimitState;
}
