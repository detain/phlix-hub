<?php

/**
 * Phlix hub component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Http;

use Closure;
use RuntimeException;

/**
 * Reads Vite's manifest.json to provide asset paths for the built SPA.
 *
 * @package Phlix\Hub\Http
 * @since   0.11.0 (Phase C)
 */
final class ViteAssets
{
    /**
     * The public URL base the SPA build is served under. Single source in this
     * class for BOTH facts it expresses: where the manifest lives inside
     * public/ and what prefix the entry URL needs. Must stay equal to
     * web-ui/vite.config.ts's `base` — the two ends of one wire.
     */
    private const string URL_BASE = '/assets/app/';

    /**
     * S-hub-edge-25 (phlix-hub-edge-030): the window, in milliseconds, during
     * which a prior resolve's stat verdict is trusted with ZERO filesystem
     * syscalls. The resolver sits on the /app shell path, where a resident
     * worker used to run clearstatcache()/file_exists()/filemtime()/filesize()
     * on EVERY request. Past the window the next resolve re-stats, and the
     * mtime+size validation below still catches a rebuilt manifest: staleness
     * is bounded by this window (the rebuild-freshness law of the S253 bundle
     * gates stays intact — bounded, not zero, was always the contract).
     */
    private const int STAT_TTL_MS = 1_000;

    private readonly string $manifestPath;

    /**
     * Process-lifetime memo of the parsed entry URL, keyed by manifest path.
     * statAtMs is the monotonic millisecond reading taken when mtime+size were
     * last ACTUALLY verified; an entry fresher than {@see self::STAT_TTL_MS}
     * answers with no syscalls at all, an older one re-validates against
     * mtime+size so a rebuilt manifest self-heals.
     *
     * @var array<string, array{mtime: int, size: int, url: string, statAtMs: int}>
     */
    private static array $entryMemo = [];

    /**
     * Seam (phlix-hub-edge-030): counts the stat passes — the
     * clearstatcache/exists/mtime/size block — this class actually executed,
     * so the unit pins can prove the TTL window issues zero stat syscalls
     * (pair with {@see self::resetForTests()}). On a resident worker it should
     * climb at most once per window per manifest path, never per request.
     */
    private static int $statPasses = 0;

    /** @var \Closure(): int */
    private readonly Closure $nowMs;

    /**
     * @param string               $publicRoot Absolute path to the hub's public/ directory.
     * @param (callable(): int)|null $nowMs    Test seam returning "now" in milliseconds;
     *                                         production passes null and gets the monotonic
     *                                         hrtime() clock. Memo entries are comparable
     *                                         only within one clock domain, which holds:
     *                                         the memo is process-static state and the
     *                                         seam's sole non-null users are tests that
     *                                         share one fake clock across their instances.
     */
    public function __construct(private readonly string $publicRoot, ?callable $nowMs = null)
    {
        $this->manifestPath = $this->publicRoot . self::URL_BASE . '.vite/manifest.json';
        $this->nowMs = $nowMs === null
            ? static fn (): int => self::monotonicMs()
            : Closure::fromCallable($nowMs);
    }

    /**
     * Returns the PUBLIC URL of the entry JavaScript chunk from the Vite
     * manifest, composed with the build's base — i.e. a URL that actually
     * resolves when fetched (browser-side) and maps 1:1 onto the committed
     * file on disk (server-side: publicRoot . the returned URL).
     *
     * (The name used to be getEntryJsPath() and the value was '/' . file —
     * the manifest's `file` entries are base-RELATIVE ('assets/index-X.js'),
     * so that string was neither a filesystem path under public/ nor a
     * fetchable URL: it 404'd everywhere. ViteAssetsEntryUrlTest pins the
     * composition against the committed bundle.)
     *
     * @return string Absolute public URL, e.g. '/assets/app/assets/index-X.js'.
     *
     * @throws RuntimeException If the manifest file does not exist.
     */
    public function getEntryJsUrl(): string
    {
        $nowMs = ($this->nowMs)();
        $memo = self::$entryMemo[$this->manifestPath] ?? null;
        if ($memo !== null && ($nowMs - $memo['statAtMs']) < self::STAT_TTL_MS) {
            return $memo['url'];
        }

        // Stat pass — reached only with no fresh memo (first resolve of the
        // process, or the TTL window elapsed). This block is what the phlix-
        // hub-edge-030 fix moves off the per-request hot path.
        ++self::$statPasses;

        // Drop PHP's per-process stat cache FIRST: a resident worker must not see
        // a stale positive for a manifest removed (or a stale mtime/size for one
        // rebuilt) behind its back, by file_exists() or by the memo check below.
        clearstatcache(true, $this->manifestPath);
        if (! file_exists($this->manifestPath)) {
            // Pruning the memo on refusal is what keeps the TTL window from
            // ever flapping a removed manifest back into service: removal may
            // stay invisible INSIDE a window (bounded staleness), but once
            // observed it is never undone by a stale memo hit.
            unset(self::$entryMemo[$this->manifestPath]);

            throw new RuntimeException(
                "Vite manifest not found at {$this->manifestPath}. "
                . 'Run `cd web-ui && NPM_CONFIG_USERCONFIG=/dev/null npm ci && npm run build` first.'
            );
        }

        $mtime = (int) filemtime($this->manifestPath);
        $size = (int) filesize($this->manifestPath);
        if ($memo !== null && $memo['mtime'] === $mtime && $memo['size'] === $size) {
            // Re-validated unchanged: restamp the window so the next
            // STAT_TTL_MS answers without a single syscall.
            self::$entryMemo[$this->manifestPath] = [
                'mtime' => $mtime,
                'size' => $size,
                'url' => $memo['url'],
                'statAtMs' => $nowMs,
            ];

            return $memo['url'];
        }

        $content = file_get_contents($this->manifestPath);
        if ($content === false) {
            throw new RuntimeException("Could not read Vite manifest at {$this->manifestPath}.");
        }

        /** @var array<string, array{file: string, isEntry?: bool}> $manifest */
        $manifest = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        foreach ($manifest as $entry) {
            if (($entry['isEntry'] ?? false) === true && isset($entry['file'])) {
                /** @var string $file */
                $file = $entry['file'];
                $url = self::URL_BASE . ltrim($file, '/');
                self::$entryMemo[$this->manifestPath] = [
                    'mtime' => $mtime,
                    'size' => $size,
                    'url' => $url,
                    'statAtMs' => $nowMs,
                ];

                return $url;
            }
        }

        throw new RuntimeException(
            "No entry point found in Vite manifest at {$this->manifestPath}."
        );
    }

    /**
     * Number of stat passes this class has executed since the last reset (see
     * {@see self::$statPasses} — resident-worker hygiene + test visibility).
     */
    public static function statPassCount(): int
    {
        return self::$statPasses;
    }

    /**
     * Drop the memo AND the stat-pass counter.
     *
     * Test isolation only (mirrors the
     * {@see \Phlix\Hub\Relay\InboundHandshakeGuard::resetForTests()} law): the
     * memo is process-global static state.
     *
     * @return void
     */
    public static function resetForTests(): void
    {
        self::$entryMemo = [];
        self::$statPasses = 0;
    }

    /**
     * Monotonic milliseconds for the TTL window: hrtime() never steps back on
     * an NTP correction, so a clock adjustment cannot widen the staleness
     * bound past the wall it was cut on.
     */
    private static function monotonicMs(): int
    {
        $nanos = hrtime(true);
        if (! is_int($nanos)) {
            throw new RuntimeException('hrtime() is unavailable; cannot measure the Vite memo window.');
        }

        return intdiv($nanos, 1_000_000);
    }

    /**
     * Returns the absolute path to the public root directory.
     */
    public function getPublicRoot(): string
    {
        return $this->publicRoot;
    }
}
