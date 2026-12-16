<?php

/**
 * S-tunnel-32 — behavioral smoke over the S458 parallel runner core.
 *
 * Finding phlix-hub-tunnel-015 named the gap: before this file, nothing ever
 * EXECUTED scripts/parallel/ParallelTestRunner.php. The existing guards
 * (ParallelRunnerPipeGuardWiringTest, DurationCacheTracksSuiteTest) only
 * inspect its source text and cache inventory — the code that launches bucket
 * workers, relays their exit status, and merges their junit artifacts back
 * into the artifact the CI gates read had never run against anything.
 *
 * This harness closes that gap the way the finding asks: it copies the REAL
 * runner and the REAL CI wrapper into a throwaway sandbox tree (ROOT is a
 * compile-time constant derived from the runner's own file location, so a
 * byte-identical copy is what redirects it at synthetic fixtures), installs
 * committed fixture sources as fake test files, and drives the real wrapper as
 * a CHILD PROCESS over them. Child processes are mandatory, not incidental:
 * the boundary rejects (missing duration cache entry, unknown runner option)
 * end in exit() deep inside the normal CI path, so an in-process invocation
 * would kill the very PHPUnit run that hosts this test.
 *
 * What each scenario pins:
 *  - green fan-out: zero exit relay, merged junit root/children shape, exact
 *    per-bucket testcase counts, skipped empty buckets leave no junit;
 *  - red bucket: exit-1 relay, the merged artifact carries the failure node
 *    attributed to the right class::method while the clean bucket's junit
 *    stays failure-free, and the stderr digest names the red case;
 *  - cache/argument boundaries: hard exit 2 BEFORE any worker launches
 *    (no per-bucket junit may exist — a silent zero-cost pack is exactly the
 *    gateless failure mode the finding warned about).
 *
 * The fixture sources under fixtures/ carry the .inc extension and their
 * installed names end in *Test.php only inside the sandbox: the repo's Unit
 * scan, the runner's inventory walk, phpcs and PHPStan all key off *.php /
 * *Test.php, and a fixture whose red case is the point of the test must never
 * join the real suite.
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Scripts;

use DOMDocument;
use DOMElement;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class ParallelTestRunnerSmokeTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../../..';

    private const FIXTURE_DIR = __DIR__ . '/fixtures';

    /** Fixture source file => class short name; installed as tests/<name>.php. */
    private const FIXTURES = [
        'bucket_pass_alpha.inc' => 'BucketPassAlphaTest',
        'bucket_pass_beta.inc' => 'BucketPassBetaTest',
        'bucket_fail_gamma.inc' => 'BucketFailGammaTest',
    ];

    /** Fixed nominal durations so LPT packing is deterministic per scenario. */
    private const DURATIONS = [
        'BucketPassAlphaTest' => 0.9,
        'BucketPassBetaTest' => 0.7,
        'BucketFailGammaTest' => 0.5,
    ];

    /** @var list<string> sandboxes built by this class, removed on teardown */
    private static array $sandboxes = [];

    public function testGreenRunRelaysZeroExitAndMergesExactBucketShape(): void
    {
        $sandbox = $this->makeSandbox('green');
        $installs = ['bucket_pass_alpha.inc', 'bucket_pass_beta.inc'];
        $this->installFixtures($sandbox, $installs);
        $this->writeDurationCache($sandbox, $installs);

        $run = $this->runWrapper($sandbox, ['--unit-shards=3', '--concurrency=2']);
        $context = 'stdout: ' . $run['stdout'] . ' stderr: ' . $run['stderr'];

        self::assertSame(0, $run['exit'], $context);
        self::assertStringContainsString('=== S458 parallel run', $run['stdout']);
        self::assertStringContainsString(
            'unit-shards=3 concurrency=2 cpu-set=unpinned coverage=off',
            $run['stdout'],
        );
        self::assertStringContainsString(
            'merged totals: 3 tests, 3 assertions, 0 skipped',
            $run['stdout'],
        );
        self::assertStringContainsString('merged junit: ' . $run['merged'], $run['stdout']);
        self::assertStringNotContainsString('FAILURES', $run['stderr']);

        $merged = $this->loadXml($run['merged']);
        $root = $merged->documentElement;
        self::assertInstanceOf(DOMElement::class, $root);
        self::assertSame('testsuites', $root->nodeName);
        self::assertSame('merged', $root->getAttribute('name'));
        self::assertSame(0, $root->getElementsByTagName('failure')->count());
        self::assertSame(0, $root->getElementsByTagName('error')->count());
        self::assertSame(3, $root->getElementsByTagName('testcase')->count());

        // One direct <testsuite> child per LAUNCHED bucket, in bucket order:
        // shard #0 = alpha (2 cases), shard #1 = beta (1 case); shard #2 and
        // the trailing integration bucket are empty and contribute nothing.
        $children = $this->directSuiteChildren($root);
        self::assertCount(2, $children);
        self::assertSame('2', $children[0]->getAttribute('tests'));
        self::assertSame('0', $children[0]->getAttribute('failures'));
        self::assertSame('1', $children[1]->getAttribute('tests'));
        self::assertSame('0', $children[1]->getAttribute('failures'));

        $bucket0 = $this->loadXml($run['out'] . '/junit-0.xml');
        self::assertSame(2, $bucket0->getElementsByTagName('testcase')->count());
        self::assertSame('BucketPassAlphaTest', $this->singleClassOf($bucket0));
        $bucket1 = $this->loadXml($run['out'] . '/junit-1.xml');
        self::assertSame(1, $bucket1->getElementsByTagName('testcase')->count());
        self::assertSame('BucketPassBetaTest', $this->singleClassOf($bucket1));

        self::assertFileDoesNotExist($run['out'] . '/junit-2.xml');
        self::assertFileDoesNotExist($run['out'] . '/junit-3.xml');
    }

    public function testFailingBucketRelaysExitOneNamesTheRedAndKeepsCleanBucketShape(): void
    {
        $sandbox = $this->makeSandbox('fail');
        $installs = ['bucket_pass_alpha.inc', 'bucket_pass_beta.inc', 'bucket_fail_gamma.inc'];
        $this->installFixtures($sandbox, $installs);
        $this->writeDurationCache($sandbox, $installs);

        // shards=2 under the pinned durations packs #0=[alpha], #1=[beta, gamma];
        // concurrency=1 additionally proves the capped pool drains serially.
        $run = $this->runWrapper($sandbox, ['--unit-shards=2', '--concurrency=1']);
        $context = 'stdout: ' . $run['stdout'] . ' stderr: ' . $run['stderr'];

        // THE exit-status relay: a red worker must surface as runner exit 1.
        self::assertSame(1, $run['exit'], $context);
        self::assertStringContainsString(
            'merged totals: 5 tests, 5 assertions, 0 skipped',
            $run['stdout'],
        );
        self::assertStringContainsString('bucket #0 done', $run['stdout']);
        self::assertStringContainsString('bucket #1 done', $run['stdout']);
        self::assertStringContainsString('FAILURES:', $run['stderr']);
        self::assertStringContainsString('bucket #1 exit 1 — see ', $run['stderr']);
        self::assertStringContainsString(
            'BucketFailGammaTest::testGammaFail — Failed asserting that false is true.',
            $run['stderr'],
        );

        $merged = $this->loadXml($run['merged']);
        $root = $merged->documentElement;
        self::assertInstanceOf(DOMElement::class, $root);
        self::assertSame(5, $root->getElementsByTagName('testcase')->count());

        // The failure rides the merged artifact with its identity intact...
        $failures = $root->getElementsByTagName('failure');
        self::assertSame(1, $failures->count());
        $failedCase = $failures->item(0)?->parentNode;
        self::assertInstanceOf(DOMElement::class, $failedCase);
        self::assertSame('testGammaFail', $failedCase->getAttribute('name'));
        self::assertSame('BucketFailGammaTest', $failedCase->getAttribute('class'));

        // ...while the clean bucket's junit stays provably clean (merge did not
        // launder, fabricate, or cross-contaminate counts).
        $children = $this->directSuiteChildren($root);
        self::assertCount(2, $children);
        self::assertSame('2', $children[0]->getAttribute('tests'));
        self::assertSame('0', $children[0]->getAttribute('failures'));
        self::assertSame('3', $children[1]->getAttribute('tests'));
        self::assertSame('1', $children[1]->getAttribute('failures'));

        $bucket0 = $this->loadXml($run['out'] . '/junit-0.xml');
        self::assertSame(2, $bucket0->getElementsByTagName('testcase')->count());
        self::assertSame(0, $bucket0->getElementsByTagName('failure')->count());
        self::assertSame('BucketPassAlphaTest', $this->singleClassOf($bucket0));
        $bucket1 = $this->loadXml($run['out'] . '/junit-1.xml');
        self::assertSame(3, $bucket1->getElementsByTagName('testcase')->count());
        self::assertSame(1, $bucket1->getElementsByTagName('failure')->count());
    }

    public function testUnitFileMissingFromDurationCacheIsRejectedBeforeAnyLaunch(): void
    {
        $sandbox = $this->makeSandbox('nocache');
        $installs = ['bucket_pass_alpha.inc', 'bucket_pass_beta.inc'];
        $this->installFixtures($sandbox, $installs);
        $this->writeDurationCache($sandbox, []);

        $run = $this->runWrapper($sandbox, ['--unit-shards=2', '--concurrency=2']);

        // Boundary reject: exit 2, named cause, and NOTHING launched — a pack
        // that silently zero-costed unknown files is the gateless failure this
        // step exists to make impossible.
        self::assertSame(2, $run['exit'], 'stdout: ' . $run['stdout'] . ' stderr: ' . $run['stderr']);
        self::assertStringContainsString('duration cache has no entry for 2 Unit file(s)', $run['stderr']);
        self::assertFileDoesNotExist($run['merged']);
        self::assertSame([], glob($run['out'] . '/junit-*.xml') ?: []);
        self::assertSame([], glob($run['out'] . '/log-*.txt') ?: []);
    }

    public function testUnknownRunnerOptionIsRejectedAtTheBoundary(): void
    {
        $sandbox = $this->makeSandbox('boundary');

        $run = $this->runWrapper($sandbox, ['--bogus=1']);

        // The forwarded argv stays canonical; an unrecognized runner option is
        // a hard reject, never a silently dropped flag.
        self::assertSame(2, $run['exit'], 'stdout: ' . $run['stdout'] . ' stderr: ' . $run['stderr']);
        self::assertStringContainsString('unknown runner option: --bogus', $run['stderr']);
        self::assertFileDoesNotExist($run['merged']);
        self::assertSame([], glob($run['out'] . '/junit-*.xml') ?: []);
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        foreach (self::$sandboxes as $path) {
            self::removeTree($path);
        }
        self::$sandboxes = [];
    }

    /**
     * @param list<string> $runnerOpts runner options, all before the `--` separator
     * @return array{exit:int,stdout:string,stderr:string,merged:string,out:string}
     */
    private function runWrapper(string $sandbox, array $runnerOpts): array
    {
        $merged = $sandbox . '/merged-junit.xml';
        $out = $sandbox . '/out';
        $command = array_merge(
            ['php', $sandbox . '/scripts/parallel/run-parallel-tests.php'],
            $runnerOpts,
            ['--out-dir=' . $out, '--', self::REPO_ROOT . '/vendor/bin/phpunit'],
            ['--testsuite', 'Unit,Integration', '--log-junit', $merged],
        );

        $process = proc_open(
            $command,
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $sandbox . '/runner-stdout.log', 'w'],
                2 => ['file', $sandbox . '/runner-stderr.log', 'w'],
            ],
            $pipes,
            $sandbox,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('failed to start runner wrapper in ' . $sandbox);
        }

        $exit = proc_close($process);

        return [
            'exit' => $exit,
            'stdout' => self::readFileOrFail($sandbox . '/runner-stdout.log'),
            'stderr' => self::readFileOrFail($sandbox . '/runner-stderr.log'),
            'merged' => $merged,
            'out' => $out,
        ];
    }

    private function makeSandbox(string $tag): string
    {
        $path = sys_get_temp_dir() . '/phlix-hub-runner-smoke-' . $tag . '-' . bin2hex(random_bytes(6));
        foreach (['', '/scripts/parallel', '/tests', '/src', '/out'] as $leaf) {
            if (!mkdir($conjured = $path . $leaf, 0777, true) && !is_dir($conjured)) {
                throw new RuntimeException('cannot create sandbox directory ' . $conjured);
            }
        }

        // ROOT/DURATION_CACHE are compile-time constants of the runner's own
        // file location, so the sandbox runs BYTE-IDENTICAL production scripts.
        self::copyOrFail(
            self::REPO_ROOT . '/scripts/parallel/ParallelTestRunner.php',
            $path . '/scripts/parallel/ParallelTestRunner.php',
        );
        self::copyOrFail(
            self::REPO_ROOT . '/scripts/parallel/run-parallel-tests.php',
            $path . '/scripts/parallel/run-parallel-tests.php',
        );
        self::copyOrFail(self::REPO_ROOT . '/phpunit.xml', $path . '/phpunit.xml');
        self::copyOrFail(self::REPO_ROOT . '/tests/bootstrap.php', $path . '/tests/bootstrap.php');
        if (!symlink(self::REPO_ROOT . '/vendor', $path . '/vendor')) {
            throw new RuntimeException('cannot link vendor into ' . $path);
        }

        self::$sandboxes[] = $path;

        return $path;
    }

    /** @param list<string> $fixtureFiles */
    private function installFixtures(string $sandbox, array $fixtureFiles): void
    {
        foreach ($fixtureFiles as $fixture) {
            $class = self::FIXTURES[$fixture] ?? throw new RuntimeException('unknown fixture ' . $fixture);
            self::copyOrFail(self::FIXTURE_DIR . '/' . $fixture, $sandbox . '/tests/' . $class . '.php');
        }
    }

    /** @param list<string> $fixtureFiles fixtures whose classes enter the cache; others stay unknown */
    private function writeDurationCache(string $sandbox, array $fixtureFiles): void
    {
        $unit = [];
        foreach ($fixtureFiles as $fixture) {
            $class = self::FIXTURES[$fixture] ?? throw new RuntimeException('unknown fixture ' . $fixture);
            $unit['tests/' . $class . '.php'] = self::DURATIONS[$class];
        }

        $json = json_encode(
            ['generatedFrom' => 'S-tunnel-32 smoke sandbox', 'unit' => $unit],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($json)) {
            throw new RuntimeException('cannot encode sandbox duration cache');
        }
        self::writeOrFail($sandbox . '/scripts/parallel/test-durations.json', $json . "\n");
    }

    private function loadXml(string $path): DOMDocument
    {
        $document = new DOMDocument();
        if (!@$document->load($path)) {
            throw new RuntimeException('cannot parse junit artifact ' . $path);
        }

        return $document;
    }

    /** @return list<DOMElement> */
    private function directSuiteChildren(DOMElement $root): array
    {
        $children = [];
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === 'testsuite') {
                $children[] = $child;
            }
        }

        return $children;
    }

    /** Asserts every testcase belongs to one class and names it. */
    private function singleClassOf(DOMDocument $document): string
    {
        $class = null;
        foreach ($document->getElementsByTagName('testcase') as $case) {
            if (!$case instanceof DOMElement) {
                continue;
            }
            $owner = $case->getAttribute('class');
            self::assertNotSame('', $owner);
            $class ??= $owner;
            self::assertSame($class, $owner, 'mixed classes in one bucket junit');
        }
        self::assertNotNull($class);

        return $class;
    }

    private static function copyOrFail(string $from, string $to): void
    {
        if (!copy($from, $to)) {
            throw new RuntimeException('cannot copy ' . $from . ' to ' . $to);
        }
    }

    private static function writeOrFail(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('cannot write ' . $path);
        }
    }

    private static function readFileOrFail(string $path): string
    {
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('cannot read ' . $path);
        }

        return $contents;
    }

    /** Literal-prefix guard: only this suite's own sandboxes may ever be removed. */
    private static function removeTree(string $path): void
    {
        $prefix = sys_get_temp_dir() . '/phlix-hub-runner-smoke-';
        if (!str_starts_with($path, $prefix) || $path === $prefix) {
            throw new RuntimeException('refusing to remove non-sandbox path ' . $path);
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            if ($entry->isLink() || $entry->isFile()) {
                if (!unlink($entry->getPathname())) {
                    throw new RuntimeException('cannot unlink ' . $entry->getPathname());
                }

                continue;
            }
            if (!rmdir($entry->getPathname())) {
                throw new RuntimeException('cannot rmdir ' . $entry->getPathname());
            }
        }

        if (!rmdir($path)) {
            throw new RuntimeException('cannot rmdir ' . $path);
        }
    }
}
