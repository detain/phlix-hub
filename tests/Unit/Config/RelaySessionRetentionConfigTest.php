<?php

/**
 * Phlix hub component: Config tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Config;

use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\ServerReaper;
use PHPUnit\Framework\TestCase;

/**
 * Pins the relay-session retention env seam (S-hub-edge-29) against the
 * mass-delete footgun, mirroring AuditRetentionConfigTest for the audit dial:
 * the config layer is a pure FORWARDER — $envInt accepts any numeric,
 * including 0 and negatives — so the safety MUST hold at the consumer. This
 * test walks the real production path end-to-end:
 * env → config/server.php → ServerReaper::normalizeRetentionDays (the shared
 * clamp RelaySessionManager runs the window through), proving env=0 and
 * env=-5 resolve to the documented keep-90-days default while env=1 is
 * honored verbatim and an oversized dial caps at RETENTION_DAYS_CAP.
 *
 * If someone ever "helpfully" clamps inside config/server.php too, the
 * forwarder pins below go red and the duplication gets noticed — the
 * single clamp point is deliberate (config files stay autoload-free).
 */
final class RelaySessionRetentionConfigTest extends TestCase
{
    private const ENV = 'HUB_RELAY_SESSION_RETENTION_DAYS';

    /** @var string|false */
    private string|false $saved;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->saved = getenv(self::ENV);
        putenv(self::ENV);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->saved === false) {
            putenv(self::ENV);
        } else {
            putenv(self::ENV . '=' . $this->saved);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function serverConfig(): array
    {
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/../../../config/server.php';

        return $config;
    }

    public function testEnvUnsetDefaultsToKeep90(): void
    {
        $config = $this->serverConfig();

        $this->assertSame(90, $config['relay_session_retention_days']);
        $this->assertSame(
            RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
            $config['relay_session_retention_days'],
        );
    }

    public function testZeroEnvForwardsZeroButNormalizesToDefault(): void
    {
        putenv(self::ENV . '=0');
        $config = $this->serverConfig();

        // Boundary truth: config forwards the raw dial (0), unchanged.
        $this->assertSame(0, $config['relay_session_retention_days']);
        // Consumer truth: the clamp turns it into the safe default, NOT a
        // zero-day cutoff that would prune closed relay_sessions 1000 rows
        // per tick down to nothing.
        $this->assertSame(
            90,
            ServerReaper::normalizeRetentionDays(
                $config['relay_session_retention_days'],
                RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
            ),
        );
    }

    public function testNegativeEnvNormalizesToDefault(): void
    {
        putenv(self::ENV . '=-5');
        $config = $this->serverConfig();

        $this->assertSame(-5, $config['relay_session_retention_days']);
        $this->assertSame(
            90,
            ServerReaper::normalizeRetentionDays(
                $config['relay_session_retention_days'],
                RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
            ),
        );
    }

    public function testPositiveEnvIsHonoredEndToEnd(): void
    {
        putenv(self::ENV . '=1');
        $config = $this->serverConfig();

        $this->assertSame(
            1,
            ServerReaper::normalizeRetentionDays(
                $config['relay_session_retention_days'],
                RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
            ),
        );
    }

    public function testOversizedEnvCapsAtSharedCeiling(): void
    {
        putenv(self::ENV . '=40000');
        $config = $this->serverConfig();

        $this->assertSame(
            ServerReaper::RETENTION_DAYS_CAP,
            ServerReaper::normalizeRetentionDays(
                $config['relay_session_retention_days'],
                RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS,
            ),
        );
    }
}
