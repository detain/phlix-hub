<?php

/**
 * Phlix hub component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use RuntimeException;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

use function count;
use function error_log;
use function hrtime;
use function is_int;
use function is_numeric;
use function round;
use function spl_object_id;
use function sprintf;

/**
 * Repo-owned deadline between TCP-accept and the first complete HTTP request.
 *
 * WHY (phlix-hub-edge-017): the HTTP worker's `onConnect` pinned only the
 * declared 1 MiB body cap (M-HUB-30) — a SIZE bound. Nothing bounded TIME:
 * a client that accepts the socket and trickles request bytes (the classic
 * slow-loris) or simply falls silent after connect held a worker connection
 * slot and the vendor's per-connection reassembly buffer open indefinitely.
 * The governed WS trio got its deadline from the handshake-guard family
 * ({@see \Phlix\Hub\Relay\InboundHandshakeGuard}, HOST-3); the HTTP surface
 * — the SPA/API front door — had none. Silent sockets are how the incident
 * program lost hours; the hub must not keep them.
 *
 * MECHANISM: an `onConnect` decorator. {@see self::compose()} keeps the
 * surface's declared inbound-cap handler (the inner closure it wraps is the
 * M-HUB-30 `maxPackageSize` pin, kept visibly at the assignment site) and
 * additionally arms a ONE-SHOT deadline timer per accepted connection. The
 * window covers the whole receive phase until first dispatch: the vendored
 * `http://` protocol fires `onMessage` only once a complete request
 * (headers + body within the cap) has materialized, so `Application`'s
 * HTTP `onMessage` cancels the deadline as its first statement, and the
 * worker's `onClose` cancels it too (belt: the map must not outlive the
 * connection — `spl_object_id()` is reused after destroy, so a stale entry
 * could silently disarm a NEW connection's deadline; the timer-id identity
 * check inside the armed callback is the second belt).
 *
 * DISCLOSED BOUNDARY: the deadline is per-connection from accept to FIRST
 * dispatched request; it is not re-armed per keep-alive request. Idle time
 * between two complete requests on a healthy keep-alive connection is a
 * legitimate state (HAProxy fronts this hub with keepalive pools) and must
 * NOT be killed by a header-phase policy. A trickle-attacker is bounded at
 * one window per connection: it can reconnect, but no single connection —
 * and no reassembly buffer — survives the window without landing a full
 * request, which is exactly the "held indefinitely" class this finding
 * names. A completed-then-trickled follow-up request on the same pooled
 * connection is out of policy scope BY DESIGN (it is a connection that
 * already proved it can speak HTTP; killing HAProxy pools is not the cure).
 *
 * When the deadline fires on a still-incomplete socket: ONE WARN line on the
 * http channel (`reason=header_phase_timeout`, plus `listener`,
 * `remote_ip`, `timeout_seconds`, `elapsed_seconds`, `bytes_read`,
 * `bytes_written`) and a plain `$connection->close()`.
 *
 * MEASUREMENT (phlix-hub-edge-032): the window is measured MONOTONICALLY —
 * `armedAt` is an hrtime(true) nanosecond sample taken at arm and
 * `elapsed_seconds` is the difference of two such samples, so an NTP step
 * between accept and expiry can neither warp nor invert the figure the
 * incident log carries. The two readings are only ever differenced against
 * EACH OTHER (never against a TokenBucket or a persisted stamp), which is
 * what makes the raw since-boot domain safe here — the estate idiom of
 * {@see \Phlix\Hub\Application::latencyNowSeconds()}, ViteAssets and
 * HookDelivery.
 *
 * Redaction law (F-4, inherited from the guard family): `remote_ip` is the
 * only peer identity
 * logged and NO payload bytes are ever logged — an incomplete head is
 * untrusted input; the transport byte counters are the F-3 fingerprint
 * idiom (bytes_read in the hundreds with bytes_written 0 IS the slow-loris
 * signature), not payload. The close destroys the socket, which fires the
 * worker's own `onClose` — the cancel belt releases the slot regardless of
 * which teardown loses the race.
 *
 * LOG SAFETY (phlix-hub-tunnel-037, family law): `fire()` runs inside a
 * timer callback of the HTTP worker pool. A log write that throws there
 * would either consume the armed slot without closing the socket or crash
 * the whole worker — both defeat the guard. The warning (and the close-threw
 * breadcrumb) are emitted through {@see self::emitGuardLog()}, whose catch
 * arm falls back to `error_log()` (the repo's last-resort idiom), so the
 * close always proceeds.
 *
 * WIRE LAW: the guard answers NOTHING — a socket refused here never
 * completed a request the hub agreed to serve, so there is no response to
 * shape: no body, no new close codes, no envelopes. Successful clients are
 * byte-for-byte identical to pre-guard builds: their timer is cancelled
 * before the handler does anything (and before the body-cap 413, which
 * remains the dispatch boundary's own refusal).
 *
 * CONFIG GATE: seconds come from `http_header_timeout_seconds`
 * (config/server.php, env `HUB_HTTP_HEADER_TIMEOUT_SECONDS`), default 30 s,
 * chosen with the same math as the WS family: the worst LEGITIMATE class is
 * a retransmit storm (initial-SYN loss, Linux RTO 1 s doubling — ≈ 9-11 s
 * before a complete head can land at cellular RTTs, REVIEW-HUB-GUARD §5),
 * while a healthy complete request lands <1 s; the stall class defended
 * against here holds sockets for MINUTES to indefinitely. `0` disables the
 * deadline (the family's "`0` = off" law); a negative value is a typo, not
 * a policy → parsed to the default.
 */
final class HeaderPhaseGuard
{
    /**
     * Default header-phase deadline in seconds. Healthy accept → complete
     * request lands <1 s; the worst LEGITIMATE class (retransmit storm)
     * reaches ≈ 9-11 s (REVIEW-HUB-GUARD §5 math), so the bound sits at
     * 30 s with the WS family: it erases the false-positive class entirely
     * while the defended trickle/stall class holds sockets for MINUTES,
     * making the slack near-free detection cost.
     */
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    /**
     * Armed deadlines keyed by `spl_object_id(TcpConnection)`.
     *
     * @var array<int, int> connection id => one-shot timer id. 0 IS a valid
     *                        id (Events\Event can allocate its first id as 0;
     *                        StreamSelect/Ev/Swoole start at 1), so ids are
     *                        handled by identity, never by truthiness —
     *                        existence is slot null/absence, acting is
     *                        $held === $timerId.
     */
    private static array $armed = [];

    /**
     * phlix-hub-edge-032: test seam replacing the monotonic nanosecond clock
     * in {@see self::monotonicNanos()} with a fake. Null (the default) reads
     * hrtime(true). Pins inject an ADVANCING clock and assert the emitted
     * `elapsed_seconds` is the seam's difference, not a wall-clock read.
     *
     * @var (\Closure(): int)|null
     */
    private static ?\Closure $monotonicClockForTests = null;

    /**
     * Not instantiable — static composition helper only.
     */
    private function __construct()
    {
    }

    /**
     * Parse the configured timeout into a trusted deadline in seconds.
     *
     * Boundary parse (config may carry env-string slop): numeric and >= 0 →
     * that many seconds; anything else (missing, non-numeric, NEGATIVE — a
     * typo, not a policy) → the default. `0` is the documented OFF switch
     * and stays 0.
     *
     * @param mixed $raw Raw config value.
     *
     * @return float Deadline seconds; <= 0 means "guard disabled".
     */
    public static function resolveTimeoutSeconds(mixed $raw): float
    {
        if (!is_numeric($raw)) {
            return self::DEFAULT_TIMEOUT_SECONDS;
        }

        $seconds = (float) $raw;

        return $seconds < 0.0 ? self::DEFAULT_TIMEOUT_SECONDS : $seconds;
    }

    /**
     * Build the `onConnect` handler: run $inner, then arm the deadline.
     *
     * @param callable(TcpConnection): void $inner The surface's existing
     *                                             TCP-accept handler — by
     *                                             law the declared M-HUB-30
     *                                             `maxPackageSize` pin,
     *                                             kept visibly at the
     *                                             assignment site.
     * @param float                         $timeoutSeconds Parsed deadline;
     *                                             <= 0 arms nothing (guard
     *                                             disabled — inner still
     *                                             runs, wire behavior
     *                                             identical to pre-guard
     *                                             builds).
     * @param string                        $listener Human-stable surface
     *                                             label for the WARN line
     *                                             (e.g. "http :8000").
     *
     * @return callable(TcpConnection): void
     */
    public static function compose(callable $inner, float $timeoutSeconds, string $listener): callable
    {
        return static function (TcpConnection $connection) use ($inner, $timeoutSeconds, $listener): void {
            $inner($connection);

            if ($timeoutSeconds <= 0.0) {
                return;
            }

            self::arm($connection, $timeoutSeconds, $listener);
        };
    }

    /**
     * Cancel this connection's deadline (request dispatched, or socket closed).
     *
     * Idempotent: an un-armed or already-cancelled connection is a no-op.
     *
     * @param TcpConnection $connection The dispatched/closed connection.
     *
     * @return void
     */
    public static function cancel(TcpConnection $connection): void
    {
        $connectionId = spl_object_id($connection);
        if (!isset(self::$armed[$connectionId])) {
            return;
        }

        $timerId = self::$armed[$connectionId];
        unset(self::$armed[$connectionId]);
        Timer::del($timerId);
    }

    /**
     * Number of currently-armed deadlines (resident-worker hygiene + test
     * visibility: this must be ~live-incomplete-connections, never growing).
     */
    public static function armedCount(): int
    {
        return count(self::$armed);
    }

    /**
     * Drop all armed bookkeeping WITHOUT touching live timers.
     *
     * Test isolation only: the map is process-global static state. Also
     * restores the default monotonic clock — an injected seam must never leak
     * across tests.
     *
     * @return void
     */
    public static function resetForTests(): void
    {
        self::$armed = [];
        self::$monotonicClockForTests = null;
    }

    /**
     * phlix-hub-edge-032: inject a fake monotonic clock (callable(): int
     * nanoseconds, since-boot domain) or pass null to restore the hrtime()
     * default. Mirrors the pinnable-seam precedent of
     * {@see \Phlix\Hub\Application::setLatencyClockForTests()} — the
     * timer-callback fire path is otherwise unreachable from unit tests.
     *
     * @param (callable(): int)|null $clock Fake clock, or null for hrtime().
     *
     * @return void
     */
    public static function setMonotonicClockForTests(?callable $clock): void
    {
        /** @var (\Closure(): int)|null $monotonicClock the seam contract documents an int clock; null restores the default */
        $monotonicClock = $clock === null ? null : \Closure::fromCallable($clock);
        self::$monotonicClockForTests = $monotonicClock;
    }

    /**
     * Arm the one-shot deadline for one accepted, not-yet-complete socket.
     *
     * Contained (R3 survivor-sweep law, family): a throw from `Timer::add()`
     * outside a running loop must never take the worker down through its
     * accept path — the connection then simply keeps yesterday's behavior
     * (held until peer/vendor teardown) and the failure is logged, never
     * silent.
     *
     * @param TcpConnection $connection Accepted connection whose request head is not complete.
     * @param float         $timeoutSeconds Deadline in seconds (> 0).
     * @param string        $listener   Surface label for the WARN line.
     *
     * @return void
     */
    private static function arm(TcpConnection $connection, float $timeoutSeconds, string $listener): void
    {
        $connectionId = spl_object_id($connection);
        $armedAt = self::monotonicNanos();

        /** @var int $timerId */
        $timerId = 0;

        try {
            // One-shot (persistent=false) → vendor routes this through the
            // event driver's delay(); Events\Event can hand back 0 as a real
            // id (StreamSelect/Ev/Swoole start at 1), hence the by-reference
            // identity capture below and the identity existence checks in
            // fire() — a timer id is never tested for truthiness.
            $expire = static function () use (
                $connection,
                $connectionId,
                $timeoutSeconds,
                $listener,
                $armedAt,
                &$timerId,
            ): void {
                self::fire($connection, $connectionId, $timeoutSeconds, $listener, $armedAt, $timerId);
            };
            $timerId = Timer::add($timeoutSeconds, $expire, [], false);
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::HTTP)->error(
                'Http: header-phase guard unavailable (timer arm failed)',
                ['listener' => $listener, 'remote_ip' => $connection->getRemoteIp(), 'error' => $e->getMessage()],
            );

            return;
        }

        self::$armed[$connectionId] = $timerId;
    }

    /**
     * Deadline expiry handler — the close-on-incomplete-head half of the guard.
     *
     * Two gates before acting: the identity gate (this callback must still
     * own the connection's armed slot — id reuse after destroy would
     * otherwise let a departed connection's timer close its replacement) and
     * the status gate (a socket already tearing down needs no second close).
     *
     * @param TcpConnection $connection The guarded connection.
     * @param int           $connectionId spl_object_id captured at arm time.
     * @param float         $timeoutSeconds Configured deadline (log context).
     * @param string        $listener   Surface label (log context).
     * @param int           $armedAt    Monotonic nanoseconds (hrtime) at arm
     *                                  (elapsed in log context).
     * @param int           $timerId    This callback's own timer id (by-ref
     *                                  from {@see self::arm()}).
     */
    private static function fire(
        TcpConnection $connection,
        int $connectionId,
        float $timeoutSeconds,
        string $listener,
        int $armedAt,
        int $timerId,
    ): void {
        // Identity gate: the vendor event drivers fire this exactly once, but
        // the map slot may since have been cancelled (dispatched/closed) or
        // re-armed by a connection whose object id was reused. Only the
        // callback still holding the slot may act.
        $held = self::$armed[$connectionId] ?? null;
        if ($held === null || $held !== $timerId) {
            return;
        }

        unset(self::$armed[$connectionId]);

        // Status gate: ESTABLISHED is the only state a silent socket can sit
        // in pre-dispatch; anything else is already teardown.
        if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
            return;
        }

        // Contained (phlix-hub-tunnel-037): this runs in a worker timer
        // callback — a throwing log write must never consume the armed
        // slot's closing action nor crash the loop; emitGuardLog's catch arm
        // leaves the last-resort error_log() breadcrumb instead.
        self::emitGuardLog(
            static function () use ($listener, $connection, $timeoutSeconds, $armedAt): void {
                LoggerFactory::get(LogChannels::HTTP)->warning(
                    'Http: inbound request never completed its head — closing on header-phase timeout',
                    [
                        'reason' => 'header_phase_timeout',
                        'listener' => $listener,
                        'remote_ip' => $connection->getRemoteIp(),
                        'timeout_seconds' => $timeoutSeconds,
                        'elapsed_seconds' => round((float) (self::monotonicNanos() - $armedAt) / 1_000_000_000.0, 3),
                        // Transport counters (F-3 fingerprint idiom), never payload.
                        'bytes_read' => $connection->bytesRead,
                        'bytes_written' => $connection->bytesWritten,
                    ],
                );
            },
            'header-phase-timeout warning',
        );

        try {
            // Plain close(): the socket never completed a request, so there
            // is nothing to answer (WIRE LAW) — no body, no envelope. The
            // vendor destroy fires the worker's onClose, whose cancel belt
            // is inert here because the slot was released above.
            $connection->close();
        } catch (Throwable $e) {
            self::emitGuardLog(
                static function () use ($e, $listener, $connection): void {
                    LoggerFactory::get(LogChannels::HTTP)->error(
                        'Http: header-phase-timeout close threw',
                        [
                            'listener' => $listener,
                            'remote_ip' => $connection->getRemoteIp(),
                            'error' => $e->getMessage(),
                        ],
                    );
                },
                'header-phase-timeout close-threw error',
            );
        }
    }

    /**
     * Monotonic nanoseconds for the deadline pair (phlix-hub-edge-032) —
     * hrtime(true), the estate idiom of Application's latency clock,
     * ViteAssets and HookDelivery. Only differences of two readings are ever
     * consumed, so the raw since-boot domain is safe; what the old wall-clock
     * pair could not promise was an NTP-step-immune `elapsed_seconds`.
     *
     * @return int Nanoseconds on the monotonic clock.
     */
    private static function monotonicNanos(): int
    {
        if (self::$monotonicClockForTests !== null) {
            return (self::$monotonicClockForTests)();
        }

        $nanos = hrtime(true);
        if (! is_int($nanos)) {
            throw new RuntimeException('hrtime() is unavailable; cannot measure the hub header-phase deadline.');
        }

        return $nanos;
    }

    /**
     * Emit one guard log line, containing a throwing logger.
     *
     * The guard's actions run inside timer callbacks of the HTTP worker pool
     * (phlix-hub-tunnel-037 family law): an exception escaping here would
     * take the process down or short-circuit the close that follows. The
     * fallback is the repo's last-resort `error_log()` idiom so the failure
     * is never silent — both the original guard event and the log-write
     * failure are recorded.
     *
     * @param callable $emit      The LoggerFactory emission to attempt.
     * @param string   $description Which guard emission this is (breadcrumb).
     *
     * @return void
     */
    private static function emitGuardLog(callable $emit, string $description): void
    {
        try {
            $emit();
        } catch (Throwable $e) {
            error_log(sprintf('[phlix-hub] http guard %s log write failed (%s)', $description, $e->getMessage()));
        }
    }
}
