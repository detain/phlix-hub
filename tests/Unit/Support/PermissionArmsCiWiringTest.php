<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Support;

use FilesystemIterator;
use Phlix\Hub\Tests\Support\Permission\PermissionArms;
use Phlix\Hub\Tests\Unit\Hub\Ed25519KeyManagerTest;
use Phlix\Hub\Tests\Unit\Relay\RelayWorkerTlsMaterialTest;
use Phlix\Hub\Tests\Unit\Relay\WsTlsBootTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * hub-tunnel-054 — the privileged / unprivileged permission arms must actually
 * EXECUTE in CI, and the leg that proves it must not be one deletable line away
 * from silent.
 *
 * ## The defect this closes
 *
 * Six arms in three files skip on the process euid alone. Three need uid 0
 * (staging a loose Ed25519 key owned by a FOREIGN uid is a root-only `chown()`);
 * three need a NON-zero uid (root reads its own mode-0000 file, which is the
 * unreadable-material fixture). One PHPUnit process has one euid, so the `phpunit`
 * job — always the unprivileged runner account — has NEVER executed the root half.
 * Two of those three arms were never recorded in `ALLOWED_SKIPS`, so the S173
 * zero-skip gate reds the build and blames the MySQL service for a uid problem;
 * the third is allowed, which only hides it. Either way the strict key-file-mode
 * refuse-adoption law had no CI evidence at all.
 *
 * ## What this test pins, and the mutation each row answers
 *
 * | mutation                                              | this test |
 * | ----------------------------------------------------- | --------- |
 * | delete the `permission-arms:` job                     | RED       |
 * | drop one of its two PHPUnit steps                     | RED       |
 * | drop or rename a `--filter` arm                       | RED       |
 * | point a gate step at a report its run does not write | RED       |
 * | give either gate step `continue-on-error`            | RED       |
 * | drop `if: always()` from a gate step                  | RED       |
 * | add a `needs:` chain to the job                       | RED       |
 * | run the sudo leg before the leg that writes the tree  | RED       |
 * | rename/delete an arm in a test file, not in the map   | RED       |
 * | assign an arm to the wrong venue                      | RED       |
 * | add a NEW root-only arm and not register it           | RED       |
 * | delete the gate script                                | RED       |
 *
 * ## Why the map rows are checkable at all
 *
 * Nothing here trusts the map: it reads the real classes by reflection and their
 * real source by file, so an arm that stops existing — or whose own
 * `markTestSkipped()` polarity disagrees with the venue it is filed under — is a
 * red build rather than a gate that quietly demands less. And the control at the
 * bottom is not a fixture: it runs PHPUnit as a child process in THIS process's
 * polarity and demands the gate accept its own polarity and REJECT the other, so
 * both verdicts come from a real run.
 *
 * @package Phlix\Hub\Tests\Unit\Support
 */
final class PermissionArmsCiWiringTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../../..';

    private const GATE_SCRIPT = self::REPO_ROOT . '/scripts/assert-permission-arms-ran.php';

    private const WORKFLOW = self::REPO_ROOT . '/.github/workflows/ci.yml';

    private const JOB = 'permission-arms';

    /** The seat's own three files: the arm census is scoped to them. */
    private const SEAT_FILES = [
        Ed25519KeyManagerTest::class,
        RelayWorkerTlsMaterialTest::class,
        WsTlsBootTest::class,
    ];

    private string $workDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $dir = sys_get_temp_dir() . '/hub-tunnel054-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0o700, true), 'temp dir for the JUnit fixtures');
        $this->workDir = $dir;
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->workDir === '') {
            return;
        }

        foreach ((array) glob($this->workDir . '/*') as $file) {
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->workDir)) {
            rmdir($this->workDir);
        }

        $this->workDir = '';
    }

    // -----------------------------------------------------------------------
    // 1. The map: every demanded arm exists, in the venue it claims.
    // -----------------------------------------------------------------------

    public function testTheGateScriptExists(): void
    {
        self::assertFileExists(self::GATE_SCRIPT);
    }

    public function testBothVenuesDemandArms(): void
    {
        // A venue whose list went empty turns its gate step into a no-op that
        // exits 0 — the exact shape this leg exists to refuse.
        foreach (PermissionArms::venues() as $venue) {
            self::assertGreaterThan(
                0,
                PermissionArms::armCount($venue),
                'venue ' . $venue . ' demands zero arms, so its CI step certifies nothing',
            );
        }

        self::assertSame(
            [PermissionArms::VENUE_ROOT, PermissionArms::VENUE_UNPRIVILEGED],
            PermissionArms::venues(),
            'the two polarities are the whole venue set — a third would need a third euid',
        );
    }

    public function testAnArmBelongsToExactlyOneVenue(): void
    {
        $seen = [];
        foreach (PermissionArms::venues() as $venue) {
            foreach (PermissionArms::armsFor($venue) as $class => $methodList) {
                foreach ($methodList as $method) {
                    $case = $class . '::' . $method;
                    self::assertArrayNotHasKey(
                        $case,
                        $seen,
                        $case . ' is demanded by both ' . ($seen[$case] ?? '?') . ' and ' . $venue
                        . ' — an arm cannot run in both polarities, so one of the two is wrong',
                    );
                    $seen[$case] = $venue;
                }
            }
        }

        self::assertCount(6, $seen, 'six arms across the two polarities is the measured set');
    }

    /**
     * @return array<string, array{0: string, 1: class-string, 2: string}>
     */
    public static function armProvider(): array
    {
        $cases = [];
        foreach (PermissionArms::venues() as $venue) {
            foreach (PermissionArms::armsFor($venue) as $class => $methodList) {
                foreach ($methodList as $method) {
                    $cases[$venue . '::' . $class . '::' . $method] = [$venue, $class, $method];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('armProvider')]
    public function testEveryNamedArmExistsOnItsRealClass(string $venue, string $class, string $method): void
    {
        /** @var class-string $class — armProvider declares it, but PHPStan does not follow PHPUnit data providers. */
        $reflection = new ReflectionClass($class);
        self::assertTrue(
            $reflection->hasMethod($method),
            sprintf(
                'PermissionArms::ARMS_BY_VENUE (%s venue) names %s::%s but the class has no such '
                . 'method — a renamed or deleted arm silently stops being demanded by the CI gate',
                $venue,
                $class,
                $method,
            ),
        );
    }

    #[DataProvider('armProvider')]
    public function testEveryArmCarriesThePolarityGuardOfItsVenue(string $venue, string $class, string $method): void
    {
        /** @var class-string $class — see the note in testEveryNamedArmExistsOnItsRealClass. */
        $body = self::methodSource($class, $method);

        self::assertStringContainsString(
            PermissionArms::polarityToken($venue),
            $body,
            sprintf(
                '%s::%s is filed under venue "%s" but its own body never tests "%s" — the map and '
                . 'the guard have drifted, so the gate demands an arm that will skip in this venue',
                $class,
                $method,
                $venue,
                PermissionArms::polarityToken($venue),
            ),
        );

        self::assertStringNotContainsString(
            PermissionArms::oppositePolarityToken($venue),
            $body,
            sprintf(
                '%s::%s carries the OPPOSITE polarity guard ("%s") to the venue it is filed under '
                . '("%s") — the venue assignment is backwards',
                $class,
                $method,
                PermissionArms::oppositePolarityToken($venue),
                $venue,
            ),
        );

        // The guard must be a SKIP, not an assert: a hard failure would red the
        // other polarity's leg instead of skipping it, and the two legs are meant
        // to be independent.
        self::assertStringContainsString(
            'markTestSkipped',
            $body,
            $class . '::' . $method . ' guards on the euid but never calls markTestSkipped() — '
            . 'without the skip it is a hard failure in the other venue',
        );
    }

    // -----------------------------------------------------------------------
    // 2. Completeness: no polarity arm is left unregistered.
    // -----------------------------------------------------------------------

    /**
     * The root half is the CI GAP — the arms the `phpunit` job can never run — so
     * its list must be exhaustive over the whole Unit tree, not merely over the
     * seat's three files: a seventh root-only arm written tomorrow is invisible
     * to CI exactly like the three that have always been.
     */
    public function testTheRootVenueIsExhaustiveOverTheWholeUnitTree(): void
    {
        $found = [];
        foreach (self::unitTestFiles() as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source, $file . ' must be readable for the arm census');
            $rootToken = PermissionArms::polarityToken(PermissionArms::VENUE_ROOT);
            foreach (self::polarityMethods($source, $rootToken) as $method) {
                $found[$method] = $file;
            }
        }

        $mapped = [];
        foreach (PermissionArms::armsFor(PermissionArms::VENUE_ROOT) as $class => $methodList) {
            foreach ($methodList as $method) {
                $mapped[$method] = $class;
            }
        }

        self::assertGreaterThan(
            0,
            count($found),
            'the census found no root-only arm anywhere — the walk is blind, so the comparison below '
            . 'would pass against an empty map too',
        );

        self::assertEqualsCanonicalizing(
            array_keys($mapped),
            array_keys($found),
            sprintf(
                'the root venue must name every arm that skips unless posix_geteuid() === 0. '
                . 'Unregistered: [%s]. Registered but no longer guarded: [%s]. An unregistered one is '
                . 'a permission law with no CI evidence — the defect this step exists to close.',
                implode(', ', array_diff(array_keys($found), array_keys($mapped))),
                implode(', ', array_diff(array_keys($mapped), array_keys($found))),
            ),
        );
    }

    /**
     * The seat's three files, both polarities: every euid-gated arm in them is
     * registered, so the map cannot lose one of the arms this step was written for.
     */
    public function testTheSeatCitedFilesHaveNoUnregisteredPolarityArm(): void
    {
        $mapped = [];
        foreach (PermissionArms::venues() as $venue) {
            foreach (PermissionArms::armsFor($venue) as $methodList) {
                foreach ($methodList as $method) {
                    $mapped[$method] = $venue;
                }
            }
        }

        foreach (self::SEAT_FILES as $class) {
            $reflection = new ReflectionClass($class);
            $file = (string) $reflection->getFileName();
            $source = file_get_contents($file);
            self::assertIsString($source, $file . ' must be readable for the arm census');

            $guarded = array_values(array_unique(array_merge(
                self::polarityMethods($source, PermissionArms::polarityToken(PermissionArms::VENUE_ROOT)),
                self::polarityMethods($source, PermissionArms::polarityToken(PermissionArms::VENUE_UNPRIVILEGED)),
            )));

            self::assertGreaterThanOrEqual(
                1,
                count($guarded),
                'the census found no polarity arm in ' . $class . ' — the file moved or its guards '
                . 'were deleted, and a blind scan must not certify the map',
            );

            foreach ($guarded as $method) {
                self::assertArrayHasKey(
                    $method,
                    $mapped,
                    $class . '::' . $method . ' skips on the process euid but is absent from '
                    . 'PermissionArms::ARMS_BY_VENUE, so no CI leg is obliged to run it',
                );
            }
        }
    }

    // -----------------------------------------------------------------------
    // 3. The workflow: one job, one step per polarity, each gated.
    // -----------------------------------------------------------------------

    public function testThePermissionArmsJobExists(): void
    {
        self::assertNotSame(
            '',
            $this->jobBlock(),
            'ci.yml must still define a `' . self::JOB . ':` job — this leg is the only CI evidence '
            . 'for the root-only strict key-file-mode arms',
        );
    }

    public function testTheJobRunsExactlyOnePHPUnitStepPerVenue(): void
    {
        $runs = array_values(array_filter(
            $this->steps(),
            static fn (string $step): bool => str_contains($step, './vendor/bin/phpunit'),
        ));

        self::assertCount(
            2,
            $runs,
            'the ' . self::JOB . ' job must hold exactly two PHPUnit steps — one per polarity. A '
            . 'third would be a leg nobody gates, and one fewer is the gap this step exists to close.',
        );

        foreach (PermissionArms::venues() as $venue) {
            $matching = array_values(array_filter(
                $runs,
                static fn (string $step): bool => str_contains($step, PermissionArms::filterRegex($venue)),
            ));

            self::assertCount(
                1,
                $matching,
                sprintf(
                    'exactly one step of the %s job must select the %s arms with the filter the map '
                    . 'derives (%s). Dropping an arm from a --filter stops running it; the gate below '
                    . 'would then report it ABSENT, but the pairing itself is pinned here.',
                    self::JOB,
                    $venue,
                    PermissionArms::filterRegex($venue),
                ),
            );

            self::assertStringContainsString(
                '--log-junit junit-' . $venue . '.xml',
                $matching[0],
                'the ' . $venue . ' run must write junit-' . $venue . '.xml — the name its gate reads',
            );

            self::assertStringContainsString(
                '--do-not-cache-result',
                $matching[0],
                'a filtered partial run must not write .phpunit.cache: the last bucket to finish '
                . 'would record a suite state that only ever covered six tests',
            );
        }
    }

    /**
     * The two halves could each be present and still not meet — a run writing
     * `junit-root.xml` against a gate reading `junit-unprivileged.xml` reds CI for
     * a reason nobody could read off the diff, and worse, could then be "fixed" by
     * pointing both at one file.
     */
    public function testEachGateStepReadsTheReportItsOwnRunWrites(): void
    {
        $steps = $this->steps();
        $gateSteps = array_values(array_filter(
            $steps,
            static fn (string $step): bool => str_contains(
                $step,
                'run: php scripts/assert-permission-arms-ran.php',
            ),
        ));

        self::assertCount(
            2,
            $gateSteps,
            'the job must carry exactly one gate step per venue, each as a `run:` line — the guard '
            . 'matches the invocation, never a comment that merely names the script',
        );

        foreach (PermissionArms::venues() as $venue) {
            $matching = array_values(array_filter(
                $gateSteps,
                static fn (string $step): bool => str_contains(
                    $step,
                    'assert-permission-arms-ran.php ' . $venue . ' ',
                ),
            ));

            self::assertCount(1, $matching, 'exactly one gate step may demand venue "' . $venue . '"');

            self::assertStringContainsString(
                'assert-permission-arms-ran.php ' . $venue . ' junit-' . $venue . '.xml',
                $matching[0],
                'the ' . $venue . ' gate must be pointed at the report the ' . $venue . ' run writes',
            );

            $run = array_values(array_filter(
                $steps,
                static fn (string $step): bool => str_contains($step, PermissionArms::filterRegex($venue)),
            ));
            self::assertCount(1, $run, 'one run per venue');

            // Ordering: the gate must come AFTER its run, or it reads a report
            // that does not exist yet.
            $gateIndex = array_search($matching[0], $steps, true);
            $runIndex = array_search($run[0], $steps, true);
            self::assertIsInt($gateIndex);
            self::assertIsInt($runIndex);
            self::assertLessThan(
                $gateIndex,
                $runIndex,
                'the ' . $venue . ' gate step must follow its run step',
            );
        }
    }

    public function testTheGateStepsCannotBeNeutered(): void
    {
        $checked = 0;
        foreach ($this->steps() as $step) {
            if (!str_contains($step, 'assert-permission-arms-ran.php')) {
                continue;
            }

            $checked++;
            self::assertStringNotContainsString(
                'continue-on-error',
                $step,
                'a gate step carrying `continue-on-error` reports a FAILED gate as success — the '
                . 'exact shape S173/S258/S316/S329 remove, and this leg is modelled on them',
            );

            self::assertStringContainsString(
                'if: always()',
                $step,
                'the gate must keep `if: always()`: when the run above it goes red is precisely when '
                . '"did the named arms run at all?" is most informative',
            );
        }

        self::assertSame(2, $checked, 'both gate steps must exist for the neuter checks to mean anything');
    }

    /**
     * A SKIPPED job reads as SUCCESS at the checks API with no branch protection,
     * so a dependent of `phpunit` would stop running the moment the suite goes red
     * — the silence this leg exists to remove. Same doctrine as
     * SpaBundleCiWiringTest and CrossRepoPathAssertCiWiringTest.
     */
    public function testThePermissionArmsJobHasNoNeedsChain(): void
    {
        self::assertStringNotContainsString(
            'needs:',
            $this->jobBlock(),
            'the ' . self::JOB . ' job must declare no `needs:` — GitHub skips dependents of failed '
            . 'jobs and counts a skipped job as SUCCESS, so chaining it to `phpunit` would stop the '
            . 'permission evidence running exactly when the suite is broken',
        );
    }

    public function testTheRootLegRunsUnderSudoAndTheOtherDoesNot(): void
    {
        $steps = $this->steps();

        $root = array_values(array_filter(
            $steps,
            static fn (string $step): bool => str_contains(
                $step,
                PermissionArms::filterRegex(PermissionArms::VENUE_ROOT),
            ),
        ));
        $unprivileged = array_values(array_filter(
            $steps,
            static fn (string $step): bool => str_contains(
                $step,
                PermissionArms::filterRegex(PermissionArms::VENUE_UNPRIVILEGED),
            ),
        ));

        self::assertCount(1, $root);
        self::assertCount(1, $unprivileged);

        self::assertStringContainsString(
            'sudo',
            $root[0],
            'the root arms cannot be staged without uid 0, so their step must be privileged — '
            . 'without sudo they skip and their gate reds (which is the point of the gate)',
        );

        self::assertStringNotContainsString(
            'sudo',
            $unprivileged[0],
            'the unreadable-material arms need a NON-root euid: a privileged step makes its own '
            . 'gate skip them',
        );

        // The order matters for a reason that is easy to lose in a later tidy: the
        // sudo leg runs PHPUnit as root, so every step that writes into the
        // checkout must precede it.
        $rootIndex = array_search($root[0], $steps, true);
        $unprivIndex = array_search($unprivileged[0], $steps, true);
        self::assertIsInt($rootIndex);
        self::assertIsInt($unprivIndex);
        self::assertLessThan(
            $rootIndex,
            $unprivIndex,
            'the unprivileged leg must run BEFORE the sudo leg, which leaves root-owned PHPUnit '
            . 'artefacts in the workspace',
        );
    }

    // -----------------------------------------------------------------------
    // 4. The gate script's own failure paths, driven against crafted reports.
    // -----------------------------------------------------------------------

    public function testTheGateAcceptsACompleteRootReport(): void
    {
        $report = $this->writeReport($this->junit(PermissionArms::VENUE_ROOT));

        [$code, $stdout] = $this->runGate(PermissionArms::VENUE_ROOT, $report);

        self::assertSame(0, $code, $stdout);
        self::assertStringContainsString('3/3 `root` arms EXECUTED', $stdout);
    }

    public function testTheGateAcceptsACompleteUnprivilegedReport(): void
    {
        $report = $this->writeReport($this->junit(PermissionArms::VENUE_UNPRIVILEGED));

        [$code, $stdout] = $this->runGate(PermissionArms::VENUE_UNPRIVILEGED, $report);

        self::assertSame(0, $code, $stdout);
        self::assertStringContainsString('3/3 `unprivileged` arms EXECUTED', $stdout);
    }

    public function testTheGateFailsWhenAnArmWasSkipped(): void
    {
        $report = $this->writeReport($this->junit(PermissionArms::VENUE_ROOT, skipFirst: true));

        [$code, $output] = $this->runGate(PermissionArms::VENUE_ROOT, $report);

        self::assertSame(1, $code, 'an arm that skipped in its own venue must FAIL the leg');
        self::assertStringContainsString('were SKIPPED', $output);
        self::assertStringContainsString('testStrictKeyFileModeRefusesAdoptionWhenRepairImpossible', $output);
        // Names the cause (polarity), not the gate.
        self::assertStringContainsString('sudo', $output);
    }

    public function testTheGateFailsWhenAnArmIsAbsent(): void
    {
        $report = $this->writeReport($this->junit(PermissionArms::VENUE_UNPRIVILEGED, dropFirst: true));

        [$code, $output] = $this->runGate(PermissionArms::VENUE_UNPRIVILEGED, $report);

        self::assertSame(
            1,
            $code,
            'a missing arm must FAIL: deleting the tests is how a zero-skip check alone is gamed',
        );
        self::assertStringContainsString('are ABSENT', $output);
        self::assertStringContainsString('testUnreadablePreviousKeySidecarWarnsRateLimited', $output);
    }

    public function testTheGateFailsWhenAnArmAssertedNothing(): void
    {
        $report = $this->writeReport($this->junit(PermissionArms::VENUE_ROOT, zeroAssertions: true));

        [$code, $output] = $this->runGate(PermissionArms::VENUE_ROOT, $report);

        self::assertSame(1, $code, 'a case that asserts nothing proves as much as a skip');
        self::assertStringContainsString('ZERO assertions', $output);
    }

    public function testTheGateFailsOnAnEmptyReport(): void
    {
        $report = $this->writeReport('<?xml version="1.0" encoding="UTF-8"?>' . "\n<testsuites/>\n");

        [$code, $output] = $this->runGate(PermissionArms::VENUE_ROOT, $report);

        self::assertSame(1, $code, 'a run that executed nothing must not pass');
        self::assertStringContainsString('no <testcase> elements', $output);
    }

    public function testTheGateFailsWhenTheReportIsMissing(): void
    {
        [$code, $output] = $this->runGate(PermissionArms::VENUE_ROOT, $this->workDir . '/never-written.xml');

        self::assertSame(1, $code);
        self::assertStringContainsString('was not produced', $output);
        self::assertStringContainsString('--log-junit', $output);
    }

    public function testTheGateFailsWhenTheReportIsUnparseable(): void
    {
        $report = $this->writeReport("<testsuites><testsuite oops='\n");

        [$code, $output] = $this->runGate(PermissionArms::VENUE_ROOT, $report);

        self::assertSame(1, $code);
        self::assertStringContainsString('not parseable XML', $output);
    }

    public function testTheGateFailsOnAnUnknownVenue(): void
    {
        $report = $this->writeReport($this->junit(PermissionArms::VENUE_ROOT));

        [$code, $output] = $this->runGate('rootish', $report);

        self::assertSame(1, $code, 'a typo\'d venue must not select an empty required set and pass');
        self::assertStringContainsString('unknown venue', $output);
    }

    public function testTheGateRejectsTheOtherVenuesReport(): void
    {
        // Cross-wiring control: the unprivileged report must not satisfy the root
        // demand (nor vice versa), or one step could stand in for both.
        $unprivileged = $this->writeReport($this->junit(PermissionArms::VENUE_UNPRIVILEGED));

        [$code, $output] = $this->runGate(PermissionArms::VENUE_ROOT, $unprivileged);

        self::assertSame(1, $code);
        self::assertStringContainsString('are ABSENT', $output);
    }

    // -----------------------------------------------------------------------
    // 5. End-to-end control: the gate driven by a REAL child PHPUnit run.
    // -----------------------------------------------------------------------

    /**
     * The venue this process belongs to must satisfy its own gate, and the venue
     * it cannot be must fail it. Both verdicts come from real runs, so neither is
     * available from a canned fixture — which is the whole point of a gate whose
     * failure mode is "it can no longer fail".
     */
    public function testARealRunInThisPolaritySatisfiesItsOwnGateAndFailsTheOther(): void
    {
        $mine = function_exists('posix_geteuid') && posix_geteuid() === 0
            ? PermissionArms::VENUE_ROOT
            : PermissionArms::VENUE_UNPRIVILEGED;
        $theirs = $mine === PermissionArms::VENUE_ROOT
            ? PermissionArms::VENUE_UNPRIVILEGED
            : PermissionArms::VENUE_ROOT;

        [$myCode, $myOutput] = $this->runArmsAndGate($mine);
        self::assertSame(0, $myCode, "this venue must satisfy its own gate:\n" . $myOutput);
        self::assertStringContainsString('arms EXECUTED', $myOutput);

        [$theirCode, $theirOutput] = $this->runArmsAndGate($theirs);
        self::assertSame(
            1,
            $theirCode,
            "the opposite polarity's arms must be REJECTED when run in this venue — a gate that "
            . 'accepts them here cannot fail, and a gate that cannot fail is not evidence:'
            . "\n" . $theirOutput,
        );
        self::assertStringContainsString('were SKIPPED', $theirOutput);
        self::assertStringContainsString($theirs, $theirOutput);
    }

    // -----------------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------------

    /**
     * The `permission-arms:` job block with comment-only lines removed, so a
     * commented-out step cannot satisfy anything here. Jobs sit at two spaces.
     */
    private function jobBlock(): string
    {
        self::assertFileExists(self::WORKFLOW, 'the CI workflow must exist');

        $lines = preg_split('/\R/', (string) file_get_contents(self::WORKFLOW)) ?: [];
        $block = [];
        $inJob = false;

        foreach ($lines as $line) {
            if (preg_match('/^  ' . preg_quote(self::JOB, '/') . ':\s*$/', $line) === 1) {
                $inJob = true;
                continue;
            }

            if ($inJob && preg_match('/^  \S/', $line) === 1) {
                break;
            }

            if (!$inJob || preg_match('/^\s*#/', $line) === 1) {
                continue;
            }

            $block[] = $line;
        }

        return implode("\n", $block);
    }

    /**
     * The job's steps, in file order, comments already stripped.
     *
     * @return list<string>
     */
    private function steps(): array
    {
        $job = $this->jobBlock();

        return array_values(array_filter(
            preg_split('/^(?=      - name:)/m', $job) ?: [],
            static fn (string $step): bool => str_contains($step, '- name:'),
        ));
    }

    /**
     * Split a source file into methods and keep those whose body tests the given
     * euid polarity. Signatures in this tree are `public function test…` at 4
     * spaces; a body runs to the next method signature at class depth.
     *
     * @return list<string>
     */
    private static function polarityMethods(string $source, string $token): array
    {
        $found = [];

        $parts = preg_split(
            '/^    public function (test\w+)\(/m',
            $source,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        ) ?: [];

        for ($i = 1; $i < count($parts); $i += 2) {
            $body = self::trimToNextMethod((string) ($parts[$i + 1] ?? ''));
            if (str_contains($body, $token)) {
                $found[] = (string) $parts[$i];
            }
        }

        return $found;
    }

    /**
     * Cut a split remainder at the next method signature at class depth, so a
     * polarity token cannot leak from one body into the census of the last method
     * of a file.
     */
    private static function trimToNextMethod(string $tail): string
    {
        $lines = preg_split('/\R/', $tail) ?: [];
        $kept = [];

        foreach ($lines as $line) {
            if (preg_match('/^    (public|private|protected) (static )?function /', $line) === 1) {
                break;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    /**
     * The source of one method, from its signature to the next one at class depth.
     *
     * @param class-string $class
     */
    private static function methodSource(string $class, string $method): string
    {
        $reflection = new ReflectionClass($class);
        self::assertTrue($reflection->hasMethod($method), $class . '::' . $method . ' must exist');

        $file = (string) $reflection->getFileName();
        $source = file_get_contents($file);
        self::assertIsString($source, $file . ' must be readable');

        $start = $reflection->getMethod($method)->getStartLine();
        self::assertIsInt($start, $class . '::' . $method . ' must have a start line');

        $lines = array_slice(preg_split('/\R/', $source) ?: [], $start - 1);
        $body = [];

        foreach ($lines as $index => $line) {
            if ($index > 0 && preg_match('/^    (public|private|protected) (static )?function /', $line) === 1) {
                break;
            }
            $body[] = $line;
        }

        $text = implode("\n", $body);
        self::assertNotSame('', $text, $class . '::' . $method . ' has no readable body');

        return $text;
    }

    /**
     * Every Unit test file in the tree. The census root is resolved from __DIR__,
     * never the cwd — phpunit's working directory is caller-controlled.
     *
     * @return list<string>
     */
    private static function unitTestFiles(): array
    {
        $root = realpath(self::REPO_ROOT . '/tests/Unit');
        self::assertIsString($root, 'the census root must exist (resolved from __DIR__)');

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        // Anti-vacuity: a blind walk would make the census assertions trivially
        // true. The floor sits far below the measured tree and far above zero.
        self::assertGreaterThan(150, count($files), 'the census walk found almost nothing: ' . count($files));

        return $files;
    }

    /**
     * Build a JUnit report in PHPUnit 10+ shape for one venue's arms.
     */
    private function junit(
        string $venue,
        bool $skipFirst = false,
        bool $dropFirst = false,
        bool $zeroAssertions = false,
    ): string {
        $cases = '';
        $index = 0;

        foreach (PermissionArms::armsFor($venue) as $class => $methodList) {
            foreach ($methodList as $method) {
                $index++;
                if ($dropFirst && $index === 1) {
                    continue;
                }

                $skipped = ($skipFirst && $index === 1) ? '<skipped/>' : '';
                $assertions = 4;
                if (($zeroAssertions && $index === 2) || ($skipFirst && $index === 1)) {
                    $assertions = 0;
                }

                $cases .= sprintf(
                    "    <testcase name=\"%s\" class=\"%s\" assertions=\"%d\" time=\"0.1\">%s</testcase>\n",
                    $method,
                    $class,
                    $assertions,
                    $skipped,
                );
            }
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . "<testsuites>\n"
            . "  <testsuite name=\"phpunit.xml\">\n"
            . $cases
            . "  </testsuite>\n"
            . "</testsuites>\n";
    }

    private function writeReport(string $xml): string
    {
        $path = $this->workDir . '/junit.xml';
        self::assertNotFalse(file_put_contents($path, $xml));

        return $path;
    }

    /**
     * @return array{0: int, 1: string} exit code and combined output
     */
    private function runGate(string $venue, string $reportPath): array
    {
        return $this->exec([PHP_BINARY, self::GATE_SCRIPT, $venue, $reportPath]);
    }

    /**
     * Run one venue's arms for real, in THIS process's polarity, and hand the
     * report to that venue's gate.
     *
     * @return array{0: int, 1: string}
     */
    private function runArmsAndGate(string $venue): array
    {
        $junit = $this->workDir . '/live-' . $venue . '.xml';

        [$runCode, $runOutput] = $this->exec([
            PHP_BINARY,
            self::REPO_ROOT . '/vendor/bin/phpunit',
            '--configuration',
            self::REPO_ROOT . '/phpunit.xml',
            '--testsuite',
            'Unit',
            '--do-not-cache-result',
            '--no-coverage',
            '--filter',
            PermissionArms::filterRegex($venue),
            '--log-junit',
            $junit,
        ]);

        self::assertSame(
            0,
            $runCode,
            'the child run itself must exit 0 in BOTH cases — arms that skip exit 0 with "OK, but '
            . "some tests were skipped!\", which is the lie this gate catches. Anything else broke:\n"
            . $runOutput,
        );

        self::assertFileExists($junit, 'the child run must produce the report the gate reads');

        return $this->runGate($venue, $junit);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{0: int, 1: string}
     */
    private function exec(array $argv): array
    {
        $command = '';
        foreach ($argv as $arg) {
            $command .= ($command === '' ? '' : ' ') . escapeshellarg($arg);
        }

        /** @var list<string> $out */
        $out = [];
        $exit = 0;
        exec($command . ' 2>&1', $out, $exit);

        return [$exit, implode("\n", $out)];
    }
}
