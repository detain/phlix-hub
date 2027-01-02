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
use Phlix\Shared\Database\WriteResult;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Shared, DB-backed TTL-windowed rate limiter (HB-4.6 "Option B").
 *
 * A cluster/cross-worker-safe {@see RateLimiterInterface} implementation
 * backed by the `login_rate_limit` table (migration 040). One row per opaque
 * bucket key (`rate_key` natural PK, e.g. `auth:login:<ip>`) holds the current
 * window's `attempts` counter and its `reset_at` Unix expiry, so EVERY worker
 * process shares one counter for a key.
 *
 * ## Why (vs the worker-local {@see RateLimiter})
 *
 * The login limiter (5 / 900s) is enforced in {@see \Phlix\Hub\Auth\AuthManager}
 * on the `HUB_WORKERS` HTTP workers. The in-memory {@see RateLimiter} keeps its
 * bucket map on the instance, so each worker counts INDEPENDENTLY and the real
 * brute-force budget is roughly `max × HUB_WORKERS` (e.g. ~20 / 900 with 4
 * workers) instead of the intended 5 / 900 — a genuine weakening on the one
 * surface where it matters. Backing the login bucket with a single shared row
 * per key unifies the counter across all workers. The other five surfaces stay
 * on the worker-local {@see RateLimiter} (per-worker weakening is acceptable
 * there); only {@see RateLimitProfiles::LOGIN} is repointed here.
 *
 * ## Semantics (identical to {@see RateLimiter})
 *
 * - {@see hit()} records one attempt: a fresh (or expired) window restarts the
 *   counter at 1 with `reset_at = now + window`; an active window increments
 *   and keeps its `reset_at`. Returns the resulting {@see RateLimitState}
 *   (`limited` once `attempts >= max`). The counter mutation is an atomic
 *   `INSERT … ON DUPLICATE KEY UPDATE` so concurrent workers can't lose an
 *   increment (the shared-store race the in-memory version cannot have), and
 *   the mutation and the read-back are the SAME statement — see the
 *   read-through wire protocol below.
 * - {@see peek()} inspects WITHOUT recording (read-only, no writes on the login
 *   hot path — it runs on every attempt); an absent or expired window reports
 *   an empty, unlimited state.
 * - {@see reset()} clears the bucket row after a successful auth.
 *
 * ## Read-through wire protocol (S-edge-005)
 *
 * `hit()` needs the POST-write window, and the obvious shape — upsert, then
 * re-SELECT it — pays two round trips on the login hot path. The statement
 * instead ships the window back on its own OK packet: the UPDATE clause ends
 * with `attempts = LAST_INSERT_ID(attempts * 4294967296 + reset_at)
 * DIV 4294967296`. MySQL evaluates the assignment list LEFT-TO-RIGHT, so that
 * trailing term sees the post-`IF()` window: it packs `attempts` into the high
 * 32 bits and `reset_at` into the low 32, and `LAST_INSERT_ID(expr)` both
 * RETURNS the pack (the stored column then divides it back down to the
 * untouched true `attempts`, so the column itself is never corrupted) and
 * REMEMBERS it, which is what makes the statement's insert-id carry the whole
 * bucket. {@see self::decodeSlot()} unpacks it. A fresh INSERT never evaluates
 * the UPDATE clause, leaving the insert-id at `0` — which decodes to exactly
 * `(1, :reset)` with no read-back either.
 *
 * This is the shape phlix-server has shipped since S-server-platform-13
 * (`src/Common/RateLimit/DbRateLimiter.php`), ported here with the hub's NAMED
 * param discipline (the server's own leg is positional). The leg is APPENDED
 * after the two adjudicated `IF()` legs rather than woven into them, so the
 * estate's one KEEP upsert keeps its pinned bytes verbatim
 * ({@see \Phlix\Hub\Tests\Unit\Common\Database\UpsertSyntaxStatementLawTest})
 * and the statement census does not move: the leg adds no `ON DUPLICATE` and
 * no new statement.
 *
 * Bounds: both columns are `INT UNSIGNED`, so the pack reaches 2^64-1, but a
 * decoded slot is trusted only while it round-trips through PHP's signed
 * 64-bit int (`attempts` < 2^31 — more than 2.1 billion hits on one key in one
 * window). `reset_at` lives in the low 32 unsigned bits, matching the column's
 * own 2038 boundary exactly; the pack neither adds nor hides a date limit.
 * Anything off-protocol that is NOT the fresh-insert zero (an unreadable
 * driver shape, or a pack beyond the band) falls back to the shipped re-SELECT
 * rather than to an assumed count — deliberately stricter than the server's
 * blanket "window opened once" fallback, because under-reporting a login
 * counter is precisely the failure this limiter exists to prevent.
 *
 * ## DB conventions (hub rules)
 *
 * - Only {@see Connection} with NAMED `:param` placeholders (colon-free keys —
 *   positional `?` breaks `bindMore()`; see {@see \Phlix\Hub\Common\Database\PhlixMySQLConnection}).
 *   A placeholder that repeats in the SQL is bound under a DISTINCT key each
 *   time (no reused named params) so emulated prepares stay unambiguous.
 * - The bounded sweep binds its `LIMIT` as a native PHP INT. Under the hub's
 *   emulated prepares a string would be quoted (`LIMIT '100'`) → MySQL 1064
 *   (phlix-server hit exactly this). {@see PhlixMySQLConnection::execute()}
 *   binds ints as `PARAM_INT` (unquoted); passing an int is the correct type
 *   and defends against a future regression.
 * - Injected the pooled `'mysql'` {@see Connection} (NOT the dedicated `'txn'`
 *   connection): these are simple single-statement reads/writes, not a
 *   multi-statement transaction.
 *
 * ## Table bound
 *
 * The table holds one row per distinct key (not per attempt), but expired rows
 * for keys that never return accumulate, so a bounded
 * `DELETE … WHERE reset_at <= :threshold LIMIT :batch` sweep keeps it from
 * growing without bound. The sweep is TICK-DRIVEN (S-hub-edge-14): it runs in
 * {@see sweepExpired()} from the maintenance worker's timer, NEVER on the auth
 * hot path — mirroring the in-repo IdleReaper/ServerReaper exemplars rather
 * than phlix-server's request-path sweep.
 *
 * ## Bounded backlog drain (S-edge-005)
 *
 * One `LIMIT :batch` DELETE reclaims at most {@see CLEANUP_BATCH_SIZE} rows, so
 * a backlog — a long outage, or a surface that keys per attempt — needs SEVERAL
 * passes to drain, and a single-pass sweep leaves the table growing while one
 * exists. {@see sweepExpired()} therefore loops, bounded twice over: a
 * wall-clock budget ({@see SWEEP_TIME_BUDGET_MS}) and a pass ceiling
 * ({@see SWEEP_MAX_PASSES}). Both bounds exist because the drain runs inside a
 * timer callback on the maintenance worker, where one arm that overruns its
 * budget starves every other arm scheduled there. Whatever the budget did not
 * reclaim stays for the next tick: the drain is a bounded limb, never a race to
 * finish, and it stops the moment a pass comes back short of a full batch
 * (nothing left to reclaim).
 *
 * @package Phlix\Hub\Common\RateLimit
 */
final class DbRateLimiter implements RateLimiterInterface
{
    /** Expired rows removed per {@see sweepExpired()} sweep batch (bounds the table). */
    private const int CLEANUP_BATCH_SIZE = 100;

    /**
     * Tick interval (seconds) of the maintenance-worker sweep that reclaims
     * expired rows (S-hub-edge-14). The sweep left the auth hot path at this
     * step; the tick default is pinned here so the wiring and the tests agree
     * on one number.
     */
    public const int DEFAULT_SWEEP_INTERVAL_SECONDS = 60;

    /**
     * Wall-clock budget for ONE {@see sweepExpired()} drain (S-edge-005).
     *
     * The sweep is a maintenance-worker timer arm, so the cost of overrun is
     * not a slow reclaim — it is every OTHER arm scheduled on that worker
     * waiting behind it. 250 ms is well under the
     * {@see DEFAULT_SWEEP_INTERVAL_SECONDS} tick and far over what a healthy
     * batch of indexed `DELETE … LIMIT` calls costs, so it binds only when the
     * database is already slow, which is exactly when the arm must yield.
     */
    private const int SWEEP_TIME_BUDGET_MS = 250;

    /**
     * Pass ceiling for ONE {@see sweepExpired()} drain (S-edge-005).
     *
     * The deterministic companion to the wall budget: the budget bounds
     * elapsed TIME, this bounds WORK (at most this many ×
     * {@see CLEANUP_BATCH_SIZE} rows per tick) so a backlog cannot be drained
     * faster than the next tick's share by a run of cheap passes — and so a
     * double that keeps reporting a full batch terminates on a count, not only
     * on a clock.
     */
    private const int SWEEP_MAX_PASSES = 20;

    /**
     * Radix of the read-through pack (2^32): `attempts` occupies the high
     * words, `reset_at` the low 32 bits — matching the columns' own ranges.
     */
    private const int PACK_BASE = 4294967296;

    /**
     * Largest digit-string {@see decodeSlot()} may trust ((int) must not
     * saturate). Equals (string) PHP_INT_MAX on the 64-bit platforms this
     * estate ships; a literal because PHP constant expressions forbid casts.
     */
    private const string PACK_MAX_DIGITS = '9223372036854775807';

    /** Validated window length in seconds (>= 1). */
    private readonly int $windowSeconds;

    /** Validated maximum attempts per window (>= 1). */
    private readonly int $maxAttempts;

    /**
     * Unix-timestamp clock. Injectable so tests advance time deterministically;
     * defaults to {@see time()}.
     *
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param Connection             $db            pooled `'mysql'` connection (NOT `'txn'`)
     * @param int                    $windowSeconds length of the counting window in seconds
     * @param int                    $maxAttempts   attempts allowed within a window before `limited`
     * @param (callable(): int)|null $clock         unix-timestamp source (defaults to {@see time()})
     */
    public function __construct(
        private readonly Connection $db,
        int $windowSeconds = 900,
        int $maxAttempts = 5,
        ?callable $clock = null,
    ) {
        $this->windowSeconds = $windowSeconds > 0 ? $windowSeconds : 1;
        $this->maxAttempts = $maxAttempts > 0 ? $maxAttempts : 1;

        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): int => time();
    }

    /**
     * @inheritDoc
     *
     * MUST-NOT-THROW (hub-tunnel-032): the whole probe is contained. The
     * ordinary production throw source is a dead DB pool mid-query (the
     * F-R3-1 shape FederationPeerManager documented before this contract
     * existed); either way one named error line records the degraded
     * posture and the caller receives the fail-open empty state —
     * unthrottled, per the interface contract. The body lives in
     * {@see self::hitBucket()} so the adjudicated KEEP upsert statement
     * keeps its pinned bytes (UpsertSyntaxStatementLawTest) untouched by
     * the wrap.
     *
     * DEAD-DB POLICY (S-edge-005, RATIFIED — not an open question): of the
     * two decidable postures for a dead store, fail-open with a named log
     * line is the one this repo ships; a defined 503 frame was considered
     * and rejected, because refusing every login when the database is down
     * converts a degraded throttle into a total auth outage. The posture is
     * pinned by name by the `testDeadDbPolicyIsRatified...` case of
     * {@see \Phlix\Hub\Tests\Unit\Common\RateLimit\DbRateLimiterTest};
     * changing it is a designed decision, never a drive-by edit.
     */
    #[\Override]
    public function hit(string $key): RateLimitState
    {
        try {
            return $this->hitBucket($key);
        } catch (Throwable $e) {
            LoggerFactory::get(LogChannels::DATABASE)->error(
                'DbRateLimiter: hit() threw — failing open (unlimited)',
                ['key' => $key, 'error' => $e->getMessage()],
            );

            return $this->emptyState();
        }
    }

    /**
     * Record the attempt and read the resulting state back — the throwing
     * core {@see self::hit()} contains.
     */
    private function hitBucket(string $key): RateLimitState
    {
        $now = ($this->clock)();
        $reset = $now + $this->windowSeconds;

        // Atomic increment/restart AND the post-write window, in ONE statement:
        // a fresh or expired window restarts at 1 with a new reset_at; an active
        // window increments and keeps its reset_at; the appended leg carries the
        // resulting (attempts, reset_at) back on this statement's own insert-id
        // (class docblock: read-through wire protocol) instead of a second
        // re-SELECT. Every repeated placeholder gets a DISTINCT key (no reused
        // named params), and the leg itself binds nothing.
        /** @var mixed $slot the driver's insert-id shape the read-through protocol rides */
        $slot = $this->db->query(
            'INSERT INTO login_rate_limit (rate_key, attempts, reset_at) '
            . 'VALUES (:rateKey, 1, :freshReset) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'attempts = IF(reset_at <= :nowCheck, 1, attempts + 1), '
            . 'reset_at = IF(reset_at <= :nowReset, :renewReset, reset_at)'
            . ', attempts = LAST_INSERT_ID(attempts * 4294967296 + reset_at) DIV 4294967296',
            [
                'rateKey'    => $key,
                'freshReset' => $reset,
                'nowCheck'   => $now,
                'nowReset'   => $now,
                'renewReset' => $reset,
            ],
        );

        $window = self::decodeSlot($slot);

        if ($window !== null) {
            return $this->stateFrom($window[0], $window[1]);
        }

        if (self::isFreshInsertSlot($slot)) {
            // The UPDATE clause never ran, so this statement INSERTED the row:
            // the window is exactly (1, :reset) by construction. No read-back.
            return $this->stateFrom(1, $reset);
        }

        // An off-protocol slot we cannot attribute to a fresh insert — a driver
        // shape that carries no pack, or a pack beyond the signed-int band. Do
        // NOT assume a count here: read the row back and report what the shared
        // store actually holds (the pre-protocol path), falling back to our own
        // single hit only when the row raced away to a concurrent reset()/tick
        // sweep. Assuming (1, :reset) would under-report a live counter, which
        // is the one error a login limiter must not make.
        $row = $this->fetchBucket($key);

        if ($row === null) {
            return $this->stateFrom(1, $reset);
        }

        return $this->stateFrom($row['attempts'], $row['reset_at']);
    }

    /**
     * True when the upsert's insert-id is the FRESH-INSERT zero — the one
     * off-protocol slot that carries a provable meaning.
     *
     * `login_rate_limit` has no AUTO_INCREMENT column, so a statement that took
     * the INSERT arm answers `0` (as int or as the digit-string `'0'`, both of
     * which the driver can hand back); the UPDATE arm, which is the only thing
     * that calls `LAST_INSERT_ID(expr)`, cannot have run.
     */
    private static function isFreshInsertSlot(mixed $slot): bool
    {
        return $slot === 0 || $slot === '0';
    }

    /**
     * Unpack the read-through slot the upsert's OK-packet insert-id carries
     * into the post-write `[attempts, reset_at]` window.
     *
     * Returns null whenever the value is OFF-PROTOCOL — the fresh-insert zero
     * (handled by {@see self::isFreshInsertSlot()}), a driver return that is
     * not an integer digit-string, or a pack beyond PHP's signed-int band.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function decodeSlot(mixed $slot): ?array
    {
        if (is_int($slot)) {
            $value = $slot;
        } elseif (is_string($slot) && preg_match('/^\d{1,19}$/', $slot) === 1) {
            if (strlen($slot) === strlen(self::PACK_MAX_DIGITS) && strcmp($slot, self::PACK_MAX_DIGITS) > 0) {
                return null;
            }
            $value = (int) $slot;
        } else {
            return null;
        }

        if ($value < self::PACK_BASE) {
            return null;
        }

        $attempts = intdiv($value, self::PACK_BASE);
        $resetAt = $value % self::PACK_BASE;

        if ($attempts < 1 || $resetAt < 1) {
            return null;
        }

        return [$attempts, $resetAt];
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function reset(string $key): void
    {
        $this->db->query(
            'DELETE FROM login_rate_limit WHERE rate_key = :rateKey',
            ['rateKey' => $key],
        );
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function peek(string $key): RateLimitState
    {
        $now = ($this->clock)();
        $row = $this->fetchBucket($key);

        if ($row === null || $row['reset_at'] <= $now) {
            return $this->emptyState();
        }

        return $this->stateFrom($row['attempts'], $row['reset_at']);
    }

    /**
     * Read the bucket row for `$key`, or null when absent.
     *
     * @return array{attempts: int, reset_at: int}|null
     */
    private function fetchBucket(string $key): ?array
    {
        $result = $this->db->query(
            'SELECT attempts, reset_at FROM login_rate_limit WHERE rate_key = :rateKey',
            ['rateKey' => $key],
        );

        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $row = $result[0];

        return [
            'attempts' => self::toInt($row['attempts'] ?? 0),
            'reset_at' => self::toInt($row['reset_at'] ?? 0),
        ];
    }

    /**
     * Coerce a query-result cell (typed `mixed` under strict analysis) to a
     * non-negative int, defaulting to 0 for non-numeric values.
     */
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Bounded sweep of expired rows (S-hub-edge-14).
     *
     * Runs on the maintenance worker's tick
     * ({@see \Phlix\Hub\Common\Container\Providers\HubServicesProvider::startDbMaintenanceTimers()}),
     * NEVER on the auth hot path: a login attempt no longer pays for
     * reclamation. The sweep is table-wide, so the one timer reclaims the rows
     * of every surface that shares the table. The `LIMIT` is a native int so
     * emulated prepares don't quote it (see class docblock), and a live row is
     * never touched (its reset_at > now).
     *
     * A single batch is a single PASS, not the whole drain: while a pass
     * removes a FULL batch there is demonstrably more backlog behind it, so the
     * sweep keeps going until a pass comes back short, until the wall budget is
     * spent, or until the pass ceiling is reached — whichever first (class
     * docblock: bounded backlog drain). Overrun is not a failure: what is left
     * is reclaimed by the next tick.
     *
     * @param float|null $budgetMs Wall budget for this drain, in milliseconds.
     *                             Defaults to {@see SWEEP_TIME_BUDGET_MS}; the
     *                             override is the test seam that proves the
     *                             budget actually gates a further pass without
     *                             the pin having to sleep (a `0.0` budget must
     *                             drain exactly one pass whatever the backlog).
     */
    public function sweepExpired(?float $budgetMs = null): void
    {
        $budgetNanos = (int) round(($budgetMs ?? (float) self::SWEEP_TIME_BUDGET_MS) * 1_000_000.0);
        $deadlineNanos = self::monotonicNanos() + $budgetNanos;
        $threshold = ($this->clock)();

        for ($pass = 0; $pass < self::SWEEP_MAX_PASSES; $pass++) {
            $removed = WriteResult::affectedRows($this->db->query(
                'DELETE FROM login_rate_limit WHERE reset_at <= :threshold LIMIT :batch',
                [
                    'threshold' => $threshold,
                    'batch'     => self::CLEANUP_BATCH_SIZE,
                ],
            ));

            if ($removed < self::CLEANUP_BATCH_SIZE) {
                // Short batch: the expired set is drained for now.
                return;
            }

            if (self::monotonicNanos() >= $deadlineNanos) {
                // Budget spent with backlog still behind us — hand the rest to
                // the next tick rather than overrun this timer arm.
                return;
            }
        }
    }

    /**
     * Monotonic nanoseconds (hrtime(true)) — the estate idiom, shared with
     * {@see \Phlix\Hub\Http\IdleConnectionGuard} and
     * {@see \Phlix\Hub\Http\HeaderPhaseGuard}. Only differences of two readings
     * are consumed, so the raw since-boot domain is safe and an NTP step cannot
     * warp the sweep budget.
     */
    private static function monotonicNanos(): int
    {
        $nanos = hrtime(true);
        if (!is_int($nanos)) {
            throw new RuntimeException('hrtime() is unavailable; cannot bound the hub rate-limit sweep.');
        }

        return $nanos;
    }

    /**
     * Build a state snapshot from a live bucket's counters.
     */
    private function stateFrom(int $attempts, int $resetAt): RateLimitState
    {
        $remaining = $this->maxAttempts - $attempts;

        return new RateLimitState(
            count: $attempts,
            remaining: $remaining > 0 ? $remaining : 0,
            resetAt: $resetAt,
            limited: $attempts >= $this->maxAttempts,
            limit: $this->maxAttempts,
        );
    }

    /**
     * The empty (unlimited, full-remaining) state for an absent/expired window.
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
}
