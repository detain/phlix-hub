<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http;

use Phlix\Hub\Http\ViteAssets;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function exec;
use function escapeshellarg;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;
use function unlink;
use function file_exists;
use function json_decode;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Pins the ViteAssets entry-URL contract against the COMMITTED hub bundle.
 *
 * The method used to be getEntryJsPath() and returned '/' . $entry['file'].
 * Manifest `file` values are BASE-RELATIVE ('assets/index-X.js') and the
 * build is mounted under vite base '/assets/app/', so that string was
 * neither a filesystem path under public/ nor a fetchable URL — it 404'd in
 * every direction (only the sole caller's manifest-existence probe kept it
 * from being felt; the wrong value was discarded).
 *
 * These assertions run against public/assets/app/.vite/manifest.json as
 * committed — the same bytes the daemon reads — so they redden on any future
 * base/file drift, on the '/'-prefix regression class, and on the method
 * name disappearing again.
 *
 * The second half pins the S-hub-edge-25 short-TTL stat memo (phlix-
 * hub-edge-030): inside the window a resolve issues NO clearstatcache/exists/
 * mtime/size syscalls (stat-counter seam), staleness stays bounded by the
 * window, and after expiry a changed manifest mtime IS observed — the
 * rebuild-freshness law of the S253 bundle gates, kept as the bounded
 * contract it always was. Tests drive the clock through the constructor seam
 * (deterministic, zero sleeping).
 */
final class ViteAssetsEntryUrlTest extends TestCase
{
    private const PUBLIC_ROOT = __DIR__ . '/../../../public';

    /** @var array<string, array{file: string, isEntry?: bool}> */
    private array $manifest;

    private ViteAssets $assets;

    /** Stat-pass counter baseline taken after resetForTests(), for delta pins. */
    private int $statBase;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The memo + stat counter are process-static; every test starts from a
        // clean window and pins DELTAS against this baseline.
        ViteAssets::resetForTests();
        $this->statBase = ViteAssets::statPassCount();

        $this->assets = new ViteAssets(self::PUBLIC_ROOT);

        $raw = file_get_contents(self::PUBLIC_ROOT . '/assets/app/.vite/manifest.json');
        self::assertIsString($raw, 'the committed Vite manifest must be readable by the pin');

        /** @var array<string, array{file: string, isEntry?: bool}> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->manifest = $decoded;
    }

    public function testTheEntryUrlResolvesToAnExistingCommittedAsset(): void
    {
        $url = $this->assets->getEntryJsUrl();

        self::assertTrue(
            file_exists(self::PUBLIC_ROOT . $url),
            "the composed entry URL must map 1:1 onto a committed file under the "
            . "public root — that mapping is the whole point of the rename; got {$url}"
        );
    }

    public function testTheEntryUrlIsExactlyBasePlusManifestFile(): void
    {
        $entries = [];
        foreach ($this->manifest as $entry) {
            if (($entry['isEntry'] ?? false) === true && isset($entry['file'])) {
                $entries[] = $entry['file'];
            }
        }
        self::assertNotEmpty($entries, 'the committed manifest must carry an entry chunk');

        $url = $this->assets->getEntryJsUrl();
        self::assertTrue(
            str_starts_with($url, '/assets/app/'),
            "the entry URL must be served under the vite base '/assets/app/'; got {$url}"
        );

        $suffix = substr($url, strlen('/assets/app/'));
        self::assertContains(
            $suffix,
            $entries,
            "the part after the base must be the manifest's own file value (no '/' "
            . 'prefix resurrection, no second guess at the base); got ' . $suffix
        );
    }
    /**
     * Write a one-entry manifest under a scratch public root.
     */
    private function scratchRoot(string $entryFile): string
    {
        $root = sys_get_temp_dir() . '/phlix-hub-vite-' . uniqid('', true);
        mkdir($root . '/assets/app/.vite', 0700, true);
        $this->writeManifest($root, $entryFile);

        return $root;
    }

    private function writeManifest(string $root, string $entryFile): void
    {
        file_put_contents(
            $root . '/assets/app/.vite/manifest.json',
            json_encode(['src/main.ts' => ['file' => $entryFile, 'isEntry' => true]], JSON_THROW_ON_ERROR),
        );
    }

    private function prune(string $root): void
    {
        @unlink($root . '/assets/app/.vite/manifest.json');
        @rmdir($root . '/assets/app/.vite');
        @rmdir($root . '/assets/app');
        @rmdir($root . '/assets');
        @rmdir($root);
    }

    /**
     * The memo window constant is production-private; the pins read it by
     * reflection (the ApplicationStaticAssetCacheTest ceiling-read idiom) so
     * the tests bound staleness against the shipped value, never a copy.
     */
    private static function ttlMs(): int
    {
        $ttl = (new ReflectionClass(ViteAssets::class))->getConstant('STAT_TTL_MS');
        self::assertIsInt($ttl, 'the memo window must be an int millisecond constant');

        return $ttl;
    }

    /**
     * @return array{\Closure(): int, \Closure(int): void}
     *         [fake now-clock in ms, clock-advance hook]
     */
    private static function frozenClock(int $startMs = 0): array
    {
        $now = $startMs;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $advance = static function (int $deltaMs) use (&$now): void {
            $now += $deltaMs;
        };

        return [$clock, $advance];
    }

    public function testSecondResolveWithinTheTtlWindowIssuesNoStatSyscalls(): void
    {
        [$clock, $advance] = self::frozenClock();
        $root = $this->scratchRoot('assets/index-EEEE.js');
        try {
            $assets = new ViteAssets($root, $clock);
            self::assertSame('/assets/app/assets/index-EEEE.js', $assets->getEntryJsUrl());
            self::assertSame(
                $this->statBase + 1,
                ViteAssets::statPassCount(),
                'the first resolve of a process must run exactly one stat pass',
            );

            // Fresh instances of the same root are the resident worker's next
            // requests: the memo answers them WITHOUT a single
            // clearstatcache/exists/mtime/size syscall (the phlix-hub-edge-030
            // pin — the counter seam stays frozen).
            for ($step = 0; $step < 3; $step++) {
                $advance(137);
                self::assertSame(
                    '/assets/app/assets/index-EEEE.js',
                    (new ViteAssets($root, $clock))->getEntryJsUrl(),
                );
            }
            self::assertSame(
                $this->statBase + 1,
                ViteAssets::statPassCount(),
                'within the TTL window a resolve must not issue any stat syscall',
            );

            // Bounded, not zero: a rebuild landing INSIDE the window is
            // deliberately not chased (that is exactly the syscall saving).
            $this->writeManifest($root, 'assets/index-FFFFFFFFFFFFF.js');
            self::assertSame(
                '/assets/app/assets/index-EEEE.js',
                $assets->getEntryJsUrl(),
                'inside the window the memo must not chase a rebuild',
            );
            self::assertSame($this->statBase + 1, ViteAssets::statPassCount());

            // Past the window the rebuild IS observed, on exactly one new pass.
            $advance(self::ttlMs());
            self::assertSame(
                '/assets/app/assets/index-FFFFFFFFFFFFF.js',
                $assets->getEntryJsUrl(),
                'after TTL expiry a rebuilt manifest must be observed (S253 freshness, bounded)',
            );
            self::assertSame($this->statBase + 2, ViteAssets::statPassCount());
        } finally {
            $this->prune($root);
        }
    }

    public function testMemoSelfHealsWhenTheManifestIsRebuilt(): void
    {
        [$clock, $advance] = self::frozenClock();
        $root = $this->scratchRoot('assets/index-AAAA.js');
        try {
            $path = $root . '/assets/app/.vite/manifest.json';
            $assets = new ViteAssets($root, $clock);
            self::assertSame('/assets/app/assets/index-AAAA.js', $assets->getEntryJsUrl());

            // First window expiry: identical mtime+size re-validates the memo
            // and RESTAMPS the window (one pass, URL unchanged).
            $advance(self::ttlMs());
            self::assertSame('/assets/app/assets/index-AAAA.js', $assets->getEntryJsUrl());
            self::assertSame($this->statBase + 2, ViteAssets::statPassCount());

            // Rebuild the entry name at IDENTICAL byte length (the size arm
            // stays blind) and move the REAL mtime past the memo's stamp.
            $this->writeManifest($root, 'assets/index-DDDD.js');
            self::assertTrue(touch($path, time() + 600), 'the mtime leg needs a real future touch');

            // Inside the restamped window the change is NOT chased — a pure
            // mtime shift cannot be seen by a class that does not stat.
            $advance(1);
            self::assertSame(
                '/assets/app/assets/index-AAAA.js',
                $assets->getEntryJsUrl(),
                'staleness is bounded by the window, so a fresh mtime must not be observed inside it',
            );
            self::assertSame($this->statBase + 2, ViteAssets::statPassCount());

            // After expiry the changed mtime IS observed: the memo re-parses
            // on the mtime arm ALONE (size is provably unchanged), which is
            // the acceptance pin — rebuild-freshness survives with the TTL.
            $advance(self::ttlMs());
            self::assertSame(
                '/assets/app/assets/index-DDDD.js',
                $assets->getEntryJsUrl(),
                'after TTL expiry a changed manifest mtime must be observed (size held equal)',
            );
            self::assertSame($this->statBase + 3, ViteAssets::statPassCount());
        } finally {
            $this->prune($root);
        }
    }

    public function testRemovedManifestIsReportedEvenAfterAMemoisedRead(): void
    {
        if (!function_exists('exec')) {
            self::markTestSkipped('exec() is disabled; cannot remove the manifest outside this process.');
        }
        [$clock, $advance] = self::frozenClock();
        $root = $this->scratchRoot('assets/index-CCCC.js');
        try {
            $assets = new ViteAssets($root, $clock);
            self::assertSame('/assets/app/assets/index-CCCC.js', $assets->getEntryJsUrl());
            $path = $root . '/assets/app/.vite/manifest.json';
            self::assertTrue(file_exists($path)); // last stat'd path: primes a positive cache entry
            exec('rm -f ' . escapeshellarg($path));

            // Inside the TTL window the removal is invisible — that is the
            // purchased saving, and the bound the edge-030 fix declares.
            $advance(1);
            self::assertSame(
                '/assets/app/assets/index-CCCC.js',
                $assets->getEntryJsUrl(),
                'a removal must not be chased inside the window (bounded staleness)',
            );

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Vite manifest not found');
            $advance(self::ttlMs());
            $assets->getEntryJsUrl();
        } finally {
            $this->prune($root);
        }
    }

    public function testAnObservedRemovalNeverFlapsBackFromTheMemo(): void
    {
        if (!function_exists('exec')) {
            self::markTestSkipped('exec() is disabled; cannot remove the manifest outside this process.');
        }
        [$clock, $advance] = self::frozenClock();
        $root = $this->scratchRoot('assets/index-GGGG.js');
        try {
            $assets = new ViteAssets($root, $clock);
            self::assertSame('/assets/app/assets/index-GGGG.js', $assets->getEntryJsUrl());
            $path = $root . '/assets/app/.vite/manifest.json';
            exec('rm -f ' . escapeshellarg($path));

            // After the window the refusal must be STABLE: the removal pass
            // prunes the memo, so no later call may answer the stale URL from
            // a window that never restedamped (no success/failure oscillation).
            $advance(self::ttlMs());
            $refusals = 0;
            for ($i = 0; $i < 3; $i++) {
                try {
                    $assets->getEntryJsUrl();
                } catch (\RuntimeException $exception) {
                    self::assertStringContainsString('Vite manifest not found', $exception->getMessage());
                    $refusals++;
                }
                $advance(1);
            }
            self::assertSame(3, $refusals, 'every post-window resolve of a removed manifest must refuse');
        } finally {
            $this->prune($root);
        }
    }
}
