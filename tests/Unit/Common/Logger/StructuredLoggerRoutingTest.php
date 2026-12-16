<?php

/**
 * Phlix hub test: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Logger;

use Phlix\Hub\Common\Logger\StructuredLogger;
use PHPUnit\Framework\TestCase;

/**
 * Pins for the per-handler `channels` routing gate (server-twin feature,
 * S-hub-once-06): an audit record reaches ONLY the audit and error sinks,
 * dedicated subsystem channels keep landing in the general file too, a
 * mis-scoped gate suppresses the handler, and a missing gate preserves the
 * historical "every channel" behaviour.
 *
 * All sinks are plain `stream` handlers on temp paths (StreamHandler creates
 * the file lazily on its first written record), so file presence is exactly
 * the routing decision. Shipped size_rotating bounds are pinned separately
 * by {@see LoggerConfigPolicyTest}.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Logger
 */
final class StructuredLoggerRoutingTest extends TestCase
{
    private string $dir;

    /** @var string|false */
    private string|false $savedLevelEnv;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_hub_route_' . uniqid('', true);
        self::assertTrue(mkdir($this->dir, 0o777, true));

        // The HUB_LOG_LEVEL floor is exercised in StructuredLoggerParityTest;
        // routing pins need the CONFIG levels untouched, so clear the knob.
        $this->savedLevelEnv = getenv('HUB_LOG_LEVEL');
        putenv('HUB_LOG_LEVEL');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->savedLevelEnv === false || $this->savedLevelEnv === '') {
            putenv('HUB_LOG_LEVEL');
        } else {
            putenv('HUB_LOG_LEVEL=' . $this->savedLevelEnv);
        }

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testAuditInfoReachesOnlyTheAuditSink(): void
    {
        $this->routedLogger('audit')->info('audit-info-marker');
        $this->quiesce();

        self::assertStringContainsString('audit-info-marker', $this->contents('audit.log'));
        self::assertFalse($this->written('app.log'));
        self::assertFalse($this->written('hub.log'));
        self::assertFalse($this->written('relay.log'));
        // Level floor: error.log only ever takes error+, so info never lands.
        self::assertFalse($this->written('error.log'));
    }

    public function testAuditErrorReachesAuditAndErrorSinksOnly(): void
    {
        $this->routedLogger('audit')->error('audit-error-marker');
        $this->quiesce();

        self::assertStringContainsString('audit-error-marker', $this->contents('audit.log'));
        self::assertStringContainsString('audit-error-marker', $this->contents('error.log'));
        self::assertFalse($this->written('app.log'));
        self::assertFalse($this->written('hub.log'));
        self::assertFalse($this->written('relay.log'));
    }

    public function testHubChannelWritesItsDedicatedFileAndTheGeneralOne(): void
    {
        $this->routedLogger('hub')->info('hub-marker');
        $this->quiesce();

        self::assertStringContainsString('hub-marker', $this->contents('hub.log'));
        self::assertStringContainsString('hub-marker', $this->contents('app.log'));
        self::assertFalse($this->written('relay.log'));
        self::assertFalse($this->written('audit.log'));
    }

    public function testRelayChannelWritesItsDedicatedFileAndTheGeneralOne(): void
    {
        $this->routedLogger('relay')->info('relay-marker');
        $this->quiesce();

        self::assertStringContainsString('relay-marker', $this->contents('relay.log'));
        self::assertStringContainsString('relay-marker', $this->contents('app.log'));
        self::assertFalse($this->written('hub.log'));
        self::assertFalse($this->written('audit.log'));
    }

    public function testApplicationChannelWritesOnlyTheGeneralSink(): void
    {
        $this->routedLogger('application')->info('app-marker');
        $this->quiesce();

        self::assertStringContainsString('app-marker', $this->contents('app.log'));
        self::assertFalse($this->written('hub.log'));
        self::assertFalse($this->written('relay.log'));
        self::assertFalse($this->written('audit.log'));
        self::assertFalse($this->written('error.log'));
    }

    public function testOperationalErrorAlsoLandsInTheErrorSink(): void
    {
        $this->routedLogger('application')->error('op-error-marker');
        $this->quiesce();

        self::assertStringContainsString('op-error-marker', $this->contents('app.log'));
        self::assertStringContainsString('op-error-marker', $this->contents('error.log'));
    }

    public function testMisScopedGateSuppressesTheHandlerEntirely(): void
    {
        $config = [
            'handlers' => [
                'hubonly' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/hub.log',
                    'level' => 'debug',
                    'channels' => ['hub'],
                ],
            ],
        ];

        (new StructuredLogger('application', $config))->info('nowhere-marker');
        $this->quiesce();

        self::assertFalse($this->written('hub.log'));
        self::assertCount(0, glob($this->dir . '/*') ?: []);
    }

    public function testAbsentGateKeepsTheHistoricalEveryChannelBehaviour(): void
    {
        $config = [
            'handlers' => [
                'general' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/app.log',
                    'level' => 'debug',
                ],
            ],
        ];

        foreach (['application', 'hub', 'audit'] as $channel) {
            (new StructuredLogger($channel, $config))->info($channel . '-marker');
        }
        $this->quiesce();

        $contents = $this->contents('app.log');
        self::assertStringContainsString('application-marker', $contents);
        self::assertStringContainsString('hub-marker', $contents);
        self::assertStringContainsString('audit-marker', $contents);
    }

    /**
     * Shipped routing shape expressed with plain stream sinks: file gated to
     * every operational channel except audit, error untagged at the error
     * floor, hub/relay/audit gated to their own channels.
     */
    private function routedLogger(string $channel): StructuredLogger
    {
        $config = [
            'handlers' => [
                'file' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/app.log',
                    'level' => 'debug',
                    'channels' => ['application', 'http', 'websocket', 'database', 'auth', 'hub', 'relay'],
                ],
                'error' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/error.log',
                    'level' => 'error',
                ],
                'hub' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/hub.log',
                    'level' => 'debug',
                    'channels' => ['hub'],
                ],
                'relay' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/relay.log',
                    'level' => 'debug',
                    'channels' => ['relay'],
                ],
                'audit' => [
                    'type' => 'stream',
                    'path' => $this->dir . '/audit.log',
                    'level' => 'debug',
                    'channels' => ['audit'],
                ],
            ],
        ];

        return new StructuredLogger($channel, $config);
    }

    /**
     * Flush every handler the logger built: the logger is per-test, so the
     * streams die with it — closing via a fresh reflection pass is unnecessary;
     * clearstatcache() alone fixes the size/existence view.
     */
    private function quiesce(): void
    {
        clearstatcache();
    }

    private function written(string $name): bool
    {
        return file_exists($this->dir . '/' . $name);
    }

    private function contents(string $name): string
    {
        $path = $this->dir . '/' . $name;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
