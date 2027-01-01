<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Application;
use Phlix\Hub\Http\Response;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Phlix\Hub\Tests\Support\Narrow;

/**
 * Unit tests for {@see Application}'s static-asset caching: the hashed-immutable
 * vs. short-max-age+ETag header decision, the conditional-GET (304) handling,
 * and the per-worker realpath/stat memo that keeps blocking syscalls off the
 * event loop.
 */
final class ApplicationStaticAssetCacheTest extends TestCase
{
    private const string CSS_MIME = 'text/css; charset=utf-8';

    /** A real committed non-hashed asset (JSON, revalidating shape). */
    private const string NON_HASHED_ASSET = '/assets/app/.vite/manifest.json';

    private function etagFor(int $mtime, int $size): string
    {
        return sprintf('"%x-%x"', $mtime, $size);
    }

    // ---- header presence ---------------------------------------------------

    public function testNonHashedAssetCarriesEtagAndShortCacheControl(): void
    {
        $mtime = 1_700_000_000;
        $size = 4096;
        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            $size,
            null,
            null,
        );

        $this->assertSame(200, $decision['status']);
        $this->assertSame('public, max-age=86400', $decision['headers']['Cache-Control']);
        $this->assertSame($this->etagFor($mtime, $size), $decision['headers']['ETag']);
        $this->assertArrayHasKey('Last-Modified', $decision['headers']);
        $this->assertSame(self::CSS_MIME, $decision['headers']['Content-Type']);
        // Non-hashed assets must be revalidatable, so NOT immutable.
        $this->assertStringNotContainsString('immutable', $decision['headers']['Cache-Control']);
    }

    public function testHashedAssetCarriesImmutableLongMaxAgeAndNoEtag(): void
    {
        $decision = Application::computeStaticCacheDecision(
            'application/javascript; charset=utf-8',
            true,
            1_700_000_000,
            512,
            null,
            null,
        );

        $this->assertSame(200, $decision['status']);
        $this->assertSame(
            'public, max-age=31536000, immutable',
            $decision['headers']['Cache-Control'],
        );
        // Immutable assets need no revalidation validators.
        $this->assertArrayNotHasKey('ETag', $decision['headers']);
        $this->assertArrayNotHasKey('Last-Modified', $decision['headers']);
    }

    public function testHashedAssetIgnoresConditionalHeadersAndStays200(): void
    {
        // Even if a client sends If-None-Match, an immutable asset is served 200
        // (the browser never revalidates it, so no ETag / 304 machinery).
        $decision = Application::computeStaticCacheDecision(
            'application/javascript; charset=utf-8',
            true,
            1_700_000_000,
            512,
            '"anything"',
            null,
        );

        $this->assertSame(200, $decision['status']);
        $this->assertArrayNotHasKey('ETag', $decision['headers']);
    }

    // ---- conditional GET / 304 --------------------------------------------

    public function testMatchingIfNoneMatchYields304WithValidatorsNoBody(): void
    {
        $mtime = 1_700_000_000;
        $size = 4096;
        $etag = $this->etagFor($mtime, $size);

        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            $size,
            $etag,
            null,
        );

        $this->assertSame(304, $decision['status']);
        $this->assertSame($etag, $decision['headers']['ETag']);
        $this->assertSame('public, max-age=86400', $decision['headers']['Cache-Control']);
        // A 304 must not describe a body payload.
        $this->assertArrayNotHasKey('Content-Type', $decision['headers']);
    }

    public function testNonMatchingIfNoneMatchYields200WithBodyAndEtag(): void
    {
        $mtime = 1_700_000_000;
        $size = 4096;

        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            $size,
            '"stale-etag"',
            null,
        );

        $this->assertSame(200, $decision['status']);
        $this->assertSame($this->etagFor($mtime, $size), $decision['headers']['ETag']);
        $this->assertSame(self::CSS_MIME, $decision['headers']['Content-Type']);
    }

    public function testWeakIfNoneMatchMatchesStrongEtag(): void
    {
        $mtime = 1_700_000_000;
        $size = 4096;
        $weak = 'W/' . $this->etagFor($mtime, $size);

        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            $size,
            $weak,
            null,
        );

        $this->assertSame(304, $decision['status']);
    }

    public function testStarIfNoneMatchYields304(): void
    {
        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            1_700_000_000,
            4096,
            '*',
            null,
        );

        $this->assertSame(304, $decision['status']);
    }

    public function testIfNoneMatchListContainingEtagYields304(): void
    {
        $mtime = 1_700_000_000;
        $size = 4096;
        $list = '"other", ' . $this->etagFor($mtime, $size) . ', "third"';

        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            $size,
            $list,
            null,
        );

        $this->assertSame(304, $decision['status']);
    }

    public function testIfModifiedSinceNotOlderThanMtimeYields304(): void
    {
        $mtime = 1_700_000_000;
        $ims = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            4096,
            null,
            $ims,
        );

        $this->assertSame(304, $decision['status']);
    }

    public function testIfModifiedSinceOlderThanMtimeYields200(): void
    {
        $mtime = 1_700_000_000;
        $ims = gmdate('D, d M Y H:i:s', $mtime - 3600) . ' GMT';

        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            4096,
            null,
            $ims,
        );

        $this->assertSame(200, $decision['status']);
        $this->assertArrayHasKey('Content-Type', $decision['headers']);
    }

    public function testIfNoneMatchTakesPrecedenceOverIfModifiedSince(): void
    {
        // Non-matching If-None-Match wins even though If-Modified-Since would 304.
        $mtime = 1_700_000_000;
        $ims = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        $decision = Application::computeStaticCacheDecision(
            self::CSS_MIME,
            false,
            $mtime,
            4096,
            '"stale-etag"',
            $ims,
        );

        $this->assertSame(200, $decision['status']);
    }

    // ---- realpath/stat memo ------------------------------------------------

    /**
     * @return array{real: string, mtime: int, size: int}|false
     */
    private function invokeStaticFileMemo(string $candidate): array|false
    {
        $method = new ReflectionMethod(Application::class, 'getStaticFileMemo');

        /** @var array{real: string, mtime: int, size: int}|false $result */
        $result = $method->invoke(null, $candidate);

        return $result;
    }

    public function testStatMemoResolvesRealMtimeAndSize(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'phlix_asset_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, str_repeat('a', 123));

        $file = $this->invokeStaticFileMemo($tmp);

        $this->assertIsArray($file);
        $this->assertSame(realpath($tmp), $file['real']);
        $this->assertSame(123, $file['size']);
        $this->assertSame((int) filemtime($tmp), $file['mtime']);

        unlink($tmp);
    }

    public function testStatMemoHitDoesNotRestatAfterFileRemoved(): void
    {
        // A second lookup for the same path must return the memoized stat even
        // after the file is deleted — proving no re-stat/re-realpath syscall.
        $tmp = tempnam(sys_get_temp_dir(), 'phlix_asset_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, str_repeat('b', 77));

        $first = $this->invokeStaticFileMemo($tmp);
        $this->assertIsArray($first);

        unlink($tmp);

        $second = $this->invokeStaticFileMemo($tmp);
        $this->assertIsArray($second);
        $this->assertSame($first, $second);
        $this->assertSame(77, $second['size']);
    }

    public function testStatMemoReturnsFalseForMissingPath(): void
    {
        $missing = sys_get_temp_dir() . '/phlix_asset_does_not_exist_' . uniqid('', true);

        $this->assertFalse($this->invokeStaticFileMemo($missing));
    }

    private function invokeRealPathMemo(string $path): string|false
    {
        $method = new ReflectionMethod(Application::class, 'getRealPathMemo');

        /** @var string|false $result */
        $result = $method->invoke(null, $path);

        return $result;
    }

    private function realPathMemoSize(): int
    {
        $property = new ReflectionProperty(Application::class, 'realPathMemo');

        /** @var array<string, string|false> $memo */
        $memo = $property->getValue();

        return count($memo);
    }

    /**
     * phlix-hub-edge-003: the realpath memo caches misses (false entries) like
     * it caches hits, so a flood of distinct 404 candidate paths is the growth
     * vector. Pump >2 full caps of distinct non-existent paths through
     * getRealPathMemo(): the map must fill to STATIC_FILE_MEMO_MAX exactly,
     * clear-on-overflow, and never sit above the cap (same posture as
     * getStaticFileMemo). Mutation teeth: strip the cap arm and the per-pump
     * invariant breaks past $cap; the exact-max leg also convicts a refusal-to-
     * insert variant that would silently keep the map below the cap forever.
     */
    public function testRealPathMemoCapsTheMissCacheUnderAPathFlood(): void
    {
        $cap = (new \ReflectionClass(Application::class))->getConstant('STATIC_FILE_MEMO_MAX');
        $this->assertIsInt($cap);

        $prefix = sys_get_temp_dir() . '/phlix_realpath_flood_' . uniqid('', true) . '_';
        $flood = 2 * $cap + 7;

        $maxSeen = 0;
        for ($i = 0; $i < $flood; $i++) {
            $entry = $this->invokeRealPathMemo($prefix . $i);
            $size = $this->realPathMemoSize();
            if ($entry !== false || $size > $cap) {
                $this->fail(
                    "realpath memo invariant broke at pump step $i "
                    . '(entry=' . var_export($entry, true) . ", size=$size, cap=$cap)",
                );
            }
            $maxSeen = max($maxSeen, $size);
        }

        // Non-vacuity: the flood engaged the bound exactly (an uncapped map
        // would have peaked at $flood plus prior entries, not at $cap).
        $this->assertSame($cap, $maxSeen);
        $this->assertLessThanOrEqual($cap, $this->realPathMemoSize());
    }

    /**
     * Capping must not degrade the memo into a pass-through: a resolved hit
     * stays served from the map (no fresh realpath syscall) even after the
     * file itself is gone — the same staleness posture the stat memo pins.
     */
    public function testRealPathMemoStillMemoizesHitsAfterCapping(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'phlix_rp_');
        $this->assertIsString($tmp);

        $first = $this->invokeRealPathMemo($tmp);
        $this->assertSame(realpath($tmp), $first);

        unlink($tmp);

        $second = $this->invokeRealPathMemo($tmp);
        $this->assertSame($first, $second, 'the memo must answer from the map, not re-syscall');
    }

    // ---- R20-03 static deny list ------------------------------------------

    public function testDeniedStaticPathRefusesRawPhpAndSourceMaps(): void
    {
        $this->assertTrue(Application::isDeniedStaticPath('/public/index.php'));
        $this->assertTrue(Application::isDeniedStaticPath('/public/TOOLS.PHP'));
        // pathinfo takes the LAST dot: the shipped SPA maps are `.js.map`.
        $this->assertTrue(
            Application::isDeniedStaticPath('/public/assets/app/assets/users-CNniaPj9-BfHRV-eJ.js.map'),
        );
        $this->assertTrue(Application::isDeniedStaticPath('/public/views/page.tpl'));
    }

    public function testDeniedStaticPathKeepsServingRealAssets(): void
    {
        $this->assertFalse(Application::isDeniedStaticPath('/public/assets/app/assets/app-abc123.js'));
        $this->assertFalse(Application::isDeniedStaticPath('/public/assets/app/styles.css'));
        $this->assertFalse(Application::isDeniedStaticPath('/public/index.html'));
        $this->assertFalse(Application::isDeniedStaticPath('/public/favicon.ico'));
        // Extension decision, not substring: lookalikes must stay servable.
        $this->assertFalse(Application::isDeniedStaticPath('/public/sitemap.xml'));
        $this->assertFalse(Application::isDeniedStaticPath('/public/tool.phpx'));
        $this->assertFalse(Application::isDeniedStaticPath('/public/map'));
    }

    public function testDeniedStaticExtensionSetIsTheCoordinatedEstateList(): void
    {
        // Byte-coordinated with phlix-server HttpHandler::DENIED_STATIC_EXTENSIONS
        // (85c06de1). Changing one side without the other splits the estate's
        // static-exposure posture — this pin makes that loud.
        $constant = (new ReflectionMethod(Application::class, 'isDeniedStaticPath'))
            ->getDeclaringClass()
            ->getConstant('DENIED_STATIC_EXTENSIONS');

        $this->assertSame(['php', 'map', 'tpl'], $constant);
    }

    // ---- SH-071: hashed-asset detection over the real Vite bundle ----------

    /**
     * The legacy detector (`.hex6-12.`) never fired on a single committed
     * chunk: Vite hashes use mixed-case base64url segments glued with a DASH
     * (`Foo-DeZOGC0--DAyU1OvF.js`), so every immutable candidate was served
     * with the short-max-age revalidating shape. The detector must therefore
     * keep the legacy branch (additive) and learn the dash-hashed shape.
     */
    public function testIsHashedAssetPathMatchesRealViteChunkNames(): void
    {
        // Real committed names (census test below enforces all of them).
        $hashed = [
            '/assets/app/assets/AdminLayout-DeZOGC0--DAyU1OvF.js',
            '/assets/app/assets/CommandPalette-MAUsLYzl-Bj_6TB9X.js',
            '/assets/app/assets/jetbrains-mono-var-latin-6fWv1k7M.woff2',
            // Generic Vite-era shapes.
            '/assets/app/assets/index-abcdefgh.js',
            '/assets/app/assets/style-ZYXWVUTS.css',
            '/assets/app/assets/x-Ab3Cd5Ef.mjs',
            // Legacy dotted-hex branch stays honoured (purely additive).
            '/assets/app/app.abc123def456.js',
        ];
        foreach ($hashed as $path) {
            $this->assertTrue(Application::isHashedAssetPath($path), $path);
        }

        $plain = [
            '/assets/app/index.html',
            '/assets/app/.vite/manifest.json',
            // Maps end in .map — pathinfo extension is not in the set.
            '/assets/app/assets/AdminLayout-DeZOGC0--DAyU1OvF.js.map',
            // No dash segment before the extension at all.
            '/assets/app/logo.png',
            // Final segment run is 10 chars — longer than a Vite hash; the
            // exact {7,8} boundary must refuse (disclosed in the docblock).
            '/assets/app/vendor-library-abcdefghij.js',
        ];
        foreach ($plain as $path) {
            $this->assertFalse(Application::isHashedAssetPath($path), $path);
        }
    }

    /**
     * phlix-hub-once-091 (S-once-021): Vite hashes IMPORTED images with the
     * same dash-glued 7-8 char tail as chunks (`logo-DeZOGC0--DAyU1OvF.svg`),
     * but the classifier's extension set stopped at js/css/fonts, so every
     * content-hashed icon fell to the revalidating shape — a conditional
     * round-trip per repeat visit. The image set now shares the immutable
     * class; a hand-named image (no hash tail) and the {7,8} boundary stay
     * revalidatable exactly as before.
     */
    public function testIsHashedAssetPathMatchesContentHashedImageNames(): void
    {
        $hashed = [
            '/assets/app/assets/logo-DeZOGC0--DAyU1OvF.svg',
            '/assets/app/assets/icon-6fWv1k7M.png',
            '/assets/app/assets/photo-aB3dE5gF.jpeg',
            '/assets/app/assets/hero-ZYXWVUTS.jpg',
            '/assets/app/assets/spinner-abcdefgh.gif',
            '/assets/app/assets/field-Ab3Cd5Ef.webp',
            '/assets/app/assets/bg-xY7wP3qR.avif',
        ];
        foreach ($hashed as $path) {
            $this->assertTrue(Application::isHashedAssetPath($path), $path);
        }

        $plain = [
            // Hand-named image, no hash tail — must keep revalidating.
            '/assets/app/logo.png',
            // Final dash segment is 10 chars — outside the {7,8} boundary.
            '/assets/app/assets/photo-abcdefghij.png',
            // The map arm refuses: an image `.map` is not a cacheable icon.
            '/assets/app/assets/logo-DeZOGC0--DAyU1OvF.svg.map',
        ];
        foreach ($plain as $path) {
            $this->assertFalse(Application::isHashedAssetPath($path), $path);
        }
    }

    public function testHashedAssetPathCensusOverCommittedBundle(): void
    {
        $publicRoot = dirname(__DIR__, 2) . '/public';
        $assetsDir = $publicRoot . '/assets/app/assets';
        // S-once-021: images join the census — a future regen that emits
        // hashed .svg/.png/... output is enforced immutable, and a plain-
        // named image slipping into the build dir is convicted here.
        $hashedExtensions = [
            'js',
            'mjs',
            'css',
            'woff',
            'woff2',
            'ttf',
            'otf',
            'svg',
            'png',
            'jpg',
            'jpeg',
            'gif',
            'webp',
            'avif',
        ];

        $walked = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($assetsDir, \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $extension = strtolower($entry->getExtension());
            if ($extension === 'map') {
                $path = substr($entry->getPathname(), strlen($publicRoot));
                $this->assertFalse(
                    Application::isHashedAssetPath($path),
                    "source map must stay revalidatable: $path",
                );
                continue;
            }
            if (!in_array($extension, $hashedExtensions, true)) {
                continue;
            }
            $path = substr($entry->getPathname(), strlen($publicRoot));
            $walked++;
            $this->assertTrue(
                Application::isHashedAssetPath($path),
                "hashed Vite output must classify immutable: $path",
            );
        }

        // Zero walked files would make the loop vacuous — the bundle ships
        // dozens of chunks; a floor keeps the census honest across eras.
        $this->assertGreaterThan(20, $walked);
        $this->assertFalse(Application::isHashedAssetPath('/assets/app/index.html'));
    }

    // ---- SH-071: fast-path method disposition (HEAD/GET) -------------------

    public function testStaticFastPathMethodDisposition(): void
    {
        $this->assertSame('body', Application::staticFastPathMethodDisposition('GET'));
        $this->assertSame('head', Application::staticFastPathMethodDisposition('HEAD'));
        // Case tolerance at the seam (clients are not always canonical).
        $this->assertSame('body', Application::staticFastPathMethodDisposition('get'));
        $this->assertSame('head', Application::staticFastPathMethodDisposition('Head'));
        // Everything else falls through to the router (the hub's documented
        // no-verb-oracle posture answers unknown paths 404, never 405).
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $this->assertNull(Application::staticFastPathMethodDisposition($method), $method);
        }
    }

    /**
     * @return array{real: string, mtime: int, size: int}
     */
    private function staticFileShape(string $relative): array
    {
        $real = dirname(__DIR__, 2) . '/public' . $relative;
        $size = filesize($real);
        $mtime = filemtime($real);
        $this->assertIsInt($size);
        $this->assertIsInt($mtime);

        return ['real' => $real, 'mtime' => $mtime, 'size' => $size];
    }

    public function testFaviconIsServedByTheStaticFastPathWithIconContentType(): void
    {
        $real = dirname(__DIR__, 2) . '/public/favicon.ico';
        $this->assertFileExists($real);
        $this->assertFalse(Application::isDeniedStaticPath($real));
        $this->assertFalse(Application::isStaticHtmlDenial($real));
        $size = filesize($real);
        $mtime = filemtime($real);
        $this->assertIsInt($size);
        $this->assertIsInt($mtime);
        $wire = (string) Application::buildStaticFastPathResponse(
            'body',
            '/favicon.ico',
            ['real' => (string) realpath($real), 'mtime' => $mtime, 'size' => $size],
            null,
            null,
        );
        $this->assertStringContainsString('HTTP/1.1 200 OK', $wire);
        $this->assertStringContainsString("Content-Type: image/x-icon\r\n", $wire);
    }

    public function testHeadStaticReplyIsBodylessWithAuthoritativeContentLength(): void
    {
        $file = $this->staticFileShape(self::NON_HASHED_ASSET);
        $response = Application::buildStaticFastPathResponse('head', self::NON_HASHED_ASSET, $file, null, null);
        $wire = (string) $response;

        // Exact terminator: the head ends and NO entity bytes follow.
        $this->assertStringEndsWith("\r\n\r\n", $wire);
        $this->assertStringNotContainsString('_Button-Dfl4y6vO-B2IjqPMe.js', $wire);
        // The GET-equivalent length is advertised, per RFC 9110 §9.3.2.
        $this->assertStringContainsString('HTTP/1.1 200 OK', $wire);
        $this->assertStringContainsString("Content-Length: {$file['size']}\r\n", $wire);
        $this->assertStringContainsString("Content-Type: application/json; charset=utf-8\r\n", $wire);
        $this->assertStringContainsString("X-Content-Type-Options: nosniff\r\n", $wire);
        $this->assertStringContainsString('Cache-Control: public, max-age=86400', $wire);
        $this->assertStringContainsString('ETag: ', $wire);
    }

    public function testGetOfNonHashedAssetKeepsLegacyByteShape(): void
    {
        $file = $this->staticFileShape(self::NON_HASHED_ASSET);
        $response = Application::buildStaticFastPathResponse('body', self::NON_HASHED_ASSET, $file, null, null);
        $wire = (string) $response;

        // File-backed reply: the head is the whole rendering; Http::encode
        // appends `Content-Length` (from filesize at send time) and
        // `Accept-Ranges: bytes` and streams the entity. The pin therefore
        // covers the full decision-header set plus the file pointer — the
        // entity bytes are the file itself, unchanged (byte-identity by
        // construction: offset 0, full length, no body rewriting).
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $wire);
        $this->assertStringContainsString('Cache-Control: public, max-age=86400', $wire);
        $this->assertStringContainsString(sprintf('ETag: "%x-%x"', $file['mtime'], $file['size']), $wire);
        $this->assertStringContainsString('Connection: keep-alive', $wire);
        $this->assertStringContainsString('Content-Type: application/json; charset=utf-8', $wire);
        $this->assertStringContainsString('X-Content-Type-Options: nosniff', $wire);
        $this->assertSame(
            ['file' => $file['real'], 'offset' => 0, 'length' => 0],
            $response->file,
        );
    }

    public function testGetOfHashedChunkCarriesImmutableYear(): void
    {
        // Resolve the live committed chunk by prefix: the content hash rotates on every
        // /app regen, so a literal name would rot at each ui re-vendor.
        $found = Narrow::globFiles(dirname(__DIR__, 2) . '/public/assets/app/assets/AdminLayout-*.js');
        $relative = '/assets/app/assets/' . basename($found[0]);
        $file = $this->staticFileShape($relative);
        $response = Application::buildStaticFastPathResponse('body', $relative, $file, null, null);
        $wire = (string) $response;

        $this->assertStringContainsString('Cache-Control: public, max-age=31536000, immutable', $wire);
        $this->assertStringNotContainsString('ETag:', $wire);
        $this->assertStringContainsString('Content-Type: application/javascript', $wire);
    }

    /**
     * S-once-021: the wire shape for a content-hashed image. No .svg/.png is
     * committed under public/assets/app/ today (the S253 gate pins the
     * bundle to a fresh `npm run build`, so the lane must NOT add files
     * there), which is why the proof runs on temp files through the real
     * fast-path builder: immutable Cache-Control, image MIME, no validators.
     */
    public function testHashedImageWireCarriesImmutableClassAndImageMime(): void
    {
        $tmpDir = $this->makeTempAssetDir();

        try {
            foreach (['svg' => 'image/svg+xml', 'png' => 'image/png'] as $ext => $mime) {
                $name = 'icon-DeZOGC0--DAyU1OvF.' . $ext;
                $file = $this->tempAssetShape($tmpDir . '/' . $name, str_repeat('x', 2048));
                $wire = (string) Application::buildStaticFastPathResponse(
                    'body',
                    '/assets/app/assets/' . $name,
                    $file,
                    null,
                    null,
                );

                $this->assertStringContainsString('HTTP/1.1 200 OK', $wire);
                $this->assertStringContainsString(
                    'Cache-Control: public, max-age=31536000, immutable',
                    $wire,
                );
                $this->assertStringNotContainsString('ETag:', $wire);
                $this->assertStringContainsString('Content-Type: ' . $mime . "\r\n", $wire);
                // The identity leg is file-backed, and Workerman's withFile()
                // appends its own Last-Modified at encode time — so the
                // validator-free law is pinned at the pure decision seam (the
                // gzip tier pins it on the wire in the HUB-S40 test).
                $decision = Application::computeStaticCacheDecision(
                    $mime,
                    true,
                    $file['mtime'],
                    $file['size'],
                    null,
                    null,
                );
                $this->assertSame(200, $decision['status']);
                $this->assertArrayNotHasKey('Last-Modified', $decision['headers']);
                $this->assertArrayNotHasKey('ETag', $decision['headers']);
            }
        } finally {
            $this->removeTempAssetDir($tmpDir);
        }
    }

    /**
     * The gzip tier follows the extension law, not the cache class: a hashed
     * .svg is text-typed and compresses; a hashed .png is already packed and
     * must stay identity with no `Vary` fork (HUB-39 posture).
     */
    public function testHashedSvgIsGzippedWhileHashedPngStaysIdentity(): void
    {
        $tmpDir = $this->makeTempAssetDir();

        try {
            $svgName = 'logo-DeZOGC0--DAyU1OvF.svg';
            $svg = $this->tempAssetShape(
                $tmpDir . '/' . $svgName,
                '<svg>' . str_repeat('<rect/>', 300) . '</svg>',
            );
            $wire = (string) Application::buildStaticFastPathResponse(
                'body',
                '/assets/app/assets/' . $svgName,
                $svg,
                null,
                null,
                'gzip',
            );
            $this->assertStringContainsString("Content-Encoding: gzip\r\n", $wire);
            $this->assertStringContainsString("Vary: Accept-Encoding\r\n", $wire);
            $this->assertStringContainsString('immutable', $wire);

            $pngName = 'logo-DeZOGC0--DAyU1OvF.png';
            $png = $this->tempAssetShape($tmpDir . '/' . $pngName, str_repeat('x', 2048));
            $wire = (string) Application::buildStaticFastPathResponse(
                'body',
                '/assets/app/assets/' . $pngName,
                $png,
                null,
                null,
                'gzip',
            );
            $this->assertStringNotContainsString('Content-Encoding', $wire);
            $this->assertStringNotContainsString('Vary:', $wire);
            $this->assertStringContainsString(
                'Cache-Control: public, max-age=31536000, immutable',
                $wire,
            );
        } finally {
            $this->removeTempAssetDir($tmpDir);
        }
    }

    private function makeTempAssetDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix_once021_' . uniqid('', true);
        $this->assertTrue(mkdir($dir));

        return $dir;
    }

    /**
     * @return array{real: string, mtime: int, size: int}
     */
    private function tempAssetShape(string $real, string $body): array
    {
        $this->assertIsInt(file_put_contents($real, $body));
        clearstatcache();
        $size = filesize($real);
        $mtime = filemtime($real);
        $this->assertIsInt($size);
        $this->assertIsInt($mtime);

        return ['real' => $real, 'mtime' => $mtime, 'size' => $size];
    }

    private function removeTempAssetDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            $this->assertTrue(unlink($f));
        }
        $this->assertTrue(rmdir($dir));
    }

    public function testConditionalGetStillAnswers304OnNonHashedAsset(): void
    {
        $file = $this->staticFileShape(self::NON_HASHED_ASSET);
        $etag = sprintf('"%x-%x"', $file['mtime'], $file['size']);
        $response = Application::buildStaticFastPathResponse('body', self::NON_HASHED_ASSET, $file, $etag, null);
        $wire = (string) $response;

        $this->assertStringStartsWith('HTTP/1.1 304 Not Modified', $wire);
        $this->assertStringNotContainsString("\r\n\r\n\r\n", $wire);
        $this->assertStringEndsWith("\r\n\r\n", $wire);
    }

    // ---- SH-071: raw SPA shell denial (hub-only gate) ----------------------

    /**
     * The coordinated estate DENIED list stays ['php','map','tpl'] (server
     * twin — do not extend). The SPA shell is a HUB-only concern: raw
     * /assets/app/index.html bypassed the nonce/CSP-configured shell()
     * emitter. A separate gate keeps the coordinated list untouched.
     */
    public function testStaticHtmlDenialRefusesShellAndKeepsRealAssets(): void
    {
        $this->assertTrue(Application::isStaticHtmlDenial('/srv/hub/public/assets/app/index.html'));
        $this->assertTrue(Application::isStaticHtmlDenial('/x/Index.HTM'));
        $this->assertTrue(Application::isStaticHtmlDenial('/x/page.htm'));
        $this->assertFalse(Application::isStaticHtmlDenial('/x/App-Bj_6TB9X.js'));
        $this->assertFalse(Application::isStaticHtmlDenial('/x/manifest.json'));
        $this->assertFalse(Application::isStaticHtmlDenial('/x/noext'));
    }

    /**
     * The gates are unit-pinned at their seams, but the fast path lives in an
     * onMessage closure that no HTTP-level unit test drives — a dropped arm
     * there would be silent. This source pin keeps the closure's wiring to
     * the extracted gates load-bearing (SH-071 convictions M-A/M-B/M-C):
     * every conjunct of the admission condition is required verbatim, and a
     * reformat that preserves the law trips the pin so the reviewer can see
     * exactly which arm moved.
     */
    public function testFastPathClosureWiresTheExtractedGates(): void
    {
        $location = (new \ReflectionClass(Application::class))->getFileName();
        if (!is_string($location)) {
            $this->fail('Application must be loaded from a file for the source pin.');
        }
        $source = file_get_contents($location);
        if (!is_string($source)) {
            $this->fail('Could not read the Application source for the pin.');
        }

        $required = [
            '$fastPathMethod = self::staticFastPathMethodDisposition($request->method());',
            '$fastPathMethod !== null',
            '&& !self::isDeniedStaticPath($file[\'real\'])',
            '&& !self::isStaticHtmlDenial($file[\'real\'])',
            '$resp = self::buildStaticFastPathResponse(',
        ];
        foreach ($required as $needle) {
            $this->assertSame(
                1,
                substr_count($source, $needle),
                "fast-path arm missing or duplicated: $needle",
            );
        }
        // The old inline classifier must not survive beside the extracted one.
        $this->assertStringNotContainsString('$isHashedAsset = (bool) preg_match(', $source);
    }

    // ---- HUB-39: gzip tier for hashed text assets ----------------------------

    public function testAcceptsGzipParsesTokensAndQValues(): void
    {
        $this->assertTrue(Application::acceptsGzip('gzip'));
        $this->assertTrue(Application::acceptsGzip('br, gzip;q=0.5, deflate'));
        $this->assertTrue(Application::acceptsGzip('GZIP'));
        $this->assertFalse(Application::acceptsGzip('gzip;q=0'));
        $this->assertFalse(Application::acceptsGzip('br, deflate'));
        $this->assertFalse(Application::acceptsGzip(''));
        $this->assertFalse(Application::acceptsGzip(null));
    }

    /**
     * URL path of the committed hashed PlayerPage chunk, resolved from disk so
     * an SPA regen (which renames every chunk) never needs a test edit.
     */
    private function hashedPlayerChunkPath(): string
    {
        $found = Narrow::globFiles(dirname(__DIR__, 2) . '/public/assets/app/assets/PlayerPage-*.js');

        return '/assets/app/assets/' . basename($found[0]);
    }

    public function testHashedJsGzipWireLegCarriesContentEncodingAndVary(): void
    {
        $path = $this->hashedPlayerChunkPath();
        $file = $this->staticFileShape($path);
        $wire = (string) Application::buildStaticFastPathResponse('body', $path, $file, null, null, 'gzip, br');

        $this->assertStringContainsString("Content-Encoding: gzip\r\n", $wire);
        $this->assertStringContainsString("Vary: Accept-Encoding\r\n", $wire);
        $this->assertStringContainsString('immutable', $wire);
        $this->assertStringContainsString("\x1f\x8b", $wire);

        $head = (string) Application::buildStaticFastPathResponse('head', $path, $file, null, null, 'gzip');
        $gz = Application::gzipStaticVariant($file);
        $this->assertNotNull($gz);
        $this->assertStringContainsString('Content-Length: ' . strlen($gz) . "\r\n", $head);
        $this->assertStringContainsString("Content-Encoding: gzip\r\n", $head);
    }

    public function testHashedJsWithoutGzipAcceptIsIdentityButStillVaries(): void
    {
        $path = $this->hashedPlayerChunkPath();
        $file = $this->staticFileShape($path);
        $wire = (string) Application::buildStaticFastPathResponse('body', $path, $file, null, null, null);

        $this->assertStringNotContainsString('Content-Encoding', $wire);
        $this->assertStringContainsString("Vary: Accept-Encoding\r\n", $wire);
    }

    public function testBinaryAndNonHashedAssetsAreNeverGzipped(): void
    {
        $font = '/assets/app/assets/jetbrains-mono-var-latin-6fWv1k7M.woff2';
        $fontFile = $this->staticFileShape($font);
        $wire = (string) Application::buildStaticFastPathResponse('body', $font, $fontFile, null, null, 'gzip');
        $this->assertStringNotContainsString('Content-Encoding', $wire);
        $this->assertStringNotContainsString('Vary:', $wire);

        $wire = (string) Application::buildStaticFastPathResponse(
            'body',
            self::NON_HASHED_ASSET,
            $this->staticFileShape(self::NON_HASHED_ASSET),
            null,
            null,
            'gzip',
        );
        $this->assertStringNotContainsString('Content-Encoding', $wire);
    }

    /**
     * HUB-S40 invariant. The two variant-correctness hazards raised against
     * the gzip tier (a 304 that omits `Vary: Accept-Encoding`, and one strong
     * ETag shared by the identity and gzip bodies) are unreachable BY
     * CONSTRUCTION: only hashed-immutable assets are compressed, and a hashed
     * asset carries NO validators (no ETag, no Last-Modified) and can never
     * answer 304; the non-hashed tier that does carry an ETag is identity-only.
     * Should either property ever change, this test fails and forces the
     * per-encoding ETag / Vary-on-304 work to be done with it.
     */
    public function testCompressedTierCarriesNoValidatorsAndNeverAnswers304(): void
    {
        $path = $this->hashedPlayerChunkPath();
        $file = $this->staticFileShape($path);

        foreach (['*', '"anything"', 'W/"anything"'] as $inm) {
            $since = 'Mon, 01 Jan 2035 00:00:00 GMT';
            $wire = (string) Application::buildStaticFastPathResponse('body', $path, $file, $inm, $since, 'gzip');
            $this->assertStringStartsWith('HTTP/1.1 200', $wire, "hashed asset must ignore If-None-Match {$inm}");
            $this->assertStringNotContainsString('ETag:', $wire);
            $this->assertStringNotContainsString('Last-Modified:', $wire);
        }

        // The validator-bearing (non-hashed) tier is never content-encoded.
        $nonHashed = $this->staticFileShape(self::NON_HASHED_ASSET);
        $wire = (string) Application::buildStaticFastPathResponse(
            'body',
            self::NON_HASHED_ASSET,
            $nonHashed,
            null,
            null,
            'gzip',
        );
        $this->assertStringContainsString('ETag:', $wire);
        $this->assertStringNotContainsString('Content-Encoding', $wire);
    }

    public function testGzipSavesAtLeastTwoMegabytesAcrossCommittedHashedTextAssets(): void
    {
        $root = dirname(__DIR__, 2) . '/public/assets/app/assets';
        $raw = 0;
        $packed = 0;
        foreach (glob($root . '/*.{js,css}', GLOB_BRACE) ?: [] as $f) {
            $real = (string) realpath($f);
            $size = (int) filesize($real);
            $raw += $size;
            $gz = Application::gzipStaticVariant(['real' => $real, 'mtime' => (int) filemtime($real), 'size' => $size]);
            $packed += $gz === null ? $size : strlen($gz);
        }
        $this->assertGreaterThan(2_000_000, $raw - $packed, "raw={$raw} gz={$packed}");
    }

    // ---- HUB-4: HSTS on the static fast-path surface -----------------------

    public function testStaticDecisionCarriesHstsOnlyWhenEligible(): void
    {
        $mtime = 1_700_000_000;
        $size = 4096;

        $eligible = Application::computeStaticCacheDecision(self::CSS_MIME, false, $mtime, $size, null, null, true);
        $default = Application::computeStaticCacheDecision(self::CSS_MIME, false, $mtime, $size, null, null);
        $hashed = Application::computeStaticCacheDecision(self::CSS_MIME, true, $mtime, $size, null, null, true);

        self::assertSame(Response::STRICT_TRANSPORT_SECURITY_VALUE, $eligible['headers']['Strict-Transport-Security']);
        self::assertSame(Response::STRICT_TRANSPORT_SECURITY_VALUE, $hashed['headers']['Strict-Transport-Security']);
        self::assertArrayNotHasKey('Strict-Transport-Security', $default['headers']);
    }

    public function testStaticNotModifiedArmAlsoCarriesHstsWhenEligible(): void
    {
        $mtime = 1_700_000_000;
        $size = 4096;
        $etag = $this->etagFor($mtime, $size);

        $decision = Application::computeStaticCacheDecision(self::CSS_MIME, false, $mtime, $size, $etag, null, true);

        self::assertSame(304, $decision['status']);
        self::assertSame(Response::STRICT_TRANSPORT_SECURITY_VALUE, $decision['headers']['Strict-Transport-Security']);
    }

    public function testFastPathWireCarriesHstsOnlyWhenEligible(): void
    {
        $file = $this->staticFileShape(self::NON_HASHED_ASSET);

        $with = (string) Application::buildStaticFastPathResponse(
            'body',
            self::NON_HASHED_ASSET,
            $file,
            null,
            null,
            null,
            true,
        );
        $without = (string) Application::buildStaticFastPathResponse('body', self::NON_HASHED_ASSET, $file, null, null);

        self::assertStringContainsString(
            'Strict-Transport-Security: ' . Response::STRICT_TRANSPORT_SECURITY_VALUE . "\r\n",
            $with,
        );
        self::assertStringNotContainsString('Strict-Transport', $without);
    }

    public function testHstsSeamMapsForwardedProtoValuesToEligibility(): void
    {
        // Header->bool seam (review MINOR-1): the delegation matrix. The
        // first hop is what HAProxy makes the browser-visible scheme; junk
        // tiers mirror CookiePolicy::isHttpsForwarded's own pinned behavior.
        $saved = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES');
        \Phlix\Hub\Common\Http\TrustedProxyResolver::resetShared();

        try {
            self::assertTrue(Application::hstsEligibleFromForwardedProto('https'));
            self::assertTrue(Application::hstsEligibleFromForwardedProto('  HTTPS  '));
            self::assertTrue(Application::hstsEligibleFromForwardedProto('https, http'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto('http'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto('http, https'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto(''));
            self::assertFalse(Application::hstsEligibleFromForwardedProto(null));
            // The header bag is untyped (mixed); non-strings never opt in.
            self::assertFalse(Application::hstsEligibleFromForwardedProto(123));
            self::assertFalse(Application::hstsEligibleFromForwardedProto(true));

            // S-hub-edge-11 (phlix-hub-edge-041): with a peer named, the value
            // counts ONLY from a trusted proxy — the same 'https' forged by a
            // direct attacker never opts into HSTS, while the loopback HAProxy
            // front does. The un-armed calls above keep the legacy 1-arg form
            // (caller-verified) contract intact.
            self::assertTrue(Application::hstsEligibleFromForwardedProto('https', '127.0.0.1'));
            self::assertTrue(Application::hstsEligibleFromForwardedProto('https', '::1'));
            self::assertTrue(Application::hstsEligibleFromForwardedProto('https', '127.5.5.5'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto('https', '203.0.113.7'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto('https', '192.168.1.50'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto('https', '0.0.0.0'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto('https', 'not-an-ip'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto('http', '127.0.0.1'));
            self::assertFalse(Application::hstsEligibleFromForwardedProto(null, '127.0.0.1'));
        } finally {
            \Phlix\Hub\Common\Http\TrustedProxyResolver::resetShared();
            if ($saved === false) {
                putenv('TRUSTED_PROXIES');
            } else {
                putenv('TRUSTED_PROXIES=' . $saved);
            }
        }
    }

    public function testOnMessageWiresHstsExclusivelyThroughTheSeam(): void
    {
        // Source pin, sibling of testFastPathClosureWiresTheExtractedGates:
        // eligibility is computed once, ONLY via the seam, and forwarded at
        // every respond site. Mutation teeth (review MINOR-1): replacing the
        // assignment with a constant (the "HSTS on plaintext dev" flip)
        // breaks the assignment count and the not-contains leg; dropping or
        // renaming the arg at any send site drops that count below five.
        $location = (new \ReflectionClass(Application::class))->getFileName();
        if (!is_string($location)) {
            $this->fail('Application must be loaded from a file for the source pin.');
        }
        $source = file_get_contents($location);
        if (!is_string($source)) {
            $this->fail('Could not read the Application source for the pin.');
        }

        // S-hub-edge-11 (phlix-hub-edge-041): the needle re-anchored to the
        // gated form — the seam now receives the direct peer so a forged
        // x-forwarded-proto from a non-proxy cannot opt into HSTS. Counts,
        // send-site and constant legs unchanged (fail-closed '0.0.0.0'
        // fallback mirrors Request::fromWorkerman's no-connection idiom).
        // The peer coercion is pinned as its own line so both closure source
        // lines stay within the 120-column corpus gate.
        $peerLine = '$protoPeerIp = $connection->getRemoteIp() ?: \'0.0.0.0\';';
        $assignment = '$hstsEligible = self::hstsEligibleFromForwardedProto('
            . "\$request->header('x-forwarded-proto'), \$protoPeerIp);";
        $this->assertSame(1, substr_count($source, $peerLine), 'the seam must receive a coerced direct-peer IP');
        $seamReads = substr_count($source, $assignment);
        $this->assertSame(1, $seamReads, 'the seam must be the single eligibility computation');
        $sendSites = substr_count($source, '->toWorkermanResponse($hstsEligible)');
        $this->assertSame(5, $sendSites, 'all five send sites must forward the seam result');
        // Two argument forwards: closure -> buildStaticFastPathResponse and
        // builder -> computeStaticCacheDecision (parameter declarations read
        // `$hstsEligible = false,` and never match this needle).
        $staticLegs = substr_count($source, '$hstsEligible,');
        $this->assertSame(2, $staticLegs, 'both static fast-path legs must forward it');
        // Semicolon-terminated constants only: parameter declarations
        // (`bool $hstsEligible = false,`) legitimately carry the comma form.
        $this->assertStringNotContainsString('$hstsEligible = true;', $source);
        $this->assertStringNotContainsString('$hstsEligible = false;', $source);
        $this->assertStringNotContainsString(
            '$hstsEligible = CookiePolicy::',
            $source,
            'the closure must not compute eligibility inline beside the seam',
        );
    }
}
