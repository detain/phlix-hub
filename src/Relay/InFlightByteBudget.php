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
use Throwable;
use Workerman\Connection\TcpConnection;

use function count;
use function spl_object_id;

/**
 * Process-global aggregate in-flight byte budget for the four WebSocket
 * surfaces (:8802 relay, :8803 client-relay, :8804 SyncPlay, :8805
 * federation) — phlix-hub__tunnel::S-tunnel-043 (finding hub-tunnel-033).
 *
 * ## What "in flight" counts
 *
 * Bytes QUEUED-BUT-UNFLUSHED on the OUTBOUND side: for every registered
 * connection, `TcpConnection::getSendBufferQueueSize()` — the vendor's own
 * measure (`strlen($this->sendBuffer)` plus the protocol write queue).
 * Inbound residency is already bounded per socket by
 * {@see InboundPackageCap::MAX_INBOUND_PACKAGE_BYTES} and per tunnel by
 * `Tunnel::MAX_PENDING_BYTES`; what was NOT bounded anywhere was the sum of
 * send buffers across every live socket in the process — a handful of slow
 * readers with big fanout (SyncPlay state broadcasts, relay body queues)
 * could park unbounded bytes in hub RAM with no per-listener cap able to see
 * it, because the caps count SOCKETS, not queued bytes.
 *
 * ## The budget
 *
 * One process-global dial (`relay.inflight_byte_budget` /
 * HUB_RELAY_INFLIGHT_BYTE_BUDGET, default {@see self::DEFAULT_BUDGET_BYTES}
 * = 64 MiB). The relay workers are all `count=1`
 * ({@see ProcessLocalTopology}), so a per-process static IS the true global.
 * The default is honest against the shipped per-socket bounds: 64 MiB is
 * ~6 full 10 MiB inbound packages plus headroom, and half of ONE tunnel's
 * 32 MiB pending cap times a couple of saturated tunnels — a hub that needs
 * more raises the dial, it does not discover the ceiling under load.
 * A value <= 0 DISABLES the budget (the estate's off-switch idiom, same as
 * the handshake-timeout dial).
 *
 * ## Shedding, defined (the seat demands the definition be named)
 *
 * SHED = **close the worst offender**. When the aggregate crosses the
 * budget, {@see self::shedIfOverBudget()} closes the ONE registered
 * connection with the LARGEST send-buffer queue, via a real WS close frame
 * carrying code 1013 ({@see RelayWorker::CLOSE_TRY_AGAIN_LATER} — try again
 * later, the peer may reconnect) through {@see WebSocketCloseFrame::reject()}
 * (the estate's two-phase containment law), unregisters it, and logs one
 * LOUD warning naming the listener, the offending bytes and the budget.
 *
 * Chosen over "drop the write and log": dropping writes would mean
 * intercepting every `->send()` (SyncPlay has direct send sites, Tunnel has
 * its own queueing, the vendor protocol writes on its own) — a seam we do
 * not own — and it frees nothing until the OS buffer drains. Closing the
 * worst offender is provable at the handler seam we DO own, actually frees
 * the memory, and the victim is exactly the right one: the socket whose
 * peer is slowest to drain is the one parking hub RAM.
 *
 * ## Who registers
 *
 * Each worker registers a connection in `onWebSocketConnect` the moment it
 * passes that listener's cap + budget admission, and unregisters in
 * `onClose` (idempotent; the shed path unregisters too). Refused sockets are
 * never registered, so a cap/budget refusal can never grow the very queue it
 * is refusing over.
 */
final class InFlightByteBudget
{
    /**
     * 64 MiB — see the class docblock for the arithmetic behind the number.
     */
    public const DEFAULT_BUDGET_BYTES = 67108864;

    /**
     * Registered live connections, keyed by `spl_object_id`.
     *
     * @var array<int, TcpConnection>
     */
    private static array $connections = [];

    private static int $budgetBytes = self::DEFAULT_BUDGET_BYTES;

    /**
     * Install the process-global budget. Every WS listener's constructor
     * calls this with the same config dial value, so whichever boot path
     * constructs a worker configures the shared budget; last writer wins and
     * all writers write the one key.
     */
    public static function setBudgetBytes(int $budgetBytes): void
    {
        self::$budgetBytes = $budgetBytes;
    }

    public static function budgetBytes(): int
    {
        return self::$budgetBytes;
    }

    /**
     * Track a connection that has been admitted past its listener's cap.
     * Idempotent (keyed by object id).
     */
    public static function register(TcpConnection $connection): void
    {
        self::$connections[spl_object_id($connection)] = $connection;
    }

    /**
     * Stop tracking. Idempotent — safe for sockets that were never
     * registered (refused pre-upgrade, or closed twice).
     */
    public static function unregister(TcpConnection $connection): void
    {
        unset(self::$connections[spl_object_id($connection)]);
    }

    /**
     * Sum of every registered connection's queued-but-unflushed outbound
     * bytes. A connection whose queue measure throws (dead-socket edge in
     * the vendor transport) counts as 0 and is left registered — onClose
     * still reclaims it; the budget must not be held hostage to one socket's
     * accounting glitch.
     */
    public static function inFlightBytes(): int
    {
        $bytes = 0;
        foreach (self::$connections as $connection) {
            try {
                $bytes += $connection->getSendBufferQueueSize();
            } catch (Throwable) {
                // Counted as 0 — see docblock.
            }
        }

        return $bytes;
    }

    /**
     * True when the aggregate in-flight bytes EXCEED the budget. A budget of
     * 0 or less disables the check entirely (off-switch).
     */
    public static function overBudget(): bool
    {
        if (self::$budgetBytes <= 0) {
            return false;
        }

        return self::inFlightBytes() > self::$budgetBytes;
    }

    /**
     * The shed leg: if the aggregate is over budget, close the worst
     * offender (largest send-buffer queue) with a real 1013 close frame,
     * unregister it, and log one loud warning. No-op otherwise.
     *
     * Only ONE socket is shed per call; a still-over-budget aggregate sheds
     * the next offender on the next sampled event (the next inbound frame
     * anywhere, or the next connect admission). This is deliberate: shedding
     * is a pressure valve, not a mass eviction, and one close per callback
     * keeps a single handler invocation from cascading dozens of closes
     * across the event loop.
     *
     * @param string $listener label naming the listener that sampled ("relay-ws :8802")
     *
     * @return TcpConnection|null the shed connection, for tests/observability
     */
    public static function shedIfOverBudget(string $listener): ?TcpConnection
    {
        if (!self::overBudget()) {
            return null;
        }

        $worst = null;
        $worstBytes = 0;
        foreach (self::$connections as $connection) {
            try {
                $queued = $connection->getSendBufferQueueSize();
            } catch (Throwable) {
                continue;
            }

            if ($queued > $worstBytes) {
                $worst = $connection;
                $worstBytes = $queued;
            }
        }

        if ($worst === null) {
            // Over budget with no measurable offender — cannot happen while
            // inFlightBytes() > 0, but a budget of exactly 0 bytes with a
            // throwing queue would land here. Nothing to shed.
            return null;
        }

        $inFlight = self::inFlightBytes();
        self::unregister($worst);
        WebSocketCloseFrame::reject($worst, RelayWorker::CLOSE_TRY_AGAIN_LATER);
        LoggerFactory::get(LogChannels::RELAY)->warning(
            'Relay: in-flight byte budget exceeded — shed worst offender (closed with 1013)',
            [
                'listener' => $listener,
                'in_flight_bytes' => $inFlight,
                'budget_bytes' => self::$budgetBytes,
                'shed_bytes' => $worstBytes,
                'remote_addr' => self::safeRemoteAddress($worst),
                'connections' => count(self::$connections),
            ],
        );

        return $worst;
    }

    /**
     * Number of registered connections (test/observability seam).
     */
    public static function registeredCount(): int
    {
        return count(self::$connections);
    }

    /**
     * Clear the registry and restore the default budget. Intended for test
     * isolation only — production lifecycle is register-on-admit /
     * unregister-on-close.
     */
    public static function reset(): void
    {
        self::$connections = [];
        self::$budgetBytes = self::DEFAULT_BUDGET_BYTES;
    }

    private static function safeRemoteAddress(TcpConnection $connection): string
    {
        try {
            return $connection->getRemoteAddress() ?: 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
