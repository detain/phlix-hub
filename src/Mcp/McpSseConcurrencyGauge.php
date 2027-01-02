<?php

/**
 * Phlix hub component: Mcp.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Mcp;

use function array_sum;
use function max;

/**
 * Per-token concurrency gauge for live `GET /mcp` SSE streams (S-identity-008,
 * finding hub-identity-008).
 *
 * ## The hole this closes
 *
 * {@see McpSseStream}'s lifetime ceiling bounds how LONG one stream may live —
 * up to {@see McpSseStream::DEFAULT_MAX_SECONDS} — but nothing bounded how MANY
 * streams a single PAT could hold open AT ONCE. Each admitted stream is a
 * resident socket, two event-loop timers and a closure set inside a worker that
 * never restarts, so one token could park hundreds of live streams on one
 * worker and keep them there for the whole ceiling. A ceiling on duration is
 * not a ceiling on concurrency; this is the concurrency half.
 *
 * ## Why a plain in-memory counter, and why per worker
 *
 * The counter lives on ONE instance shared by every request in a Workerman
 * worker — the same resident-memory posture {@see McpSseStream} itself
 * documents (one controller, one stream, one gauge per worker process). It is
 * deliberately NOT a DB-backed `DbRateLimiter` leg, and the reason is the
 * decrement: a slot frees in a connection-close callback, where the only
 * acceptable failure mode is no failure at all. A DB write on every close turns
 * teardown into a network round trip that can block or throw exactly when the
 * socket is already gone. Admission is the mirror image: it must be synchronous
 * and cheap because it runs before the head is written, on the request path.
 *
 * Scope honesty, stated rather than assumed: with N workers the estate-wide
 * bound for one token is cap × N, not cap. That is the containment the finding
 * asks for — a flood can no longer multiply without bound on any single worker
 * — and a global cross-worker quota would need shared state on both the admit
 * and the close path, i.e. the DB round trips this class exists to avoid.
 *
 * ## Keying and release law
 *
 * Keyed by {@see McpToken::$id}, not by user id: the finding is a per-token
 * capability, and a user who mints two tokens gets two budgets BY DESIGN —
 * counting per user instead would silently change what a second token means,
 * which is an owner dial, not a fix-lane decision.
 *
 * Every admitted stream owns exactly one release. {@see releaseOnce()} hands
 * out the guarded callable the stream carries; double-release is impossible by
 * construction there, and {@see release()} itself floors at zero so even a
 * misbehaving caller cannot inflate a token's budget above the cap by
 * over-decrementing.
 *
 * A cap of `0` is a legitimate operator setting: it refuses every new stream
 * (kill switch), which is why admission compares `>=` rather than treating a
 * non-positive cap as "unlimited".
 *
 * @package Phlix\Hub\Mcp
 * @since   S-identity-008 (per-token SSE stream concurrency cap)
 */
final class McpSseConcurrencyGauge
{
    /**
     * Streams one token may hold open at once, per worker.
     *
     * Four: an honest MCP client opens ONE server-to-client stream per session,
     * and the `retry:` hint means a reconnect can briefly overlap the stream it
     * replaces (the old socket's close is asynchronous). Four allows a few
     * concurrent sessions plus reconnect overlap on each, while a flood script
     * hits the wall after a handful of sockets instead of hundreds.
     */
    public const int DEFAULT_MAX_STREAMS_PER_TOKEN = 4;

    /** @var array<string, int> Live stream count keyed by McpToken id. */
    private array $live = [];

    /** The effective (clamped) cap per token per worker. */
    private readonly int $maxStreamsPerToken;

    /**
     * @param int $maxStreamsPerToken Cap per token per worker; `0` refuses all.
     *        A negative mis-set floors to `0` HERE rather than at each caller,
     *        so the `>=` admission law cannot be bypassed by a signed config
     *        value — same clamp-at-the-consumer posture the retention knobs in
     *        config/server.php document.
     */
    public function __construct(int $maxStreamsPerToken = self::DEFAULT_MAX_STREAMS_PER_TOKEN)
    {
        $this->maxStreamsPerToken = max(0, $maxStreamsPerToken);
    }

    /**
     * The configured cap (for refusal frames and wiring assertions).
     */
    public function maxStreamsPerToken(): int
    {
        return $this->maxStreamsPerToken;
    }

    /**
     * Reserve a slot for `$tokenId`, or refuse without reserving.
     *
     * Admission and reservation are ONE operation on purpose: a two-step
     * "check, then count" would let two requests both pass the check between
     * the reads. Within a single worker the event loop is not preemptive
     * mid-statement, but the reservation must still be the only place the
     * count grows, so the invariant `live(token) <= cap` is structural, not
     * a race outcome.
     */
    public function tryAdmit(string $tokenId): bool
    {
        $current = $this->live[$tokenId] ?? 0;
        if ($current >= $this->maxStreamsPerToken) {
            return false;
        }
        $this->live[$tokenId] = $current + 1;

        return true;
    }

    /**
     * Free one slot for `$tokenId`. Floors at zero (see the class docblock).
     */
    public function release(string $tokenId): void
    {
        $current = $this->live[$tokenId] ?? 0;
        if ($current <= 1) {
            unset($this->live[$tokenId]);

            return;
        }
        $this->live[$tokenId] = $current - 1;
    }

    /**
     * A release callable for ONE admitted stream: the first call decrements,
     * every later call is inert. The stream teardown paths (hang-up, failed
     * write, lifetime ceiling, fail-closed refusal) can each reach the callback
     * and the gauge sees exactly one decrement per admission.
     */
    public function releaseOnce(string $tokenId): callable
    {
        $done = false;

        return function () use (&$done, $tokenId): void {
            if ($done) {
                return;
            }
            $done = true;
            $this->release($tokenId);
        };
    }

    /**
     * Live streams currently held for one token.
     */
    public function liveStreams(string $tokenId): int
    {
        return $this->live[$tokenId] ?? 0;
    }

    /**
     * Live streams across every token — the boundedness number the flood
     * assertion reads.
     */
    public function totalLiveStreams(): int
    {
        return array_sum($this->live);
    }
}
