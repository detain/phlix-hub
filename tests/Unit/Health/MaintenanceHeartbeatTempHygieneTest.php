<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Health;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Health\MaintenanceHeartbeat;
use ReflectionMethod;

/**
 * Temp-file hygiene for {@see MaintenanceHeartbeat} (phlix-hub-once-032).
 *
 * The heartbeat writes a unique temp sibling and renames it into place —
 * correct under the four interleaving sweep coroutines, but it means a kill
 * between the write and the rename leaves a .tmp behind, and the measured
 * crash-loop that motivated the class (see its docblock) re-forked roughly
 * every 61 seconds: one orphan per minute, forever, invisible to every
 * monitor that was already blind to the loop. These tests pin the two halves
 * of the cure: an age-gated sweep at construction that reclaims those corpses
 * without touching a live coroutine's in-flight sibling, and a write path
 * that LOGS its failures (with the recovered reason) instead of swallowing
 * them behind bare @-suppression.
 *
 * No coverage metadata on purpose (S311): in this repository that annotation
 * DISCARDS every other file's coverage from the test's contribution.
 */
final class MaintenanceHeartbeatTempHygieneTest extends TestCase
{
    private string $dir = '';

    private string $path = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $dir = sys_get_temp_dir() . '/phlix-hub-hbtmp-' . uniqid('', true);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            self::fail('could not create the scratch directory for the heartbeat tests');
        }

        $this->dir = $dir;
        $this->path = $dir . '/maintenance-heartbeat.json';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (scandir($this->dir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $child = $this->dir . '/' . $entry;
                    if (is_dir($child)) {
                        rmdir($child);
                    } else {
                        unlink($child);
                    }
                }
            }

            rmdir($this->dir);
        }

        $this->dir = '';
        $this->path = '';

        parent::tearDown();
    }

    /**
     * A stale temp sibling — a corpse of an interrupted write — is gone after
     * the next construction, and the real record is untouched by the sweep.
     */
    public function testConstructionSweepsAgedOrphan(): void
    {
        $record = '{"armed_at":1000,"pid":4242}';
        file_put_contents($this->path, $record);

        $orphan = $this->path . '.' . getmypid() . '.7.tmp';
        file_put_contents($orphan, '{"partial":');
        $this->age($orphan);

        new MaintenanceHeartbeat($this->path);

        self::assertFileDoesNotExist($orphan, 'the aged orphan must not survive construction');
        self::assertSame($record, file_get_contents($this->path), 'the sweep must not touch the record itself');
    }

    /**
     * The age gate is the control that makes the sweep safe: a temp sibling
     * inside the window may belong to a coroutine that is mid-write RIGHT NOW
     * (the exact scenario the pid+sequence naming exists for), so a FRESH
     * sibling must survive construction untouched.
     */
    public function testFreshSiblingSurvivesTheAgeGate(): void
    {
        $inFlight = $this->path . '.' . getmypid() . '.3.tmp';
        file_put_contents($inFlight, '{"partial":');

        new MaintenanceHeartbeat($this->path);

        self::assertFileExists($inFlight, 'a sibling inside the write window must not be swept');
    }

    /**
     * The finding's scenario end-to-end: write the temp, die before the
     * rename, and the next writer's construction leaves no orphan behind.
     */
    public function testCrashBetweenWriteAndRenameLeavesNoOrphansAfterNextConstruction(): void
    {
        $first = new MaintenanceHeartbeat($this->path);
        $first->arm(1, 1000);

        // Reproduce the crash window: a temp written as write() would, then
        // abandoned (no rename) exactly as a SIGKILL in that gap would.
        $tempPath = new ReflectionMethod(MaintenanceHeartbeat::class, 'tempPath');
        /** @var string $abandoned */
        $abandoned = $tempPath->invoke($first);
        file_put_contents($abandoned, '{"armed_at":1000,"pid":1,"started":');
        $this->age($abandoned);

        new MaintenanceHeartbeat($this->path);

        $leftover = glob($this->dir . '/maintenance-heartbeat.json.*.tmp');
        self::assertSame([], $leftover === false ? [] : $leftover, 'no temp orphan may survive the next construction');
    }

    /**
     * A failed rename is a LOGGED failure naming the recovered reason, and the
     * orphan it produces is removed on the spot — not left for luck.
     *
     * The destination being an existing directory (a corrupt/spoofed var/) is
     * the portable way to make rename() itself fail deterministically.
     */
    public function testRenameFailureIsLoggedWithReasonAndTempRemoved(): void
    {
        mkdir($this->path, 0700, true);

        $logger = $this->createMock(StructuredLogger::class);
        $logger
            ->expects(self::once())
            ->method('error')
            ->with(
                self::stringContains('rename failed'),
                self::callback(static fn (array $context): bool => ($context['path'] ?? null) !== null
                    && is_string($context['reason'] ?? null)
                    && $context['reason'] !== ''),
            );

        $heartbeat = new MaintenanceHeartbeat($this->path, 180, true, $logger);
        $heartbeat->arm(1, 1000);

        $orphans = glob($this->dir . '/maintenance-heartbeat.json.*.tmp');
        $remaining = $orphans === false ? [] : $orphans;
        self::assertSame([], $remaining, 'the failed rename must not leave its temp file behind');
    }

    /**
     * A write path that cannot even create the directory logs the failure —
     * once — and keeps the process safe: no exception escapes onto the sweep.
     */
    public function testUncreatableDirectoryIsLoggedNotThrown(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger
            ->expects(self::once())
            ->method('error')
            ->with(self::stringContains('could not be created'), self::callback(
                static fn (array $context): bool => is_string($context['reason'] ?? null) && $context['reason'] !== '',
            ));

        $heartbeat = new MaintenanceHeartbeat(
            '/proc/phlix-hub-once-09-cannot-exist/maintenance-heartbeat.json',
            180,
            true,
            $logger,
        );
        $heartbeat->arm(1, 1000);
    }

    /**
     * The sweep is anchored to THIS writer's record basename: an unrelated
     * .tmp in the shared directory (another component's) is none of its
     * business, even when aged.
     */
    public function testSweepNeverConsumesForeignTempFiles(): void
    {
        $foreign = $this->dir . '/unrelated.tmp';
        file_put_contents($foreign, 'do-not-touch');
        $this->age($foreign);

        new MaintenanceHeartbeat($this->path);

        self::assertFileExists($foreign, 'the sweep must only consume the temp siblings of its own record');
    }

    /**
     * Push a file older than the sweep's age gate, deterministically.
     */
    private function age(string $file): void
    {
        $old = time() - MaintenanceHeartbeat::STALE_TEMP_MAX_AGE_SECONDS - 1;
        if (!touch($file, $old)) {
            self::fail('could not age the fixture file: ' . $file);
        }

        clearstatcache(true, $file);
    }
}
