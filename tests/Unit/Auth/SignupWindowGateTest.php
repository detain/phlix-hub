<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\SignupWindow;
use Phlix\Hub\Auth\SignupsDisabledException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * phlix-hub__edge::S-edge-035 (finding phlix-hub-edge-053) — the signup
 * time-box ENFORCED at the gate, which is the half the finding is about.
 *
 * ## What was broken
 *
 * `HUB_SIGNUPS_ENABLED` ships `true` on purpose (a fresh hub has no accounts
 * and `/signup` is the only way the first operator gets in), and every document
 * in the repo told the operator to flip it closed afterwards. An instruction is
 * not a control: a hub whose operator skipped that one line stayed joinable by
 * strangers for the rest of its life, with nothing in the running process ever
 * reminding anyone. S-hub-edge-34 made the posture visible at boot; visibility
 * was still not enforcement.
 *
 * ## The law these pins hold
 *
 *  1. past the deadline, `register()` refuses with the SAME
 *     {@see SignupsDisabledException} the env deny-list emits — no new wire
 *     shape, so a caller cannot learn which dial shut it, and the existing
 *     403 `auth.signups_disabled` contract frame is the whole story;
 *  2. the refusal happens BEFORE any hashing, limiter or repository work, the
 *     same pre-flight position the flag has always held (a closed box must not
 *     cost an Argon2id digest per probe);
 *  3. inside the window, the first-boot flow still works — including the
 *     first-user-crowned-admin arm, which is why the box cannot simply be
 *     `HUB_SIGNUPS_ENABLED=false` at ship time;
 *  4. the window is a CEILING, never a floor: it can close registration
 *     earlier than the env/settings row would, and can never open what they
 *     closed.
 *
 * The clock is advanced through {@see SignupWindow::withClock()} — the seam the
 * acceptance names — never by sleeping and never by a fixture date that rots.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class SignupWindowGateTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';

    /** A boot instant far from any real clock, so the window arithmetic is exact. */
    private const BOOT = 1_700_000_000;

    /**
     * @return array{
     *     0: UserRepository&\PHPUnit\Framework\MockObject\MockObject,
     *     1: JwtHandler,
     *     2: AuditLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     3: StructuredLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     4: RateLimiter
     * }
     */
    private function deps(): array
    {
        return [
            $this->createMock(UserRepository::class),
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
        ];
    }

    /**
     * Stub the repo so a register() call would SUCCEED if the gate opened.
     *
     * countUsers() returns 1 — the row `create()` has just written — so the
     * `<= 1` first-user arm crowns this signup admin.
     *
     * @param UserRepository&\PHPUnit\Framework\MockObject\MockObject $repo
     */
    private function stubOpenSignupRepo(UserRepository $repo): void
    {
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(1);
        $repo->method('create')->willReturn('u-first');
        $repo->method('findById')->willReturn([
            'id'            => 'u-first',
            'username'      => 'alice',
            'email'         => 'a@example.com',
            'password_hash' => 'secret',
        ]);
    }

    /**
     * @param array{
     *     0: UserRepository&\PHPUnit\Framework\MockObject\MockObject,
     *     1: JwtHandler,
     *     2: AuditLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     3: StructuredLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     4: RateLimiter
     * } $deps
     */
    private function manager(
        array $deps,
        SignupWindow $window,
        bool $bootEnabled = true,
        ?callable $resolver = null,
    ): AuthManager {
        [$repo, $jwt, $audit, $logger, $rl] = $deps;

        // Named arguments for the two slots this step cares about: the
        // constructor's positional shape is long and load-bearing (see
        // AuthServicesProvider's wiring notes), and a test that counts its way
        // to parameter fifteen is a test that breaks on an unrelated insert.
        return new AuthManager(
            $repo,
            $jwt,
            $audit,
            $logger,
            $rl,
            signupsEnabled: $bootEnabled,
            signupsDisabledResolver: $resolver,
            signupWindow: $window,
        );
    }

    /**
     * A window whose clock is already past a 3600s box opened at boot.
     */
    private function expiredWindow(int $windowSeconds = 3600): SignupWindow
    {
        return (new SignupWindow(null, true, $windowSeconds, self::BOOT))
            ->withClock(static fn (): int => self::BOOT + $windowSeconds + 1);
    }

    /**
     * A window whose clock sits in the middle of a 3600s box opened at boot.
     */
    private function liveWindow(int $windowSeconds = 3600): SignupWindow
    {
        return (new SignupWindow(null, true, $windowSeconds, self::BOOT))
            ->withClock(static fn (): int => self::BOOT + intdiv($windowSeconds, 2));
    }

    // ------------------------------------------------------------------
    // Acceptance bullet 1: past the window, signups refuse
    // ------------------------------------------------------------------

    public function testExpiredWindowRefusesSignupWithTheSignupsDisabledFrame(): void
    {
        $deps = $this->deps();
        // Bullet 2 measured: nothing about the repository may be reached. The
        // refusal is the first thing register() does, exactly where the env
        // flag's refusal has always sat — a closed box must not cost an
        // Argon2id digest per probe.
        $deps[0]->expects(self::never())->method('usernameExists');
        $deps[0]->expects(self::never())->method('emailExists');
        $deps[0]->expects(self::never())->method('create');

        $mgr = $this->manager($deps, $this->expiredWindow());

        $this->expectException(SignupsDisabledException::class);
        $mgr->register('alice', 'a@example.com', 'longenough-pw');
    }

    public function testTheWindowClosesRegistrationEvenWithNoAdminEstablished(): void
    {
        // THE finding, stated as a test. The whole first-boot argument for the
        // open door is "somebody has to be able to sign up"; that argument
        // expires with the window. A hub that reaches the deadline with zero
        // users is a hub nobody ever claimed, and the answer to "should
        // strangers still be able to create accounts here?" is no — the door
        // cannot stay open on the theory that an operator might show up later.
        $deps = $this->deps();
        $deps[0]->method('countUsers')->willReturn(0);
        $deps[0]->expects(self::never())->method('create');

        $mgr = $this->manager($deps, $this->expiredWindow(60));

        $this->expectException(SignupsDisabledException::class);
        $mgr->register('stranger', 's@example.com', 'longenough-pw');
    }

    public function testTheDeadlineRefusalIsIndistinguishableFromTheEnvRefusal(): void
    {
        // One frame, one code, whatever the number of dials. Had the window
        // shipped its own exception type, the HTTP layer would need a new
        // mapping and the wire would start telling callers WHICH knob shut the
        // hub — an enumeration oracle about the deployment's posture, handed to
        // the same anonymous client the box exists to refuse.
        $closedByEnv = $this->manager($this->deps(), SignupWindow::unbudgeted(), bootEnabled: false);
        $closedByBox = $this->manager($this->deps(), $this->expiredWindow(10));

        $messages = [];
        foreach ([$closedByEnv, $closedByBox] as $label => $mgr) {
            try {
                $mgr->register('alice', 'a@example.com', 'longenough-pw');
                self::fail('closed signups must refuse (arm ' . $label . ')');
            } catch (SignupsDisabledException $failure) {
                $messages[] = $failure::class . '|' . $failure->getMessage();
            }
        }

        self::assertCount(1, array_unique($messages), 'both dials must answer byte-identically');
        self::assertSame(
            SignupsDisabledException::class . '|Registration is disabled on this hub',
            $messages[0],
        );
    }

    // ------------------------------------------------------------------
    // Bullet 3: inside the window, first-boot still works
    // ------------------------------------------------------------------

    public function testAnUnexpiredWindowStillLetsTheFirstOperatorInAndCrownsThem(): void
    {
        // The other side of the ceiling, and the reason this cannot be a
        // ship-time default of `false`: the box must not eat the flow it
        // exists to bound.
        $deps = $this->deps();
        $this->stubOpenSignupRepo($deps[0]);
        $deps[0]->expects(self::once())->method('setAdmin')->with('u-first', true);

        $result = $this->manager($deps, $this->liveWindow())
            ->register('alice', 'a@example.com', 'longenough-pw');

        self::assertArrayHasKey('access_token', $result);
    }

    public function testTheLastUsableSecondStillAdmitsASignup(): void
    {
        // The boundary must be the same on both sides of the gate: a window
        // that reads open in SignupWindowTest but refused one second earlier at
        // the manager would be an off-by-one the operator experiences as "my
        // install script stopped working and nothing said why".
        $deps = $this->deps();
        $this->stubOpenSignupRepo($deps[0]);

        $window = (new SignupWindow(null, true, 3600, self::BOOT))
            ->withClock(static fn (): int => self::BOOT + 3600);

        $result = $this->manager($deps, $window)->register('alice', 'a@example.com', 'longenough-pw');

        self::assertArrayHasKey('access_token', $result);
    }

    public function testTheFirstUnusableSecondRefuses(): void
    {
        $deps = $this->deps();
        $deps[0]->expects(self::never())->method('create');

        $window = (new SignupWindow(null, true, 3600, self::BOOT))
            ->withClock(static fn (): int => self::BOOT + 3601);

        $this->expectException(SignupsDisabledException::class);
        $this->manager($deps, $window)->register('alice', 'a@example.com', 'longenough-pw');
    }

    // ------------------------------------------------------------------
    // Bullet 4: ceiling, never floor
    // ------------------------------------------------------------------

    public function testAnOpenWindowCannotReopenSignupsTheEnvClosed(): void
    {
        $deps = $this->deps();
        $deps[0]->expects(self::never())->method('create');

        $mgr = $this->manager($deps, $this->liveWindow(), bootEnabled: false);

        $this->expectException(SignupsDisabledException::class);
        $mgr->register('alice', 'a@example.com', 'longenough-pw');
    }

    public function testAnOpenWindowCannotReopenSignupsTheSettingsRowClosed(): void
    {
        // The live admin toggle keeps its precedence in the closing direction:
        // an operator who flipped `auth.signups_disabled` on must not find
        // registration re-opened because the window had not elapsed yet.
        $deps = $this->deps();
        $deps[0]->expects(self::never())->method('create');

        $mgr = $this->manager(
            $deps,
            $this->liveWindow(),
            bootEnabled: true,
            resolver: static fn (): bool => true,
        );

        $this->expectException(SignupsDisabledException::class);
        $mgr->register('alice', 'a@example.com', 'longenough-pw');
    }

    // ------------------------------------------------------------------
    // The opt-out, and the unwired shape
    // ------------------------------------------------------------------

    public function testAnOptedOutWindowKeepsThePreStepPostureExactly(): void
    {
        // The opt-out must be a true no-op, not a subtly different posture.
        $deps = $this->deps();
        $this->stubOpenSignupRepo($deps[0]);

        $result = $this->manager($deps, SignupWindow::unbudgeted())
            ->register('alice', 'a@example.com', 'longenough-pw');

        self::assertArrayHasKey('access_token', $result);
    }

    public function testAnUnwiredManagerBehavesAsItDidBeforeThisStep(): void
    {
        // Construction-shape pin. The whole existing suite (and every
        // out-of-tree caller) builds AuthManager without a window; none of them
        // may acquire a deadline by omission, or this step would have silently
        // closed registration in every unit test that registers a user.
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $this->stubOpenSignupRepo($repo);

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        self::assertFalse($mgr->signupWindow()->hasTimebox());
        self::assertArrayHasKey('access_token', $mgr->register('alice', 'a@example.com', 'longenough-pw'));
    }

    // ------------------------------------------------------------------
    // The window /health reports is the window the gate enforces
    // ------------------------------------------------------------------

    public function testTheManagerPublishesTheWindowItEnforces(): void
    {
        // HealthController reads the deadline through this accessor (the same
        // container node, per AuthServicesProvider), so a copy handed out here
        // could drift from the enforced one and the field would lie.
        $window = new SignupWindow(self::BOOT + 42, true, 3600, self::BOOT);

        $published = $this->manager($this->deps(), $window)->signupWindow();

        self::assertSame($window, $published);
        self::assertSame(self::BOOT + 42, $published->deadline());
    }

    public function testTheGateAndThePublishedWindowAgreeOnTheBoundary(): void
    {
        // One clock, two verdicts: whatever the accessor tells /health, the gate
        // must answer the same way at that instant.
        $deps = $this->deps();
        $this->stubOpenSignupRepo($deps[0]);
        $window = $this->expiredWindow();

        $mgr = $this->manager($deps, $window);

        self::assertFalse($mgr->signupWindow()->isOpen());

        try {
            $mgr->register('alice', 'a@example.com', 'longenough-pw');
            self::fail('a window the accessor calls closed must refuse at the gate');
        } catch (SignupsDisabledException) {
            $this->addToAssertionCount(1);
        }
    }
}
