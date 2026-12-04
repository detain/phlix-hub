<?php

/**
 * Phlix hub component: Hub tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\ServerReaper;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Window-policy tests for the closed-relay-session retention prune
 * (S-hub-edge-29): the manager is the clamp point for the owner knob
 * (config/server.php['relay_session_retention_days'], env
 * HUB_RELAY_SESSION_RETENTION_DAYS), mirroring ServerReaper's retention
 * posture — raw dials arrive from the config seam, non-positive values
 * resolve to the documented keep-90-days default and oversized ones clamp to
 * ServerReaper::RETENTION_DAYS_CAP (either way with a boot-time warning),
 * and the prune SELECT can never see a window ≤ 0.
 *
 * The SQL mechanics themselves (two-phase keyed delete, batch bound, index
 * ride) are pinned by RelaySessionManagerTest and
 * RelaySessionsClosedAtIndexRealDbTest; this file pins ONLY the window
 * resolution order: explicit call arg > instance (config) window > shipped
 * default, with the shared ServerReaper::normalizeRetentionDays belt across
 * every path.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class RelaySessionRetentionWindowTest extends TestCase
{
    /**
     * Recording fake: captures the prune SELECT's params, no-op everything
     * else (empty batch → the keyed DELETE is never issued).
     *
     * @param list<array{sql: string, params: mixed}> $calls
     */
    private function fakeDb(array &$calls): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$calls) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'SELECT id FROM relay_sessions')) {
                    return [];
                }
                return 0;
            },
        );

        return $db;
    }

    /**
     * @param list<array{sql: string, params: mixed}> $calls
     *
     * @return array<string, mixed>
     */
    private function pruneParams(array $calls): array
    {
        foreach ($calls as $call) {
            if (str_contains($call['sql'], 'SELECT id FROM relay_sessions')) {
                /** @var array<string, mixed> $params */
                $params = $call['params'];

                return $params;
            }
        }

        $this->fail('no retention prune SELECT was issued');
    }

    public function testShippedDefaultIsKeepNinetyDays(): void
    {
        // The owner-row re-ground (S-hub-edge-29): 7 (heartbeat mirror) → 90
        // (conservative keep). Pinning the literal so a silent constant move
        // without a knob story goes red.
        self::assertSame(90, RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS);

        $calls = [];
        $manager = new RelaySessionManager(
            $this->fakeDb($calls),
            $this->createMock(StructuredLogger::class),
        );
        $manager->reapStaleSessions();

        self::assertSame(['retention' => 90], $this->pruneParams($calls));
    }

    public function testConfiguredWindowThreadsToPruneSelect(): void
    {
        $calls = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->never())->method('warning');

        $manager = new RelaySessionManager($this->fakeDb($calls), $logger, 45);
        $manager->reapStaleSessions();

        self::assertSame(['retention' => 45], $this->pruneParams($calls));
    }

    public function testConstructorRejectsZeroWindowWithWarning(): void
    {
        // HUB_RELAY_SESSION_RETENTION_DAYS=0 forwards raw (config is a pure
        // seam); the consumer clamps to the default and says so at boot.
        $calls = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())->method('warning')
            ->with(
                'Relay: rejected relay-session retention window, falling back to default',
                $this->callback(
                    static fn (array $context): bool => $context['provided_days'] === 0
                        && $context['effective_days'] === 90
                        && $context['reason'] === 'retention window must be between 1 and '
                            . ServerReaper::RETENTION_DAYS_CAP . ' days',
                ),
            );

        $manager = new RelaySessionManager($this->fakeDb($calls), $logger, 0);
        $manager->reapStaleSessions();

        // The prune never sees the rejected 0 — the default is in effect.
        self::assertSame(['retention' => 90], $this->pruneParams($calls));
    }

    public function testConstructorRejectsNegativeWindow(): void
    {
        $calls = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())->method('warning');

        $manager = new RelaySessionManager($this->fakeDb($calls), $logger, -5);
        $manager->reapStaleSessions();

        self::assertSame(['retention' => 90], $this->pruneParams($calls));
    }

    public function testConstructorCapsOversizedWindow(): void
    {
        // An absurd dial (centuries) is capped, not honored — the same
        // ~100-year ceiling every hub retention window shares.
        $calls = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())->method('warning');

        $manager = new RelaySessionManager($this->fakeDb($calls), $logger, 40000);
        $manager->reapStaleSessions();

        self::assertSame(
            ['retention' => ServerReaper::RETENTION_DAYS_CAP],
            $this->pruneParams($calls),
        );
    }

    public function testExplicitCallArgumentTakesPrecedence(): void
    {
        $calls = [];
        $manager = new RelaySessionManager(
            $this->fakeDb($calls),
            $this->createMock(StructuredLogger::class),
            45,
        );
        $manager->reapStaleSessions(180, 30);

        self::assertSame(['retention' => 30], $this->pruneParams($calls));
    }

    public function testExplicitZeroArgumentIsClampedNotHonored(): void
    {
        // The per-call belt: even a direct reapStaleSessions(180, 0) cannot
        // arm a zero-day mass-delete; it falls back to the documented
        // default window (90), mirroring normalizeRetentionDays semantics
        // (the clamp default is the class constant, by design — same rule
        // ServerReaper applies to its sweeps' callers).
        $calls = [];
        $manager = new RelaySessionManager(
            $this->fakeDb($calls),
            $this->createMock(StructuredLogger::class),
            45,
        );
        $manager->reapStaleSessions(180, 0);

        self::assertSame(['retention' => 90], $this->pruneParams($calls));
    }
}
