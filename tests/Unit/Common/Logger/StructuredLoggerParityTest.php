<?php

/**
 * Phlix hub test: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Logger;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Phlix\Hub\Common\Logger\StructuredLogger;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Pins for the S-hub-once-06 server-parity surface on {@see StructuredLogger}:
 * every routed handler wrapped in WhatFailureGroupHandler (a captured write
 * failure degrades instead of throwing, siblings still land), the
 * HUB_LOG_LEVEL floor reaching the hub/relay/audit channels, the config-gated
 * request_id/user_id processors, and the one-time error_log warnings on
 * unknown handler-type/level fallbacks.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Logger
 */
final class StructuredLoggerParityTest extends TestCase
{
    private string $dir;

    /** @var string|false */
    private string|false $savedLevelEnv;

    /** @var array<array-key, mixed>|null */
    private ?array $savedSession;

    private string|false $savedRequestHeader;

    private string|false $savedErrorLogIni;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_hub_parity_' . uniqid('', true);
        self::assertTrue(mkdir($this->dir, 0o777, true));

        $this->savedLevelEnv = getenv('HUB_LOG_LEVEL');
        putenv('HUB_LOG_LEVEL');

        $this->savedSession = $_SESSION ?? null;
        unset($_SESSION);

        $headerRaw = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        $this->savedRequestHeader = is_string($headerRaw) ? $headerRaw : false;
        unset($_SERVER['HTTP_X_REQUEST_ID']);

        $this->savedErrorLogIni = ini_get('error_log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->savedLevelEnv === false || $this->savedLevelEnv === '') {
            putenv('HUB_LOG_LEVEL');
        } else {
            putenv('HUB_LOG_LEVEL=' . $this->savedLevelEnv);
        }

        if ($this->savedSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->savedSession;
        }

        if ($this->savedRequestHeader === false) {
            unset($_SERVER['HTTP_X_REQUEST_ID']);
        } else {
            $_SERVER['HTTP_X_REQUEST_ID'] = $this->savedRequestHeader;
        }

        if ($this->savedErrorLogIni !== false) {
            ini_set('error_log', $this->savedErrorLogIni);
        }

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testEveryRoutedHandlerIsWrappedInWhatFailureGroupHandler(): void
    {
        $config = [
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->dir . '/app.log', 'level' => 'debug'],
                'errors' => ['type' => 'stream', 'path' => $this->dir . '/error.log', 'level' => 'error'],
                'hubonly' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/hub.log',
                    'level' => 'debug',
                    'channels' => ['hub'],
                ],
            ],
        ];

        $monolog = $this->innerMonolog(new StructuredLogger('application', $config));

        $handlers = $monolog->getHandlers();
        // The mis-gated handler is skipped before wrapping; the two routed
        // ones are both wrapped.
        self::assertCount(2, $handlers);
        foreach ($handlers as $handler) {
            self::assertInstanceOf(WhatFailureGroupHandler::class, $handler);
        }
    }

    public function testHandlerWriteFailureDegradesInsteadOfThrowing(): void
    {
        $appPath = $this->dir . '/app.log';
        $errorPath = $this->dir . '/error.log';

        $config = [
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $appPath, 'level' => 'debug'],
                'errors' => ['type' => 'stream', 'path' => $errorPath, 'level' => 'error'],
            ],
        ];

        $logger = new StructuredLogger('application', $config);
        $monolog = $this->innerMonolog($logger);

        // Swap the app sink's inner handler for one that throws exactly the
        // message Monolog's StreamHandler throws when a stray diagnostic is
        // captured during its fwrite window (the PHP 8.5 + Swoole hazard).
        $throwing = new class implements HandlerInterface {
            #[\Override]
            public function isHandling(LogRecord $record): bool
            {
                return true;
            }

            #[\Override]
            public function handle(LogRecord $record): bool
            {
                throw new RuntimeException('Writing to the log file failed: E_DEPRECATED from an unrelated coroutine');
            }

            /**
             * @param array<LogRecord> $records
             */
            #[\Override]
            public function handleBatch(array $records): void
            {
                throw new RuntimeException('Writing to the log file failed in batch');
            }

            #[\Override]
            public function close(): void
            {
            }
        };

        $replaced = false;
        foreach ($monolog->getHandlers() as $handler) {
            $inner = (new ReflectionProperty(WhatFailureGroupHandler::class, 'handlers'))->getValue($handler);
            if (
                is_array($inner)
                && count($inner) === 1
                && $inner[0] instanceof StreamHandler
                && $inner[0]->getUrl() === $appPath
            ) {
                (new ReflectionProperty(WhatFailureGroupHandler::class, 'handlers'))->setValue($handler, [$throwing]);
                $replaced = true;
                break;
            }
        }
        self::assertTrue($replaced, 'the app sink must be the wrapped StreamHandler under test');

        $logger->error('resilience-marker');

        // If the wrap were absent this line would be unreachable: the inner
        // throw escapes and PHPUnit errors the test. Reaching it with the app
        // sink still unwritten proves the failure was swallowed in place; the
        // sibling-sink half of the hazard lives in the next test.
        self::assertFileDoesNotExist($appPath, 'the throwing sink wrote nothing while its exception was swallowed');
    }

    public function testSiblingSinkStillWritesWhenAnotherSinkThrows(): void
    {
        $appPath = $this->dir . '/app.log';
        $errorPath = $this->dir . '/error.log';

        $config = [
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $appPath, 'level' => 'debug'],
                'errors' => ['type' => 'stream', 'path' => $errorPath, 'level' => 'error'],
            ],
        ];

        $logger = new StructuredLogger('application', $config);
        $monolog = $this->innerMonolog($logger);

        $throwing = new class implements HandlerInterface {
            #[\Override]
            public function isHandling(LogRecord $record): bool
            {
                return true;
            }

            #[\Override]
            public function handle(LogRecord $record): bool
            {
                throw new RuntimeException('Writing to the log file failed: E_DEPRECATED from an unrelated coroutine');
            }

            /**
             * @param array<LogRecord> $records
             */
            #[\Override]
            public function handleBatch(array $records): void
            {
                throw new RuntimeException('Writing to the log file failed in batch');
            }

            #[\Override]
            public function close(): void
            {
            }
        };

        foreach ($monolog->getHandlers() as $handler) {
            $inner = (new ReflectionProperty(WhatFailureGroupHandler::class, 'handlers'))->getValue($handler);
            if (
                is_array($inner)
                && count($inner) === 1
                && $inner[0] instanceof StreamHandler
                && $inner[0]->getUrl() === $appPath
            ) {
                (new ReflectionProperty(WhatFailureGroupHandler::class, 'handlers'))->setValue($handler, [$throwing]);
                break;
            }
        }

        $logger->error('sibling-marker');
        clearstatcache();

        self::assertStringContainsString('sibling-marker', (string) file_get_contents($errorPath));
        self::assertFileDoesNotExist($appPath);
    }

    public function testHubLogLevelFloorReachesHubRelayAndAuditChannels(): void
    {
        putenv('HUB_LOG_LEVEL=warning');

        $config = [
            'handlers' => [
                'hub' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/hub.log',
                    'level' => 'info',
                    'channels' => ['hub'],
                ],
                'relay' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/relay.log',
                    'level' => 'info',
                    'channels' => ['relay'],
                ],
                'audit' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/audit.log',
                    'level' => 'info',
                    'channels' => ['audit'],
                ],
            ],
        ];

        foreach (['hub', 'relay', 'audit'] as $channel) {
            $logger = new StructuredLogger($channel, $config);
            $logger->info($channel . '-quiet');
            $logger->warning($channel . '-loud');
        }
        clearstatcache();

        foreach (['hub', 'relay', 'audit'] as $channel) {
            $contents = (string) file_get_contents($this->dir . '/' . $channel . '.log');
            self::assertStringContainsString(
                $channel . '-loud',
                $contents,
                $channel . ' sink missed the warning',
            );
            self::assertStringNotContainsString(
                $channel . '-quiet',
                $contents,
                $channel . ' sink leaked info under the floor',
            );
        }
    }

    public function testConfigLevelsStandWhenTheFloorKnobIsUnset(): void
    {
        $config = [
            'handlers' => [
                'audit' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/audit.log',
                    'level' => 'info',
                    'channels' => ['audit'],
                ],
            ],
        ];

        (new StructuredLogger('audit', $config))->info('floor-off-info');
        clearstatcache();

        self::assertStringContainsString('floor-off-info', (string) file_get_contents($this->dir . '/audit.log'));
    }

    public function testRequestIdProcessorIsConfigGatedAndHonoursTheHeader(): void
    {
        $_SERVER['HTTP_X_REQUEST_ID'] = 'trace-123';

        $config = [
            'processors' => ['request_id' => true],
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->dir . '/app.log', 'level' => 'debug'],
            ],
        ];

        (new StructuredLogger('application', $config))->info('stamp-me');
        clearstatcache();

        $contents = (string) file_get_contents($this->dir . '/app.log');
        self::assertStringContainsString('"request_id":"trace-123"', $contents);

        unset($_SERVER['HTTP_X_REQUEST_ID']);

        $freshConfig = [
            'processors' => ['request_id' => true],
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->dir . '/fresh.log', 'level' => 'debug'],
            ],
        ];
        (new StructuredLogger('application', $freshConfig))->info('stamp-fallback');
        clearstatcache();

        $freshContents = (string) file_get_contents($this->dir . '/fresh.log');
        self::assertMatchesRegularExpression('/"request_id":"req-[0-9a-f]+"/', $freshContents);
    }

    public function testProcessorsAreAbsentWhenTheGateIsClosed(): void
    {
        $config = [
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->dir . '/app.log', 'level' => 'debug'],
            ],
        ];

        (new StructuredLogger('application', $config))->info('unstamp-me');
        clearstatcache();

        $contents = (string) file_get_contents($this->dir . '/app.log');
        self::assertStringNotContainsString('request_id', $contents);
        self::assertStringNotContainsString('user_id', $contents);
    }

    public function testUserIdProcessorIsConfigGatedAndHonoursTheSession(): void
    {
        $_SESSION = ['user_id' => 7];

        $config = [
            'processors' => ['user_id' => true],
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->dir . '/app.log', 'level' => 'debug'],
            ],
        ];

        (new StructuredLogger('application', $config))->info('who-me');
        clearstatcache();

        self::assertStringContainsString('"user_id":"7"', (string) file_get_contents($this->dir . '/app.log'));

        unset($_SESSION['user_id']);

        $noSession = [
            'processors' => ['user_id' => true],
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->dir . '/anon.log', 'level' => 'debug'],
            ],
        ];
        (new StructuredLogger('application', $noSession))->info('anon-me');
        clearstatcache();

        self::assertStringContainsString('"user_id":null', (string) file_get_contents($this->dir . '/anon.log'));
    }

    public function testUnknownHandlerTypeWarnsOncePerDistinctValue(): void
    {
        $errorLogFile = $this->dir . '/php-error.log';
        self::assertNotFalse(ini_set('error_log', $errorLogFile));

        $mkConfig = fn (string $type): array => [
            'handlers' => ['odd' => ['type' => $type, 'path' => $this->dir . '/never.log', 'level' => 'debug']],
        ];

        new StructuredLogger('application', $mkConfig('carrier-pigeon'));
        new StructuredLogger('hub', $mkConfig('carrier-pigeon'));
        new StructuredLogger('relay', $mkConfig('smoke-signal'));
        clearstatcache();

        $contents = (string) file_get_contents($errorLogFile);
        self::assertSame(
            1,
            substr_count($contents, 'unknown handler type "carrier-pigeon"'),
            'the first distinct fallback must warn exactly once',
        );
        self::assertSame(1, substr_count($contents, 'unknown handler type "smoke-signal"'));
    }

    public function testUnrecognisedLevelWarnsOnceAndFallsBackToInfo(): void
    {
        $errorLogFile = $this->dir . '/php-error2.log';
        self::assertNotFalse(ini_set('error_log', $errorLogFile));

        $config = [
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->dir . '/app.log', 'level' => 'howdy-pardner'],
            ],
        ];

        $logger = new StructuredLogger('application', $config);
        new StructuredLogger('hub', $config);
        $logger->info('fallback-lands');
        $logger->debug('below-fallback');
        clearstatcache();

        $warningLog = (string) file_get_contents($errorLogFile);
        self::assertSame(1, substr_count($warningLog, 'unrecognised log level "howdy-pardner"'));

        $contents = (string) file_get_contents($this->dir . '/app.log');
        self::assertStringContainsString('fallback-lands', $contents);
        self::assertStringNotContainsString('below-fallback', $contents);
    }

    private function innerMonolog(StructuredLogger $logger): Logger
    {
        $monolog = (new ReflectionProperty(StructuredLogger::class, 'logger'))->getValue($logger);
        self::assertInstanceOf(Logger::class, $monolog);

        return $monolog;
    }
}
