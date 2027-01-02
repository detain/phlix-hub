<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Mcp;

use Phlix\Hub\Mcp\McpSseConcurrencyGauge;
use PHPUnit\Framework\TestCase;

use function array_shift;
use function max;
use function str_repeat;

/**
 * Unit tests for {@see McpSseConcurrencyGauge} — the per-token live-stream cap
 * behind `GET /mcp` (S-identity-008, finding hub-identity-008).
 *
 * ## What this suite is really about
 *
 * The gauge is one integer per token, so the interesting failures are not
 * arithmetic — they are the two laws the class docblock states:
 *
 *  1. **Admission and reservation are one operation.** A check that does not
 *     count, or a count that admits past the cap, is the whole defect the
 *     finding names. Asserted as: after `cap + 1` admits, exactly `cap` are
 *     live and the excess was refused.
 *  2. **Every admission owns exactly one release.** In a resident-memory
 *     worker, a release that fires twice per admission lets a token inflate
 *     its own budget by opening and closing streams, and a release that never
 *     fires is a permanent slot leak. The once-guard is the mechanism, so it
 *     gets the direct assertions below.
 *
 * The controller-side wiring (what happens on a real `GET /mcp`) lives in
 * `McpControllerTest` and `McpSseStreamTest`; this file is the counter's own
 * contract, including the flood-boundedness number the acceptance names.
 *
 * @package Phlix\Hub\Tests\Unit\Mcp
 */
final class McpSseConcurrencyGaugeTest extends TestCase
{
    private const TOKEN_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const TOKEN_B = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    public function testAdmitsUpToTheCapAndRefusesTheNextOne(): void
    {
        $gauge = new McpSseConcurrencyGauge(2);

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A), 'the first stream must be admitted.');
        self::assertTrue($gauge->tryAdmit(self::TOKEN_A), 'the second stream fills the cap and is admitted.');
        self::assertFalse($gauge->tryAdmit(self::TOKEN_A), 'cap+1 for one token must be refused.');

        self::assertSame(2, $gauge->liveStreams(self::TOKEN_A));
    }

    /**
     * A refusal must not have counted. If `tryAdmit()` incremented before
     * deciding (or decided and then incremented), the refused request would
     * occupy a slot it was told it could not have, and the live count would
     * drift above the cap under any flood.
     */
    public function testARefusalReservesNothing(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));
        for ($i = 0; $i < 50; $i++) {
            self::assertFalse($gauge->tryAdmit(self::TOKEN_A));
        }

        self::assertSame(1, $gauge->liveStreams(self::TOKEN_A), 'refused admits inflated the count.');
    }

    /**
     * The cap is PER TOKEN — the finding is a per-token capability, and a user
     * holding two tokens gets two budgets by design. A gauge keyed by user id
     * instead would let one token's streams refuse another's, which is a
     * different (and owner-gated) policy.
     */
    public function testTwoTokensHoldIndependentBudgets(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));
        self::assertFalse($gauge->tryAdmit(self::TOKEN_A));
        self::assertTrue($gauge->tryAdmit(self::TOKEN_B), "one token's full gauge must not refuse another's.");

        self::assertSame(1, $gauge->liveStreams(self::TOKEN_A));
        self::assertSame(1, $gauge->liveStreams(self::TOKEN_B));
        self::assertSame(2, $gauge->totalLiveStreams());
    }

    public function testReleaseFreesASlotForTheNextAdmit(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));
        self::assertFalse($gauge->tryAdmit(self::TOKEN_A));

        $gauge->release(self::TOKEN_A);

        self::assertSame(0, $gauge->liveStreams(self::TOKEN_A));
        self::assertTrue($gauge->tryAdmit(self::TOKEN_A), 'a closed stream must hand its slot back.');
    }

    /**
     * The release the controller hands down is once-guarded: `McpSseStream`
     * runs it from BOTH `finish()` and the chained `onClose`, and those can
     * both fire for one stream (the ceiling closes the socket, Workerman then
     * invokes `onClose`). A raw decrement here would free a slot the next
     * stream never took — the budget-inflation direction of the same bug that
     * a leak frees in the other direction.
     */
    public function testReleaseOnceDecrementsOnlyOnTheFirstCall(): void
    {
        $gauge = new McpSseConcurrencyGauge(2);

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));
        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));

        $release = $gauge->releaseOnce(self::TOKEN_A);
        $release();
        $release();
        $release();

        self::assertSame(
            1,
            $gauge->liveStreams(self::TOKEN_A),
            'one admission released more than one slot.',
        );
    }

    /**
     * Each admission's release is its OWN guard: releasing stream A twice must
     * not touch stream B's slot.
     */
    public function testReleaseOnceHandlesArePerAdmission(): void
    {
        $gauge = new McpSseConcurrencyGauge(2);

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));
        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));

        $first = $gauge->releaseOnce(self::TOKEN_A);
        $second = $gauge->releaseOnce(self::TOKEN_A);

        $first();
        $first();

        self::assertSame(1, $gauge->liveStreams(self::TOKEN_A));

        $second();

        self::assertSame(0, $gauge->liveStreams(self::TOKEN_A));
    }

    /**
     * An unbalanced release (a caller that decrements without a matching
     * admission) floors at zero rather than going negative: a negative count
     * would hand that token `cap + n` admits, which is the cap defeated by a
     * bug in teardown code.
     */
    public function testOverReleaseCannotGoBelowZero(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);

        $gauge->release(self::TOKEN_A);
        $gauge->release(self::TOKEN_A);

        self::assertSame(0, $gauge->liveStreams(self::TOKEN_A));

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));
        self::assertFalse($gauge->tryAdmit(self::TOKEN_A), 'the cap still binds after an over-release.');
    }

    /**
     * `0` is a legitimate operator setting — a kill switch — not an unset
     * value. This is why admission compares `>=` rather than treating a
     * non-positive cap as unlimited.
     */
    public function testACapOfZeroRefusesEveryStream(): void
    {
        $gauge = new McpSseConcurrencyGauge(0);

        self::assertFalse($gauge->tryAdmit(self::TOKEN_A));
        self::assertFalse($gauge->tryAdmit(self::TOKEN_B));
        self::assertSame(0, $gauge->totalLiveStreams());
    }

    /**
     * A signed config value cannot bypass the `>=` law: the clamp happens at
     * construction so no caller has to remember it.
     */
    public function testANegativeCapClampsToTheKillSwitch(): void
    {
        $gauge = new McpSseConcurrencyGauge(-5);

        self::assertSame(0, $gauge->maxStreamsPerToken());
        self::assertFalse($gauge->tryAdmit(self::TOKEN_A));
    }

    public function testTheDefaultCapIsTheDocumentedOne(): void
    {
        self::assertSame(
            McpSseConcurrencyGauge::DEFAULT_MAX_STREAMS_PER_TOKEN,
            (new McpSseConcurrencyGauge())->maxStreamsPerToken(),
        );
    }

    /**
     * THE FLOOD LEG. Open and close streams far past the cap, on a token that
     * never behaves, and the live count must never exceed the cap — neither
     * during the flood nor after it. This is the boundedness promise the
     * finding asks for, asserted on the counter rather than on a socket.
     */
    public function testAFloodKeepsTheGaugeBounded(): void
    {
        $cap = 3;
        $gauge = new McpSseConcurrencyGauge($cap);

        $highest = 0;
        $expected = 0;
        $admitted = 0;
        /** @var list<callable> $openReleases */
        $openReleases = [];

        for ($round = 0; $round < 200; $round++) {
            // A client that opens as many as it can.
            while ($gauge->tryAdmit(self::TOKEN_A)) {
                $openReleases[] = $gauge->releaseOnce(self::TOKEN_A);
                $expected++;
                $admitted++;
                $highest = max($highest, $gauge->liveStreams(self::TOKEN_A));
            }

            self::assertLessThanOrEqual(
                $cap,
                $gauge->liveStreams(self::TOKEN_A),
                'the live count crossed the cap mid-flood (round ' . $round . ').',
            );

            // ...and closes the oldest one, which must free exactly one slot.
            $oldest = array_shift($openReleases);
            if ($oldest !== null) {
                $oldest();
                $expected--;
            }

            self::assertSame(
                $expected,
                $gauge->liveStreams(self::TOKEN_A),
                'the gauge drifted from the outstanding admissions on round ' . $round . '.',
            );
        }

        self::assertGreaterThan(0, $highest, 'the flood never admitted anything — vacuous.');
        self::assertLessThanOrEqual($cap, $highest);
        self::assertGreaterThanOrEqual(
            $cap * 10,
            $admitted,
            'over 200 rounds the flood admitted fewer than 10 full caps of streams — it never '
            . 'actually churned, so the boundedness assertion above is inspecting a trickle.',
        );
        self::assertSame(
            $expected,
            $gauge->liveStreams(self::TOKEN_A),
            'the gauge drifted from the outstanding admissions after the flood.',
        );
    }

    /**
     * A release callable must survive being stored on a connection and invoked
     * later (that is exactly how `McpSseStream` treats it) — a closure bound to
     * a dead gauge would silently stop decrementing. Asserted against the real
     * object identity rather than assumed.
     */
    public function testAReleaseKeepsWorkingWhenInvokedThroughAStoredCallable(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);

        self::assertTrue($gauge->tryAdmit(self::TOKEN_A));

        /** @var callable $held */
        $held = $gauge->releaseOnce(self::TOKEN_A);
        $carrier = ['onClose' => $held];

        self::assertSame(1, $gauge->liveStreams(self::TOKEN_A));

        ($carrier['onClose'])();

        self::assertSame(0, $gauge->liveStreams(self::TOKEN_A));
    }

    /**
     * Token ids are opaque strings; the gauge must not care about their shape.
     * (An id-keyed `int` cast here would collide distinct tokens.)
     */
    public function testTokenIdsAreKeyedByStringNotByNumber(): void
    {
        $gauge = new McpSseConcurrencyGauge(1);

        self::assertTrue($gauge->tryAdmit('1'));
        self::assertFalse($gauge->tryAdmit('1'));
        self::assertTrue($gauge->tryAdmit('01'), "'01' and '1' are different tokens and must not share a slot.");
        self::assertTrue($gauge->tryAdmit(str_repeat('f', 36)));
    }
}
