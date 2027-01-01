<?php

/**
 * Phlix hub component: Config tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Config;

use InvalidArgumentException;
use Phlix\Hub\Auth\SignupWindow;
use Phlix\Hub\Hub\HubSettingsRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Red-first pins for phlix-hub__edge::S-edge-035 (finding phlix-hub-edge-053)
 * at the layer the operator actually touches: `config/auth.php`.
 *
 * {@see \Phlix\Hub\Tests\Unit\Auth\SignupWindowTest} pins the class's grammar
 * and {@see \Phlix\Hub\Tests\Unit\Auth\SignupWindowGateTest} pins the gate; this
 * file pins the WIRE between them — that the env names in the README are the
 * names the config reads, that the resolved shape is what `fromConfig()`
 * expects to receive, and that a rejected value aborts the LOAD rather than
 * degrading into an open door. That last arm is the security half: a config
 * file that swallowed a parse error would return a posture with no deadline,
 * which is precisely the state this step exists to make impossible.
 *
 * The file is loaded by `require`, the same way the provider loads it, and the
 * estate's no-autoloader doctrine is what makes that cheap: config/auth.php
 * pulls SignupWindow in by path, so these pins need no bootstrap beyond the
 * require itself.
 *
 * @package Phlix\Hub\Tests\Unit\Config
 */
final class AuthSignupWindowConfigTest extends TestCase
{
    private const ENVS = [
        'HUB_SIGNUP_OPEN_UNTIL',
        'HUB_SIGNUP_WINDOW_SECONDS',
        'HUB_SIGNUPS_ENABLED',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENVS as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function authConfig(): array
    {
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/../../../config/auth.php';

        return $config;
    }

    // ------------------------------------------------------------------
    // The shipped posture
    // ------------------------------------------------------------------

    public function testAFreshBootIsArmedWithTheDefaultWindowAndNoPin(): void
    {
        $config = $this->authConfig();

        self::assertArrayHasKey('signup_open_until', $config);
        self::assertArrayHasKey('signup_timebox', $config);
        self::assertArrayHasKey('signup_window_seconds', $config);

        self::assertNull($config['signup_open_until'], 'nothing pinned: the deadline derives from boot');
        self::assertTrue($config['signup_timebox'], 'the box ships ARMED — an absent env is not an opt-out');
        self::assertSame(SignupWindow::DEFAULT_WINDOW_SECONDS, $config['signup_window_seconds']);
    }

    public function testTheArmedDefaultResolvesToAWindowThatActuallyCloses(): void
    {
        // The end-to-end shape of the finding's complaint: with NO env set at
        // all — the state of a hub whose operator never read a single doc — the
        // posture the config produces must reach a deadline. `deadline()` null
        // here means the whole step bought nothing.
        $window = SignupWindow::fromConfig($this->authConfig());

        self::assertTrue($window->hasTimebox());
        self::assertNotNull($window->deadline());
        self::assertTrue($window->isOpen(), 'a fresh boot is inside its own window');
    }

    // ------------------------------------------------------------------
    // The opt-out
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function optOutProvider(): array
    {
        $out = [];
        foreach (SignupWindow::OPT_OUT_WORDS as $word) {
            // The key is a case label, never the word itself: '0' would arrive
            // as the INTEGER key 0, and a data set whose labels are not all
            // strings is a type error the analyser is right to refuse.
            $out['word: ' . $word] = [$word];
        }

        return $out;
    }

    #[DataProvider('optOutProvider')]
    public function testEveryDocumentedOptOutWordRemovesTheBox(string $word): void
    {
        putenv('HUB_SIGNUP_OPEN_UNTIL=' . $word);
        $config = $this->authConfig();

        self::assertFalse($config['signup_timebox']);
        self::assertNull($config['signup_open_until'], 'an opt-out must not smuggle in a deadline');
        self::assertFalse(SignupWindow::fromConfig($config)->hasTimebox());
    }

    public function testTheOptOutLeavesTheEnvDenyListAsTheOnlyCloser(): void
    {
        // Documented consequence, pinned: opting out of the box restores the
        // pre-step posture exactly, so the operator who set
        // HUB_SIGNUPS_ENABLED=false still has their door shut.
        putenv('HUB_SIGNUP_OPEN_UNTIL=never');
        putenv('HUB_SIGNUPS_ENABLED=false');
        $config = $this->authConfig();

        self::assertFalse($config['signup_timebox']);
        self::assertFalse($config['signups_enabled']);
    }

    // ------------------------------------------------------------------
    // The absolute pin
    // ------------------------------------------------------------------

    public function testAUnixInstantIsForwardedAsTheDeadline(): void
    {
        putenv('HUB_SIGNUP_OPEN_UNTIL=1800000000');
        $config = $this->authConfig();

        self::assertTrue($config['signup_timebox']);
        self::assertSame(1800000000, $config['signup_open_until']);
        self::assertSame(1800000000, SignupWindow::fromConfig($config)->deadline());
    }

    public function testADateStringIsResolvedToAnInstantAtConfigLoad(): void
    {
        // The parse happens HERE, not in each consumer: three readers
        // (gate, banner, /health) each calling DateTimeImmutable on the raw
        // string could disagree about a relative phrase like "tomorrow"
        // depending on when in the boot they ran.
        putenv('HUB_SIGNUP_OPEN_UNTIL=2027-02-01T00:00:00Z');
        $config = $this->authConfig();

        self::assertIsInt($config['signup_open_until']);
        self::assertGreaterThan(time(), $config['signup_open_until']);
        self::assertSame(
            SignupWindow::parseOpenUntil('2027-02-01T00:00:00Z'),
            $config['signup_open_until'],
        );
    }

    public function testTheWindowLengthEnvReachesTheConfig(): void
    {
        putenv('HUB_SIGNUP_WINDOW_SECONDS=900');
        $config = $this->authConfig();

        self::assertSame(900, $config['signup_window_seconds']);
        self::assertSame(
            SignupWindow::processBootInstant() + 900,
            SignupWindow::fromConfig($config)->deadline(),
        );
    }

    public function testAZeroWindowLengthIsForwardedRatherThanSwallowed(): void
    {
        // The HUB-2.1 lesson, applied to the new key: `?:`-shaped readers turn
        // an explicit 0 into the default. 0 means "no self-service from boot",
        // which is an operator dial and must arrive.
        putenv('HUB_SIGNUP_WINDOW_SECONDS=0');
        $config = $this->authConfig();

        self::assertSame(0, $config['signup_window_seconds']);
        self::assertSame(
            SignupWindow::processBootInstant(),
            SignupWindow::fromConfig($config)->deadline(),
        );
    }

    public function testAnEmptyWindowLengthMeansUnsetNotZero(): void
    {
        // The EnvConfig convention the sibling keys already follow: set-but-
        // empty is "not configured". Read the other way, an empty value in an
        // env file would lock every first-boot operator out.
        putenv('HUB_SIGNUP_WINDOW_SECONDS=');
        $config = $this->authConfig();

        self::assertSame(SignupWindow::DEFAULT_WINDOW_SECONDS, $config['signup_window_seconds']);
    }

    // ------------------------------------------------------------------
    // Loud refusal at load
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableDeadlineProvider(): array
    {
        return [
            // A duration typed into the deadline key: the single most likely
            // operator mistake, and the one that reads as "closed in 1970".
            'hours as a bare number' => ['72'],
            'a small instant' => ['1'],
            'not a date' => ['soonish'],
            'a near-miss opt-out word' => ['neverr'],
            'an empty-looking word' => ['nada'],
        ];
    }

    #[DataProvider('unusableDeadlineProvider')]
    public function testAnUnusableDeadlineAbortsTheConfigLoad(string $value): void
    {
        putenv('HUB_SIGNUP_OPEN_UNTIL=' . $value);

        $this->expectException(InvalidArgumentException::class);
        $this->authConfig();
    }

    public function testTheRefusalNamesBothKeysAndTheWordThatWouldHaveWorked(): void
    {
        putenv('HUB_SIGNUP_OPEN_UNTIL=72');

        try {
            $this->authConfig();
            self::fail('a 1970-shaped deadline must abort the load, not arm a hub silently');
        } catch (InvalidArgumentException $failure) {
            // The floor arm's job is to redirect the duration to the key that
            // takes it; the vocabulary of opt-out words is the UNPARSABLE arm's
            // job (pinned by testAnUnparsableValueIsRefusedRatherThanGuessed),
            // and cramming both into one message would teach neither.
            self::assertStringContainsString('HUB_SIGNUP_OPEN_UNTIL', $failure->getMessage());
            self::assertStringContainsString('HUB_SIGNUP_WINDOW_SECONDS', $failure->getMessage());
            self::assertStringContainsString('1970', $failure->getMessage());
        }
    }

    public function testAParseFailureCannotDegradeIntoAnOpenDoor(): void
    {
        // The census half of the rule above: if the config ever caught its own
        // parse failure and fell back to a default, every behavioural test in
        // this file would still pass while a production hub booted with no
        // deadline. Asserted structurally because a swallowed error is
        // invisible behaviourally — and the whole file, not just the new arm,
        // is what must stay free of them: `HUB_JWT_SECRETS`'s loud-refusal
        // doctrine rests on the same absence.
        $source = (string) file_get_contents(__DIR__ . '/../../../config/auth.php');

        self::assertStringContainsString('SignupWindow::parseOpenUntil(', $source);
        self::assertStringNotContainsString(
            'catch',
            $source,
            'config/auth.php must swallow nothing: a refused load is the safe arm',
        );
    }

    // ------------------------------------------------------------------
    // The precedence the two keys owe each other
    // ------------------------------------------------------------------

    public function testAnOptOutWordOutranksAnAbsolutePinInTheSameLoad(): void
    {
        // Both keys arrive through env at once; the config must resolve the
        // conflict in the SAFE-AND-LOUD direction (the word is the explicit
        // instruction) rather than letting whichever line came last win.
        putenv('HUB_SIGNUP_OPEN_UNTIL=never');
        $config = $this->authConfig();

        self::assertFalse($config['signup_timebox']);
        self::assertNull($config['signup_open_until']);
        self::assertNull(SignupWindow::fromConfig($config)->deadline());
    }

    public function testTheTimeboxKeysDoNotDisturbTheSignupsTwin(): void
    {
        // The dotted-twin law HubSettingsAllowListTest rule 4 guards:
        // `signups_disabled` must stay exactly `!signups_enabled` whatever the
        // window says, because the settings-row default reads that pair.
        putenv('HUB_SIGNUP_OPEN_UNTIL=1800000000');
        $config = $this->authConfig();

        self::assertSame(!$config['signups_enabled'], $config['signups_disabled']);
    }

    public function testTheWindowIsNotASettingsRow(): void
    {
        // Deliberate design, pinned so a future "make it live-toggleable" patch
        // has to be a decision rather than an oversight: a hub-settings row
        // could re-OPEN an expired signup window over the network, which is a
        // worse door than the one the box closes.
        foreach (
            [
                'auth.signup_open_until',
                'auth.signup_timebox',
                'auth.signup_window_seconds',
            ] as $key
        ) {
            self::assertArrayNotHasKey(
                $key,
                HubSettingsRepository::ALLOWED_KEYS,
                $key . ' must stay boot-only — see SignupWindow::class wiring',
            );
        }
    }

    public function testTheGrammarLivesInOnePlaceOnly(): void
    {
        // config/auth.php must not re-implement the word list or the floor:
        // a second copy is how the README, the banner and the gate start
        // disagreeing about what `HUB_SIGNUP_OPEN_UNTIL=0` means.
        $source = (string) file_get_contents(__DIR__ . '/../../../config/auth.php');

        self::assertStringNotContainsString("'never'", $source);
        self::assertStringNotContainsString('1_000_000_000', $source);
        self::assertStringNotContainsString('"never"', $source);
    }
}
