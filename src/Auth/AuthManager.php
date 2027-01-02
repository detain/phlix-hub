<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use InvalidArgumentException;
use Phlix\Hub\Common\Env\EnvConfig;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Shared\Auth\FamilyRefusalReason;
use Phlix\Shared\Auth\SessionFamily;
use Phlix\Shared\Events\Auth\UserCreated;
use Phlix\Shared\Events\Auth\UserLoggedIn;
use Phlix\Shared\Events\Auth\UserLoggedOut;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Orchestrates the hub's user-account lifecycle: register, login, refresh,
 * logout, password reset (Phase 1), plus the race-free auto-promotion of the
 * first registered user to admin.
 *
 * Each lifecycle method:
 *
 *  - persists or validates state through {@see UserRepository},
 *  - mints / validates tokens through {@see JwtHandler},
 *  - records every action through {@see AuditLogger}, and
 *  - dispatches the matching `Phlix\Shared\Events\Auth\*` event on the
 *    optional PSR-14 dispatcher.
 *
 * @package Phlix\Hub\Auth
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class AuthManager
{
    /** @var int Floor of the shared username contract ({@see usernameContractFailure()}). */
    public const int USERNAME_MIN_LENGTH = 3;

    /** @var int Ceiling of the shared username contract ({@see usernameContractFailure()}). */
    public const int USERNAME_MAX_LENGTH = 50;

    /**
     * Env override naming the directory the password-reset hand-off files land
     * in (finding phlix-hub-edge-052).
     */
    private const string RESET_HANDOFF_ENV = 'HUB_RESET_HANDOFF_DIR';

    /** Default hand-off directory, relative to the install's `var/` data path. */
    private const string RESET_HANDOFF_SUBDIR = 'password-resets';

    /** Mode of a hand-off file: owner read/write only — it holds a live credential. */
    private const int RESET_HANDOFF_FILE_MODE = 0600;

    /** Mode of the directory holding them: owner-only, no group, no world. */
    private const int RESET_HANDOFF_DIR_MODE = 0700;

    /**
     * Width of the refresh-replay grace window (seconds) — the server's CP-005
     * design constant mirrored hub-side (CP-029 / D-1a). One number rules the
     * store read ({@see TokenSessionRepository::findGrant()}) AND the mint
     * stamp: a consumed grant replayed within this window is the benign
     * multi-tab race and rotates on; outside it, it is reuse and the family
     * dies. The hub has no in-process rotation memo (deviation from the
     * server, recorded in the twin register). Single-sourced to the shared
     * kernel at v0.56.0 ({@see SessionFamily::ROTATION_GRACE_SECONDS}) — the
     * same literal 10, now shared-side SSOT so the twin ladder cannot drift.
     * The OAuth refresh arm joined that same seam in S-hub-identity-10
     * ({@see \Phlix\Hub\OAuth\OAuthTokenService::REFRESH_REUSE_GRACE_SECONDS}),
     * so one window governs rotation races for both credential ladders.
     */
    private const int ROTATION_GRACE_SECONDS = SessionFamily::ROTATION_GRACE_SECONDS;

    /**
     * Dated retirement cutoff for the two legacy silent-accept refresh arms
     * (S-identity-015, findings hub-identity-017 / hub-identity-018): a
     * wall-clock unix instant, NOT a duration — the comparison is
     * `time() > cutoff` against an absolute calendar date, so the estate's
     * monotonic-clock law for measured intervals does not apply here (and
     * hrtime, being monotonic from an arbitrary origin, could not express
     * "is it past 2027-06-01" in the first place).
     *
     * 1811808000 = 2027-06-01T00:00:00Z. Rationale: refresh `jti` stamping
     * has shipped on every hub mint since the auth MVP (9d242e5e,
     * 2026-05-17) — migration 047 (bcbad51c, 2026-09-28) added the
     * REVOCATION REGISTRY that consumes the jti, not the stamp itself —
     * and `sid` session families with 055 (c0ed2c28, 2026-11-10); every
     * pre-MVP/pre-055 token's life is bounded by one refresh TTL (default
     * 604800s, the
     * same horizon the key-rotation law in {@see JwtHandler} already
     * cites for retiring pre-rotation grants). A hub that shipped either
     * claim-stamp more than a TTL before this date holds no live
     * claim-less credential, so the retirement executes nobody — it only
     * closes the written end hub-identity-018 asked for. Operators move
     * the instant via `config/auth.php` `legacy_refresh_cutoff` /
     * HUB_JWT_LEGACY_REFRESH_CUTOFF.
     *
     * ⚠ TRIPWIRE: once the wall clock passes this date, the retirement
     * fires. The estate's incidental legacy pins no longer ride on this
     * default being in the future (S-identity-015 r1: they pass an
     * explicit far-future cutoff through the seam), so the alarm lives in
     * LegacyRefreshCutoffTest's default-cutoff boundary pin — when THAT
     * pin reddens, the fix is to delete the legacy arms and their pins in
     * one booked step, never to quietly move the constant back.
     */
    public const int LEGACY_REFRESH_CUTOFF_DEFAULT = 1811808000;

    /**
     * Audit-vocabulary reason for the sid-less retirement arm
     * (hub-identity-018). Deliberately a hub-side literal, not a new
     * {@see FamilyRefusalReason} case: that enum is the shared audit
     * vocabulary in phlix-shared and adding members to it is an
     * owner-gated queue row, not a side effect of this seat. The literal
     * stays in the same `refresh_*` snake as the cases beside it; the wire
     * text remains the collapsed one either way (no-probe law).
     */
    private const string LEGACY_SID_RETIREMENT_REASON = 'refresh_legacy_sid_missing';

    /**
     * Primary key of the one-row first-admin election guard
     * (`auth_signup_guard`, migration 047).
     */
    private const string FIRST_ADMIN_GUARD_KEY = 'first-admin-election';

    /**
     * @param UserRepository                $userRepository
     * @param JwtHandler                    $jwtHandler
     * @param AuditLogger                   $auditLogger
     * @param StructuredLogger              $logger
     * @param RateLimiterInterface          $rateLimiter        Bounded, TTL-windowed login
     *                                                          attempt counter keyed by the
     *                                                          real client IP (finding B1 —
     *                                                          replaces the old unbounded
     *                                                          `static array` map).
     * @param EventDispatcherInterface|null $eventDispatcher    Optional PSR-14 dispatcher.
     * @param Connection|null               $db                 Optional DB handle so the
     *                                                          first-admin election can run
     *                                                          on its own transaction.
     * @param RateLimiterInterface|null     $signupRateLimiter  Optional global attempt cap
     *                                                          on account creation (the
     *                                                          `rate_limiter.signup` profile,
     *                                                          3 / 3600s per IP). Null keeps
     *                                                          register unthrottled — unit
     *                                                          tests only; production wiring
     *                                                          always injects it.
     * @param bool                          $signupsEnabled     When false, `register()`
     *                                                          throws {@see SignupsDisabledException}
     *                                                          before any crypto work.
     * @param RefreshTokenRevocationService|null $revocations   Optional jti revocation
     *                                                          registry consulted by
     *                                                          `refresh()` and written by
     *                                                          `logout()` (migration 047).
     * @param (callable(): ?bool)|null          $signupsDisabledResolver Optional LIVE
     *                                                          gate consulted BEFORE the
     *                                                          boot-time `$signupsEnabled`
     *                                                          flag: returns `?bool` —
     *                                                          true = registrations closed,
     *                                                          null = "no live answer, use
     *                                                          the flag". Wired by
     *                                                          AuthServicesProvider to read
     *                                                          the `auth.signups_disabled`
     *                                                          hub setting so an admin
     *                                                          toggle applies to the very
     *                                                          next request without a
     *                                                          restart; any throw from it
     *                                                          degrades to the flag
     *                                                          (fail-safe: a settings-read
     *                                                          outage must not change what
     *                                                          the env already dictates).
     * @param TokenSessionRepository|null $tokenSessions     Optional CP-029 / D-1a
     *                                                          session-family store. When
     *                                                          wired, every mint stamps an
     *                                                          `sid` claim, registers the
     *                                                          minted refresh `jti` as a
     *                                                          grant, and every family-
     *                                                          carrying refresh is
     *                                                          adjudicated (reuse → family
     *                                                          death). Null keeps the
     *                                                          pre-055 wire byte-ident.
     *                                                          Like `$revocations` above,
     *                                                          this MUST be passed by the
     *                                                          explicit AuthServicesProvider
     *                                                          factory — a silently-unwired
     *                                                          store would disable theft
     *                                                          detection while every other
     *                                                          signal stayed green; pinned
     *                                                          by AuthTokenSessionWiringGuardTest.
     * @param PasswordResetService|null     $passwordResets    Token store for the
     *                                                          self-service recovery
     *                                                          flow. Unlike the two
     *                                                          stores above a null is
     *                                                          SAFE: the manager then
     *                                                          LAZILY builds one over
     *                                                          its own $txn handle
     *                                                          (same-connection init —
     *                                                          structurally impossible
     *                                                          to be silently unwired),
     *                                                          so the provider pin-set
     *                                                          is unchanged.
     * @param int                           $legacyRefreshCutoff Dated retirement
     *                                                          cutoff for the legacy
     *                                                          silent-accept refresh
     *                                                          arms — wall-clock unix
     *                                                          instant, see
     *                                                          {@see self::LEGACY_REFRESH_CUTOFF_DEFAULT}.
     *                                                          Production reads it
     *                                                          from config/auth.php
     *                                                          through the provider;
     *                                                          the parameter exists so
     *                                                          tests drive both sides
     *                                                          of the date without
     *                                                          waiting or sleeping.
     * @param SignupWindow|null             $signupWindow       S-hub-edge-35
     *                                                          (phlix-hub-edge-053): the
     *                                                          time-box on the open
     *                                                          posture. Null (unit
     *                                                          tests, a bare
     *                                                          construction) means NO
     *                                                          box — the pre-35 posture,
     *                                                          decided by the flag and
     *                                                          the settings row alone.
     *                                                          Production wiring passes
     *                                                          the window parsed from
     *                                                          config/auth.php; the
     *                                                          class carries its own
     *                                                          clock seam, so a test
     *                                                          advances the deadline
     *                                                          instead of sleeping.
     */
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly JwtHandler $jwtHandler,
        private readonly AuditLogger $auditLogger,
        private readonly StructuredLogger $logger,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?Connection $db = null,
        private readonly ?RateLimiterInterface $signupRateLimiter = null,
        private readonly bool $signupsEnabled = true,
        private readonly ?RefreshTokenRevocationService $revocations = null,
        ?callable $signupsDisabledResolver = null,
        private readonly ?TokenSessionRepository $tokenSessions = null,
        ?PasswordResetService $passwordResets = null,
        private readonly int $legacyRefreshCutoff = self::LEGACY_REFRESH_CUTOFF_DEFAULT,
        ?SignupWindow $signupWindow = null,
    ) {
        // `callable` is not a legal property type in PHP — the seam is stored
        // as a native \Closure, coerced at this boundary (review hub Major 34
        // tail), mirroring JwtHandler::$ttlResolver.
        $this->signupsDisabledResolver = $signupsDisabledResolver === null
            ? null
            : \Closure::fromCallable($signupsDisabledResolver);
        // Mutable (not promoted): the lazy same-connection fallback below
        // replaces a null — same storage pattern as the resolver seam.
        $this->passwordResets = $passwordResets;
        // Non-promoted for the same reason as $bootInstant in SignupWindow:
        // the null arm resolves to a default object, which a promoted parameter
        // default cannot express without constructing it at every call site.
        $this->signupWindow = $signupWindow ?? SignupWindow::unbudgeted();
    }

    /**
     * The signup time-box consulted by {@see registrationsAreClosed()}. Null
     * wiring arrives as {@see SignupWindow::unbudgeted()} — no deadline, so an
     * unwired manager behaves exactly as it did before S-hub-edge-35.
     */
    private readonly SignupWindow $signupWindow;

    /**
     * Live signup-gate resolver — see the constructor documentation. Null
     * means "no live store wired"; the boot-time `$signupsEnabled` flag decides.
     *
     * Stored as a native \Closure (review hub Major 34 tail): the constructor
     * accepts any callable and coerces at the boundary.
     *
     * @var \Closure(): ?bool|null
     */
    private ?\Closure $signupsDisabledResolver;

    /**
     * Reset-token store — see the constructor documentation. Null means the
     * lazy fallback: the first use builds it over this manager's own $txn
     * connection handle.
     */
    private ?PasswordResetService $passwordResets;

    /**
     * The reset-token store, lazily built over the manager's own transactional
     * handle when the provider did not pass one (see the constructor note).
     *
     * @throws RuntimeException When neither a store nor a connection exists —
     *                          the recovery flow cannot run credential-less.
     */
    private function resets(): PasswordResetService
    {
        if ($this->passwordResets !== null) {
            return $this->passwordResets;
        }

        if ($this->db === null) {
            throw new RuntimeException(
                'Password resets require the transactional connection — AuthManager was constructed without one.',
            );
        }

        return $this->passwordResets = new PasswordResetService($this->db);
    }

    /**
     * Build the per-IP leg of the two-leg login rate-limit budget. Empty/unknown
     * IPs collapse to a single shared bucket rather than going unlimited.
     *
     * S-hub-identity-01: this is the IP dimension only. The account dimension
     * ({@see accountRateLimitKey()}) rides the SAME limiter instance and the
     * same 5 / 900 profile budget, so spending either leg refuses further
     * attempts until the window passes.
     */
    private static function rateLimitKey(string $clientIp): string
    {
        $ip = $clientIp !== '' ? $clientIp : 'unknown';
        return 'auth:login:' . $ip;
    }

    /**
     * Build the per-account leg of the login budget (S-hub-identity-01,
     * finding phlix-hub-identity-001) — or `''` when no account dimension is
     * in play, which means "IP leg only, no second peek/hit".
     *
     * Keyed on the 16-char hex {@see AuditLogger::identifierFingerprint()} of
     * the SUBMITTED identifier (username-or-email as typed, or the user id on
     * the change-password door), never the plaintext — the same redaction
     * shape the audit trail already uses. Keying on the submitted string is
     * what keeps the forgot-password arms collapse-symmetric: known and
     * unknown addresses charge the identical key, so bucket behaviour is not
     * an existence oracle.
     *
     * Registered in the profile catalogue at
     * {@see RateLimitProfiles::LOGIN_ACCOUNT_KEY_PREFIX}; S11's OAUTH_TOKEN
     * account leg follows this shape.
     */
    private static function accountRateLimitKey(string $identifier): string
    {
        return $identifier === ''
            ? ''
            : RateLimitProfiles::LOGIN_ACCOUNT_KEY_PREFIX . AuditLogger::identifierFingerprint($identifier);
    }

    /**
     * Email-shape boolean for the pseudonymized failed-auth audits
     * (S-hub-identity-22, finding phlix-hub-identity-027): an investigator
     * learns whether the submitted identifier was email-shaped without the
     * trail ever storing the identifier itself. Same FILTER_VALIDATE_EMAIL
     * idiom as the register() door; the claim describes the SUBMISSION shape,
     * not which repository lookup resolves an account.
     */
    private static function identifierIsEmail(string $identifier): bool
    {
        return filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Correlation fingerprint of a raw password-reset token for the log
     * channel (finding phlix-hub-once-009, HUB-OBS-003).
     *
     * The reset token is a single-use bearer credential that unlocks an
     * account's password, so it never enters a log line: this is the first 16
     * hex chars of its SHA-256, the estate hashing idiom already used by
     * {@see AuditLogger::identifierFingerprint()} and by the R20-04 claim-code
     * fingerprints. Not a secret hash — the token's own one-way hash is the
     * stored fact.
     *
     * Correlation is exact, not approximate: {@see
     * PasswordResetService::issue()} persists `token_hash = hash('sha256',
     * $rawToken)`, so this prefix matches the leading 16 chars of that column.
     * An investigator holding a suspicious log line can therefore pin (or rule
     * out) the DB row behind it without the trail ever carrying the spendable
     * secret.
     */
    private static function resetTokenFingerprint(string $rawToken): string
    {
        return substr(hash('sha256', $rawToken), 0, 16);
    }

    /**
     * Directory the password-reset hand-off files land in (finding
     * phlix-hub-edge-052).
     *
     * `HUB_RESET_HANDOFF_DIR` overrides. The default is `var/password-resets`
     * inside the install — the same data path that already carries the pid and
     * status files (`config/server.php`) and the MCP e2e token dump, and
     * outside the served document root (`public/`), so no HTTP reader reaches
     * it. Read per call, never memoised: a long-lived worker must pick up an
     * operator's env change the way every other dial read at this boundary
     * does.
     */
    private function resetHandoffDir(): string
    {
        return EnvConfig::text(
            self::RESET_HANDOFF_ENV,
            dirname(__DIR__, 2) . '/var/' . self::RESET_HANDOFF_SUBDIR,
        );
    }

    /**
     * Write the spendable reset secret to a 0600 one-time hand-off file under
     * the data path (finding phlix-hub-edge-052).
     *
     * This is the outlet the log channel used to be, minus the leak. Since
     * phlix-hub-once-009 stripped the raw token from the log line the secret
     * had NO outlet at all — which cured the durability problem this finding
     * names (var/logs is tailable through the admin log surface and hoarded by
     * every backup and shipper, so a logged secret is a persisted one) but
     * removed the recovery door with it: with no mail transport an operator
     * holding a forgot-request had nothing to hand the member except the admin
     * reset. A 0600 file under the data path is the door that satisfies both
     * laws — owner-readable from birth (`tempnam()` is 0600 whatever the umask,
     * then an explicit chmod, the same idiom as
     * {@see \Phlix\Hub\Hub\Ed25519KeyManager::writeSecretAtomically()}),
     * renamed into place so a crash never leaves a half-written secret at the
     * final path, and named with the token's own fingerprint so the file lines
     * up with the log line that points at it.
     *
     * Failure is loud but never fatal: a filesystem refusal must not turn the
     * known arm of {@see requestPasswordReset()} into a distinguishable
     * outcome — that asymmetry is the enumeration oracle — so the caller gets
     * `null` and the trail gets an error line instead.
     *
     * @param string $userId   Account the mint belongs to (written into the
     *                         file for the operator; never into a filename).
     * @param string $rawToken The spendable secret.
     *
     * @return string|null Absolute path of the hand-off file, or null when it
     *                     could not be written.
     */
    private function writeResetHandoffFile(string $userId, string $rawToken): ?string
    {
        $dir = $this->resetHandoffDir();

        try {
            if (!is_dir($dir) && !@mkdir($dir, self::RESET_HANDOFF_DIR_MODE, true) && !is_dir($dir)) {
                return null;
            }

            $tmp = @tempnam($dir, 'reset-');
            if ($tmp === false) {
                return null;
            }

            $body = "phlix-hub password reset hand-off — SINGLE USE, delete after reading\n"
                . 'user_id: ' . $userId . "\n"
                . 'token: ' . $rawToken . "\n"
                . 'expires_in_seconds: ' . PasswordResetService::RESET_TTL_SECONDS . "\n"
                . 'issued_at: ' . date('c') . "\n";

            if (@file_put_contents($tmp, $body) === false) {
                @unlink($tmp);
                return null;
            }

            // tempnam() is already 0600; the chmod keeps the guarantee
            // explicit if that ever changes.
            @chmod($tmp, self::RESET_HANDOFF_FILE_MODE);

            $final = $dir . '/' . basename($tmp) . '-' . self::resetTokenFingerprint($rawToken) . '.txt';
            if (!@rename($tmp, $final)) {
                @unlink($tmp);
                return null;
            }

            return $final;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Build the per-IP signup rate-limit bucket key. Same collapse rule as
     * {@see rateLimitKey()}.
     */
    private static function signupRateLimitKey(string $clientIp): string
    {
        $ip = $clientIp !== '' ? $clientIp : 'unknown';
        return 'auth:signup:' . $ip;
    }

    /**
     * Reject the attempt if EITHER login-budget leg (client IP, or the
     * submitted account) is already over the limit, WITHOUT recording an
     * attempt (the attempt itself is counted only on failure via
     * {@see recordFailedAttempt()}). Preserves the historical semantics: once
     * the threshold of failures within the window is reached on either leg,
     * subsequent attempts are blocked until the window resets.
     *
     * Both refusals carry the identical envelope (same exception, same
     * resetAt/remaining shape) — which leg tripped is not a distinguishable
     * outcome, so the account leg leaks nothing about account existence.
     *
     * @throws RateLimitException When the rate limit is exceeded.
     */
    private function checkRateLimit(string $clientIp, string $identifier = ''): void
    {
        foreach ([self::rateLimitKey($clientIp), self::accountRateLimitKey($identifier)] as $key) {
            if ($key === '') {
                continue;
            }
            $state = $this->rateLimiter->peek($key);
            if ($state->limited) {
                throw new RateLimitException(
                    resetAt: $state->resetAt,
                    remaining: 0,
                );
            }
        }
    }

    /**
     * Record a failed authentication attempt against BOTH login-budget legs:
     * the client IP, and — when an identifier was submitted — the account.
     *
     * Parity with {@see checkSignupRateLimit()}'s hit-every-attempt model:
     * every failure at this door is charged, symmetric arms included, so the
     * per-account counter cannot be sidestepped by rotating source IPs.
     */
    private function recordFailedAttempt(string $clientIp, string $identifier = ''): void
    {
        $this->rateLimiter->hit(self::rateLimitKey($clientIp));
        $accountKey = self::accountRateLimitKey($identifier);
        if ($accountKey !== '') {
            $this->rateLimiter->hit($accountKey);
        }
    }

    /**
     * Clear the per-account leg of the login budget after this account's own
     * successful auth (S-hub-identity-01, findings phlix-hub-identity-001/-024).
     *
     * The old clear took the client IP and reset the SHARED IP bucket — which
     * laundered every pending failure recorded there against OTHER accounts
     * (an attacker four-strikes deep on a victim was restored to a clean
     * budget by any successful login at the same IP, including the victim's
     * own). The clear is now scoped to the (ip, account) pair actually
     * exercised: the exercising account's own leg is reset, and the IP bucket
     * — which carries the collective history of every account tried from that
     * address — is never touched. A returning member still gets a clean per-
     * account budget; they were never blocked by their own successes.
     */
    private function clearRateLimit(string $identifier): void
    {
        $accountKey = self::accountRateLimitKey($identifier);
        if ($accountKey !== '') {
            $this->rateLimiter->reset($accountKey);
        }
    }

    /**
     * Count every signup attempt for the client IP and refuse when the bucket
     * is over budget. Unlike login (which counts only failures so a legitimate
     * user is never penalised), signup caps TOTAL attempts: a successfully
     * created account is exactly the event the limit exists to bound, and each
     * attempt costs an Argon2id hash on a path anyone can hit.
     *
     * @throws RateLimitException When the client IP is over the signup budget.
     */
    private function checkSignupRateLimit(string $clientIp): void
    {
        if ($this->signupRateLimiter === null) {
            return;
        }
        $state = $this->signupRateLimiter->hit(self::signupRateLimitKey($clientIp));
        if ($state->limited) {
            throw new RateLimitException(
                resetAt: $state->resetAt,
                remaining: $state->remaining,
            );
        }
    }

    /**
     * Whether self-service registration is closed RIGHT NOW.
     *
     * Precedence (auth spec-debt fix, 2026-09-29): the live
     * `auth.signups_disabled` hub setting answers first when a resolver is
     * wired and reachable; otherwise the boot-time `HUB_SIGNUPS_ENABLED`
     * flag decides. Concretely:
     *
     *  1. resolver returns `bool` → that is the effective gate (the resolver
     *     itself composes override-row → config-default, so "no settings row"
     *     already falls through to the env-derived default and the historical
     *     precedence is preserved without a second lookup here);
     *  2. resolver returns `null` (no DB pool — unit tests, CLI) → flag;
     *  3. resolver THROWS (DB down, bad row) → flag, fail-safe: a settings
     *     outage must never brick registration beyond what the env dictates.
     *     Mirrors the JwtHandler TTL-resolver doctrine — "token minting must
     *     never fail because a settings lookup did", applied to signup.
     *
     * S-hub-edge-35 (phlix-hub-edge-053) adds a CEILING in front of all three:
     * when the signup time-box has expired, registrations are closed whatever
     * the dials above say. The window can only ever close registration
     * earlier, never open it — an expired box with `auth.signups_disabled`
     * false still refuses, and an unexpired box with the env closed still
     * refuses. A refusal the window decides wears the same
     * `403 auth.signups_disabled` frame as every other closed answer, so no
     * caller learns which dial shut it.
     *
     * Evaluated before ANY hashing, limiter, or repository work.
     */
    private function registrationsAreClosed(): bool
    {
        if (!$this->signupWindow->isOpen()) {
            return true;
        }

        if ($this->signupsDisabledResolver === null) {
            return !$this->signupsEnabled;
        }

        try {
            $live = ($this->signupsDisabledResolver)();
        } catch (Throwable) {
            return !$this->signupsEnabled;
        }

        return $live === null ? !$this->signupsEnabled : $live;
    }

    /**
     * Register a fresh account.
     *
     * @param string $username Chosen username (3-50 chars).
     * @param string $email    Email; must pass {@see FILTER_VALIDATE_EMAIL}.
     * @param string $password Plain password (8-4096 chars). Hashed with Argon2ID.
     * @param string $clientIp Real client IP the signup limiter buckets on
     *                         (empty disables only the IP granularity, never
     *                         the cap — unknown IPs share one bucket).
     *
     * @return array{access_token:string,refresh_token:string,token_type:string,expires_in:int,user:array<string,mixed>,claims:array<string,mixed>}
     *
     * @throws SignupsDisabledException When self-service registration is off.
     * @throws RateLimitException       When the client IP exceeded the signup budget.
     * @throws InvalidArgumentException When validation fails or the email/username is already taken.
     */
    public function register(string $username, string $email, string $password, string $clientIp = ''): array
    {
        if ($this->registrationsAreClosed()) {
            throw new SignupsDisabledException('Registration is disabled on this hub');
        }
        $usernameFailure = self::usernameContractFailure($username);
        if ($usernameFailure !== null) {
            throw new InvalidArgumentException($usernameFailure);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid email format');
        }
        self::assertPasswordPolicy($password);

        $this->checkSignupRateLimit($clientIp);

        if ($this->userRepository->usernameExists($username)) {
            throw new InvalidArgumentException('Username already taken');
        }
        if ($this->userRepository->emailExists($email)) {
            throw new InvalidArgumentException('Email already registered');
        }

        // Minor 45: the CPU-bound Argon2id digest is computed BEFORE the
        // transaction opens — hashing inside BEGIN..COMMIT stretched the
        // signup-election gap locks across pure CPU work. Pure function of
        // $password; the insert below now rides the precomputed arm. B-06:
        // the mint goes through the SSOT so the canonical cost parameters
        // are explicit, never host-ini-dependent.
        $passwordHash = PasswordHasher::hash($password);

        $db = $this->db;
        if ($db !== null) {
            $db->beginTrans();
        }

        try {
            $userId = $this->userRepository->create([
                'username'      => $username,
                'email'         => $email,
                'password_hash' => $passwordHash,
                'display_name'  => $username,
            ]);

            // identity-017: the fallback arm must share the atomic arm's
            // post-insert denominator. `create()` has already written this
            // row, so a lone first user counts ITSELF: `=== 0` was read
            // pre-insert and could never crown anybody. `<= 1` is the same
            // test the election applies inside the transaction (below, and
            // at the electFirstAdminAtomically tail).
            $isFirstUser = $db !== null
                ? $this->electFirstAdminAtomically($userId)
                : $this->userRepository->countUsers() <= 1;

            if ($isFirstUser) {
                $this->userRepository->setAdmin($userId, true);
                $this->logger->info('Promoted first user to admin', [
                    'user_id'  => $userId,
                    'username' => $username,
                ]);
            }

            if ($db !== null) {
                $db->commitTrans();
            }
        } catch (Throwable $e) {
            if ($db !== null) {
                try {
                    $db->rollBackTrans();
                } catch (Throwable $rollbackError) {
                    $this->logger->error('Failed to roll back failed registration', [
                        'username'       => $username,
                        'rollback_error' => $rollbackError->getMessage(),
                    ]);
                }
            }

            // identity-016: the exists-probes above are TOCTOU by nature — a
            // concurrent signup can slip between probe and INSERT. The unique
            // index (`uk_users_username` / `uk_users_email`) is the real
            // arbiter; when it fires, the DB handle surfaces the vendor's
            // re-wrap (SQLSTATE 23000, message embedding the raw statement —
            // and with it the password digest). Losing that race is NOT a
            // server fault: map it onto the exact InvalidArgument the probe
            // path emits, so the signup endpoint answers the byte-identical
            // 400 validation frame and the wire stays enumeration-proof.
            // Nothing derived from the vendor message escapes this method.
            $dupeKey = self::duplicateRegistrationKey($e);
            if ($dupeKey !== null) {
                $this->logger->info('Signup lost the unique-index race', [
                    'field' => $dupeKey,
                ]);
                if ($dupeKey === 'username') {
                    throw new InvalidArgumentException('Username already taken');
                }
                throw new InvalidArgumentException('Email already registered');
            }

            $this->logger->error('User registration failed', [
                'username' => $username,
                'error'    => $e->getMessage(),
            ]);
            throw $e;
        }

        $this->logger->info('User registered', ['user_id' => $userId, 'username' => $username]);
        $this->auditLogger->logSignup($userId, $username, $email, $clientIp);
        $this->dispatchUserCreated($userId, $username, $email);

        return $this->createAuthResponse($userId);
    }

    /**
     * Recognise a unique-index violation on the `users` registration keys.
     *
     * The workerman/mysql handle re-wraps driver errors as a PDOException
     * carrying SQLSTATE (23000) as its code and the full statement — digest
     * included — in its message. We match on code + 'Duplicate entry' +
     * the index name (message inspection, never an exception-class import
     * of the PDO family, per hub doctrine) and return only which key
     * collided. An unrecognised duplicate (some future third index) is
     * deliberately NOT mapped — it fails loud as a server fault rather
     * than laundering an unmodelled state into a 400.
     *
     * @return 'username'|'email'|null
     */
    private static function duplicateRegistrationKey(Throwable $e): ?string
    {
        if ((string) $e->getCode() !== '23000') {
            return null;
        }
        $message = $e->getMessage();
        if (!str_contains($message, 'Duplicate entry')) {
            return null;
        }
        if (str_contains($message, 'uk_users_username')) {
            return 'username';
        }
        if (str_contains($message, 'uk_users_email')) {
            return 'email';
        }
        return null;
    }

    /**
     * Race-free first-admin election.
     *
     * The old code read `countUsers() === 0` OUTSIDE the transaction, so two
     * concurrent registrations could both see zero and both self-elect. The
     * election is now decided by a one-row INSERT on the `auth_signup_guard`
     * PRIMARY KEY: InnoDB's duplicate-key check serialises rival inserters
     * (each blocks until the guard holder commits or rolls back), and the
     * winner is then read back from the same connection — the row carries the
     * electee's id, so `guard.user_id === $userId` is the verdict. (The
     * affected-rows signal is unusable here: workerman's `query()` returns
     * `lastInsertId()` — `'0'` on this auto-increment-less table — for an
     * INSERT and `null` for an IGNORE-duplicate, so only the read-back
     * distinguishes win from lose.)
     *
     * Winning the row alone is not enough — on an upgraded install the users
     * table already has rows while the guard table is empty, and the next
     * newcomer must NOT inherit the first-admin crown. So the winner is
     * promoted only when it is also alone in `users` at election time
     * (`countUsers() <= 1`, counting its own just-created row). The residual
     * failure mode is fail-SAFE: two simultaneous bootstrap registrations can
     * leave the hub with zero admins (recoverable by operator), never with
     * two.
     *
     * Runs on the dedicated 'txn' connection inside the caller's transaction,
     * so a rolled-back registration releases the guard for a retry.
     */
    private function electFirstAdminAtomically(string $userId): bool
    {
        $db = $this->db;
        if ($db === null) {
            return false;
        }

        // The return value of the INSERT is deliberately unread: on this
        // auto-increment-less table it cannot distinguish 'I won' ('0' =
        // lastInsertId) from 'someone already holds the row' (null). The
        // race-free signal is that this call BLOCKS until any rival guard
        // holder commits or rolls back; the read-back on the same connection
        // then sees the settled truth.
        $db->query(
            'INSERT IGNORE INTO auth_signup_guard (guard_key, user_id) VALUES (:guard_key, :user_id)',
            ['guard_key' => self::FIRST_ADMIN_GUARD_KEY, 'user_id' => $userId],
        );

        /** @var mixed $rows */
        $rows = $db->query(
            'SELECT user_id FROM auth_signup_guard WHERE guard_key = :guard_key LIMIT 1',
            ['guard_key' => self::FIRST_ADMIN_GUARD_KEY],
        );

        $holder = '';
        if (is_array($rows) && isset($rows[0]) && is_array($rows[0])) {
            /** @var mixed $holderRaw */
            $holderRaw = $rows[0]['user_id'] ?? null;
            $holder = is_string($holderRaw) ? $holderRaw : '';
        }
        $wonGuard = $holder === $userId && $holder !== '';

        return $wonGuard && $this->userRepository->countUsers() <= 1;
    }

    /**
     * Authenticate a user with credentials.
     *
     * @param string $usernameOrEmail Either the username or the email — looked up against both indexes.
     * @param string $password        Plain password.
     * @param string $clientIp        Real client IP (from `Request::getTrustedClientIp()`); the IP
     *                                leg the login limiter buckets on. Distinct from `$deviceId`.
     * @param string $deviceId        Opaque device/session identifier (no formal session rows yet).
     *
     * @return array{access_token:string,refresh_token:string,token_type:string,expires_in:int,user:array<string,mixed>,claims:array<string,mixed>}
     *
     * @throws InvalidArgumentException When the credentials do not match.
     * @throws RateLimitException       When either leg of the login budget — the client
     *                                  IP or the submitted account — is spent.
     */
    public function login(string $usernameOrEmail, string $password, string $clientIp, string $deviceId = ''): array
    {
        $this->checkRateLimit($clientIp, $usernameOrEmail);

        $user = $this->userRepository->findByUsername($usernameOrEmail);
        if ($user === null) {
            $user = $this->userRepository->findByEmail($usernameOrEmail);
        }

        if ($user === null) {
            // Equalise against the bad-password path: an unknown identifier
            // still pays one Argon2id verification, so response time cannot
            // enumerate accounts. B-06: the burn lives on the repository
            // (deterministic canonical-cost dummy constant) so entry points
            // beyond this one inherit the equalisation.
            $this->userRepository->burnPasswordVerifyTime($password);
            $this->recordFailedAttempt($clientIp, $usernameOrEmail);
            // S-hub-once-08: the tried identifier ships as a correlation
            // fingerprint — a plaintext unknown-username guess never enters
            // the audit trail. S-hub-identity-22 completes the pseudonym: the
            // row also carries the username/email SHAPE as a boolean, so a
            // brute-force profile (email spraying vs. username guessing) is
            // readable from the trail without recovering any identifier.
            $this->auditLogger->logFailedAuth('unknown_user', [
                'identifier_fp'       => AuditLogger::identifierFingerprint($usernameOrEmail),
                'identifier_is_email' => self::identifierIsEmail($usernameOrEmail),
                'device_id'           => $deviceId,
            ], $clientIp);
            throw new InvalidArgumentException('Invalid username or password');
        }

        $userId = self::asString($user['id'] ?? null);
        // hub-identity-028: the row this request just read rides into the
        // verification — the repository must not re-fetch it by id.
        if ($userId === '' || !$this->userRepository->verifyPassword($userId, $password, $user)) {
            $this->recordFailedAttempt($clientIp, $usernameOrEmail);
            $this->auditLogger->logLogin($userId, $deviceId, false, 'bad_password', $clientIp);
            throw new InvalidArgumentException('Invalid username or password');
        }

        // S-hub-identity-01: success clears THIS account's leg only — never the
        // shared IP bucket, whose failures belong to every account tried there.
        $this->clearRateLimit($usernameOrEmail);
        $this->userRepository->updateLastLogin($userId);
        $this->auditLogger->logLogin($userId, $deviceId, true, null, $clientIp);
        $this->logger->info('User logged in', ['user_id' => $userId, 'device_id' => $deviceId]);
        $this->dispatchUserLoggedIn($userId, $deviceId);

        // The response echo reuses the row already in hand — no second read.
        // Honest consequence, stated rather than hidden: `user.updated_at` in
        // the login envelope is now the value read at lookup time, i.e. the
        // PREVIOUS activity stamp, not the one updateLastLogin() just wrote.
        // Every other field of the echo is identical (same projection, same
        // columns); the hub has no other reader of that cell in a login
        // response, and one-users-SELECT is the law this thread-through buys.
        return $this->createAuthResponse($userId, null, $user);
    }

    /**
     * The single password-strength policy for every secret this hub persists:
     * 8..4096 characters, resolved through the {@see PasswordHasher}
     * length-policy seam so the {@see register()} / {@see changePassword()} /
     * admin-reset paths and the `user:create` CLI all read ONE set of bounds
     * and emit ONE set of messages.
     *
     * Messages are the exact historical register() strings — byte-stable
     * wire text for the 400 `validation_failed` frame.
     *
     * @throws InvalidArgumentException When the secret is too short or too long.
     */
    private static function assertPasswordPolicy(string $password): void
    {
        $failure = PasswordHasher::lengthPolicyFailure($password);
        if ($failure !== null) {
            throw new InvalidArgumentException($failure);
        }
    }

    /**
     * The one username field contract every account-creating surface applies:
     * 3..50 characters of letters, digits and underscore. Enforced verbatim
     * by {@see register()} and by the `user:create` CLI (S-hub-identity-031:
     * the CLI used to check a charset the web path never did, while its
     * docblock claimed parity — one predicate now, no drift).
     */
    public static function usernameContractFailure(string $username): ?string
    {
        if (strlen($username) < self::USERNAME_MIN_LENGTH || strlen($username) > self::USERNAME_MAX_LENGTH) {
            return 'Username must be ' . self::USERNAME_MIN_LENGTH . '-' . self::USERNAME_MAX_LENGTH . ' characters';
        }
        if (preg_match('/^[a-zA-Z0-9_]+$/', $username) !== 1) {
            return 'Username must be alphanumeric with underscores only';
        }

        return null;
    }

    /**
     * Change an authenticated user's OWN password.
     *
     * The self-service counterpart of the admin-only
     * `POST /api/v1/admin/users/{id}/reset-password`: the caller proves
     * knowledge of the current secret BEFORE any write happens, so a stolen
     * access token alone cannot lock the owner out of their own account
     * (the proof-first order is the whole point — checking the new
     * password's policy first would let an attacker who only holds a token
     * learn policy details and, worse, rewrite the secret of any account
     * whose token they captured).
     *
     * Gates, in order, mirroring {@see login()}'s limiter posture:
     *
     *  1. the shared login budget for this client IP is consulted first
     *     (`peek`, no consumption) and every failed current-password proof
     *     consumes one unit — a brute-force of THIS endpoint drains the
     *     attacker's own login budget, exactly like repeated bad logins;
     *     a successful change never clears the bucket (only a successful
     *     LOGIN does — the budget is a login defence, not a courtesy);
     *  2. current-password proof via {@see UserRepository::verifyPassword()}
     *     — an unknown user id fails the same way (false), so the endpoint
     *     is no account oracle;
     *  3. {@see assertPasswordPolicy()} on the NEW secret (same 8..4096
     *     ceiling and the same messages as registration).
     *
     * The write goes through {@see UserRepository::update()} — the one
     * hashing path (Argon2ID minted inside the repository), so this method
     * never touches a hash itself.
     *
     * Scope note (S-hub-identity-21 + S-identity-005): a successful change
     * darkens EVERY credential the account ever minted — OAuth grants, MCP
     * personal access tokens and every device family — through the one
     * revoke-all SSOT the delete seam already runs,
     * {@see UserRepository::revokeAllCredentialsForUser()} (reason
     * 'password_changed'; the session leg inside it is the bulk primitive
     * {@see TokenSessionRepository::revokeAllForUser()}). Full-cut
     * posture, deliberately: the self-service door carries no acting
     * session id that could be spared, and sparing the caller's own
     * family would let a stolen-token caller keep the device that issued
     * the change. The reset-token path cuts the same complete scope
     * through the same primitive (reason 'password_reset'); the ADMIN
     * reset (reason 'admin_reset', since S-edge-015) still fires the
     * session-only cut through the shared seam
     * {@see self::revokeAllSessionsForUser()} — that door is outside this
     * seat, so its reason vocabulary stands beside the two member doors.
     * Honest scope limit unchanged: already-minted access JWTs ride out
     * their short TTL (no per-user carrier watermark).
     *
     * Audit: the failure rides `logFailedAuth` with reason
     * 'password_change_current_invalid' (auth-failure family, like logins);
     * the success rides {@see AuditLogger::logAdminAction()} with action
     * 'user.password_changed' — the generic audited-mutation recorder the
     * sibling 'user.reset_password' admin path uses; `self_service` context
     * distinguishes owner-initiated changes from admin-imposed ones. (No
     * PSR-14 event: the shared package's Auth event set is
     * Created/LoggedIn/LoggedOut only; adding one is a shared-repo seam
     * this hub-local cure must not fork.)
     *
     * @param string $userId          Authenticated user id (from the JWT claim).
     * @param string $currentPassword Plain current secret, presented as proof.
     * @param string $newPassword     Plain replacement secret (8..4096 chars).
     * @param string $clientIp        Real client IP — the IP leg of the login budget.
     *
     * @throws RateLimitException            When the login budget (IP or account leg)
     *                                        is spent.
     * @throws CurrentPasswordInvalidException When the proof does not verify.
     * @throws InvalidArgumentException      When the new secret violates the policy.
     */
    public function changePassword(
        string $userId,
        string $currentPassword,
        string $newPassword,
        string $clientIp = '',
    ): void {
        $this->checkRateLimit($clientIp, $userId);

        if ($userId === '' || !$this->userRepository->verifyPassword($userId, $currentPassword)) {
            $this->recordFailedAttempt($clientIp, $userId);
            $this->auditLogger->logFailedAuth('password_change_current_invalid', [
                'user_id' => $userId,
            ], $clientIp);
            throw new CurrentPasswordInvalidException('Current password is incorrect');
        }

        self::assertPasswordPolicy($newPassword);

        $this->userRepository->update($userId, ['password' => $newPassword]);

        // S-hub-identity-21 + S-identity-005: the rotation takes every
        // credential the account ever minted with it — OAuth grants, MCP
        // tokens and every surviving session family — through the ONE
        // revoke-all SSOT the delete seam already runs
        // ({@see UserRepository::revokeAllCredentialsForUser()}), reason
        // 'password_changed'. Ordered AFTER the credential write: a write
        // failure must never sign anyone out. The primitive is unguarded
        // by design: the repository builds its own stores over the same
        // connection, so there is no unwired no-capability arm left on
        // this door.
        $this->userRepository->revokeAllCredentialsForUser($userId, 'password_changed');

        $this->auditLogger->logAdminAction($userId, 'user.password_changed', $userId, [
            'self_service' => true,
        ]);
        $this->logger->info('User password changed', ['user_id' => $userId]);
    }

    /**
     * The account-wide session-family cut for doors outside this manager.
     *
     * S-edge-015: the admin reset (AdminUserController::resetPassword) is
     * the first caller — an admin rotates a secret precisely when the
     * account is suspect, so the imposed-secret door no longer lets the
     * attacker's live families ride out the rotation; it fires the same
     * session leg the member-facing doors fire, with reason 'admin_reset'.
     * Since S-identity-005 the member doors go wider than this seam —
     * changePassword() (reason 'password_changed') and
     * completePasswordReset() (reason 'password_reset') run the complete
     * credential cut through {@see
     * UserRepository::revokeAllCredentialsForUser()}, OAuth and MCP
     * included — while this session-only seam stays the admin door's
     * shape, which is that step's scope, not this one's. The store guard
     * here is the honest no-capability case (the null-guard idiom): an
     * unwired store no-ops the sweep while the credential write stands.
     * The cut is the user-keyed bulk UPDATE of
     * {@see TokenSessionRepository::revokeAllForUser()} — cap-free by
     * construction, so no family beyond any listed page survives it.
     *
     * @param string $userId Owner whose families all die.
     * @param string $reason Audit context carried into revoke_reason
     *                       ('admin_reset' from the admin door) —
     *                       free-form, never a wire code.
     */
    public function revokeAllSessionsForUser(string $userId, string $reason): void
    {
        if ($this->tokenSessions !== null) {
            $this->tokenSessions->revokeAllForUser($userId, $reason);
        }
    }

    /**
     * Forgot-password leg (Phase 1, finding phlix-hub-once-064): start a
     * recovery for an email address.
     *
     * There is no mail transport on the hub, so there is no email link to
     * send. The raw secret's ONE automatic outlet is the 0600 one-time
     * hand-off file under the data path ({@see writeResetHandoffFile()},
     * finding phlix-hub-edge-052); the auth log line
     * ({@see StructuredLogger::warning()}) carries only its SHA-256
     * fingerprint plus the path of that file, never the spendable value
     * itself — var/logs is durable, tailable through the admin log surface and
     * hoarded by every backup, which is exactly why the secret does not ride
     * it (phlix-hub-once-009, phlix-hub-edge-052). That line's shape is pinned
     * leg by leg by `tests/Unit/Auth/PasswordResetIssuedLogShapeTest.php`
     * (finding phlix-hub-identity-009): the correlation handle is present with
     * exact values, and no 64-hex token value reaches any recorded context. An
     * operator recovering a member reads that file from a root shell — by hand
     * or through `bin/phlix reset:peek`, which prints the live unconsumed
     * value to the terminal and nowhere else — or uses the admin door
     * (AdminUserController::resetPassword, which returns a freshly generated
     * password once — the README FAQ), never a copied log line. The CALLER learns nothing either way — the
     * controller emits the identical ack regardless of which arm ran, and
     * this method never throws for an unknown address (throwing on one arm
     * would be the enumeration oracle this whole surface exists to avoid).
     *
     * Enumeration collapse, including the limiter: BOTH arms consume exactly
     * one unit of the shared login budget — what a failed login costs — so
     * neither timing nor 429 pressure distinguishes a known address from an
     * unknown one (an asymmetric charge would itself be the oracle: only
     * misses would ever exhaust the bucket). The account leg keys on the
     * SUBMITTED address (S-hub-identity-01), so known and unknown arms charge
     * the identical key and the symmetry holds on both dimensions. On the
     * known arm the account's
     * unspent tokens are retired BEFORE the mint, so at most one reset token
     * is ever live and repeats cannot pile up hand-off lines. The audit row
     * for the unknown arm carries only the hashed identifier fingerprint and
     * the email-shape boolean (login's unknown-user idiom, S-hub-identity-22)
     * — never the submitted address.
     *
     * @param string $email    Account address as submitted (already trimmed
     *                         by the controller; '' collapses to unknown).
     * @param string $clientIp Real client IP — the IP leg of the login budget.
     *
     * @throws RateLimitException When the login budget (IP or account leg) is spent.
     */
    public function requestPasswordReset(string $email, string $clientIp = ''): void
    {
        $this->checkRateLimit($clientIp, $email);

        $user = $email !== '' ? $this->userRepository->findByEmail($email) : null;
        $userId = '';
        if (is_array($user) && isset($user['id']) && is_string($user['id'])) {
            $userId = $user['id'];
        }

        // Symmetric budget charge: BOTH arms pay exactly one unit (see the
        // docblock law). The helper name describes the login-failure arm —
        // here it is the attempt-budget tax for every request through this
        // door, known address or not.
        $this->recordFailedAttempt($clientIp, $email);

        if ($userId === '') {
            $this->auditLogger->logFailedAuth('password_reset_unknown_email', [
                'identifier_fp'       => AuditLogger::identifierFingerprint($email),
                'identifier_is_email' => self::identifierIsEmail($email),
            ], $clientIp);

            return;
        }

        // At most one live token per account: retire unspent tokens BEFORE
        // the mint so repeated requests cannot stack hand-off lines.
        $this->resets()->revokeOutstandingFor($userId);

        $rawToken = $this->resets()->issue($userId);

        // Findings phlix-hub-once-009 (HUB-OBS-003) + phlix-hub-edge-052. This
        // line used to be the ONLY outlet for the raw secret, which made every
        // log shipper, backup and reader a bearer-credential leak — var/logs is
        // a durable store, tailable through the admin log surface. The secret
        // never rides the log channel now (never the response body, never a
        // database column either): what the operator gets is the fingerprint
        // plus the path of the 0600 hand-off file written just below, and the
        // spendable value lives only in that file. Correlation survives because
        // token_fp is the prefix of the very hash the store persists as
        // token_hash (see the helper) and the tail of the file's name.
        $handoffFile = $this->writeResetHandoffFile($userId, $rawToken);

        $this->logger->warning('Password reset token issued (no mail transport; hand-off file under the data path)', [
            'user_id' => $userId,
            'token_fp' => self::resetTokenFingerprint($rawToken),
            'handoff_file' => $handoffFile ?? 'unavailable',
            'ttl_seconds' => PasswordResetService::RESET_TTL_SECONDS,
        ]);
        if ($handoffFile === null) {
            // The mint stands (the token is live in the store) but the door is
            // shut: say so loudly, and name the operator's alternative. Never
            // throw here — a failure visible on the wire is an oracle.
            $this->logger->error(
                'Password reset hand-off file could not be written;'
                    . ' recovery must use the admin reset door',
                [
                    'user_id' => $userId,
                    'token_fp' => self::resetTokenFingerprint($rawToken),
                    'handoff_dir' => $this->resetHandoffDir(),
                ],
            );
        }
        $this->logger->info('Password reset requested', ['user_id' => $userId]);
    }

    /**
     * Confirm leg: spend a reset token and rotate the secret.
     *
     * Gates, in order:
     *  1. login-budget peek (the limiter gate every credential-proof surface
     *     on this hub runs first);
     *  2. token proof — {@see PasswordResetService::findByToken()} only ever
     *     matches unspent AND unexpired rows, so unknown/expired/spent all
     *     collapse to ONE message here (and each miss consumes a budget unit
     *     + audit row, exactly like a bad login proof: token probing drains
     *     attacker budget, not nobody's);
     *  3. password policy BEFORE spending — a typo on the new secret leaves
     *     the token live for a retry, and the policy prose is already public
     *     knowledge on /register;
     *  4. atomic single-use spend — losing the race against a concurrent
     *     confirm produces the same collapsed failure;
     *  5. the write itself goes through {@see UserRepository::update()} so
     *     the Argon2id SSOT hashes it (this manager never touches hashes);
     *  6. retirement sweep — every OTHER outstanding token of the account is
     *     spent and every credential the account minted is darkened
     *     (reason 'password_reset') through the one revoke-all SSOT the
     *     delete seam runs, {@see
     *     UserRepository::revokeAllCredentialsForUser()}: OAuth grants,
     *     MCP personal access tokens and every active device session
     *     (S-identity-005, widening the S-identity-002 session bulk cut).
     *     changePassword performs the same complete cut through the same
     *     primitive (reason 'password_changed', S-hub-identity-21); the
     *     admin reset (reason 'admin_reset', fired through
     *     revokeAllSessionsForUser() by AdminUserController since
     *     S-edge-015) still cuts the session set only — that door is
     *     another step's scope. Every rotation door cuts the whole family
     *     set, because a reset is exactly what an operator reaches for
     *     when an account is compromised — a stolen logged-in session must
     *     die with the rotation on every door. In-flight access JWTs ride
     *     their short TTL — the hub has no per-user bulk carrier cut, the
     *     honest scope limit all three rotation doors document;
     *  7. audit 'user.reset_password' marked self_service/reset_token, then
     *     the logger line (changePassword's idiom).
     *
     * @param string $token       Raw reset secret as submitted (no delivery
     *                            outlet since phlix-hub-once-009 — see the
     *                            law on requestPasswordReset()).
     * @param string $newPassword Plain replacement secret (8..4096 chars).
     * @param string $clientIp    Real client IP — the IP leg of the login budget.
     *
     * @throws RateLimitException             When the login budget (IP leg; this door
     *                                        has no submitted account until the token
     *                                        resolves) is spent.
     * @throws PasswordResetInvalidException  When the token is unknown/expired/spent.
     * @throws InvalidArgumentException       When the new secret violates the policy.
     */
    public function completePasswordReset(string $token, string $newPassword, string $clientIp = ''): void
    {
        $this->checkRateLimit($clientIp, '');

        $entry = $token !== '' ? $this->resets()->findByToken($token) : null;

        if (!is_array($entry)) {
            $this->recordFailedAttempt($clientIp, '');
            $this->auditLogger->logFailedAuth('password_reset_token_invalid', [], $clientIp);

            throw new PasswordResetInvalidException('Invalid or expired reset token');
        }

        $entryId = $entry['id'] ?? '';
        $userId = $entry['user_id'] ?? '';

        self::assertPasswordPolicy($newPassword);

        if ($entryId === '' || $userId === '' || !$this->resets()->consume($entryId)) {
            // Lost the atomic spend (concurrent confirm) or a malformed row:
            // same collapse as the proof miss — the outcome is final either way.
            $this->recordFailedAttempt($clientIp, '');
            $this->auditLogger->logFailedAuth('password_reset_token_spent', [], $clientIp);

            throw new PasswordResetInvalidException('Invalid or expired reset token');
        }

        $this->userRepository->update($userId, ['password' => $newPassword]);

        $this->resets()->revokeOutstandingFor($userId);
        // S-identity-002 + S-identity-005: the sweep is the ONE revoke-all
        // SSOT the delete seam runs
        // ({@see UserRepository::revokeAllCredentialsForUser()}) — OAuth
        // grants, MCP tokens and every session family, the session leg the
        // user-keyed bulk UPDATE, one statement, no LIMIT, whole account
        // dies. This used to drain listActiveSessions() row-by-row, but
        // that read is SQL-capped at the newest MAX_LISTED_SESSIONS page,
        // so every family beyond the cap silently outlived a "completed"
        // reset; the bulk primitive is cap-free by construction. The
        // primitive is unguarded by design: the repository builds its own
        // stores over the same connection, so there is no unwired
        // no-capability arm left on this door.
        $this->userRepository->revokeAllCredentialsForUser($userId, 'password_reset');

        $this->auditLogger->logAdminAction($userId, 'user.reset_password', $userId, [
            'self_service' => true,
            'via' => 'reset_token',
        ]);
        $this->logger->info('Password reset completed', ['user_id' => $userId]);

        // S-hub-identity-01: this door's success clears the RECOVERED
        // account's own legs — the member who just recovered must not be met
        // with a 429 on the immediate next login. A member's real failure
        // charges ride the SUBMITTED identifier (login failures and the reset
        // door key the account leg on fp(email); only changePassword ever
        // touches fp(userId)), so clearing the user-id leg alone left the
        // email-keyed budget spent straight through a successful recovery.
        // Both identifier spaces of exactly this member are cleared; the
        // shared IP bucket keeps its probe history — the old reset here wiped
        // every other account's pending failures recorded at the same address
        // (the laundering arm). A row deleted mid-flow clears only the
        // user-id leg: fail closed, the budget outlives the member.
        $this->clearRateLimit($userId);
        $recoveredRow = $this->userRepository->findById($userId);
        if (is_array($recoveredRow)) {
            $this->clearRateLimit(self::asString($recoveredRow['email'] ?? null));
        }
    }

    /**
     * Validate a refresh token and mint a fresh access + refresh pair.
     *
     * Three gates, cheapest first, all collapsing to the same indistinguishable
     * failure so the endpoint cannot be probed:
     *
     *  1. cryptography — signature/issuer/audience/expiry via {@see JwtHandler};
     *  2. revocation   — a `jti` cut by {@see logout()} is dead even while the
     *                    JWT itself still verifies (with the family kill of
     *                    arm 4, this is what makes logout end the session
     *                    for real, per the openapi promise);
     *  3. existence    — a deleted user must not keep minting fresh 7-day
     *                    rolling pairs from a pre-deletion token.
     *  4. family       — CP-029 / D-1a: a token carrying a `sid` claim must
     *                    present a KNOWN, UNCONSUMED grant of an ACTIVE
     *                    family (or a consumed one inside the grace window).
     *                    Reuse outside grace kills exactly that family. Runs
     *                    AFTER the three historical guards (a dead signature
     *                    is cheaper to refuse than an adjudicated one) and
     *                    BEFORE the mint (consume-before-mint, the server law
     *                    verbatim: a mint that dies mid-way leaves the retry
     *                    inside the grace window — it rotates on, not steals).
     *                    Every family refusal lands on the SAME collapsed
     *                    text as the other gates — the no-probe law the hub
     *                    already ships outranks the server's richer literal;
     *                    the audit reasons carry the distinction.
     *  5. retirement   — S-identity-015: past the dated cutoff
     *                    ({@see self::LEGACY_REFRESH_CUTOFF_DEFAULT}) a token
     *                    carrying NEITHER `jti` NOR `sid` is refused outright;
     *                    inside the window both legacy shapes keep the
     *                    historical skip-and-accept, byte-identical.
     *
     * @param string $refreshToken Encoded refresh JWT.
     *
     * @return array{access_token:string,refresh_token:string,token_type:string,expires_in:int,user:array<string,mixed>,claims:array<string,mixed>}
     *
     * @throws InvalidArgumentException When the token is invalid, revoked, or the user is gone.
     */
    public function refresh(string $refreshToken): array
    {
        $lineage = $this->jwtHandler->validateRefreshTokenWithSession($refreshToken);
        if ($lineage === null) {
            throw new InvalidArgumentException('Invalid or expired refresh token');
        }
        $claims = $lineage['claims'];

        if ($this->revocations !== null && $claims->jti !== null && $this->revocations->isRevoked($claims->jti)) {
            throw new InvalidArgumentException('Invalid or expired refresh token');
        }

        $user = $this->userRepository->findById($claims->sub);
        if ($user === null) {
            throw new InvalidArgumentException('Invalid or expired refresh token');
        }

        $sessionId = $lineage['session_id'];

        // S-identity-015 dated retirement (hub-identity-017 / hub-identity-018):
        // past the cutoff the two silent-accept arms — a token with NO `jti`
        // (the registry above cannot name it, so it can never be revoked) and
        // a token with NO `sid` (family adjudication below cannot track it,
        // and the mint would open an untracked genesis family) — are refused
        // instead of skipped. INSIDE the window behavior is byte-identical to
        // every historical pin: both arms still skip-and-accept. A jti-less
        // token that DOES carry a sid is arm (b)'s population and is untouched
        // here: it falls through to adjudicateRefreshFamily exactly as before,
        // before and after the cutoff alike.
        if ($sessionId === null && $this->legacyRefreshCutoffIsPast()) {
            $this->refuseLegacyRefresh(
                $claims->sub,
                $claims->jti === null
                    ? FamilyRefusalReason::GrantJtiMissing->value
                    : self::LEGACY_SID_RETIREMENT_REASON,
            );
        }

        if ($sessionId !== null) {
            $this->adjudicateRefreshFamily($claims->sub, $sessionId, $claims->jti);
        }

        // hub-identity-028: the existence gate's row is REUSED for the mint
        // response instead of being discarded and re-fetched — one users
        // SELECT for the whole refresh.
        return $this->createAuthResponse($claims->sub, $sessionId, $user);
    }

    /**
     * Has the dated retirement cutoff passed? Wall-clock by contract: the
     * cutoff is an absolute calendar instant, not a measured duration (the
     * estate's hrtime law governs intervals; a monotonic reading cannot
     * express "past 2027-06-01"). Exactly at the cutoff the window is still
     * OPEN — the retirement executes the instant AFTER it.
     */
    private function legacyRefreshCutoffIsPast(): bool
    {
        return time() > $this->legacyRefreshCutoff;
    }

    /**
     * One refusal exit for both retirement arms, mirroring {@see
     * refuseFamily()}'s fail-closed discipline: the audit names the precise
     * missing claim, the wire throws the hub's historical collapsed text —
     * the endpoint must stay unprobeable for WHICH legacy shape a holder
     * still carries.
     */
    private function refuseLegacyRefresh(string $userId, string $reason): never
    {
        $this->auditLogger->logFailedAuth($reason, [
            'user_id' => $userId,
            'context' => 'refresh',
            'cutoff'  => $this->legacyRefreshCutoff,
        ]);

        throw new InvalidArgumentException('Invalid or expired refresh token');
    }

    /**
     * The CP-029 family decision table for a presented refresh token, in the
     * server twin's exact arm order. Refusals audit a precise reason and
     * throw the hub's historical collapsed text; they NEVER leak which arm
     * fired onto the wire.
     *
     * @param string      $userId           Signed `sub` of the presented token.
     * @param string      $sessionId        The `sid` claim (non-null by caller gate).
     * @param string|null $jti              The presented token's `jti`.
     * @param bool        $afterLostConsume Internal (SRV-S16 twin): this pass runs
     *     after a lost atomic consume, so a second loss must refuse, never loop.
     *
     * @throws InvalidArgumentException On every family refusal.
     */
    private function adjudicateRefreshFamily(
        string $userId,
        string $sessionId,
        ?string $jti,
        bool $afterLostConsume = false,
    ): void {
        $store = $this->tokenSessions;

        // (a) A family-carrying token against an unwired store cannot be
        // adjudicated at all — fail closed (the store was wired when this
        // token was minted; an operator removed it underneath the fleet).
        if ($store === null) {
            $this->refuseFamily($userId, $sessionId, $jti, FamilyRefusalReason::StoreUnwired->value);
        }

        // (b) A family token without a jti cannot name a grant — dead.
        if ($jti === null || $jti === '') {
            $this->refuseFamily($userId, $sessionId, $jti, FamilyRefusalReason::GrantJtiMissing->value);
        }

        // (c) Unknown grant (never minted here): fail closed.
        $grant = $store->findGrant($jti, self::ROTATION_GRACE_SECONDS);
        if ($grant === null) {
            $this->refuseFamily($userId, $sessionId, $jti, FamilyRefusalReason::GrantUnknown->value);
        }

        // (d) The family is already revoked: refuse WITHOUT re-revoking — a
        // replay must not rewrite the reason or the timestamp of the kill
        // that already happened.
        if ($grant['sessionStatus'] !== 'active') {
            $this->refuseFamily($userId, $sessionId, $jti, FamilyRefusalReason::SessionRevoked->value);
        }

        // (e) A grant owned by a DIFFERENT family than the claim it rides is
        // forgery or corruption; nothing rotates on it.
        if ($grant['sessionId'] !== $sessionId) {
            $this->refuseFamily($userId, $sessionId, $jti, FamilyRefusalReason::GrantSessionMismatch->value);
        }

        if ($grant['consumed']) {
            // (g) Consumed INSIDE grace: the benign multi-tab race. Rotate on
            // — revoke nothing, consume nothing (this grant is already spent;
            // the new mint registers its own row downstream).
            if ($grant['withinGrace']) {
                return;
            }

            // (f) Consumed OUTSIDE grace: reuse. The family dies — exactly
            // this device's chain, the watermark-free carrier layer
            // untouched, every other family of the account intact.
            $store->revokeSession($sessionId, FamilyRefusalReason::TokenReuse->value);
            $this->refuseFamily($userId, $sessionId, $jti, FamilyRefusalReason::TokenReuse->value);
        }

        // (h) Live grant: consume BEFORE the caller mints (see the refresh()
        // docblock — the ordering is the whole anti-theft timing argument).
        // The consume is an ARBITER (SRV-S16 twin): true means THIS request
        // flipped the row; false means a concurrent rotation won it between
        // the read above and this atomic write.
        if ($store->markGrantConsumed($jti)) {
            return;
        }

        // Lost the race: re-adjudicate ONCE from a fresh read. The winner's
        // stamp is committed by now or it never will be — an in-window
        // consumption is the benign multi-tab race (arm g rotates on), an
        // out-of-window one is the reuse verdict (arm f kills the family),
        // a vanished row is the unknown-grant refusal (arm c). A SECOND lost
        // flip is a state no read can vouch for: refuse with the server
        // arbiter's audit reason — the literal admin surfaces read
        // side-by-side across hosts — behind the hub's collapsed wire text.
        if ($afterLostConsume) {
            $this->refuseFamily($userId, $sessionId, $jti, FamilyRefusalReason::GrantConsumeLost->value);
        }

        $this->adjudicateRefreshFamily($userId, $sessionId, $jti, true);
    }

    /**
     * One refusal exit for every family arm: audit first (the reason is the
     * only place the distinction lives), then the collapsed wire text.
     */
    private function refuseFamily(string $userId, string $sessionId, ?string $jti, string $reason): never
    {
        $context = [
            'user_id'    => $userId,
            'context'    => 'refresh',
            'session_id' => $sessionId,
        ];
        if ($jti !== null && $jti !== '') {
            $context['jti'] = $jti;
        }
        $this->auditLogger->logFailedAuth($reason, $context);

        throw new InvalidArgumentException('Invalid or expired refresh token');
    }

    /**
     * The caller's still-alive device families for GET /api/v1/auth/sessions.
     * Degenerates to the empty list when the store is unwired — the endpoint
     * never errors on a missing capability (a hub booted without the pool
     * has no families to list, which is the truth).
     *
     * @return list<array{id: string, created_at: string, last_used_at: string,
     *     device_type: string|null, device_name: string|null}>
     */
    public function listTokenSessions(string $userId): array
    {
        if ($this->tokenSessions === null || $userId === '') {
            return [];
        }

        return $this->tokenSessions->listActiveSessions($userId);
    }

    /**
     * End exactly ONE of the user's device families (per-device sign-out).
     *
     * Ownership is checked before anything is written, and a foreign id is
     * refused through the SAME false as a missing one — the caller renders
     * both as one 404 and the endpoint leaks nothing about who owns what.
     * The refresh `jti` registry is NOT consulted: signing one device out of
     * its family is exactly what the family row is for; the carrier layer
     * keeps its own, orthogonal job (COOKIE-DESIGN law).
     *
     * @return bool True when a family of THIS user was revoked (or was
     *              already revoked and the caller owns it — idempotent
     *              success); false for missing/foreign/blank inputs.
     */
    public function revokeTokenSession(string $userId, string $sessionId): bool
    {
        if ($this->tokenSessions === null || $userId === '' || $sessionId === '') {
            return false;
        }

        if (!$this->tokenSessions->sessionBelongsToUser($sessionId, $userId)) {
            return false;
        }

        $this->tokenSessions->revokeSession($sessionId, 'logout');
        $this->auditLogger->logLogout($userId, $sessionId);
        $this->logger->info('Token session revoked', [
            'user_id'    => $userId,
            'session_id' => $sessionId,
            'reason'     => 'logout',
        ]);

        return true;
    }

    /**
     * Effective access-token TTL in seconds (live `auth.access_ttl` override
     * → config default). The cookie dual-emit's fallback lifetime: the access
     * cookie's Max-Age must never drift from the `exp` of the JWT it stores,
     * so the value comes from the handler that minted it, never a literal
     * (mirrors the server's AuthManager::accessTtl()).
     */
    public function accessTtl(): int
    {
        return $this->jwtHandler->getAccessTtl();
    }

    /**
     * Effective refresh-token TTL in seconds (live `auth.refresh_ttl`
     * override → config default). Used by the refresh cookie's Max-Age so the
     * two lifetimes can never disagree when an admin edits the setting.
     */
    public function refreshTtl(): int
    {
        return $this->jwtHandler->getRefreshTtl();
    }

    /**
     * The signup time-box this manager enforces (S-hub-edge-35). Exposed so
     * the `/health` detail arm reports the SAME window the gate consults,
     * rather than a second object built from the same config that could
     * disagree about the deadline. An unwired manager returns
     * {@see SignupWindow::unbudgeted()}, which the controller renders as
     * "no time-box".
     */
    public function signupWindow(): SignupWindow
    {
        return $this->signupWindow;
    }

    /**
     * Mark the user as logged out and, when the caller presents the refresh
     * JWT it is ending the session with, end that lineage for real:
     *
     *  - the carrier cut (historical): the token's `jti` goes into
     *    {@see RefreshTokenRevocationService} and that exact token is dead
     *    even while its JWT still verifies;
     *  - the family kill (identity-002): when the token names a session
     *    family (`sid` claim) owned by its signed subject, the WHOLE family
     *    is revoked with reason `logout`. Every access JWT of that device
     *    then fails the {@see AuthMiddleware} liveness gate at once, live
     *    sibling refresh tokens are refused, and a consumed grant replayed
     *    inside the rotation-grace window can no longer rotate on to a
     *    fresh pair behind the logout. Without this arm the presented jti
     *    was the only thing cut: a stale presentation severed an
     *    already-consumed grant while the logged-out device kept
     *    authenticating until its access JWT expired — and kept minting
     *    fresh pairs indefinitely.
     *
     * The kill is exactly the presented device's family; the account's
     * other families are untouched (deliberate divergence from the
     * server's account-wide logout(); per-device sign-out stays
     * {@see revokeTokenSession()} behind DELETE /auth/sessions/{id}).
     *
     * A token that does not verify is ignored (logout stays the friendly 204
     * it has always been — nothing here may error on a best-effort cleanup).
     * A legacy token with no `sid` claim degrades to the carrier cut alone.
     * When a token DOES verify, its signed `sub` wins over the `$userId`
     * argument for the audit/event identity: the JWT is the authority on
     * which lineage was cut.
     */
    public function logout(
        string $userId,
        string $sessionId,
        string $reason = UserLoggedOut::REASON_EXPLICIT,
        string $refreshToken = '',
    ): void {
        if ($refreshToken !== '' && ($this->revocations !== null || $this->tokenSessions !== null)) {
            $lineage = $this->jwtHandler->validateRefreshTokenWithSession($refreshToken);
            if ($lineage !== null) {
                $claims = $lineage['claims'];
                if ($this->revocations !== null && $claims->jti !== null) {
                    $this->revocations->revoke($claims->jti, $claims->sub, $claims->exp);
                }
                $userId = $claims->sub;

                $familyId = $lineage['session_id'];
                if (
                    $familyId !== null
                    && $this->tokenSessions !== null
                    && $this->tokenSessions->sessionBelongsToUser($familyId, $claims->sub)
                ) {
                    $this->tokenSessions->revokeSession($familyId, 'logout');
                }
            }
        }

        $this->logger->info('User logged out', [
            'user_id'    => $userId,
            'session_id' => $sessionId,
            'reason'     => $reason,
        ]);
        $this->auditLogger->logLogout($userId, $sessionId);
        $this->dispatchUserLoggedOut($userId, $sessionId, $reason);
    }

    /**
     * Fetch the current user record by id, with `password_hash` stripped.
     *
     * @param array<string, mixed>|null $loadedRow A users row this request
     *        already read for `$userId` (hub-identity-028): when supplied it
     *        is projected WITHOUT a second read; null keeps the lookup.
     *
     * @return array<string, mixed>|null
     */
    public function getCurrentUser(string $userId, ?array $loadedRow = null): ?array
    {
        $user = self::rowOwnedBy($loadedRow, $userId) ?? $this->userRepository->findById($userId);
        if ($user === null) {
            return null;
        }
        unset($user['password_hash']);
        return $user;
    }

    /**
     * Build the standard JSON auth response for a user, stamping the CP-029
     * session family when the store is wired.
     *
     * Family law (server twin `buildAuthResponse`, mapped for the hub):
     *  - a null hint mints a NEW family (login/register ceremonies — a profile
     *    switch has no hub analog, see the register's deviation table);
     *  - a non-null hint CONTINUES that family (rotation) and advances its
     *    last-used watermark — rotation is the only use signal the hub has;
     *  - the family row is written BEFORE signing (the fail-closed read path
     *    must find the row the very first request references);
     *  - the freshly minted refresh token's `jti` is read back from the
     *    handler that signed it (never trusted from the builder's own scope)
     *    and registered as a grant of this family — mint-time registration is
     *    what makes an unknown presented jti fail closed.
     *
     * Unwired store → no `sid` claim anywhere, no writes: the response is the
     * historical shape byte-ident. The response `claims` echo passes through
     * the fixed-field JwtClaims DTO, which drops `sid` — the published wire
     * envelope is identical whether or not the family is stamped (pinned).
     *
     * @param string      $userId     Owner of the tokens.
     * @param string|null $familyHint Existing family to continue (rotation),
     *                                or null to open a new one.
     * @param array<string, mixed>|null $loadedRow Users row the caller already
     *                                read for `$userId` — echoed (minus the
     *                                secret) instead of re-fetched
     *                                (hub-identity-028).
     *
     * @return array{access_token:string,refresh_token:string,token_type:string,expires_in:int,user:array<string,mixed>,claims:array<string,mixed>}
     */
    private function createAuthResponse(string $userId, ?string $familyHint = null, ?array $loadedRow = null): array
    {
        $sessionId = null;
        if ($this->tokenSessions !== null) {
            $sessionId = $familyHint ?? $this->tokenSessions->createSession($userId);
        }

        $accessToken = $this->jwtHandler->createAccessToken($userId, sessionId: $sessionId);
        $refreshToken = $this->jwtHandler->createRefreshToken($userId, $sessionId);
        $claims = $this->jwtHandler->validateAccessToken($accessToken);
        $user = $this->getCurrentUser($userId, $loadedRow) ?? [];

        if ($this->tokenSessions !== null && $sessionId !== null) {
            // Authoritative `jti` from the token the handler actually signed;
            // an empty read-back (a mint that somehow carries no jti) records
            // no grant — the presented token would then fail closed as
            // unknown, which is the honest direction of that degeneracy.
            $minted = $this->jwtHandler->validateToken($refreshToken);
            $mintedJti = $minted?->jti;
            if (is_string($mintedJti) && $mintedJti !== '') {
                // D1a cure twin leg one: the row carries the SAME read-back's
                // baked exp — the grant's horizon is the token's own lifetime,
                // not a config guess (a later TTL edit must not retroactively
                // move the sweep horizon of rows minted under the old one).
                $this->tokenSessions->recordGrant($mintedJti, $sessionId, $minted?->exp);
            }
            if ($familyHint !== null) {
                $this->tokenSessions->touchSession($sessionId);
            }
        }

        return [
            'access_token'  => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type'    => 'Bearer',
            'expires_in'    => $this->jwtHandler->getAccessTtl(),
            'user'          => $user,
            'claims'        => $claims?->toPayload() ?? [],
        ];
    }

    /**
     * Dispatch the cross-repo {@see UserCreated} event when a dispatcher
     * is wired.
     */
    private function dispatchUserCreated(string $userId, string $username, string $email): void
    {
        if ($this->eventDispatcher === null) {
            return;
        }
        $this->eventDispatcher->dispatch(new UserCreated(
            userId: $userId,
            username: $username,
            email: $email,
        ));
    }

    /**
     * Dispatch the cross-repo {@see UserLoggedIn} event when a dispatcher
     * is wired.
     */
    private function dispatchUserLoggedIn(string $userId, string $sessionId): void
    {
        if ($this->eventDispatcher === null) {
            return;
        }
        $this->eventDispatcher->dispatch(new UserLoggedIn(
            userId: $userId,
            sessionId: $sessionId,
            ipAddress: '',
            userAgent: '',
        ));
    }

    /**
     * Dispatch the cross-repo {@see UserLoggedOut} event when a dispatcher
     * is wired.
     */
    private function dispatchUserLoggedOut(string $userId, string $sessionId, string $reason): void
    {
        if ($this->eventDispatcher === null) {
            return;
        }
        $this->eventDispatcher->dispatch(new UserLoggedOut(
            userId: $userId,
            sessionId: $sessionId,
            reason: $reason,
        ));
    }

    /**
     * Coerce a mixed value to a string for downstream use; returns "" for
     * non-string / non-scalar input.
     */
    private static function asString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }
        return '';
    }

    /**
     * The caller-supplied row when it genuinely belongs to `$userId`; null
     * otherwise. A thread-through read is an optimisation, never a licence to
     * echo somebody else's profile: a row whose id does not match (or is
     * missing/malformed) is refused here and the caller falls back to its own
     * lookup.
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    private static function rowOwnedBy(?array $row, string $userId): ?array
    {
        if ($row === null) {
            return null;
        }

        return self::asString($row['id'] ?? null) === $userId ? $row : null;
    }
}
