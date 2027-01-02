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
use Workerman\Worker;

use function count;
use function error_log;
use function hrtime;
use function intdiv;
use function is_int;
use function is_numeric;
use function max;
use function min;
use function round;
use function sprintf;

/**
 * Connection-level idle ceiling on the hub's HTTP front door (:8800).
 *
 * WHY (phlix-hub-edge-054 / S-hub-edge-36): the listener had NO ceiling on
 * how long an established connection may stay silent. `HeaderPhaseGuard`
 * (S-hub-edge-15) bounds the window from TCP-accept to the FIRST complete
 * request and is explicitly cancelled by that first dispatch — from then on
 * a connection that says nothing ever again is held open by the worker for
 * as long as the peer keeps the socket. Those sockets cost a worker slot,
 * a vendor reassembly buffer and a file descriptor each, and nothing in the
 * hub bounded their number or their age.
 *
 * WHY THE CEILING IS REPO-OWNED, NOT DELEGATED (the trap this class exists
 * to refuse): the vendored Workerman (composer.lock pins v5.2.4; the
 * constraint is `~5.1`) defines NO idle ceiling of its own — `maxIdleTime`
 * and `idleTimeout` appear ZERO times in `vendor/workerman/workerman/src`,
 * and the only `idle` matches in the whole tree are `TCP_KEEPIDLE` socket
 * options (AsyncTcpConnection.php:489, Worker.php:2528 — kernel keepalive
 * PROBES on an outbound link, gated behind `defined('TCP_KEEPIDLE')`, which
 * never close a socket) and one status-display string (Worker.php:1344).
 * `Workerman\Worker` is `#[AllowDynamicProperties]` (Worker.php:56), so
 * `$worker->maxIdleTime = 90;` compiles, runs, passes phpstan level 9 and
 * enforces NOTHING — a green-looking assignment with no sink behind it. The
 * pin in tests/Unit/Http/IdleConnectionGuardTest.php asserts the vendor
 * property still does not exist, so if a future Workerman adds a real one
 * that test reddens and the ceiling can move upstream instead of rotting
 * here.
 *
 * MECHANISM: a periodic sweep over the connections the OWNING worker process
 * accepted (`Worker::$connections`, populated by `acceptTcpConnection()` and
 * emptied by `TcpConnection::destroy()`, so the list is vendor-maintained and
 * cannot leak). A connection whose transport counters have not moved for at
 * least the ceiling is closed, with ONE WARN line naming
 * `reason=idle_ceiling`.
 *
 * ACTIVITY IS MEASURED IN BYTES, NOT IN DISPATCHED REQUESTS: the signal is
 * the vendor's `bytesRead + bytesWritten`, and a sweep that sees either
 * counter move restarts the window. This is load-bearing, not taste. An
 * `onMessage` stamp would define "idle" as "no complete REQUEST received",
 * which kills every server-pushed stream on the front door: the `GET /mcp`
 * SSE session is silent inbound for its whole life and pushes a comment
 * every `mcp_sse_keepalive_seconds`, and a relay-backed download sends for
 * minutes without the client sending a byte back. Counting BOTH directions
 * is what makes a 90 s ceiling safe on a streaming listener.
 *
 * `bytesWritten` counts bytes the socket ACCEPTED (`TcpConnection::write()`
 * / `baseWrite()` increment on `fwrite`'s return, never on a send-buffer
 * append), so a peer that stopped reading and filled the kernel buffer looks
 * idle and is reaped. That is the intended back-pressure death, not a
 * false positive: the hub has already agreed the stream is dead in the
 * water.
 *
 * GRANULARITY, stated honestly: the ceiling is enforced ON THE SWEEP, so a
 * connection is closed no earlier than `ceiling` and no later than
 * `ceiling + sweep interval` after its last byte. The first sweep that sees a
 * connection only SEEDS its window (`$prior === null` → record and move on),
 * so no connection is ever reaped on the pass that first noticed it, and the
 * window can only start at or after that pass — the policy errs late, which
 * is the false-positive-safe direction this family always picks (cf.
 * HeaderPhaseGuard's 30 s against a ≈ 9-11 s legitimate retransmit storm).
 *
 * CONTAINMENT (S312 / R3 family law, same as HeaderPhaseGuard): the sweep
 * runs inside a timer callback of the HTTP worker pool, and an exception
 * escaping a timer callback reaches Workerman's error handler, which is
 * `Worker::stopAll(250, $e)` — on this listener that is the whole API front
 * door crash-cycling once per interval. So {@see self::sweepGuarded()} is
 * what the timer holds, each close is individually wrapped, and every log
 * emission goes through {@see self::emitGuardLog()}, whose catch arm leaves
 * the repo's last-resort `error_log()` breadcrumb. A failed arm
 * ({@see self::startSweep()}) costs the ceiling, never the worker.
 *
 * REDACTION (F-4, inherited from the guard family): `remote_ip` is the only
 * peer identity logged, and the byte counters are transport fingerprints
 * (F-3), never payload.
 *
 * WIRE LAW: the guard answers NOTHING. A connection reaped here was silent —
 * there is no in-flight request to shape a reply for — so there is no body,
 * no new close codes and no envelopes. Busy clients are byte-for-byte
 * identical to pre-guard builds.
 *
 * CONFIG GATE: seconds come from `http_idle_ceiling_seconds`
 * (config/server.php, env `HUB_HTTP_IDLE_CEILING_SECONDS`), default
 * {@see self::DEFAULT_CEILING_SECONDS} (90 s — the same window the relay
 * tunnel reaper documents in {@see \Phlix\Hub\Relay\IdleReaper}, kept here so
 * one number means one thing across the hub). `0` disables the sweep (the
 * family's "`0` = off" law); a negative value is a typo, not a policy →
 * parsed to the default; non-numeric slop never reaches the comparison.
 *
 * INTERPLAY WITH THE PROXY FRONT DOOR: see the config key's comment in
 * config/server.php — it is the SSOT for the HAProxy keepalive relationship,
 * because that is where an operator tuning the knob is standing.
 */
final class IdleConnectionGuard
{
    /**
     * Default idle ceiling in seconds. Matches the relay side's documented
     * stale window ({@see \Phlix\Hub\Relay\IdleReaper::DEFAULT_STALE_THRESHOLD_SECONDS})
     * so "90 seconds of silence" means the same thing on every hub surface.
     */
    public const DEFAULT_CEILING_SECONDS = 90;

    /**
     * Ceiling between sweeps, in seconds, before the half-ceiling clamp of
     * {@see self::sweepIntervalSeconds()} applies. 15 s on a 90 s ceiling
     * bounds the overshoot at one-sixth of the window for a scan cost of
     * O(live connections) four times a minute.
     */
    public const SWEEP_INTERVAL_SECONDS = 15.0;

    /**
     * Nanoseconds per second — the monotonic clock's unit. Float because both
     * uses scale a SECOND COUNT into nanoseconds for a comparison, and psalm's
     * strict binary-operands mode wants no implicit int/float crossing there.
     */
    private const NANOS_PER_SECOND = 1_000_000_000.0;

    /**
     * Last-activity bookkeeping keyed by `TcpConnection::$id`.
     *
     * The vendor's connection id is a per-process counter that is never
     * reused (`TcpConnection::$idRecorder`, and the map is rebuilt from the
     * live connection list on every sweep anyway), which is why this class
     * needs no `spl_object_id()` identity belt and no `onClose` hook: a
     * destroyed connection simply stops appearing in the list and its entry
     * is dropped by the rebuild.
     *
     * @var array<int, array{bytes: int, at: int}> connection id => counters
     *                                             at last sight + the
     *                                             monotonic nanoseconds of
     *                                             that sight.
     */
    private static array $observed = [];

    /**
     * Test seam replacing the monotonic nanosecond clock in
     * {@see self::monotonicNanos()} with a fake. Null (the default) reads
     * hrtime(true). Pins inject an ADVANCING clock and drive the sweep by
     * hand, so the boundary between "just under the ceiling" and "past it"
     * is asserted without a single real sleep.
     *
     * @var (\Closure(): int)|null
     */
    private static ?\Closure $monotonicClockForTests = null;

    /**
     * Not instantiable — static sweep machinery armed by Application.
     */
    private function __construct()
    {
    }

    /**
     * Parse the configured ceiling into a trusted number of seconds.
     *
     * Boundary parse (config may carry env-string slop): numeric and >= 0 →
     * that many seconds; anything else (missing, non-numeric, NEGATIVE — a
     * typo, not a policy) → the default. `0` is the documented OFF switch
     * and stays 0.
     *
     * @param mixed $raw Raw config value.
     *
     * @return int Ceiling seconds; <= 0 means "ceiling disabled".
     */
    public static function resolveCeilingSeconds(mixed $raw): int
    {
        if (!is_numeric($raw)) {
            return self::DEFAULT_CEILING_SECONDS;
        }

        $seconds = (int) $raw;

        return $seconds < 0 ? self::DEFAULT_CEILING_SECONDS : $seconds;
    }

    /**
     * How often the sweep runs for a given ceiling.
     *
     * {@see self::SWEEP_INTERVAL_SECONDS} normally, clamped to half the
     * ceiling (floor 1 s) so an operator who sets a short ceiling is not
     * silently given a coarse enforcement granularity — the overshoot is
     * never more than half the window the operator asked for.
     *
     * @param int $ceilingSeconds Active ceiling (> 0; the caller checked).
     *
     * @return float Sweep interval in seconds.
     */
    public static function sweepIntervalSeconds(int $ceilingSeconds): float
    {
        $halfCeiling = (float) intdiv(max(1, $ceilingSeconds), 2);

        return min(self::SWEEP_INTERVAL_SECONDS, max(1.0, $halfCeiling));
    }

    /**
     * Arm the periodic sweep for one worker's listener.
     *
     * MUST be called from `onWorkerStart`, never from the master: the
     * connection registry it scans is per-process, so an arm in the master
     * would sweep an empty map in a process that owns no sockets (and
     * `Timer::add()` there falls back to the pcntl signal handler — see
     * {@see \Phlix\Hub\Hub\Updates\CoreUpdateCheckWorker}'s class docblock
     * for that trap). Each forked child of a `count = N` HTTP pool arms its
     * own sweep and sees only its own accepted connections.
     *
     * @param Worker $worker        The worker whose connections are scanned.
     * @param int    $ceilingSeconds Resolved ceiling; <= 0 arms nothing.
     * @param string $listener      Human-stable surface label for the WARN
     *                              line (e.g. "http :8800").
     *
     * @return int|null Timer id of the armed sweep, or null when the ceiling
     *                  is off or the arm failed (the arm failure is logged,
     *                  never swallowed).
     */
    public static function startSweep(Worker $worker, int $ceilingSeconds, string $listener): ?int
    {
        if ($ceilingSeconds <= 0) {
            return null;
        }

        $intervalSeconds = self::sweepIntervalSeconds($ceilingSeconds);

        try {
            /** @var int $timerId */
            $timerId = Timer::add(
                $intervalSeconds,
                static function () use ($worker, $ceilingSeconds, $listener): void {
                    self::sweepGuarded($worker, $ceilingSeconds, $listener);
                },
            );
        } catch (Throwable $e) {
            // Contained: a throw here escapes through onWorkerStart and kills
            // the child at boot, which is a worse outcome than no ceiling.
            self::emitGuardLog(
                static function () use ($e, $listener): void {
                    LoggerFactory::get(LogChannels::HTTP)->error(
                        'Http: idle-ceiling sweep unavailable (timer arm failed)',
                        ['listener' => $listener, 'error' => $e->getMessage()],
                    );
                },
                'idle-ceiling arm-failed error',
            );

            return null;
        }

        self::emitGuardLog(
            static function () use ($intervalSeconds, $ceilingSeconds, $listener): void {
                LoggerFactory::get(LogChannels::HTTP)->debug(
                    'Http: idle-connection sweep started',
                    [
                        'listener' => $listener,
                        'interval_seconds' => $intervalSeconds,
                        'ceiling_seconds' => $ceilingSeconds,
                    ],
                );
            },
            'idle-ceiling armed debug',
        );

        return $timerId;
    }

    /**
     * Run one sweep so that NOTHING escapes to the event loop.
     *
     * This is what the timer armed by {@see self::startSweep()} actually
     * holds — see the class docblock for why the guard is not optional.
     *
     * Public so a test can invoke exactly what the timer holds without going
     * through Workerman.
     *
     * @param Worker $worker        The worker whose connections are scanned.
     * @param int    $ceilingSeconds Active ceiling (> 0).
     * @param string $listener      Surface label for the WARN line.
     *
     * @return int Number of connections reaped (0 when the sweep failed
     *             before completing; the failure is logged, never silent).
     */
    public static function sweepGuarded(Worker $worker, int $ceilingSeconds, string $listener): int
    {
        try {
            /** @psalm-suppress InternalProperty */
            return self::sweep($worker->connections, $ceilingSeconds, $listener);
        } catch (Throwable $e) {
            self::emitGuardLog(
                static function () use ($e, $listener): void {
                    LoggerFactory::get(LogChannels::HTTP)->error(
                        'Http: idle-ceiling sweep failed',
                        ['listener' => $listener, 'error' => $e->getMessage()],
                    );
                },
                'idle-ceiling sweep-failed error',
            );

            return 0;
        }
    }

    /**
     * Perform one idle sweep over a connection list.
     *
     * Split out from {@see self::sweepGuarded()} so the boundary is testable
     * against fake connections and a fake clock: the list is whatever the
     * caller's worker owns, and the bookkeeping map is rebuilt from it on
     * every pass, so an entry can never outlive its connection.
     *
     * @param iterable<array-key, mixed> $connections Live connections
     *                                                (`Worker::$connections`).
     *                                                Non-TcpConnection
     *                                                members are skipped:
     *                                                the vendor types this
     *                                                array untyped, so the
     *                                                narrow is the boundary.
     * @param int                        $ceilingSeconds Ceiling in seconds (> 0).
     * @param string                     $listener     Surface label for the WARN line.
     *
     * @return int Number of connections reaped by this pass.
     */
    public static function sweep(iterable $connections, int $ceilingSeconds, string $listener): int
    {
        $nowNanos = self::monotonicNanos();
        // Float on purpose: an absurd configured ceiling must not overflow the
        // int product into a negative number, which would reap everything.
        $ceilingNanos = (float) $ceilingSeconds * self::NANOS_PER_SECOND;
        $observed = [];
        $reaped = 0;

        foreach ($connections as $connection) {
            if (!$connection instanceof TcpConnection) {
                continue;
            }

            $connectionId = $connection->id;
            $bytes = $connection->bytesRead + $connection->bytesWritten;
            $prior = self::$observed[$connectionId] ?? null;

            if ($prior === null || $prior['bytes'] !== $bytes) {
                // First sight, or traffic since the last pass: the window
                // starts (again) here.
                $observed[$connectionId] = ['bytes' => $bytes, 'at' => $nowNanos];
                continue;
            }

            $idleNanos = $nowNanos - $prior['at'];

            if ($idleNanos < $ceilingNanos) {
                // Still inside the window — carry the ORIGINAL stamp forward,
                // or a connection would never age past the ceiling.
                $observed[$connectionId] = $prior;
                continue;
            }

            if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
                // Teardown already owns the socket: no second act, but keep
                // the stamp so a late-destroying connection stays accounted.
                $observed[$connectionId] = $prior;
                continue;
            }

            // Reaped: the entry is deliberately NOT carried into the rebuilt
            // map. The close moves the socket out of ESTABLISHED, so a peer
            // that lingers in the list until destroy() re-seeds a fresh window
            // instead of being closed (and logged) once per interval.
            $reaped++;

            self::emitGuardLog(
                static function () use (
                    $listener,
                    $connection,
                    $ceilingSeconds,
                    $prior,
                    $nowNanos,
                ): void {
                    LoggerFactory::get(LogChannels::HTTP)->warning(
                        'Http: inbound connection went silent — closing on idle ceiling',
                        [
                            'reason' => 'idle_ceiling',
                            'listener' => $listener,
                            'remote_ip' => $connection->getRemoteIp(),
                            'ceiling_seconds' => $ceilingSeconds,
                            // Difference of two readings of the SAME monotonic
                            // sample pair as the decision above, so the line
                            // reports the figure that was compared.
                            'idle_seconds' => round(
                                (float) ($nowNanos - $prior['at']) / self::NANOS_PER_SECOND,
                                3,
                            ),
                            // Transport counters (F-3 fingerprint idiom), never payload.
                            'bytes_read' => $connection->bytesRead,
                            'bytes_written' => $connection->bytesWritten,
                        ],
                    );
                },
                'idle-ceiling warning',
            );

            try {
                // Plain close(): nothing was in flight, so there is nothing to
                // answer (WIRE LAW). The vendor destroy fires the worker's own
                // onClose; the entry was already released by the rebuild.
                $connection->close();
            } catch (Throwable $e) {
                self::emitGuardLog(
                    static function () use ($e, $listener, $connection): void {
                        LoggerFactory::get(LogChannels::HTTP)->error(
                            'Http: idle-ceiling close threw',
                            [
                                'listener' => $listener,
                                'remote_ip' => $connection->getRemoteIp(),
                                'error' => $e->getMessage(),
                            ],
                        );
                    },
                    'idle-ceiling close-threw error',
                );
            }
        }

        self::$observed = $observed;

        return $reaped;
    }

    /**
     * Number of connections currently accounted by the sweep (resident-worker
     * hygiene + test visibility: this must be ~live connections, never growing).
     */
    public static function observedCount(): int
    {
        return count(self::$observed);
    }

    /**
     * Drop all bookkeeping WITHOUT touching live timers.
     *
     * Test isolation only: the map is process-global static state. Also
     * restores the default monotonic clock — an injected seam must never leak
     * across tests.
     *
     * @return void
     */
    public static function resetForTests(): void
    {
        self::$observed = [];
        self::$monotonicClockForTests = null;
    }

    /**
     * Inject a fake monotonic clock (callable(): int nanoseconds, since-boot
     * domain) or pass null to restore the hrtime() default. Mirrors the
     * pinnable-seam precedent of {@see HeaderPhaseGuard::setMonotonicClockForTests()}
     * — the sweep's aging is otherwise unreachable from unit tests without a
     * real 90-second sleep.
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
     * Monotonic nanoseconds (hrtime(true)), the estate idiom shared with
     * {@see HeaderPhaseGuard} and {@see \Phlix\Hub\Application::latencyNowSeconds()}.
     * Only differences of two readings are ever consumed, so the raw
     * since-boot domain is safe and an NTP step cannot warp or invert an
     * idle figure.
     *
     * @return int Nanoseconds on the monotonic clock.
     */
    private static function monotonicNanos(): int
    {
        if (self::$monotonicClockForTests !== null) {
            return (self::$monotonicClockForTests)();
        }

        $nanos = hrtime(true);
        if (!is_int($nanos)) {
            throw new RuntimeException('hrtime() is unavailable; cannot measure the hub idle ceiling.');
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
     * is never silent — both the guard event and the log-write failure are
     * recorded.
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
            error_log(sprintf('[phlix-hub] http idle guard %s log write failed (%s)', $description, $e->getMessage()));
        }
    }
}
