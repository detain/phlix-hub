<?php

/**
 * Phlix hub test: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Logger;

use PHPUnit\Framework\TestCase;

/**
 * Policy pins for the shipped `config/logger.php` (S-hub-once-06): every
 * disk handler carries a hard byte bound (size_rotating with a positive
 * max_file_size_mb and a sane max_files), the routing law keeps audit
 * records out of the general sinks, the processors ship config-gated, and
 * the documented worst-case footprint under .logs is exactly the arithmetic
 * in the config header — ~516 MB, disk-dominating growth is impossible.
 *
 * Deliberate design pins (mutations these catch): flipping file.level to
 * the Monolog default 'debug' is NOT what shipped (info); downgrading any
 * handler back to day-count-only rotating_file fails; adding a channels
 * gate to audit-inclusive sinks or removing the audit exclusion from the
 * general sink fails; dropping the processors block fails.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Logger
 */
final class LoggerConfigPolicyTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $config;

    /** @var string|false */
    private string|false $savedDirEnv;

    /** @var string|false */
    private string|false $savedLevelEnv;

    #[\Override]
    protected function setUp(): void
    {
        // Snapshot the operator knobs so the shipped defaults are what we
        // read, whatever ran before us in the (random-ordered) suite.
        $this->savedDirEnv = getenv('HUB_LOG_DIR');
        $this->savedLevelEnv = getenv('HUB_LOG_LEVEL');
        putenv('HUB_LOG_DIR');
        putenv('HUB_LOG_LEVEL');

        /** @var mixed $config */
        $config = require __DIR__ . '/../../../../config/logger.php';
        self::assertIsArray($config);
        self::assertArrayHasKey('handlers', $config);

        /** @var array<string, mixed> $config */
        $this->config = $config;
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->savedDirEnv === false || $this->savedDirEnv === '') {
            putenv('HUB_LOG_DIR');
        } else {
            putenv('HUB_LOG_DIR=' . $this->savedDirEnv);
        }

        if ($this->savedLevelEnv === false || $this->savedLevelEnv === '') {
            putenv('HUB_LOG_LEVEL');
        } else {
            putenv('HUB_LOG_LEVEL=' . $this->savedLevelEnv);
        }
    }

    public function testPrimaryChannelShipsAnInfoLevelNotTheDebugDefault(): void
    {
        $file = $this->handler('file');

        self::assertArrayHasKey('level', $file);
        $level = $file['level'];
        self::assertIsString($level);
        self::assertNotSame('debug', $level, 'the shipped primary default must stay off the debug flood');
        self::assertSame('info', $level);
    }

    public function testEveryDiskHandlerIsSizeBounded(): void
    {
        $handlers = $this->handlers();

        foreach ($handlers as $name => $handler) {
            self::assertIsArray($handler, "handler {$name} must be a config array");
            $type = $handler['type'] ?? null;
            self::assertIsString($type, "handler {$name} must name its type");

            if ($type === 'stream') {
                // Console fallback stays write-through, never a disk file.
                self::assertSame(
                    'php://stdout',
                    $handler['path'] ?? null,
                    "stream handler {$name} must target php://stdout, not a disk file",
                );
                continue;
            }

            self::assertSame(
                'size_rotating',
                $type,
                "disk handler {$name} must be size_rotating — max_files alone bounds days, not bytes",
            );

            $maxBytesMb = $handler['max_file_size_mb'] ?? null;
            self::assertIsInt($maxBytesMb, "handler {$name} needs an integer max_file_size_mb");
            self::assertGreaterThan(0, $maxBytesMb, "handler {$name} needs a positive byte ceiling");

            $maxFiles = $handler['max_files'] ?? null;
            self::assertIsInt($maxFiles, "handler {$name} needs an integer max_files");
            self::assertGreaterThanOrEqual(0, $maxFiles);
        }

        // The five shipped sinks are all disk handlers; zero streams.
        self::assertSame(['file', 'error', 'hub', 'relay', 'audit'], array_keys($handlers));
    }

    public function testAuditRecordsAreRoutedOutOfTheGeneralSinks(): void
    {
        $fileGate = $this->handler('file')['channels'] ?? null;
        self::assertIsArray($fileGate, 'the general sink must carry the channels gate');
        self::assertNotContains('audit', $fileGate, 'audit records never belong in app.log');
        foreach (['application', 'hub', 'relay'] as $channel) {
            self::assertContains($channel, $fileGate);
        }

        self::assertArrayNotHasKey(
            'channels',
            $this->handler('error'),
            'the error sink is every channel untagged — audit included',
        );

        self::assertSame(['hub'], $this->handler('hub')['channels'] ?? null);
        self::assertSame(['relay'], $this->handler('relay')['channels'] ?? null);
        self::assertSame(['audit'], $this->handler('audit')['channels'] ?? null);
    }

    public function testDocumentedWorstCaseFootprintIsBounded(): void
    {
        $expected = ['file' => 240, 'error' => 88, 'hub' => 64, 'relay' => 64, 'audit' => 60];

        $total = 0;
        foreach ($expected as $name => $mb) {
            $handler = $this->handler($name);
            $maxFiles = $handler['max_files'] ?? null;
            $maxBytesMb = $handler['max_file_size_mb'] ?? null;
            self::assertIsInt($maxFiles);
            self::assertIsInt($maxBytesMb);
            $bound = ($maxFiles + 1) * $maxBytesMb;
            self::assertSame($mb, $bound, "{$name}.log worst-case bound drifted");
            $total += $bound;
        }

        self::assertSame(516, $total, 'the .logs worst-case envelope is a documented ~516 MB');
    }

    public function testProcessorsShipConfigGated(): void
    {
        $processors = $this->config['processors'] ?? null;

        self::assertIsArray($processors);
        self::assertTrue($processors['request_id'] ?? null);
        self::assertTrue($processors['user_id'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function handlers(): array
    {
        $handlers = $this->config['handlers'];
        self::assertIsArray($handlers);

        /** @var array<string, mixed> $handlers */
        return $handlers;
    }

    /**
     * @return array<string, mixed>
     */
    private function handler(string $name): array
    {
        $handler = $this->handlers()[$name] ?? null;
        self::assertIsArray($handler, "the shipped config must define the {$name} handler");

        /** @var array<string, mixed> $handler */
        return $handler;
    }
}
