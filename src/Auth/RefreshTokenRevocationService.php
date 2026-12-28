<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use Phlix\Hub\Common\Database\KeySweeper;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use RuntimeException;
use Workerman\MySQL\Connection;

use function hrtime;
use function is_array;
use function is_int;
use function is_numeric;

/**
 * Server-side revocation registry for hub refresh-token JWTs.
 *
 * Refresh JWTs are stateless by design, which left the old `logout()` a
 * no-op beyond an audit line: the presented refresh token stayed mintable
 * for its full 7-day rolling TTL, in direct contradiction of what the
 * openapi logout description promises ("…invalidates the refresh token").
 * The spec is the authority, so the statelessness trade-off is closed with
 * the smallest store that ends a lineage: one row per revoked `jti`,
 * consulted by {@see AuthManager::refresh()} before it mints.
 *
 * Only the `jti` (a random 32-hex id this handler minted) is persisted —
 * never the token itself — so the table leaks nothing usable even if read.
 *
 * Rows are self-cleaning: a revoked `jti` is dead weight the moment the
 * token it names expires on its own, so {@see revoke()} prunes rows whose
 * `expires_at` has passed on every write. This table deliberately does NOT
 * hang off the Relay `IdleReaper` sweep — the reaper's cadence and worker
 * ownership belong to a surface this class must not depend on, and a
 * write-time prune on a registry this small is both simpler and structural
 * (it cannot silently stop firing).
 *
 * hub-identity-026 keeps the write-time prune and stops paying for it on
 * every logout: the sweep is latched to one run per minute per process, so
 * the structural bound is a time window rather than a request count. The
 * first write after boot always sweeps, which is what preserves the "cannot
 * silently stop firing" promise the latch looks like it loosens.
 *
 * Not `final` so {@see AuthManager} unit tests can substitute a double
 * without a database.
 *
 * @package Phlix\Hub\Auth
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class RefreshTokenRevocationService
{
    /** Retention grace kept for symmetry with the OAuth stores' prune arm. */
    private const int PRUNE_GRACE_SECONDS = 86400;

    /**
     * Rows one sweep may delete — the same batch ceiling the OAuth/MCP/relay
     * pruners give {@see KeySweeper} (SH-053), so no credential-store prune in
     * this codebase issues an unbounded wide-predicate DELETE any more.
     */
    private const int PRUNE_BATCH_SIZE = 1000;

    /**
     * hub-identity-026: shortest spacing between write-time prune sweeps, in
     * monotonic nanoseconds (60 s) — the same window the grants ledger latches
     * to, and the same width as the maintenance worker's cycle.
     *
     * The sweep is indexed (`idx_art_rt_expires_at`) and cheap, but cheap times
     * every logout is a fixed extra round-trip on the session-teardown path
     * for a predicate that almost always matches nothing.
     */
    private const int PRUNE_LATCH_NS = 60_000_000_000;

    /**
     * hub-identity-026: monotonic nanoseconds of the last sweep this PROCESS
     * ran from {@see self::revoke()} (null = never, so the first logout after
     * boot always sweeps). Process-wide, not per-instance: AuthManager builds
     * its own registry per container resolve, and the finding counts
     * round-trips per worker.
     */
    private static ?int $pruneSweptAtNs = null;

    /**
     * Injectable monotonic clock (nanoseconds) for tests, per the pinnable-seam
     * precedent of {@see \Phlix\Hub\Http\HeaderPhaseGuard::setMonotonicClockForTests()};
     * null (the default) reads hrtime(true).
     *
     * @var (\Closure(): int)|null
     */
    private static ?\Closure $pruneClockForTests = null;

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Record `$jti` as revoked.
     *
     * Idempotence, scoped truthfully (identity-028 — the old unconditional
     * "re-logout of the same token is a no-op that still returns true" was
     * a lie for one arm): re-logout of a token still inside its own
     * lifetime returns true — the duplicate INSERT IGNORE yields the
     * driver's null arm (zero-row inserts report lastInsertId-or-null,
     * see vendor/workerman/mysql Connection::query), and {@see isRevoked()}
     * vouches for the still-live row. Re-logout of an EXPIRED-but-unpruned
     * jti returns false: the registry answers only for live tokens — the
     * same expiry cutoff {@see isRevoked()} applies between prunes — and a
     * dead lineage cannot be killed twice. Wire impact nil either way: the
     * sole caller ({@see AuthManager::logout()}) treats the call as
     * best-effort cleanup and ignores the return.
     *
     * @param string $jti       Token id claim of the refresh JWT.
     * @param string $userId    Subject the token was minted for (audit column).
     * @param int    $expiresAt Unix expiry of the token itself; prunes the row later.
     */
    public function revoke(string $jti, string $userId, int $expiresAt): bool
    {
        if ($jti === '') {
            return false;
        }

        // HUB-5.2 (bug #8): same janitor law as the mint path — a sweep
        // failure must never turn a logout into a 500 (the revocation row
        // below is the security-bearing write; the prune behind it is not).
        // identity-014: the announcement rides the AUTH channel, never the
        // bare error_log builtin — channel routing keeps the line inside the
        // HUB_LOG_LEVEL / HUB_LOG_DIR seams every other operator surface
        // respects (AGENTS.md logging law; precedent SharedUiController).
        // hub-identity-026: the sweep is latched to one claim per minute per
        // process. The claim sits INSIDE the guard because reading the clock
        // is part of the housekeeping too — nothing on this leg may reach the
        // caller as a throw — and a swallowed failure still consumes the
        // window, so "at most one sweep per minute" stays true even when the
        // sweep is the thing that is broken.
        try {
            if (self::claimPruneWindow()) {
                $this->pruneExpired();
            }
        } catch (\Throwable $pruneFailure) {
            LoggerFactory::get(LogChannels::AUTH)->warning(
                'expiry prune failed during revoke; revoking anyway: {error}',
                ['error' => $pruneFailure->getMessage()],
            );
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'INSERT IGNORE INTO auth_revoked_refresh_tokens (jti, user_id, expires_at)'
                . ' VALUES (:jti, :user_id, FROM_UNIXTIME(:expires_at))',
            [
                'jti'        => $jti,
                'user_id'    => $userId,
                'expires_at' => $expiresAt,
            ],
        );

        return is_numeric($result) || $this->isRevoked($jti);
    }

    /**
     * Whether `$jti` was revoked before its own expiry (an expired row is a
     * dead token either way, so the cutoff keeps the answer honest even
     * between prunes).
     */
    public function isRevoked(string $jti): bool
    {
        if ($jti === '') {
            return false;
        }

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT 1 AS revoked FROM auth_revoked_refresh_tokens'
                . ' WHERE jti = :jti AND expires_at > NOW() LIMIT 1',
            ['jti' => $jti],
        );

        return is_array($rows) && isset($rows[0]);
    }

    /**
     * Delete rows whose token has itself expired (plus a short grace so a
     * clock-skewed mint cannot resurrect a pruned jti inside the window).
     *
     * SH-053: the two-phase keyed sweep (non-locking `SELECT jti … LIMIT n`,
     * then `DELETE … WHERE jti IN (…)`), not one unbounded wide-predicate
     * DELETE — this was the last credential-store pruner still holding a
     * range-scoped next-key lock across `idx_auth_revoked_refresh_expires_at`
     * while a concurrent logout tried to INSERT (review hub__dba-code #3).
     * The PK here is `jti` (migration 047 has no surrogate `id`), so the
     * sweeper keys on the registry's real primary key.
     *
     * @return int Rows deleted.
     */
    public function pruneExpired(): int
    {
        $sweeper = new KeySweeper(
            $this->db,
            'auth_revoked_refresh_tokens',
            self::PRUNE_BATCH_SIZE,
            'jti',
        );

        return $sweeper->sweep(
            'expires_at < NOW() - INTERVAL ' . self::PRUNE_GRACE_SECONDS . ' SECOND',
        );
    }

    /**
     * Claim this process's next registry-sweep window (hub-identity-026).
     *
     * True — and the latch stamped — when this process has never swept or the
     * {@see self::PRUNE_LATCH_NS} window has elapsed; false while the window
     * is still held, so the logout path skips the sweep outright.
     *
     * @return bool
     */
    private static function claimPruneWindow(): bool
    {
        $nowNs = self::pruneNanos();

        if (self::$pruneSweptAtNs !== null && $nowNs - self::$pruneSweptAtNs < self::PRUNE_LATCH_NS) {
            return false;
        }

        self::$pruneSweptAtNs = $nowNs;

        return true;
    }

    /**
     * Monotonic nanoseconds for the prune latch — hrtime(true), the estate
     * idiom of {@see \Phlix\Hub\Common\Time\MonotonicClock}. Only differences
     * of two readings are ever consumed, so the since-boot domain is safe;
     * what a wall-clock pair could not promise is a window an NTP step can
     * neither stretch nor shrink.
     *
     * @throws RuntimeException When hrtime() is unavailable and the window
     *         therefore cannot be measured. {@see revoke()} holds this inside
     *         its janitor guard: the revocation row still lands.
     */
    private static function pruneNanos(): int
    {
        if (self::$pruneClockForTests !== null) {
            return (self::$pruneClockForTests)();
        }

        $nanos = hrtime(true);
        if (! is_int($nanos)) {
            throw new RuntimeException('hrtime() is unavailable; cannot read the hub revocation-prune latch.');
        }

        return $nanos;
    }

    /**
     * hub-identity-026 test seam: rewind the process-wide registry-prune latch
     * to "never swept" and optionally install an advancing fake clock
     * (callable(): int nanoseconds) so a test can pin the window without
     * sleeping a minute. Passing null restores the hrtime() default.
     *
     * @param (callable(): int)|null $clock Fake clock, or null for hrtime().
     *
     * @return void
     */
    public static function resetPruneLatchForTests(?callable $clock = null): void
    {
        /** @var (\Closure(): int)|null $pruneClock the seam contract documents an int clock; null restores the default */
        $pruneClock = $clock === null ? null : \Closure::fromCallable($clock);
        self::$pruneClockForTests = $pruneClock;
        self::$pruneSweptAtNs      = null;
    }
}
