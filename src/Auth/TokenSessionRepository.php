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
use Phlix\Hub\Common\Support\Ids;
use Phlix\Shared\Auth\GrantConsume;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Session-family store for the hub's JWT auth path (CP-029 / D-1a — twin of
 * the server's `Phlix\Auth\TokenSessionRepository` at 413765b6).
 *
 * ## What this is, and what it deliberately is not
 *
 * One row in `auth_token_sessions` is one LOGIN ceremony — a family. Every
 * access/refresh pair minted from that ceremony (including every later
 * rotation of the same refresh chain) carries the family id as the `sid` JWT
 * claim. Revoking one row ends exactly one device's chain. The account-wide
 * bound stays where the hub always had it: the carrier layer — the `jti`
 * revocation registry written by logout ({@see RefreshTokenRevocationService})
 * and the users FK CASCADE that sweeps both tables on account deletion. The
 * hub has no per-user token watermark, so the ONLY account-wide revocation
 * triggers are exactly two: user deletion and the member's own password
 * change (S-hub-identity-21 — {@see AuthManager::changePassword()} cuts
 * every family of the account, acting device included, through
 * {@see self::revokeAllForUser()}). User deletion since S-hub-identity-03b
 * no longer rests on the CASCADE alone: the deletion transaction runs
 * {@see self::revokeAllForUser()} as its service-leg first cut, and the FK
 * CASCADE stays as the storage-level belt (the adjudication that minted this
 * primitive — and the census law it satisfies — is recorded on the method).
 * Every public primitive on this class therefore has a production caller
 * (pinned by a census test in the family suite).
 *
 * `auth_refresh_grants` is the theft sensor: every MINTED refresh token
 * (identified by its `jti`) gets a row. Rotation marks the presented token
 * consumed. A replay of a consumed token outside the grace window is
 * indistinguishable from theft — the family dies. A replay inside the window
 * is the benign multi-tab race the server's CP-005 grace rule exists for — it
 * rotates on without revoking anything.
 *
 * ## Live-read law (CP-024 lineage, de573d6e)
 *
 * Every method here issues its query directly against the connection. There is
 * deliberately NO in-memory cache in this class: a resident worker that
 * memoized `isSessionActive()` would turn a per-device revocation into a
 * stale-cache window on exactly the security decision it exists to make
 * immediate. The repository layer stays a pure projection of the database
 * clock.
 *
 * SQL uses the hub's named-placeholder convention exclusively (AGENTS law:
 * positional `?` breaks vendored bindMore in this repo — the server twin's
 * positional style must NOT be copied verbatim).
 *
 * Not final so tests can substitute a double (same house note as
 * {@see RefreshTokenRevocationService}).
 *
 * @see \Phlix\Hub\Auth\AuthManager The token-path consumer.
 * @see \Phlix\Hub\Http\Middleware\AuthMiddleware The access-path liveness reader.
 *
 * @since CP-029 (D-1a session-family revocation)
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class TokenSessionRepository
{
    /**
     * Prune grace kept AFTER a grant's own expiry — the width of a
     * clock-skewed window in which a row may still be load-bearing (same
     * number its 047 sibling registry gives, and the same reason).
     */
    private const int PRUNE_GRACE_SECONDS = 86400;

    /**
     * Rows one sweep arm may delete — the same batch ceiling the OAuth/MCP/
     * relay/registry pruners give {@see KeySweeper} (SH-053); no credential-
     * store prune in this codebase issues an unbounded wide-predicate DELETE.
     */
    private const int PRUNE_BATCH_SIZE = 1000;

    /**
     * Retention for rows whose expiry is UNKNOWN (pre-056 mints, and the
     * honest-NULL degeneracy when a read-back carries no exp): one year,
     * far beyond any credible refresh-TTL configuration, so the grandfather
     * arm can never collect a row whose token is still presentable.
     */
    private const int UNSTAMPED_RETENTION_SECONDS = 31536000;

    /**
     * Retention for REVOKED session rows: 90 days past `revoked_at` on the
     * database clock (finding phlix-hub-identity-004). Revoked rows stay
     * queryable for a full quarter so support can answer "when did this
     * device sign out, and why" long after the access token it governed
     * expired; beyond that the row is dead history. Deliberately NOT a
     * mint-path prune — session rows are not written per-request, so the
     * collection duty lives on the maintenance worker's cycle
     * ({@see \Phlix\Hub\Relay\IdleReaper::dbMaintenanceJobs()}), mirroring
     * every other steady-state pruner here. The same predicate ships in
     * migrations/061 for the deploy-time backlog.
     */
    private const int REVOKED_SESSION_RETENTION_SECONDS = 7776000;

    /**
     * hub-identity-026: shortest spacing between write-time prune sweeps of
     * the grants ledger, in monotonic nanoseconds (60 s).
     *
     * The sweep is amortised janitorship, not a security decision: it exists
     * so the ledger stays bounded between {@see \Phlix\Hub\Relay\IdleReaper::dbMaintenanceJobs()}
     * ticks, and running its two bounded SELECT arms on EVERY mint — refresh
     * rotation is the busiest write on the auth path — taxed exactly the busy
     * moments for zero correctness, almost always matching 0 rows. One sweep
     * per minute per PROCESS cannot be outpaced by a worker's mint rate, and
     * the reaper's own 60-second cadence stays the backstop behind it.
     *
     * The window is deliberately the same width as the reaper's cycle: a
     * shorter latch would re-introduce the per-write round-trips this cured,
     * a longer one would leave the bound looser than the table's own contract.
     */
    private const int PRUNE_LATCH_NS = 60_000_000_000;

    /**
     * hub-identity-026: monotonic nanoseconds of the last grants sweep this
     * PROCESS ran from {@see self::recordGrant()} (null = never, so the first
     * write after boot always sweeps and the bound stays honest at steady
     * state). Process-wide rather than per-instance on purpose: the container
     * hands out one store but {@see UserRepository} builds its own, and the
     * finding counts round-trips per worker, not per object.
     */
    private static ?int $pruneSweptAtNs = null;

    /**
     * Injectable monotonic clock (nanoseconds) for tests, per the pinnable-seam
     * precedent of {@see \Phlix\Hub\Http\HeaderPhaseGuard::setMonotonicClockForTests()};
     * null (the default) reads hrtime(true). Only differences of two readings
     * are ever consumed, so the since-boot domain is safe.
     *
     * @var (\Closure(): int)|null
     */
    private static ?\Closure $pruneClockForTests = null;

    /**
     * Rows one listActiveSessions() call may return — the published ceiling
     * of the device-family picker (openapi: "at most 200"). Newest-used
     * first, so truncation drops the OLDEST tail; a truncated family is
     * still fully revocable by id (the DELETE endpoint never consults the
     * list), the ceiling bounds only the page, never the capability.
     */
    public const int MAX_LISTED_SESSIONS = 200;

    /** @var Connection Database connection (Workerman MySQL, the memoised 'txn' handle family) */
    private Connection $db;

    /**
     * @param Connection $db Live MySQL connection.
     */
    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    /**
     * Mint a new login family and return its id (the future `sid` claim).
     *
     * The row is written BEFORE the tokens are signed, so a minted token can
     * never reference a family the database does not have (the fail-closed
     * read path would reject the very first request otherwise). Device
     * columns are optional display metadata — the hub mints without any today
     * (its login `deviceId` stays in the audit trail), so the session list
     * honestly shows NULL.
     *
     * @param string      $userId     Owner of the family.
     * @param string|null $deviceType Display metadata ('tv', 'mobile', …) or null.
     * @param string|null $deviceName Display metadata, untrusted, length-capped
     *                                by the VARCHAR(255) column.
     *
     * @return string The 36-char UUID family id.
     */
    public function createSession(string $userId, ?string $deviceType = null, ?string $deviceName = null): string
    {
        $sessionId = Ids::uuidV4();

        $this->db->query(
            'INSERT INTO auth_token_sessions (id, user_id, device_type, device_name)'
            . ' VALUES (:id, :user_id, :device_type, :device_name)',
            [
                'id' => $sessionId,
                'user_id' => $userId,
                'device_type' => $deviceType,
                'device_name' => $deviceName,
            ],
        );

        return $sessionId;
    }

    /**
     * Is this family still alive? Single PK read, per call, uncached by design.
     *
     * Fail-closed truth table: a missing row returns false exactly like a
     * revoked one — a `sid` this store has never seen cannot authenticate
     * (whether the row was pruned, never applied, or the database moved under
     * the token, the honest answer to "is this live?" is no).
     *
     * @param string $sessionId Family id from the `sid` claim.
     *
     * @return bool True only for a row whose status is literally 'active'.
     */
    public function isSessionActive(string $sessionId): bool
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT status FROM auth_token_sessions WHERE id = :id',
            ['id' => $sessionId],
        );
        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return false;
        }

        /** @var mixed $status */
        $status = $rows[0]['status'] ?? null;

        return is_string($status) && $status === 'active';
    }

    /**
     * Read the presented refresh token's grant state in ONE joined query.
     *
     * The returned shape is the whole reuse-detection decision table, computed
     * on the DATABASE clock (same basis the `consumed_at` write uses — a
     * PHP-side clock here would make the grace window two clocks wide):
     *
     *  - null                → unknown jti (never minted or the store moved):
     *                          callers MUST fail closed.
     *  - consumed=false      → live token: rotate it.
     *  - consumed=true,
     *    withinGrace=true   → replay inside the grace window: benign multi-tab
     *                          race, rotate WITHOUT revoking the family.
     *  - consumed=true,
     *    withinGrace=false → REUSE DETECTED: revoke the family, audit, reject.
     *  - sessionStatus      → the owning family's status, joined in the same
     *                          read so a revoked family short-circuits before
     *                          any rotation is honored (no two-query TOCTOU).
     *
     * @param string $jti          The refresh token's `jti` claim (32 hex chars).
     * @param int    $graceSeconds Width of the grace window, supplied by the
     *                             caller's design constant (the server CP-005's
     *                             ten seconds, mirrored hub-side) so one number
     *                             rules both the store read and the mint stamp.
     *
     * @return array{jti: string, sessionId: string, sessionStatus: string,
     *     consumed: bool, withinGrace: bool}|null
     */
    public function findGrant(string $jti, int $graceSeconds): ?array
    {
        // The grace width is inlined, never bound as a placeholder —
        // `INTERVAL ? SECOND` is exactly the shape vendored bindMore has been
        // bitten by before, and the native int parameter type makes the
        // interpolation injection-free by construction (server twin ships the
        // same decision).
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT g.jti AS jti, g.session_id AS session_id, s.status AS session_status,'
            . ' (g.consumed_at IS NOT NULL) AS consumed,'
            . ' (g.consumed_at >= DATE_SUB(NOW(), INTERVAL ' . $graceSeconds . ' SECOND)) AS within_grace'
            . ' FROM auth_refresh_grants g'
            . ' JOIN auth_token_sessions s ON s.id = g.session_id'
            . ' WHERE g.jti = :jti',
            ['jti' => $jti],
        );
        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        // Parse-don't-validate at the SQL boundary: the SELECT above fixes the
        // column list and the computed flags are MySQL 0/1 integers — the
        // shape annotation is the trust boundary, the same narrowing idiom
        // UserRepository::findById() ships.
        /** @var array{jti: string, session_id: string, session_status: string, consumed: int, within_grace: int} $grant */
        $grant = $rows[0];

        return [
            'jti' => $grant['jti'],
            'sessionId' => $grant['session_id'],
            'sessionStatus' => $grant['session_status'],
            'consumed' => $grant['consumed'] === 1,
            'withinGrace' => $grant['within_grace'] === 1,
        ];
    }

    /**
     * Register a freshly minted refresh token as a grant of this family.
     *
     * Written at MINT time (not first use): a token that is signed, delivered
     * and never registered would be indistinguishable from an unknown forged
     * jti on presentation, so the row must exist the moment the bytes exist.
     *
     * The D1a cure twin leg (2026-11-11): the row also carries its OWN
     * expiry — the presented mint's baked `exp` claim, handed over by the
     * caller from the authoritative read-back — and the write self-prunes
     * expired grants first, exactly like {@see RefreshTokenRevocationService::
     * revoke()} prunes its registry. A write-time prune cannot silently stop
     * firing the way a cadence-owned sweep could, and rotation makes every
     * mint a prune opportunity, so the table stays bounded by construction.
     *
     * hub-identity-026 keeps that law and drops its per-write price: the
     * opportunity is latched to one sweep per {@see self::PRUNE_LATCH_NS} per
     * process, so the bound is "the oldest expired row outlives one minute of
     * traffic", not "one minute of traffic outlives every row". The first
     * write after boot always sweeps, and the maintenance worker's own
     * 60-second cycle ({@see \Phlix\Hub\Relay\IdleReaper::dbMaintenanceJobs()})
     * stays the backstop behind it.
     *
     * @param string      $jti        The new refresh token's `jti`.
     * @param string      $sessionId  Family that owns it.
     * @param int|null    $expiresAt  UNIX expiry of THAT token (its signed
     *                                `exp`), or null when the mint's own
     *                                read-back carried none — such rows ride
     *                                the conservative grandfather arm.
     *
     * @return void
     */
    public function recordGrant(string $jti, string $sessionId, ?int $expiresAt = null): void
    {
        // HUB-5.2 (bug #8): janitor posture at the mint. The estate law
        // (server TokenSessionRepository::pruneExpired, the QuickConnect
        // purge precedent) is that housekeeping must never become a login
        // dependency: a sweep hiccup (deadlock victim, lock wait timeout,
        // blips on the sweeps ledger) must cost at most one retained
        // expired row, never a 500 on the user's credential write. The
        // failure is announced LOUD on the AUTH channel (identity-014 —
        // never the bare error_log builtin, which escaped the HUB_LOG_LEVEL /
        // HUB_LOG_DIR routing every other operator surface respects);
        // it is swallowed here only in the sense that the mint proceeds.
        // pruneExpired() itself keeps its honest `int` contract for direct
        // callers (tests, operators).
        //
        // hub-identity-026: the sweep is latched to one claim per
        // PRUNE_LATCH_NS per process, so a burst of rotations pays one pair
        // of bounded SELECTs rather than one per mint. The claim happens
        // INSIDE the guard on purpose — the monotonic clock read is part of
        // the housekeeping, and nothing here may reach the caller as a
        // throw. A swallowed failure still consumes the window (the loud
        // WARNING is the operator's cue), which is what keeps the bound
        // "at most one sweep per minute" rather than "one per failed
        // attempt".
        try {
            if (self::claimPruneWindow()) {
                $this->pruneExpired();
            }
        } catch (\Throwable $pruneFailure) {
            LoggerFactory::get(LogChannels::AUTH)->warning(
                'expiry prune failed during grant mint; minting anyway: {error}',
                ['error' => $pruneFailure->getMessage()],
            );
        }

        $this->db->query(
            'INSERT INTO auth_refresh_grants (jti, session_id, expires_at)'
            . ' VALUES (:jti, :session_id, FROM_UNIXTIME(:expires_at))',
            ['jti' => $jti, 'session_id' => $sessionId, 'expires_at' => $expiresAt],
        );
    }

    /**
     * Delete grants whose token can no longer be presented — the retention
     * leg the 055 shipment lacked (booked [Minor] in the twin register).
     *
     * Two arms, each its own indexed range and its own bounded batch:
     *
     *  1. precise: `expires_at` past by more than {@see self::PRUNE_GRACE_SECONDS}
     *     (range scan on idx_arg_expires_at). Safe by gate ORDER: refresh()
     *     validates signature/exp BEFORE any store read, so a row whose token
     *     has expired cannot be consulted by a legitimate presentation any
     *     more — and a stolen expired presentation dies at the crypto gate
     *     (a replay CONVICTED must still reach arm (f) of the adjudicator,
     *     which is exactly why consumed-but-unexpired rows survive: the
     *     sweep keys on the token's life, never on its consumption).
     *  2. grandfather: rows with UNKNOWN expiry (pre-056 mints) older than
     *     {@see self::UNSTAMPED_RETENTION_SECONDS} by created_at.
     *
     * The two-phase keyed sweep (non-locking `SELECT jti … LIMIT n`, then
     * `DELETE … WHERE jti IN (…)` via {@see KeySweeper}) is the SH-053 law
     * every credential pruner in this repo obeys — the grants PK is `jti`.
     *
     * @return int Rows deleted.
     */
    public function pruneExpired(): int
    {
        $sweeper = new KeySweeper(
            $this->db,
            'auth_refresh_grants',
            self::PRUNE_BATCH_SIZE,
            'jti',
        );

        $pruned = $sweeper->sweep(
            'expires_at < NOW() - INTERVAL ' . self::PRUNE_GRACE_SECONDS . ' SECOND',
        );

        return $pruned + $sweeper->sweep(
            'expires_at IS NULL AND created_at < NOW() - INTERVAL ' . self::UNSTAMPED_RETENTION_SECONDS . ' SECOND',
        );
    }

    /**
     * Claim this process's next grants-sweep window (hub-identity-026).
     *
     * True — and the latch stamped — when this process has never swept or the
     * {@see self::PRUNE_LATCH_NS} window has elapsed; false while the window
     * is still held, so the mint path skips the sweep outright.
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
     * idiom of {@see \Phlix\Hub\Common\Time\MonotonicClock} and
     * {@see \Phlix\Hub\Http\HeaderPhaseGuard}. Only differences of two
     * readings are ever consumed, so the since-boot domain is safe; what a
     * wall-clock pair could not promise is a window an NTP step can neither
     * stretch nor shrink.
     *
     * @throws RuntimeException When hrtime() is unavailable and the window
     *         therefore cannot be measured. Callers on the mint path hold
     *         this inside their janitor guard: the mint survives, the
     *         failure is announced.
     */
    private static function pruneNanos(): int
    {
        if (self::$pruneClockForTests !== null) {
            return (self::$pruneClockForTests)();
        }

        $nanos = hrtime(true);
        if (!is_int($nanos)) {
            throw new RuntimeException('hrtime() is unavailable; cannot read the hub grant-prune latch.');
        }

        return $nanos;
    }

    /**
     * hub-identity-026 test seam: rewind the process-wide grants-prune latch
     * to "never swept" and optionally install an advancing fake clock
     * (callable(): int nanoseconds) so a test can pin the window without
     * sleeping a minute. Passing null restores the hrtime() default.
     *
     * The seam is what makes a PROCESS-wide latch testable at all: without it,
     * whichever test happened to run first would latch every later write-time
     * prune assertion in the same PHP process.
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

    /**
     * Retire revoked session rows older than {@see self::REVOKED_SESSION_RETENTION_SECONDS}.
     *
     * The steady-state counterpart of migration 061's deploy-time DELETE and
     * the identity-004 answer to unbounded revoked history: the family store
     * stamps `status = 'revoked'` + `revoked_at` and nothing collected the
     * rows afterwards. The predicate is the SAME shape every pruner here
     * uses — `status = 'revoked' AND revoked_at < NOW() - INTERVAL … SECOND`
     * computed on the DATABASE clock (a PHP-side horizon would drift with
     * the TZ-window flake class the estate documents), and NULL `revoked_at`
     * can never match, so an unstamped row is never collected by claim.
     *
     * The two-phase keyed sweep behind {@see KeySweeper} (non-locking
     * `SELECT id … LIMIT n`, then `DELETE … WHERE id IN (…)` — SH-053) keeps
     * deletes PK-keyed and batch-bounded; the sessions PK is `id`, and each
     * delete cascades any grant rows still hanging under the retired family,
     * which the adjudicator already treats as dead (revoked session status).
     *
     * Called from the maintenance worker's job list
     * ({@see \Phlix\Hub\Relay\IdleReaper::dbMaintenanceJobs()}), never from
     * the mint path: session rows are not per-request writes, and identity
     * reads must stay clean of side-effect deletes exactly as the live-read
     * law above keeps them clean of caches.
     *
     * @return int Rows deleted.
     */
    public function pruneRevokedSessions(): int
    {
        $sweeper = new KeySweeper(
            $this->db,
            'auth_token_sessions',
            self::PRUNE_BATCH_SIZE,
        );

        return $sweeper->sweep(
            "status = 'revoked' AND revoked_at < NOW() - INTERVAL "
                . self::REVOKED_SESSION_RETENTION_SECONDS . ' SECOND',
        );
    }

    /**
     * Mark the presented refresh token as used (rotation consumed it) —
     * and report WHO won.
     *
     * The `AND consumed_at IS NULL` guard makes the flip atomic: exactly one
     * UPDATE per grant can change the row, and this method is the arbiter
     * that says which caller it was. `true` means THIS statement flipped
     * `consumed_at` from NULL; `false` means it did not — a concurrent
     * rotation consumed the grant first (the live double-spend this port
     * closes: while the answer was `void`, the hub could not observe
     * lose-the-race and two same-grant refreshes BOTH minted), the row is
     * gone, or the vendor answered something this statement cannot vouch
     * for. Unvouchable answers (null/false — nothing measurable) read as
     * LOST so callers fail toward re-adjudication, never toward minting;
     * numeric answers read as the affected-rows count they claim (shared
     * GrantConsume law, matching the server twin's arbiter). The second call no longer
     * moving the stamp — the idempotence the grace window is measured from
     * — is unchanged law, now paired with the verdict.
     *
     * Server twin: SRV-S16. The hub-side caller that turns a `false` into a
     * fresh adjudication is AuthManager::adjudicateRefreshFamily().
     *
     * @param string $jti Presented token's `jti`.
     *
     * @return bool True when THIS call consumed the grant; false when the
     *              row was already spent, vanished, or the answer cannot be
     *              vouched for.
     */
    public function markGrantConsumed(string $jti): bool
    {
        /** @var mixed $result */
        $result = $this->db->query(
            'UPDATE auth_refresh_grants SET consumed_at = NOW() WHERE jti = :jti AND consumed_at IS NULL',
            ['jti' => $jti],
        );

        // v0.59 bank row 5 (S2-ADOPT 2.4): the local int>=1 math retires onto
        // the shared verdict vocabulary. For every shape the measured driver
        // contract can produce for an UPDATE (int rowCount; null only via an
        // unwrapped edge; false never) the answer is identical to the retired
        // line; for numeric answers the UPDATE contract never produces, the
        // enum's numeric reading now agrees with the server twin's arbiter
        // (wroteNothing-guard then `!== 0`) instead of the hub's older
        // int-only strictness — unreachable-value convergence, no live delta.
        // The bool seam itself stays by charter: callers owe a two-state
        // decision; the third (Indeterminate) state exists for seams that
        // later want to name it.
        return GrantConsume::fromWriteVerdict($result)->won();
    }

    /**
     * Advance the family's last-used watermark (display metadata for the
     * session list ONLY — deliberately not on the access-token hot path,
     * which stays a pure read).
     *
     * @param string $sessionId Family id.
     *
     * @return void
     */
    public function touchSession(string $sessionId): void
    {
        $this->db->query(
            'UPDATE auth_token_sessions SET last_used_at = NOW() WHERE id = :id',
            ['id' => $sessionId],
        );
    }

    /**
     * End exactly one family (per-device sign-out, reuse revocation).
     *
     * The carrier layer is NOT touched: per-device semantics are the whole
     * point of this capability, and the presented `jti` registry stays
     * exactly where COOKIE-DESIGN left it. Idempotent at the SQL level
     * (`AND status = 'active'`) so a double-revoke rewrites neither the
     * reason nor the timestamp.
     *
     * @param string $sessionId Family id to revoke.
     * @param string $reason    Audit context ('logout', 'refresh_token_reuse',
     *                          'user_revoked' …) — free-form, never a wire code.
     *
     * @return void
     */
    public function revokeSession(string $sessionId, string $reason): void
    {
        $this->db->query(
            "UPDATE auth_token_sessions SET status = 'revoked', revoke_reason = :reason, revoked_at = NOW()"
            . " WHERE id = :id AND status = 'active'",
            ['reason' => $reason, 'id' => $sessionId],
        );
    }

    /**
     * End EVERY family of one user — the account-wide revocation leg
     * (S-hub-identity-03b).
     *
     * Named to mirror the server twin's
     * `Phlix\Auth\TokenSessionRepository::revokeAllForUser()`, with two
     * honest hub differences: the hub carries no per-user watermark, so
     * this has exactly two production callers — the user-deletion seam in
     * {@see UserRepository::deleteGuardingLastAdmin()} and
     * {@see AuthManager::changePassword()} (S-hub-identity-21; caller
     * existence is pinned by the family suite's census test, this door's
     * cut by the password-change suite) — and it reports the affected-row
     * count so the teardown leg speaks the same `int` vocabulary as its
     * OAuth and MCP siblings instead of vanishing silently.
     *
     * Why the service leg exists even though 055's FK CASCADE already sweeps
     * `auth_token_sessions` on user deletion: CASCADE physically removes the
     * rows with no durable audit trail (no `revoke_reason`, nothing left to
     * read), it only fires on databases that actually applied the migration,
     * and the hub's delete law is that credentials go dark BEFORE the
     * identity row dies — this UPDATE inside the delete transaction is that
     * first cut, observed row-by-row by the recorder suite. The CASCADE
     * remains the storage-level belt underneath.
     *
     * Idempotent at the SQL level (`AND status = 'active'`) so a family
     * already dark keeps its original reason and timestamp untouched; the
     * empty-id guard issues NO query at all.
     *
     * @param string $userId Owner whose families all die.
     * @param string $reason Audit context carried into `revoke_reason`
     *                       ('user_deleted' from the delete seam,
     *                       'password_changed' from the self-service
     *                       rotation) — free-form, never a wire code.
     *
     * @return int Rows revoked.
     */
    public function revokeAllForUser(string $userId, string $reason): int
    {
        if ($userId === '') {
            return 0;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            "UPDATE auth_token_sessions SET status = 'revoked', revoke_reason = :reason, revoked_at = NOW()"
            . " WHERE user_id = :user_id AND status = 'active'",
            ['reason' => $reason, 'user_id' => $userId],
        );

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Does this family belong to this user? Ownership gate for the revoke
     * endpoint (a foreign family id must be indistinguishable from a missing
     * one — same 404, never a 403 oracle).
     *
     * @param string $sessionId Family id from the path.
     * @param string $userId    Authenticated requester.
     *
     * @return bool
     */
    public function sessionBelongsToUser(string $sessionId, string $userId): bool
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id FROM auth_token_sessions WHERE id = :id AND user_id = :user_id',
            ['id' => $sessionId, 'user_id' => $userId],
        );
        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return false;
        }

        return ($rows[0]['id'] ?? null) !== null;
    }

    /**
     * The user's still-alive families, newest activity first — the payload
     * behind GET /api/v1/auth/sessions.
     *
     * Deliberately active-only: a revoked family has already done its job (the
     * client saw the 204); resurrecting it in the list would invite "revive"
     * questions this schema has no answer for.
     *
     * Bounded at {@see self::MAX_LISTED_SESSIONS} (D1a cure twin leg two):
     * the query is the picker's live view, not an archive, and an unbounded
     * list hands a pathological account an unbounded page. The ceiling is
     * capability-neutral — every family past the newest 200 is still
     * individually revocable by id through the DELETE endpoint.
     *
     * The sort keys on COALESCE(last_used_at, created_at), not the bare column
     * (hub-identity-025): a family that has never rotated has no use to sort
     * by, and MySQL puts NULL last on a DESC page — so the just-signed-in
     * device is the row a user pruning "old" sessions cannot see, and the
     * password-reset drain in {@see AuthManager::completePasswordReset()}
     * iterates exactly this list. Creation is that family's only activity and
     * the honest fallback key. On the 055 shape `last_used_at` is NOT NULL
     * DEFAULT CURRENT_TIMESTAMP, so a fresh row already carries its mint
     * instant: the COALESCE states the ordering guarantee in the query instead
     * of inheriting it from a column default a hand-patched deploy could
     * widen. The trade is the sort expression no longer matches the 061
     * composite's trailing column, so that index serves the (user_id, status)
     * pair and the page is filesorted — the cost identity-025 accepts to keep
     * the newest device on it.
     *
     * @param string $userId Owner.
     *
     * @return list<array{id: string, created_at: string, last_used_at: string,
     *     device_type: string|null, device_name: string|null}>
     */
    public function listActiveSessions(string $userId): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT id, created_at, last_used_at, device_type, device_name'
            . " FROM auth_token_sessions WHERE user_id = :user_id AND status = 'active'"
            . ' ORDER BY COALESCE(last_used_at, created_at) DESC'
            . ' LIMIT ' . self::MAX_LISTED_SESSIONS,
            ['user_id' => $userId],
        );
        if (!is_array($rows)) {
            return [];
        }

        $sessions = [];
        /** @var mixed $raw */
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            // Shape proven by the SELECT's fixed column list (same boundary
            // narrowing as findGrant()); timestamps arrive as MySQL
            // DATETIME->string, the two device columns are the only NULLs.
            /** @var array{id: string, created_at: string, last_used_at: string, device_type: string|null, device_name: string|null} $row */
            $row = $raw;
            $sessions[] = [
                'id' => $row['id'],
                'created_at' => $row['created_at'],
                'last_used_at' => $row['last_used_at'],
                'device_type' => $row['device_type'] ?? null,
                'device_name' => $row['device_name'] ?? null,
            ];
        }

        return $sessions;
    }
}
