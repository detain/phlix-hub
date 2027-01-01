<?php

/**
 * Phlix hub component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Auth;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

use function gmdate;
use function in_array;
use function is_int;
use function max;
use function preg_match;
use function strtolower;
use function time;
use function trim;

/**
 * The time-box on the hub's open-by-default signup posture
 * (S-hub-edge-35 / finding phlix-hub-edge-053).
 *
 * ## Why this exists
 *
 * `config/auth.php` ships `HUB_SIGNUPS_ENABLED` **open**, deliberately: a fresh
 * hub has no accounts, and `/signup` is the only way the first operator gets in
 * (the first user is auto-promoted to admin). Every document that says so also
 * says what to do afterwards — `install.sh` prints "set HUB_SIGNUPS_ENABLED=false
 * when your account exists", and `docs/operator-hardening.md` binds the same
 * step. But an instruction an operator never reads is not a control: the posture
 * has no expiry of its own, so a hub whose operator skipped that one line stays
 * joinable by strangers for the rest of its life, and nothing in the running
 * process ever reminds anyone. S-hub-edge-34 added the boot-time
 * `BOOT-POSTURE` line, which is visibility; visibility is still not enforcement.
 *
 * This class is the enforcement half: the open posture is a **window**, not a
 * state. It opens at process boot and closes by itself once the configured
 * length elapses, so the failure mode "operator never flipped the switch" ends
 * with registration refused rather than with a public signup form.
 *
 * ## The three dials, and which one wins
 *
 *  - `HUB_SIGNUP_WINDOW_SECONDS` — how long the box stays open from boot.
 *    Default {@see self::DEFAULT_WINDOW_SECONDS}. A duration belongs here and
 *    nowhere else: `HUB_SIGNUP_OPEN_UNTIL` never guesses between "72 hours" and
 *    "the year 1970".
 *  - `HUB_SIGNUP_OPEN_UNTIL` — an absolute deadline (a unix instant or any
 *    `DateTimeImmutable`-parsable date), for an operator who wants the box to
 *    end at a calendar moment rather than a fixed interval after boot.
 *  - `HUB_SIGNUP_OPEN_UNTIL=never` (or `off`/`none`/`no`/`false`/`0`/
 *    `disable`/`disabled`) — the **opt-out**: no deadline at all, and the gate
 *    falls back to exactly the pre-S-hub-edge-35 posture, where only
 *    `HUB_SIGNUPS_ENABLED` / the `auth.signups_disabled` settings row decide.
 *    Opting out is a decision, so it is spelled with a word, and the boot
 *    posture says so out loud.
 *
 * An explicit `never` outranks an absolute pin: both cannot mean anything at
 * once. Anything the grammar rejects throws at **config load** — the
 * `HUB_JWT_SECRETS` doctrine, "an operator mid-rotation gets a loud refusal,
 * never a silently-partial map", applied to a security knob: a box that
 * silently failed to parse is a box that is open forever.
 *
 * ## What the box can and cannot do
 *
 * It is a CEILING, never a floor. It can close registration earlier than the
 * env would; it can never open registration the env or the admin settings row
 * has closed. {@see \Phlix\Hub\Auth\AuthManager::registrationsAreClosed()}
 * consults it first for exactly that reason, and a refusal it decides wears the
 * same `403 auth.signups_disabled` frame as every other closed-signups answer —
 * a caller must not learn which of the three dials shut it.
 *
 * ## Clock law
 *
 * The deadline is an absolute wall-clock instant compared against `time()`,
 * which is the correct tool for a calendar date and the same law
 * {@see AuthManager} already applies to `legacyRefreshCutoff` — the estate's
 * hrtime monotonic rule is for measured intervals, and this is not one. The
 * anchor for a *derived* deadline is the process boot instant, captured once
 * per process on first read (the {@see \Phlix\Hub\Common\Time\MonotonicClock}
 * precedent) so the gate, the boot banner and `/health` all name the SAME
 * deadline no matter which of them constructs a window first.
 *
 * {@see withClock()} is the seam that lets a test advance the clock instead of
 * sleeping or re-deriving a fixture date; nothing in production passes it.
 *
 * @package Phlix\Hub\Auth
 */
final class SignupWindow
{
    /**
     * Default first-boot window: 72 hours. Long enough for an operator to find
     * the hub on a Monday morning after a Friday install, short enough that a
     * forgotten switch is not a permanent open door.
     */
    public const DEFAULT_WINDOW_SECONDS = 259_200;

    /** Env key pinning an absolute deadline, or opting out of the box. */
    public const OPEN_UNTIL_ENV = 'HUB_SIGNUP_OPEN_UNTIL';

    /** Env key dialing the length of the window measured from boot. */
    public const WINDOW_SECONDS_ENV = 'HUB_SIGNUP_WINDOW_SECONDS';

    /**
     * Values of {@see self::OPEN_UNTIL_ENV} that switch the time-box off.
     *
     * Deliberately a closed set: an unrecognised word throws rather than being
     * read as an opt-out, because "did the operator mean `never` or did they
     * typo `0720`" has no safe guess on a security boundary.
     *
     * @var list<string>
     */
    public const OPT_OUT_WORDS = ['never', 'off', 'none', 'no', 'false', '0', 'disable', 'disabled'];

    /**
     * Smallest digits-only value accepted as a unix instant.
     *
     * 1e9 is 2001-09-09, comfortably before any deployment date worth pinning.
     * Below it a bare number is far more likely a mistyped duration, and the
     * result of guessing wrong is a signup box that closed in 1970 — loud
     * refusal costs the operator one line of env, silence costs them a hub
     * nobody can join and no error message explaining why.
     */
    public const MIN_PINNED_INSTANT = 1_000_000_000;

    /**
     * Process-wide boot anchor in unix seconds, captured on first read.
     *
     * One anchor for the whole process so every consumer of the window agrees:
     * the HTTP workers, the maintenance fork and the CLI each boot their own
     * container, and within one boot the gate, the banner and `/health` build
     * their windows at different instants of the same second.
     */
    private static ?int $processBootInstant = null;

    /**
     * The clock this window reads. Mutable (not promoted) so
     * {@see withClock()} can hand back a clone without touching the readonly
     * deadline dials — same storage pattern as
     * {@see \Phlix\Hub\Auth\AuthManager::$signupsDisabledResolver}.
     *
     * @var Closure(): int
     */
    private Closure $nowFn;

    /**
     * Boot instant this window measures its derived deadline from. Readonly,
     * non-promoted for the same reason: the `null` argument form resolves to
     * the process anchor in the body, which a promoted parameter default
     * cannot express.
     */
    private readonly int $bootInstant;

    /**
     * @param int|null $absoluteUntil Pinned deadline (unix seconds); null means
     *                                "derive it from the window length".
     * @param bool     $timebox       False switches the time-box off entirely
     *                                (the `HUB_SIGNUP_OPEN_UNTIL=never` arm).
     * @param int      $windowSeconds Length of the derived window in seconds;
     *                                a negative arrives clamped to 0, i.e.
     *                                closed from boot — the fail-closed
     *                                direction for a security box.
     * @param int|null $bootInstant   Anchor for the derived deadline; null uses
     *                                {@see self::processBootInstant()}. Tests
     *                                pass one explicitly instead of waiting.
     */
    public function __construct(
        private readonly ?int $absoluteUntil = null,
        private readonly bool $timebox = true,
        private readonly int $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
        ?int $bootInstant = null,
    ) {
        $this->bootInstant = $bootInstant ?? self::processBootInstant();
        $this->nowFn = static fn (): int => time();
    }

    /**
     * Build the window from a parsed `config/auth.php` return.
     *
     * Missing keys resolve to the shipped posture — box ARMED, default length,
     * no pinned instant — the same missing-key doctrine
     * {@see \Phlix\Hub\Runtime\BootPosture} applies to every other knob, so a
     * config that was never included still reads as open-but-expiring rather
     * than as never-expiring.
     *
     * @param array<string, mixed> $authConfig
     */
    public static function fromConfig(array $authConfig): self
    {
        /** @var mixed $until */
        $until = $authConfig['signup_open_until'] ?? null;
        /** @var mixed $timebox */
        $timebox = $authConfig['signup_timebox'] ?? true;
        /** @var mixed $seconds */
        $seconds = $authConfig['signup_window_seconds'] ?? self::DEFAULT_WINDOW_SECONDS;

        return new self(
            is_int($until) ? $until : null,
            // Only an explicit false opts out: a garbage value buys the box,
            // never the silence.
            $timebox !== false,
            is_int($seconds) ? max(0, $seconds) : self::DEFAULT_WINDOW_SECONDS,
        );
    }

    /**
     * A window with no time-box at all — the shape a bare, unwired construction
     * must take, so a consumer that never received the posture keeps the
     * behaviour it had before this class existed instead of inventing one.
     */
    public static function unbudgeted(): self
    {
        return new self(null, false);
    }

    /**
     * The boot instant every derived deadline in this process is measured from.
     */
    public static function processBootInstant(): int
    {
        return self::$processBootInstant ??= time();
    }

    /**
     * Is `HUB_SIGNUP_OPEN_UNTIL` carrying an opt-out word?
     *
     * Checked by `config/auth.php` BEFORE {@see self::parseOpenUntil()}, which
     * knows nothing about words: the two arms are separate reads so neither can
     * shadow the other.
     */
    public static function isOptOut(string $raw): bool
    {
        return in_array(strtolower(trim($raw)), self::OPT_OUT_WORDS, true);
    }

    /**
     * Parse a pinned deadline: a unix instant or any date string PHP can read.
     *
     * @throws InvalidArgumentException when the value is neither, or is a
     *                                  digits-only number too small to be a
     *                                  plausible instant (see
     *                                  {@see self::MIN_PINNED_INSTANT}).
     */
    public static function parseOpenUntil(string $raw): int
    {
        $value = trim($raw);

        if (preg_match('/^[0-9]+$/', $value) === 1) {
            $instant = (int) $value;
            if ($instant < self::MIN_PINNED_INSTANT) {
                throw new InvalidArgumentException(
                    self::OPEN_UNTIL_ENV . '="' . $value . '" is not a usable deadline: a bare number is a'
                        . ' unix instant, so values below ' . self::MIN_PINNED_INSTANT . ' land in 1970.'
                        . ' For a window length use ' . self::WINDOW_SECONDS_ENV . ' (seconds from boot),'
                        . ' or pin a date such as 2027-02-01T00:00:00Z.',
                );
            }

            return $instant;
        }

        try {
            return (new DateTimeImmutable($value))->getTimestamp();
        } catch (Throwable $previous) {
            throw new InvalidArgumentException(
                self::OPEN_UNTIL_ENV . '="' . $value . '" is neither a unix instant, a parsable date,'
                    . ' nor an opt-out word (' . implode(', ', self::OPT_OUT_WORDS) . ').',
                0,
                $previous,
            );
        }
    }

    /**
     * Whether this window can ever close registration.
     */
    public function hasTimebox(): bool
    {
        return $this->timebox;
    }

    /**
     * The deadline this window enforces, or null when the box is off.
     *
     * A pinned instant wins over the derived one; an explicit opt-out wins over
     * both.
     */
    public function deadline(): ?int
    {
        if (!$this->timebox) {
            return null;
        }

        return $this->absoluteUntil ?? $this->bootInstant + max(0, $this->windowSeconds);
    }

    /**
     * The instant this window reads as "now".
     */
    public function now(): int
    {
        return ($this->nowFn)();
    }

    /**
     * Is the window still open? Open AT the deadline, closed the instant after:
     * the same `time() > cutoff` boundary law
     * {@see AuthManager::legacyRefreshCutoff()} applies to its retirement date,
     * so the two dated gates in this class's neighbourhood agree on where the
     * second falls.
     */
    public function isOpen(): bool
    {
        $deadline = $this->deadline();

        return $deadline === null || $this->now() <= $deadline;
    }

    /**
     * Seconds left before the box closes, or null when it never closes.
     *
     * Never negative: a caller rendering "closes in N" has no use for a value
     * that means "N ago", and `{@see self::describe()}` publishes this directly.
     */
    public function secondsRemaining(): ?int
    {
        $deadline = $this->deadline();
        if ($deadline === null) {
            return null;
        }

        return max(0, $deadline - $this->now());
    }

    /**
     * The pinned instant this window was built with, if any. Exposed for the
     * wiring census test, which must tell "no deadline" (opted out) from
     * "deadline derived from the window" (armed) — both read as a non-null
     * {@see self::deadline()}.
     */
    public function pinnedInstant(): ?int
    {
        return $this->absoluteUntil;
    }

    /**
     * The `/health` detail-arm view of the window (S-hub-edge-35).
     *
     * `until` is an ISO-8601 UTC string rather than a raw epoch integer because
     * the field exists for an operator reading it, and `0` beside
     * `seconds_remaining: 0` is the pair that makes "already closed" legible
     * without arithmetic.
     *
     * @return array{timebox: string, open: bool, until: string|null, seconds_remaining: int|null}
     */
    public function describe(): array
    {
        $deadline = $this->deadline();
        if ($deadline === null) {
            return [
                'timebox' => 'opted_out',
                'open' => true,
                'until' => null,
                'seconds_remaining' => null,
            ];
        }

        $remaining = $this->secondsRemaining() ?? 0;

        return [
            'timebox' => 'active',
            'open' => $this->now() <= $deadline,
            'until' => gmdate('c', $deadline),
            'seconds_remaining' => $remaining,
        ];
    }

    /**
     * Return a window reading a different clock — the test seam named in the
     * acceptance, and nothing else. Immutable: the deadline dials are untouched
     * and the caller keeps its own window.
     *
     * @param callable(): int $nowFn
     */
    public function withClock(callable $nowFn): self
    {
        $probe = clone $this;
        $probe->nowFn = Closure::fromCallable($nowFn);

        return $probe;
    }
}
