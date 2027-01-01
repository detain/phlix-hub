<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use DateTimeImmutable;
use InvalidArgumentException;
use Phlix\Hub\Auth\SignupWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * phlix-hub__edge::S-edge-035 (finding phlix-hub-edge-053) — the grammar and
 * the arithmetic of the signup time-box, measured on the class itself.
 *
 * The companion {@see \Phlix\Hub\Tests\Unit\Auth\SignupWindowGateTest} proves
 * the gate ENFORCES what these pins compute; this file proves the computation
 * is the one the operator's env says it is, because on a first-boot safety net
 * both failure directions are expensive and neither is obvious:
 *
 *  - a deadline that parses LATE (or fails to parse and defaults open) leaves
 *    the hub joinable by strangers past the point the operator believed the
 *    door shut — the exact defect the finding reports;
 *  - a deadline that parses EARLY bricks the only path to the first admin
 *    account, which on a fresh hub is worse than the hole it closed.
 *
 * Hence the shape of the grammar: a duration is dialled by
 * `HUB_SIGNUP_WINDOW_SECONDS` and NEVER guessed from `HUB_SIGNUP_OPEN_UNTIL`,
 * and a bare number below {@see SignupWindow::MIN_PINNED_INSTANT} throws
 * instead of being read as 1970.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class SignupWindowTest extends TestCase
{
    /** A boot instant far from any real clock, so arithmetic is exact. */
    private const BOOT = 1_700_000_000;

    // ------------------------------------------------------------------
    // The derived deadline
    // ------------------------------------------------------------------

    public function testDefaultWindowIsSeventyTwoHoursFromBoot(): void
    {
        $window = new SignupWindow(null, true, SignupWindow::DEFAULT_WINDOW_SECONDS, self::BOOT);

        self::assertSame(
            self::BOOT + 259_200,
            $window->deadline(),
            'the shipped first-boot window is 72h; a change here is an operator-facing posture change',
        );
    }

    public function testWindowLengthIsMeasuredFromTheBootInstantItWasGiven(): void
    {
        $window = new SignupWindow(null, true, 60, self::BOOT);

        self::assertSame(self::BOOT + 60, $window->deadline());
    }

    public function testAZeroLengthWindowClosesAtBootAndNeverBefore(): void
    {
        // `HUB_SIGNUP_WINDOW_SECONDS=0` is an operator dial meaning "no
        // self-service at all", so the box must be shut from the first second —
        // and a NEGATIVE length, which no env can honestly mean, is clamped to
        // that same shut state rather than to a deadline in the past that would
        // read as a broken clock.
        $zero = new SignupWindow(null, true, 0, self::BOOT);
        $negative = new SignupWindow(null, true, -500, self::BOOT);

        self::assertSame(self::BOOT, $zero->deadline());
        self::assertSame(self::BOOT, $negative->deadline());
        self::assertTrue($zero->withClock(static fn (): int => self::BOOT)->isOpen());
        self::assertFalse($zero->withClock(static fn (): int => self::BOOT + 1)->isOpen());
    }

    // ------------------------------------------------------------------
    // isOpen() and the boundary
    // ------------------------------------------------------------------

    public function testOpenAtTheDeadlineClosedTheInstantAfter(): void
    {
        $window = new SignupWindow(self::BOOT + 100, true, 3600, self::BOOT);

        self::assertTrue($window->withClock(static fn (): int => self::BOOT + 99)->isOpen());
        // AT the deadline the door is still open: the same `<=` boundary law
        // AuthManager::legacyRefreshCutoffIsPast() applies to its dated
        // retirement, so the two dated gates in this neighbourhood agree on
        // which side of the second is which.
        self::assertTrue($window->withClock(static fn (): int => self::BOOT + 100)->isOpen());
        self::assertFalse($window->withClock(static fn (): int => self::BOOT + 101)->isOpen());
    }

    public function testTheClockSeamIsTheOnlyThingThatMovesTheVerdict(): void
    {
        // The acceptance's "test advances the clock seam": one window object,
        // three readings, and no sleep. This is also the pin that the seam is
        // real rather than decorative — a withClock() that ignored its argument
        // would leave every expiry assertion in this file vacuously green.
        $now = self::BOOT;
        $window = (new SignupWindow(null, true, 120, self::BOOT))
            ->withClock(static function () use (&$now): int {
                return $now;
            });

        self::assertTrue($window->isOpen(), 'open inside the window');
        self::assertSame(120, $window->secondsRemaining());

        $now += 60;
        self::assertTrue($window->isOpen(), 'still open at the halfway mark');
        self::assertSame(60, $window->secondsRemaining());

        $now += 61;
        self::assertFalse($window->isOpen(), 'closed past the deadline');
    }

    public function testWithClockLeavesTheDeadlineDialsAlone(): void
    {
        $window = new SignupWindow(self::BOOT + 500, true, 60, self::BOOT);
        $probe = $window->withClock(static fn (): int => self::BOOT + 9_999);

        self::assertNotSame($window, $probe, 'the seam must not mutate the shared window');
        // A pinned instant outranks the derived one even on the clone.
        self::assertSame(self::BOOT + 500, $probe->deadline());
        self::assertSame($window->deadline(), $probe->deadline());
        self::assertSame($window->pinnedInstant(), $probe->pinnedInstant());
    }

    // ------------------------------------------------------------------
    // secondsRemaining()
    // ------------------------------------------------------------------

    public function testSecondsRemainingNeverGoesNegative(): void
    {
        $window = (new SignupWindow(self::BOOT + 10, true, 3600, self::BOOT))
            ->withClock(static fn (): int => self::BOOT + 10_000);

        self::assertSame(0, $window->secondsRemaining());
        self::assertFalse($window->isOpen());
    }

    public function testAnOptedOutWindowHasNoRemainingTime(): void
    {
        $window = new SignupWindow(null, false, 3600, self::BOOT);

        self::assertNull($window->deadline());
        self::assertNull($window->secondsRemaining());
        self::assertTrue($window->isOpen(), 'opting out of the box must not close anything');
        self::assertFalse($window->hasTimebox());
    }

    public function testUnbudgetedIsTheNoBoxShape(): void
    {
        // The default an unwired collaborator gets: the pre-S-hub-edge-35
        // posture, decided by env and settings row alone.
        $window = SignupWindow::unbudgeted();

        self::assertFalse($window->hasTimebox());
        self::assertNull($window->deadline());
        self::assertTrue($window->isOpen());
    }

    // ------------------------------------------------------------------
    // The env grammar
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function optOutWordsProvider(): array
    {
        return [
            'never' => ['never'],
            'NEVER (case)' => ['NEVER'],
            'padded never' => ['  never '],
            'off' => ['off'],
            'none' => ['none'],
            'no' => ['no'],
            'false' => ['false'],
            'zero' => ['0'],
            'disable' => ['disable'],
            'disabled' => ['disabled'],
        ];
    }

    #[DataProvider('optOutWordsProvider')]
    public function testEveryOptOutWordIsRecognised(string $word): void
    {
        self::assertTrue(SignupWindow::isOptOut($word));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notAnOptOutProvider(): array
    {
        return [
            // The trap this set exists to avoid: `never` and `1` are opposite
            // instructions, and reading a truthy "keep it open" value as an
            // opt-out would close a hub the operator meant to leave joinable.
            'one' => ['1'],
            'true' => ['true'],
            'yes' => ['yes'],
            'near-miss word' => ['neverr'],
            'a date' => ['2027-02-01'],
        ];
    }

    #[DataProvider('notAnOptOutProvider')]
    public function testNothingElseReadsAsAnOptOut(string $value): void
    {
        self::assertFalse(SignupWindow::isOptOut($value));
    }

    public function testAUnixInstantParsesVerbatim(): void
    {
        self::assertSame(1_800_000_000, SignupWindow::parseOpenUntil('1800000000'));
        self::assertSame(1_800_000_000, SignupWindow::parseOpenUntil(' 1800000000 '));
    }

    public function testADateStringParsesThroughPhpSDateGrammar(): void
    {
        // Pinned against DateTimeImmutable rather than a literal epoch: the
        // test must say "the parse is delegated to PHP's date grammar", not
        // re-derive a timezone-dependent number (the brittle-pin class).
        self::assertSame(
            (new DateTimeImmutable('2027-02-01T00:00:00Z'))->getTimestamp(),
            SignupWindow::parseOpenUntil('2027-02-01T00:00:00Z'),
        );
        self::assertSame(
            (new DateTimeImmutable('2027-02-01'))->getTimestamp(),
            SignupWindow::parseOpenUntil('2027-02-01'),
        );
    }

    public function testABareNumberBelowTheFloorIsRefusedLoudly(): void
    {
        // `HUB_SIGNUP_OPEN_UNTIL=72` is the mistake the two-key grammar exists
        // to make impossible: 72 is 1970-01-01T00:01:12Z, so read as an instant
        // it means "closed since before the process started" — a hub nobody can
        // join and no error message explaining why. The refusal names the other
        // key, which is what the operator actually meant.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('HUB_SIGNUP_WINDOW_SECONDS');

        try {
            SignupWindow::parseOpenUntil('72');
            self::fail('a sub-floor bare number must be refused, not read as 1970');
        } catch (InvalidArgumentException $failure) {
            self::assertStringContainsString('land in 1970', $failure->getMessage());
            self::assertStringContainsString('HUB_SIGNUP_OPEN_UNTIL', $failure->getMessage());
            throw $failure;
        }
    }

    public function testAnUnparsableValueIsRefusedRatherThanGuessed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            SignupWindow::parseOpenUntil('next tuesday-ish');
            self::fail('the grammar must refuse a value it cannot read');
        } catch (InvalidArgumentException $failure) {
            // The message must teach the grammar it just refused, and carry its
            // cause: an operator debugging a weird env file needs both.
            self::assertStringContainsString('unix instant', $failure->getMessage());
            self::assertStringContainsString('never', $failure->getMessage());
            self::assertNotNull($failure->getPrevious());
            throw $failure;
        }
    }

    public function testTheFloorItselfIsAccepted(): void
    {
        self::assertSame(
            SignupWindow::MIN_PINNED_INSTANT,
            SignupWindow::parseOpenUntil((string) SignupWindow::MIN_PINNED_INSTANT),
        );
    }

    public function testTheTwoGrammarArmsDoNotOverlap(): void
    {
        // config/auth.php checks isOptOut() BEFORE parseOpenUntil(), so if any
        // opt-out word were also readable as a deadline, the CALL ORDER in that
        // file would decide the security posture — the most fragile possible
        // shape for a knob. Measured: PHP's date grammar refuses every word in
        // the set, and the digits-only arm catches '0' before it can be
        // date-parsed. This is the guard against a future PHP grammar change.
        foreach (SignupWindow::OPT_OUT_WORDS as $word) {
            try {
                $instant = SignupWindow::parseOpenUntil($word);
            } catch (Throwable) {
                continue;
            }

            self::fail(
                'opt-out word "' . $word . '" also parses as the instant ' . $instant
                . '; the grammar arms must not overlap',
            );
        }

        // Reaching the end is the assertion: every word threw. addToAssertionCount
        // rather than assertTrue(true), which a tautology-detector rightly calls
        // a test that can never fail.
        $this->addToAssertionCount(count(SignupWindow::OPT_OUT_WORDS));
    }

    // ------------------------------------------------------------------
    // fromConfig(): the shape the three consumers actually build
    // ------------------------------------------------------------------

    public function testAnEmptyConfigIsTheArmedShippedPosture(): void
    {
        // Missing keys must NEVER read as "no deadline" — that is the silent
        // fail-open this step exists to remove, and it is the shape a config
        // file that was never included arrives in.
        $window = SignupWindow::fromConfig([]);

        self::assertTrue($window->hasTimebox());
        self::assertNotNull($window->deadline());
        self::assertNull($window->pinnedInstant(), 'armed, so derived from boot — not pinned');
    }

    public function testFromConfigCarriesAPinnedInstantAndDropsTheDerivedLength(): void
    {
        $window = SignupWindow::fromConfig([
            'signup_open_until' => 1_800_000_000,
            'signup_timebox' => true,
            'signup_window_seconds' => 60,
        ]);

        self::assertSame(1_800_000_000, $window->deadline());
        self::assertSame(1_800_000_000, $window->pinnedInstant());
    }

    public function testFromConfigHonoursAnOptOut(): void
    {
        $window = SignupWindow::fromConfig([
            'signup_timebox' => false,
            'signup_open_until' => 1_800_000_000,
        ]);

        self::assertFalse($window->hasTimebox());
        // The opt-out outranks the pin: both cannot mean anything at once, and
        // the operator's WORD is the louder instruction.
        self::assertNull($window->deadline());
    }

    public function testAGarbageConfigValueBuysTheBoxNotSilence(): void
    {
        // Only an explicit false opts out. A string 'false' (a settings-row
        // shape, not an env shape) must not quietly remove the safety net.
        $window = SignupWindow::fromConfig(['signup_timebox' => 'false']);

        self::assertTrue($window->hasTimebox());
        self::assertNotNull($window->deadline());
    }

    public function testFromConfigClampsANegativeWindowRatherThanTrustingIt(): void
    {
        $window = SignupWindow::fromConfig(['signup_window_seconds' => -1]);

        self::assertSame(
            SignupWindow::processBootInstant(),
            $window->deadline(),
            'a negative length arrives shut at boot, never open',
        );
    }

    public function testFromConfigIgnoresANonIntegerLengthInFavourOfTheDefault(): void
    {
        // A non-int length is a config-authoring bug, not an operator dial: it
        // resolves to the SHIPPED window rather than to 0 (which would lock
        // every first-boot operator out) or to a fatality at boot.
        $window = SignupWindow::fromConfig(['signup_window_seconds' => '72 hours']);

        self::assertSame(
            SignupWindow::processBootInstant() + SignupWindow::DEFAULT_WINDOW_SECONDS,
            $window->deadline(),
        );
    }

    public function testFromConfigDropsANonIntegerPinRatherThanGuessing(): void
    {
        // config/auth.php is the only thing that can hand a non-int here (it
        // always resolves to int|null); a string must not become a deadline of
        // its own through a cast.
        $window = SignupWindow::fromConfig(['signup_open_until' => '1800000000']);

        self::assertNull($window->pinnedInstant());
        self::assertSame(
            SignupWindow::processBootInstant() + SignupWindow::DEFAULT_WINDOW_SECONDS,
            $window->deadline(),
        );
    }

    // ------------------------------------------------------------------
    // The process boot anchor
    // ------------------------------------------------------------------

    public function testTheProcessAnchorIsOneInstantForEveryWindow(): void
    {
        // The gate, the boot banner and /health each build their own window;
        // three different anchors would mean three different printed deadlines
        // for one knob, which is the "which line is true" complaint the finding
        // is made of.
        $first = new SignupWindow(null, true, 3600);
        $second = new SignupWindow(null, true, 3600);

        self::assertSame($first->deadline(), $second->deadline());
        self::assertSame(
            SignupWindow::processBootInstant() + 3600,
            $first->deadline(),
            'an unanchored window measures from the process anchor, not from its own construction',
        );
        self::assertLessThanOrEqual(time(), SignupWindow::processBootInstant());
    }

    // ------------------------------------------------------------------
    // describe(): the /health view
    // ------------------------------------------------------------------

    public function testDescribePublishesTheDeadlineInUtcAndTheTimeLeft(): void
    {
        $window = (new SignupWindow(self::BOOT + 300, true, 3600, self::BOOT))
            ->withClock(static fn (): int => self::BOOT);

        self::assertSame(
            [
                'timebox' => 'active',
                'open' => true,
                'until' => gmdate('c', self::BOOT + 300),
                'seconds_remaining' => 300,
            ],
            $window->describe(),
        );
    }

    public function testDescribeOfAnOptedOutBoxSaysSoInWords(): void
    {
        self::assertSame(
            ['timebox' => 'opted_out', 'open' => true, 'until' => null, 'seconds_remaining' => null],
            SignupWindow::unbudgeted()->describe(),
        );
    }

    public function testDescribeOfAnExpiredBoxStillCarriesTheDeadline(): void
    {
        // `open: false` beside a real `until` is what lets a monitor alert on
        // "the box expired and nobody claimed an account" instead of reading
        // the field as absent-and-therefore-fine.
        $window = (new SignupWindow(self::BOOT + 10, true, 3600, self::BOOT))
            ->withClock(static fn (): int => self::BOOT + 100);

        $described = $window->describe();

        self::assertFalse($described['open']);
        self::assertSame(0, $described['seconds_remaining']);
        self::assertSame(gmdate('c', self::BOOT + 10), $described['until']);
    }

    public function testTheVerdictSurvivesAReversedClockWithoutThrowing(): void
    {
        // Wall-clock by contract (an absolute calendar deadline), so an NTP
        // step backward can hand this class a `now` below the boot anchor. The
        // verdict must stay a plain comparison and the remaining time a plain
        // floor at zero — no wraparound, no exception, no negative seconds.
        $window = (new SignupWindow(self::BOOT + 3600, true, 3600, self::BOOT))
            ->withClock(static fn (): int => self::BOOT - 50_000);

        self::assertTrue($window->isOpen());
        // 3600 (the box past boot) + 50_000 (the step back below the anchor):
        // the floor at zero is what a FORWARD step protects, and this pin is
        // what keeps the arithmetic honest on the backward one.
        self::assertSame(53_600, $window->secondsRemaining());
    }

    public function testTheGrammarVocabularyIsTheOneTheDocsPromise(): void
    {
        // README.md and config/auth.php both enumerate the opt-out words. This
        // pins the CLASS as their source so a doc that drifts from the accepted
        // set reddens here rather than surprising an operator at boot.
        $readme = (string) file_get_contents(dirname(__DIR__, 3) . '/README.md');

        foreach (SignupWindow::OPT_OUT_WORDS as $word) {
            self::assertStringContainsString(
                $word,
                $readme,
                'the opt-out vocabulary must be documented: ' . $word,
            );
        }
    }
}
