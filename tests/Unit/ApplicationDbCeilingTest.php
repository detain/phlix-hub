<?php

/**
 * Phlix hub component: Application tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Application;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * HUB-S17: the boot DB-connection-ceiling check (workers x 3 connection names
 * x pool_size vs MySQL max_connections) is pinned on both halves it was split
 * into: the pure demand arithmetic + skip arms, and the verdict.
 *
 * S-hub-edge-05 replaced the verdict half (findings edge-005/edge-032): the
 * warn-only report became an admission law — plan (clamp / refuse / pass) is
 * pure, enforce binds the clamp through the DB_POOL_SIZE channel the pool
 * itself reads, and the probe reads max_connections THROUGH the
 * admission-gated config instead of dialing the published credential pair on
 * its own mysqli handle. The probe's dial is an injectable seam so the
 * credential-handoff and the prod-posture "never dials" arm are pinned
 * without a live MySQL.
 */
final class ApplicationDbCeilingTest extends TestCase
{
    use TempLoggerCapture;

    /** @var list<string> */
    private const MANAGED_ENV = ['DB_POOL_SIZE', 'DB_CEILING_RESERVE'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** @var list<string> scratch fixture files to unlink. */
    private array $fixtureFiles = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->startLoggerCapture();
        foreach (self::MANAGED_ENV as $name) {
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
        foreach ($this->fixtureFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->fixtureFiles = [];
        $this->stopLoggerCapture();
        parent::tearDown();
    }

    public function testDemandIsWorkersTimesThreeNamesTimesPoolSize(): void
    {
        self::assertSame(['demand' => 4 * 3 * 10, 'pool_size' => 10], Application::dbCeilingDemand(4, '10', false));
        self::assertSame(['demand' => 1 * 3 * 8, 'pool_size' => 8], Application::dbCeilingDemand(1, false, false));
    }

    /**
     * @return array<string, array{string|false}>
     */
    public static function unusablePoolSizes(): array
    {
        return ['unset' => [false], 'zero' => ['0'], 'negative' => ['-5'], 'garbage' => ['lots'], 'empty' => ['']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusablePoolSizes')]
    public function testUnusablePoolSizeFallsBackToTheDefault(string|false $raw): void
    {
        $plan = Application::dbCeilingDemand(2, $raw, false);
        self::assertNotNull($plan);
        self::assertSame(Application::DB_POOL_SIZE_DEFAULT, $plan['pool_size']);
        self::assertSame(2 * 3 * Application::DB_POOL_SIZE_DEFAULT, $plan['demand']);
    }

    public function testDisabledPoolSkipsTheCheck(): void
    {
        foreach (['0', 'false', 'off', 'no'] as $off) {
            self::assertNull(Application::dbCeilingDemand(8, '8', $off), $off);
        }
        self::assertNotNull(Application::dbCeilingDemand(8, '8', '1'));
        self::assertNotNull(Application::dbCeilingDemand(8, '8', 'true'));
    }

    /**
     * HUB-ENVBOOL host-lockstep characterization (answer CHANGE, red-first
     * against the old filter_var arm): `DB_POOL_ENABLED=""` boots the pool ON
     * on the config side — that is the documented HUB-2.1 posture the pool
     * block states verbatim — yet the boot check here read "" through
     * filter_var as DISABLED and skipped the ceiling silently. Under the one
     * estate bool grammar (EnvConfig::boolValue, default ON) "" is
     * "not-configured" and the default plans the check, matching the host the
     * config actually arms.
     */
    public function testEmptyPoolEnabledPlansTheCeilingLikeTheConfigSide(): void
    {
        self::assertNotNull(Application::dbCeilingDemand(8, '8', ''));
    }

    /**
     * Junk in the opt-out knob answers the ON default and is loud rather than
     * silently assuming DISABLED (the E-04 posture the server's reader
     * documents; the one-line warning itself is pinned at the reader suite —
     * EnvConfigTest). Red against the old arm, which skipped the ceiling for
     * any unparseable value.
     */
    public function testJunkPoolEnabledPlansTheCeiling(): void
    {
        // The junk leg's one-line warning is EnvConfig behaviour pinned at the
        // reader suite; here only the ANSWER is judged — with the warning kept
        // off stderr (PHPUnit scores stray output as risky).
        self::assertNotNull($this->withoutWarningStream(fn (): mixed => Application::dbCeilingDemand(8, '8', 'maybe')));
    }

    /**
     * Hold legs (answer-unchanged spellings): the shared grammar's trim +
     * case-fold agree with the old filter_var arm for padded false words and
     * upper-case words, and unset still plans via the default.
     */
    public function testPoolEnabledVocabularyHoldsAcrossShapes(): void
    {
        foreach ([' off ', "\tfalse", 'FALSE', 'No'] as $off) {
            self::assertNull(Application::dbCeilingDemand(8, '8', $off), $off);
        }
        self::assertNotNull(Application::dbCeilingDemand(8, '8', 'ON'));
    }

    // ------------------------------------------------------------- plan (edge-032 law)

    public function testPlanPassesWithinBudgetAndAbstainsOnAFailedProbe(): void
    {
        // New equality law: demand == budget (max 106 - reserve 10) fits; the
        // old warn bound (demand >= max) no longer exists.
        self::assertSame(
            ['pool_size' => 8, 'demand' => 96, 'clamped' => false, 'refused' => false],
            Application::dbCeilingPlan(4, 8, 106, 10),
        );

        // A failed max_connections probe stays a NO-ACTION, not a refusal —
        // blocking boot on an unreachable server would break the /health
        // reachability law (start.php's deferred ConnectionPool::init).
        foreach ([0, -1] as $deadProbe) {
            self::assertSame(
                ['pool_size' => 8, 'demand' => 96, 'clamped' => false, 'refused' => false],
                Application::dbCeilingPlan(4, 8, $deadProbe, 10),
                'probe value ' . $deadProbe,
            );
        }

        // Zero-worker guard: the refuse arm must not divide by zero.
        self::assertSame(
            ['pool_size' => 8, 'demand' => 0, 'clamped' => false, 'refused' => false],
            Application::dbCeilingPlan(0, 8, 5, 0),
        );

        self::assertStringNotContainsString('DB connection ceiling', $this->capturedLoggerOutput());
    }

    public function testPlanClampsThePoolToTheMeasuredHeadroom(): void
    {
        // RED against the warn-only era: demand 96 vs max 96 used to log an
        // ERROR and boot the doomed pool anyway. Budget is now 96 - 10 = 86,
        // and intdiv(86, 4 workers x 3 names) = 7 fits exactly under it.
        self::assertSame(
            ['pool_size' => 7, 'demand' => 84, 'clamped' => true, 'refused' => false],
            Application::dbCeilingPlan(4, 8, 96, 10),
        );

        // A single worker with a huge pool clamps to its whole budget.
        self::assertSame(
            ['pool_size' => 2, 'demand' => 6, 'clamped' => true, 'refused' => false],
            Application::dbCeilingPlan(1, 100, 16, 10),
        );

        // A zero reserve is the bare ceiling with the equality arm against
        // the budget: demand == max FITS (the old warn-only law logged an
        // error here; the new law only acts when the budget is over).
        self::assertSame(
            ['pool_size' => 8, 'demand' => 96, 'clamped' => false, 'refused' => false],
            Application::dbCeilingPlan(4, 8, 97, 0),
        );
        self::assertSame(
            ['pool_size' => 8, 'demand' => 96, 'clamped' => false, 'refused' => false],
            Application::dbCeilingPlan(4, 8, 96, 0),
        );
        // demand == max - 1 with no reserve still fits; the first byte over
        // clamps.
        self::assertSame(
            ['pool_size' => 7, 'demand' => 84, 'clamped' => true, 'refused' => false],
            Application::dbCeilingPlan(4, 8, 95, 0),
        );
    }

    public function testPlanRefusesWhenEvenAOneConnectionPoolCannotFit(): void
    {
        // Minus the reserve, workers x names alone bust the budget:
        // intdiv(2, 3) = 0 — a clamp to 0 would be a lie, so it is a refusal.
        self::assertSame(
            ['pool_size' => 8, 'demand' => 24, 'clamped' => false, 'refused' => true],
            Application::dbCeilingPlan(1, 8, 12, 10),
        );

        // max below the reserve (budget <= 0) refuses, whatever the config said.
        self::assertTrue(Application::dbCeilingPlan(2, 4, 5, 10)['refused']);
        // budget exactly 0 with positive demand refuses too.
        self::assertTrue(Application::dbCeilingPlan(1, 2, 10, 10)['refused']);
        // A negative reserve floors to 0 inside the plan (the reader-side
        // floor is dbCeilingReserve's job; the plan belt never lets a junk
        // reserve INVERT into extra headroom or force a refusal).
        self::assertSame(
            ['pool_size' => 8, 'demand' => 96, 'clamped' => false, 'refused' => false],
            Application::dbCeilingPlan(4, 8, 96, -50),
        );
    }

    // ---------------------------------------------------------- enforce (binding)

    public function testEnforceBindsTheClampThroughThePoolSizeChannel(): void
    {
        putenv('DB_POOL_SIZE=8');

        $verdict = Application::enforceDbCeiling(4, 8, 96, 10);

        self::assertTrue($verdict['clamped']);
        // The channel the workers' lazy config include reads is the one the
        // clamp writes — master runs pre-fork, so putenv propagates.
        self::assertSame('7', getenv('DB_POOL_SIZE'));

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('pool size clamped', $log);
        self::assertStringContainsString('"from_pool_size":8', $log);
        self::assertStringContainsString('"pool_size":7', $log);
        self::assertStringContainsString('"max_connections":96', $log);
        self::assertStringContainsString('"reserve":10', $log);
    }

    public function testEnforceLogsARefusalWithoutTouchingTheChannel(): void
    {
        putenv('DB_POOL_SIZE=8');

        $verdict = Application::enforceDbCeiling(1, 8, 12, 10);

        self::assertTrue($verdict['refused']);
        self::assertSame('8', getenv('DB_POOL_SIZE'), 'a refusal never pretends to have clamped');

        $log = $this->capturedLoggerOutput();
        self::assertStringContainsString('refusing to boot', $log);
        self::assertStringContainsString('"max_connections":12', $log);
        self::assertStringNotContainsString('pool size clamped', $log);
    }

    public function testEnforceWithinBudgetWritesNothingAndLogsNothing(): void
    {
        putenv('DB_POOL_SIZE=2');

        $verdict = Application::enforceDbCeiling(4, 2, 106, 10);

        self::assertFalse($verdict['clamped']);
        self::assertFalse($verdict['refused']);
        self::assertSame('2', getenv('DB_POOL_SIZE'));
        self::assertSame('', $this->capturedLoggerOutput());
    }

    // -------------------------------------------------------------- probe (edge-005 law)

    /**
     * Write a throwaway config-shaped PHP file and hand back its path.
     */
    private function writeConfigFixture(string $phpBody): string
    {
        $file = tempnam(sys_get_temp_dir(), 'phlix-ceiling-cfg-');
        self::assertIsString($file);
        $this->fixtureFiles[] = $file;
        self::assertIsInt(file_put_contents($file, "<?php\n" . $phpBody));

        return $file;
    }

    public function testProbeNeverDialsWhenTheAdmissionGateRefusesTheConfig(): void
    {
        // The prod-posture arm, in-process shape: config/database.php THROWS
        // at read time when no password is configured and no dev/opt-in
        // context admits the published pair. The probe reads nothing, so it
        // dials nothing — the literal credentials pair can no longer reach a
        // socket. (The REAL file in a REAL prod env is pinned subprocess-side
        // by testProdPostureProbeOfTheRealConfigNeverDials.)
        $path = $this->writeConfigFixture(
            "throw new RuntimeException('No database password configured');",
        );
        $dials = 0;

        $max = Application::probeDbMaxConnections($path, function (array $credentials) use (&$dials): int {
            $dials++;

            return 999;
        });

        self::assertSame(0, $max);
        self::assertSame(0, $dials, 'a refused read must never hand credentials to a dialer');
    }

    public function testProbeHandsTheDialExactlyTheConfigDerivedCredentials(): void
    {
        // Distinctive non-default values: whatever the dial receives must be
        // the config's answer, not env fallbacks and not the published pair.
        $path = $this->writeConfigFixture(
            "return ['mysql' => ['host' => '127.0.0.5', 'port' => 3399,"
            . " 'user' => 'ceiling-probe-user', 'password' => 'ceiling-probe-pass',"
            . " 'database' => 'ceiling-probe-db']];",
        );
        /** @var array<int, array<string, mixed>> $seen */
        $seen = [];

        $max = Application::probeDbMaxConnections($path, function (array $credentials) use (&$seen): int {
            $seen[] = $credentials;

            return 47;
        });

        self::assertSame(47, $max);
        self::assertCount(1, $seen);
        self::assertSame([
            'host' => '127.0.0.5',
            'port' => 3399,
            'user' => 'ceiling-probe-user',
            'password' => 'ceiling-probe-pass',
            'database' => 'ceiling-probe-db',
        ], $seen[0]);
    }

    public function testProbeAbstainsOnMissingOrUnshapedConfig(): void
    {
        $spy = static fn (array $credentials): int => 999;

        self::assertSame(0, Application::probeDbMaxConnections(null, $spy));
        self::assertSame(0, Application::probeDbMaxConnections('', $spy));
        self::assertSame(0, Application::probeDbMaxConnections('/does/not/exist.php', $spy));
        self::assertSame(0, Application::probeDbMaxConnections(sys_get_temp_dir(), $spy));

        // Returns that are not a connection map answer 0 just the same.
        self::assertSame(0, Application::probeDbMaxConnections(
            $this->writeConfigFixture('return 7;'),
            $spy,
        ));
        self::assertSame(0, Application::probeDbMaxConnections(
            $this->writeConfigFixture("return ['metrics' => 'nope'];"),
            $spy,
        ));
    }

    public function testProbeDefaultsBoundedShapeArmsAndNeverThrows(): void
    {
        // Partial mysql block: host/port fall to documented defaults, the
        // string-ish shapes are guarded — and a THROWING dial (a dead MySQL
        // behind a readable config) still answers 0, never reaching boot.
        $path = $this->writeConfigFixture(
            "return ['mysql' => ['user' => 'solo-user', 'password' => 'solo-pass']];",
        );
        /** @var array<string, mixed>|null $got */
        $got = null;

        $max = Application::probeDbMaxConnections($path, function (array $credentials) use (&$got): int {
            $got = $credentials;

            return 61;
        });

        self::assertSame(61, $max);
        self::assertIsArray($got);
        self::assertSame('127.0.0.1', $got['host']);
        self::assertSame(3306, $got['port']);
        self::assertSame('solo-user', $got['user']);
        self::assertSame('solo-pass', $got['password']);
        self::assertSame('', $got['database']);

        $throwing = Application::probeDbMaxConnections($path, static function (array $credentials): int {
            throw new RuntimeException('connection refused');
        });
        self::assertSame(0, $throwing);
    }

    /**
     * AGENTS.md convention leg + the acceptance grep as a permanent pin: the
     * probe file carries no mysqli handle, no real_connect, and no quoted
     * published-credential literal anywhere. The sanctioned driver is the
     * Workerman MySQL connection; the boot glue routes the admission-gated
     * config path and exits on a refusal verdict.
     */
    public function testApplicationSourceCarriesNoExtensionHandleOrCredentialLiteral(): void
    {
        $src = file_get_contents(__DIR__ . '/../../src/Application.php');
        self::assertIsString($src);

        self::assertStringNotContainsString('mysqli_init', $src);
        self::assertStringNotContainsString('real_connect', $src);
        self::assertStringNotContainsString("'phlix_hub'", $src);
        self::assertStringContainsString('new MySQLConnection(', $src);
        self::assertStringContainsString('self::checkDbCeiling($workers, $dbConfigPath);', $src);
        self::assertStringContainsString('probeDbMaxConnections($dbConfigPath)', $src);
    }

    /**
     * The literal acceptance, in a clean child with the REAL config file: a
     * prod posture (no HUB_DB_PASSWORD, no APP_ENV dev, no opt-in — and no
     * PHPUnit defines, which is exactly what an `env -i` child lacks) must
     * make the probe read-gate-refuse: answer 0, dialer NEVER invoked. The
     * marker file is the dial's proof-of-life.
     */
    public function testProdPostureProbeOfTheRealConfigNeverDials(): void
    {
        $root = dirname(__DIR__, 2);
        $marker = tempnam(sys_get_temp_dir(), 'phlix-ceiling-dial-');
        self::assertIsString($marker);
        // tempnam() creates the file; unlink so that its RE-APPEARANCE is
        // what proves the dial fired (the child writes the marker itself).
        unlink($marker);

        $child = 'require ' . escapeshellarg($root . '/vendor/autoload.php') . ';'
            . ' $max = \Phlix\Hub\Application::probeDbMaxConnections('
            . escapeshellarg($root . '/config/database.php') . ','
            . ' function (array $credentials): int {'
            . ' file_put_contents(' . escapeshellarg($marker) . ', "DIALED");'
            . ' return 999; });'
            . ' echo "MAX=" . $max;';
        $cmd = 'env -i PATH=' . escapeshellarg((string) getenv('PATH')) . ' '
            . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>&1';

        try {
            exec($cmd, $out, $exit);

            self::assertSame(0, $exit, 'probe must degrade silently, child said: ' . implode("\n", $out));
            self::assertStringContainsString('MAX=0', implode("\n", $out));
            self::assertFileDoesNotExist($marker);
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
        }
    }

    /**
     * Run $read with PHP's `error_log` ini target redirected to a scratch
     * file. Distinct from {@see TempLoggerCapture} (which redirects the
     * Monolog factory): EnvConfig's junk warning is a raw `error_log()`
     * line, and stray stderr output is scored risky by this repo's
     * phpunit.xml. The warning's CONTENT is pinned at EnvConfigTest.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private function withoutWarningStream(callable $read): mixed
    {
        $file = tempnam(sys_get_temp_dir(), 'phlix-envbool-');
        self::assertIsString($file);

        $previous = (string) ini_get('error_log');
        ini_set('error_log', $file);

        try {
            return $read();
        } finally {
            ini_set('error_log', $previous);
            unlink($file);
        }
    }
}
