<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Time\MonotonicClock;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

use function count;
use function error_log;
use function is_numeric;
use function round;
use function spl_object_id;
use function sprintf;

/**
 * Repo-owned deadline between TCP-accept and the WebSocket upgrade.
 *
 * WHY (live-host evidence, .reviews/2026-11-05/HOST-3.md Phase 3 item 5 /
 * flag H3-3): a TLS client that completes the transport handshake but never
 * sends the HTTP `Upgrade` request left the hub holding the inbound socket
 * ~indefinitely (10 min observed on :8802). FIX-HUB-RELAY-OBS established
 * there is NO repo-side timer on this path — the ~2 min cutoff the pre-fix
 * logs seemed to show belonged to the CLIENT destroying its socket, not to
 * any hub policy. Silent sockets are how the incident program lost hours;
 * the hub must not keep them.
 *
 * MECHANISM: an `onConnect` decorator. {@see self::compose()} keeps the
 * surface's declared inbound cap (the inner handler it wraps is always
 * {@see InboundPackageCap::onConnect()}) and additionally arms a ONE-SHOT
 * deadline timer per accepted connection. The deadline covers the whole
 * pre-upgrade window: TCP-accept → (TLS handshake, when `transport=ssl`) →
 * complete HTTP upgrade request → vendor `onWebSocketConnect`. Each governed
 * worker cancels the deadline as the first thing its `onWebSocketConnect`
 * does, and every worker's `onClose` cancels it too (belt: the map must not
 * outlive the connection — `spl_object_id()` is reused after destroy, so a
 * stale entry could silently disarm a NEW connection's deadline; the
 * timer-id identity check inside the armed callback is the second belt).
 *
 * When the deadline fires on a still-silent socket: ONE WARN line on the
 * relay channel (`reason=handshake_timeout` on the pre-upgrade window,
 * `reason=first_message_timeout` on the post-upgrade window below; plus
 * `remote_ip`, `listener`, `timeout_seconds`, `bytes_read`,
 * `bytes_written`) and a plain
 * `$connection->close()`. Redaction law (F-4): `remote_ip` is the only peer
 * identity logged and NO payload bytes are ever logged — on this path none
 * are trusted to exist in the first place; the transport byte counters are
 * the F-3 fingerprint idiom (ClientHello-only stalls read ~1.5k and write
 * ~0), not payload. The close destroys the socket, which fires the surface's
 * own `onClose` — so the F-3 lifecycle INFO line follows the WARN, giving
 * operators the pair (policy reason + confirmed teardown).
 *
 * WINDOW EXTENSION (phlix-hub-tunnel-011): the upgrade itself ends the
 * pre-`101` guard, and a socket that upgrades then never speaks used to sit
 * on a hub-wide connection slot forever — `IdleReaper` scans tunnels (not
 * bare connections), the `relay_connect` limiter caps rate (not count), and
 * the vendored WS transport has no ping/pong liveness. The `:8802` protocol
 * law (see {@see RelayWorker::handleHello()}) is that the first deframed
 * message is the JSON HELLO, so {@see self::armFirstMessageDeadline()}
 * re-arms the SAME one-shot machinery with reason `first_message_timeout`
 * at upgrade; `onMessage` cancels it whatever the first payload turns out to
 * be (a malformed HELLO path must not be punished twice), and the existing
 * `onClose` belt covers teardown. `:8803`/`:8804` are immune by design
 * (their authorization is checked synchronously at upgrade, so an upgraded
 * socket is already an authenticated tunnel) and never call this method.
 *
 * LOG SAFETY (phlix-hub-tunnel-037): `fire()` runs inside a timer callback
 * of a `count=1` worker. A log write that throws there would either consume
 * the armed slot without closing the socket or crash the whole worker —
 * both defeat the guard. The warning (and the close-threw breadcrumb) are
 * emitted through {@see self::emitGuardLog()}, whose catch arm falls back
 * to `error_log()` (the repo's last-resort idiom, cf.
 * `StructuredLogger::warnOnce`), so the close always proceeds.
 *
 * WIRE LAW: the guard answers NOTHING on a socket that never completed its
 * upgrade (a pre-`101` close frame would be HTTP-garbage per
 * {@see WebSocketCloseFrame} L-4), so successful clients are untouched
 * byte-for-byte: their timer is cancelled before any response is written.
 * No new close codes, no envelopes.
 *
 * CONFIG GATE: seconds come from `relay.ws_handshake_timeout_seconds`
 * (config/server.php, env `HUB_RELAY_WS_HANDSHAKE_TIMEOUT_SECONDS`), default
 * 30 s. Healthy TCP+TLS+upgrade round-trips finish <1 s in practice; the
 * worst LEGITIMATE class is a retransmit storm (initial-SYN loss, Linux RTO
 * 1 s doubling — ≈ 7 s can burn before TLS even starts, ≈ 9-11 s total at
 * cellular RTTs, REVIEW-HUB-GUARD §5), so a 10 s bound sat at the edge of
 * closing real clients. 30 s erases that false-positive class at negligible
 * detection cost: the stall class this guard defends against holds sockets
 * for MINUTES (10 min observed live). `0` disables the deadline
 * (same "`0` = off" law as `reconnect_drain_grace_seconds` beside it).
 * Federation `:8805` is governed too (HUB-S32, owner ruling 2026-11-13):
 * {@see FederationWorker} composes the guard over its {@see InboundPackageCap}
 * handler with the same deadline and env knob.
 */
final class InboundHandshakeGuard
{
    /**
     * Default pre-upgrade deadline in seconds. Healthy TCP + TLS + upgrade
     * completes <1 s; the worst LEGITIMATE class — a retransmit storm (SYN
     * loss, Linux RTO 1 s doubling) — reaches ≈ 9-11 s before the upgrade
     * lands (REVIEW-HUB-GUARD §5 math), so the bound sits at 30 s: it closes
     * the false-positive class entirely, while the defended stall class holds
     * sockets for MINUTES (10 min observed live) makes the slack near-free
     * detection cost.
     */
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    /**
     * Armed deadlines keyed by `spl_object_id(TcpConnection)`.
     *
     * @var array<int, int> connection id => one-shot timer id. 0 IS a valid
     *                        id (Events\Event can allocate its first id as 0;
     *                        Select/Ev/Swoole start at 1), so ids are handled
     *                        by identity, never by truthiness — existence is
     *                        slot null/absence, acting is $held === $timerId.
     */
    private static array $armed = [];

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
     * typo, not a policy) → the default. `0` is the documented OFF switch and
     * stays 0.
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
     *                                             law always the declared
     *                                             {@see InboundPackageCap}
     *                                             handler, kept visibly at
     *                                             each assignment site.
     * @param float                         $timeoutSeconds Parsed deadline;
     *                                             <= 0 arms nothing (guard
     *                                             disabled — inner still
     *                                             runs, wire behavior
     *                                             identical to pre-guard
     *                                             builds).
     * @param string                        $listener Human-stable surface
     *                                             label for the WARN line
     *                                             (e.g. "relay-ws :8802").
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

            self::arm($connection, $timeoutSeconds, $listener, 'handshake_timeout');
        };
    }

    /**
     * Cancel this connection's deadline (upgrade arrived, or socket closed).
     *
     * Idempotent: an un-armed or already-cancelled connection is a no-op.
     *
     * @param TcpConnection $connection The upgraded/closed connection.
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
     * Re-arm the one-shot deadline for the POST-upgrade first-message window.
     *
     * phlix-hub-tunnel-011: `onWebSocketConnect` cancels the pre-upgrade
     * deadline, leaving an upgraded-then-silent socket without any repo-side
     * teardown — it held a hub-wide connection slot indefinitely (the
     * incident class: `IdleReaper` scans tunnels, the connect limiter caps
     * rate, no vendor ping/pong). Callers invoke this at the end of their
     * upgrade handling, after every refuse branch, so rejected connections
     * never arm a second deadline; the connection's first frame (whatever
     * its fate) reaches `onMessage` where the caller cancels.
     *
     * Cancels any still-held pre-upgrade slot first (the caller's cancel
     * normally already released it — this makes the arm site self-ordering
     * regardless of call sequence), then arms with reason
     * `first_message_timeout`. `$timeoutSeconds <= 0` disables (same "`0` =
     * off" law as the pre-upgrade window: the knob is shared, one env value
     * governs both windows).
     *
     * @param TcpConnection $connection Upgraded connection awaiting its first frame.
     * @param float         $timeoutSeconds Deadline in seconds; <= 0 arms nothing.
     * @param string        $listener   Surface label for the WARN line.
     *
     * @return void
     */
    public static function armFirstMessageDeadline(
        TcpConnection $connection,
        float $timeoutSeconds,
        string $listener,
    ): void {
        self::cancel($connection);

        if ($timeoutSeconds <= 0.0) {
            return;
        }

        self::arm($connection, $timeoutSeconds, $listener, 'first_message_timeout');
    }

    /**
     * Number of currently-armed deadlines (resident-worker hygiene + test
     * visibility: this must be ~live-silent-connections, never growing).
     */
    public static function armedCount(): int
    {
        return count(self::$armed);
    }

    /**
     * Drop all armed bookkeeping WITHOUT touching live timers.
     *
     * Test isolation only (mirrors {@see RelayWorker::reset()}'s law): the
     * map is process-global static state.
     *
     * @return void
     */
    public static function resetForTests(): void
    {
        self::$armed = [];
    }

    /**
     * Arm the one-shot deadline for one accepted, not-yet-upgraded socket.
     *
     * Contained (R3 survivor-sweep law): a throw from `Timer::add()` outside
     * a running loop must never take the worker down through its accept
     * path — the connection then simply keeps yesterday's behavior (held
     * until peer/vendor teardown) and the failure is logged, never silent.
     *
     * @param TcpConnection $connection Accepted connection (no upgrade yet),
     *                                  or an upgraded one awaiting its first
     *                                  frame via {@see self::armFirstMessageDeadline()}.
     * @param float         $timeoutSeconds Deadline in seconds (> 0).
     * @param string        $listener   Surface label for the WARN line.
     * @param string        $reason     Policy reason carried in the WARN line:
     *                                  'handshake_timeout' (pre-upgrade
     *                                  window) or 'first_message_timeout'
     *                                  (post-upgrade window).
     *
     * @return void
     */
    private static function arm(
        TcpConnection $connection,
        float $timeoutSeconds,
        string $listener,
        string $reason,
    ): void {
        $connectionId = spl_object_id($connection);
        $armedAt = MonotonicClock::now();

        /** @var int $timerId */
        $timerId = 0;

        try {
            // One-shot (persistent=false) → vendor routes this through the
            // event driver's delay(); Events\Event can hand back 0 as a real
            // id (StreamSelect/Ev/Swoole start at 1), hence the by-reference
            // identity capture below and the `!== null`-style existence
            // checks everywhere — a timer id is never tested for truthiness.
            $expire = static function () use (
                $connection,
                $connectionId,
                $timeoutSeconds,
                $listener,
                $reason,
                $armedAt,
                &$timerId,
            ): void {
                self::fire($connection, $connectionId, $timeoutSeconds, $listener, $reason, $armedAt, $timerId);
            };
            $timerId = Timer::add($timeoutSeconds, $expire, [], false);
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::RELAY)->error(
                'Relay: inbound handshake guard unavailable (timer arm failed)',
                ['listener' => $listener, 'remote_ip' => $connection->getRemoteIp(), 'error' => $e->getMessage()],
            );

            return;
        }

        self::$armed[$connectionId] = $timerId;
    }

    /**
     * Deadline expiry handler — the close-on-silence half of the guard.
     *
     * Two gates before acting: the identity gate (this callback must still
     * own the connection's armed slot — id reuse after destroy would
     * otherwise let a departed connection's timer close its replacement) and
     * the status gate (a socket already tearing down needs no second close,
     * and its own onClose already logged the teardown).
     *
     * @param TcpConnection $connection The guarded connection.
     * @param int           $connectionId spl_object_id captured at arm time.
     * @param float         $timeoutSeconds Configured deadline (log context).
     * @param string        $listener   Surface label (log context).
     * @param string        $reason     'handshake_timeout' or
     *                                  'first_message_timeout' (log context).
     * @param float         $armedAt    Monotonic-clock seconds at arm (elapsed
     *                                  in log context).
     * @param int           $timerId    This callback's own timer id (by-ref
     *                                  from {@see self::arm()}).
     */
    private static function fire(
        TcpConnection $connection,
        int $connectionId,
        float $timeoutSeconds,
        string $listener,
        string $reason,
        float $armedAt,
        int $timerId,
    ): void {
        // Identity gate: the vendor event drivers fire this exactly once, but
        // the map slot may since have been cancelled (upgrade/closed) or
        // re-armed by a connection whose object id was reused. Only the
        // callback still holding the slot may act.
        $held = self::$armed[$connectionId] ?? null;
        if ($held === null || $held !== $timerId) {
            return;
        }

        unset(self::$armed[$connectionId]);

        // Status gate: ESTABLISHED is the only state a silent socket can sit
        // in pre-upgrade; anything else is already teardown.
        if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
            return;
        }

        $firstMessage = $reason === 'first_message_timeout';
        $message = $firstMessage
            ? 'Relay: upgraded connection never sent its first message — closing on first-message timeout'
            : 'Relay: inbound WS upgrade never arrived — closing on handshake timeout';

        // Contained (phlix-hub-tunnel-037): this runs in a count=1 worker's
        // timer callback — a throwing log write must never consume the armed
        // slot's closing action nor crash the loop; emitGuardLog's catch arm
        // leaves the last-resort error_log() breadcrumb instead.
        self::emitGuardLog(
            static function () use ($message, $reason, $listener, $connection, $timeoutSeconds, $armedAt): void {
                LoggerFactory::get(LogChannels::RELAY)->warning(
                    $message,
                    [
                        'reason' => $reason,
                        'listener' => $listener,
                        'remote_ip' => $connection->getRemoteIp(),
                        'timeout_seconds' => $timeoutSeconds,
                        'elapsed_seconds' => round(MonotonicClock::now() - $armedAt, 3),
                        // Transport counters (F-3 fingerprint idiom), never payload.
                        'bytes_read' => $connection->bytesRead,
                        'bytes_written' => $connection->bytesWritten,
                    ],
                );
            },
            'handshake-timeout warning',
        );

        try {
            // Plain close(): NO WS close frame is possible pre-upgrade (L-4
            // law) and the F-4 envelope family does not apply to a socket
            // that never spoke HTTP. destroy() inside the vendor close path
            // fires the surface's onClose, which logs the F-3 lifecycle line.
            $connection->close();
        } catch (Throwable $e) {
            self::emitGuardLog(
                static function () use ($e, $listener, $connection): void {
                    LoggerFactory::get(LogChannels::RELAY)->error(
                        'Relay: handshake-timeout close threw',
                        [
                            'listener' => $listener,
                            'remote_ip' => $connection->getRemoteIp(),
                            'error' => $e->getMessage(),
                        ],
                    );
                },
                'handshake-timeout close-threw error',
            );
        }
    }

    /**
     * Emit one guard log line, containing a throwing logger.
     *
     * The guard's actions run inside timer callbacks of a `count=1` worker
     * (phlix-hub-tunnel-037): an exception escaping here would take the
     * process down or short-circuit the close that follows. The fallback is
     * the repo's last-resort `error_log()` idiom (cf. StructuredLogger's
     * own failure path) so the failure is never silent — both the original
     * guard event and the log-write failure are recorded.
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
            error_log(sprintf('[phlix-hub] relay guard %s log write failed (%s)', $description, $e->getMessage()));
        }
    }
}
