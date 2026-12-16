<?php

/**
 * Phlix hub test: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Logger;

use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Phlix\Hub\Common\Logger\SizeRotatingFileHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins for {@see SizeRotatingFileHandler} — the hub port of the server's
 * S130 byte-ceiling handler (S-hub-once-06):
 *
 * - the active file rolls to a `.1` shard once it reaches the byte ceiling;
 * - the shard count never exceeds max_files (the total footprint stays
 *   hard-bounded at (maxFiles + 1) * maxBytes plus one record of overshoot);
 * - records below the handler's level are never written;
 * - a non-positive byte ceiling or negative shard count is rejected loudly.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Logger
 */
final class SizeRotatingFileHandlerTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_hub_srh_' . uniqid('', true);
        self::assertTrue(mkdir($this->dir, 0o777, true));
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testRollsAtTheByteCeiling(): void
    {
        $path = $this->dir . '/app.log';
        $handler = new SizeRotatingFileHandler($path, 3, 400);

        // Each line is > 120 bytes, so the ceiling is crossed within a few
        // writes and the first roll creates app.log.1.
        $this->emit($handler, 5);
        $this->quiesce($handler);

        self::assertFileExists($path . '.1');
        self::assertStringContainsString('x', (string) file_get_contents($path . '.1'));
    }

    public function testActiveFileIsRecreatedAndKeepsRecordsAfterTheRoll(): void
    {
        $path = $this->dir . '/app.log';
        $handler = new SizeRotatingFileHandler($path, 3, 400);

        $this->emit($handler, 4);
        // Last record after the roll must land in the fresh active file.
        $logger = $this->logger($handler);
        $logger->info('final-marker');
        $this->quiesce($handler);

        self::assertFileExists($path);
        self::assertFileExists($path . '.1');
        self::assertStringContainsString('final-marker', (string) file_get_contents($path));
    }

    public function testShardCountNeverExceedsMaxFiles(): void
    {
        $path = $this->dir . '/app.log';
        $handler = new SizeRotatingFileHandler($path, 2, 300);

        $this->emit($handler, 40);
        $this->quiesce($handler);

        self::assertFileExists($path);
        self::assertFileExists($path . '.1');
        self::assertFileExists($path . '.2');
        self::assertFileDoesNotExist($path . '.3');
    }

    public function testTotalFootprintIsHardBounded(): void
    {
        $path = $this->dir . '/app.log';
        $maxFiles = 3;
        $maxBytes = 500;
        $handler = new SizeRotatingFileHandler($path, $maxFiles, $maxBytes);

        $this->emit($handler, 200);
        $this->quiesce($handler);

        $total = 0;
        $nonEmpty = 0;
        foreach ([$path, $path . '.1', $path . '.2', $path . '.3'] as $file) {
            if (!file_exists($file)) {
                continue;
            }
            $size = (int) filesize($file);
            // One record's overshoot is lawful: the ceiling is checked
            // BEFORE the append, never mid-line.
            self::assertLessThanOrEqual($maxBytes + 400, $size, $file . ' blew past its byte ceiling');
            $total += $size;
            if ($size > 0) {
                $nonEmpty++;
            }
        }

        self::assertGreaterThan(1, $nonEmpty, 'the chain must hold more than just the active file');
        self::assertLessThanOrEqual(($maxFiles + 1) * ($maxBytes + 400), $total);
    }

    public function testRecordsBelowTheHandlerLevelAreNotWritten(): void
    {
        $path = $this->dir . '/app.log';
        $handler = new SizeRotatingFileHandler($path, 3, 100_000, Level::Warning);

        $logger = $this->logger($handler);
        $logger->info('quiet-info');
        $logger->debug('quiet-debug');
        $logger->error('loud-error');
        $this->quiesce($handler);

        self::assertFileExists($path);
        $contents = (string) file_get_contents($path);
        self::assertStringNotContainsString('quiet-info', $contents);
        self::assertStringNotContainsString('quiet-debug', $contents);
        self::assertStringContainsString('loud-error', $contents);
    }

    public function testRejectsNonPositiveByteCeiling(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('maxBytes');

        new SizeRotatingFileHandler($this->dir . '/app.log', 3, 0);
    }

    public function testRejectsNegativeShardCount(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('maxFiles');

        new SizeRotatingFileHandler($this->dir . '/app.log', -1, 100);
    }

    private function logger(SizeRotatingFileHandler $handler): Logger
    {
        $logger = new Logger('sizes');
        $logger->pushHandler($handler);

        return $logger;
    }

    /**
     * @return void
     */
    private function emit(SizeRotatingFileHandler $handler, int $times): void
    {
        $logger = $this->logger($handler);
        for ($i = 0; $i < $times; $i++) {
            $logger->info(str_repeat('x', 120));
        }
    }

    /**
     * Close the handler and flush stat caches so size/existence checks below
     * see every committed write.
     *
     * @return void
     */
    private function quiesce(StreamHandler $handler): void
    {
        $handler->close();
        clearstatcache();
    }
}
