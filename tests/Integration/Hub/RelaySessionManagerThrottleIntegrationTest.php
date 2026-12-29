<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Real-MySQL round-trip for the DURABLE per-user relay THROTTLE (S42 review fix,
 * migration 043 `relay_user_settings`).
 *
 * Proves {@see RelaySessionManager::setUserThrottle()} /
 * {@see RelaySessionManager::getUserThrottleBps()} persist and read the throttle
 * from the per-user `relay_user_settings` store keyed by `user_id` ALONE — NOT
 * the period-scoped `relay_user_quotas` rollup (the source of the "throttle
 * silently reverts to 3 Mbps on the 1st of the month" bug). Skipped automatically
 * when the `HUB_TEST_DB_*` env vars are not set, matching the other integration
 * suites, so it stays green in environments without MySQL.
 *
 * Required env vars: `HUB_TEST_DB_HOST`, `HUB_TEST_DB_PORT`, `HUB_TEST_DB_USER`,
 * `HUB_TEST_DB_PASSWORD`, `HUB_TEST_DB_NAME`. The named database **must already
 * exist** and the user must have full privileges on it — every table is emptied
 * at setUp().
 *
 * S185: the connect / skip-gate / schema / data-reset boilerplate moved to
 * {@see RealDatabaseTestCase}, which builds the real schema (including migration
 * 043 `relay_user_settings`) once per process and empties every table before and
 * after each test instead of re-applying all 29 migrations twice over.
 *
 * @package Phlix\Hub\Tests\Integration\Hub
 *
 */
#[Group('integration')]
final class RelaySessionManagerThrottleIntegrationTest extends RealDatabaseTestCase
{
    private RelaySessionManager $manager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $logger = $this->createMock(StructuredLogger::class);
        $this->manager = new RelaySessionManager($this->db, $logger);
    }

    public function testThrottleRoundTripsThroughDurableStore(): void
    {
        // A concrete cap persists and reads back verbatim.
        $this->manager->setUserThrottle('u-rt', 50_000_000);
        self::assertSame(50_000_000, $this->manager->getUserThrottleBps('u-rt'));

        // 0 = Unlimited is stored and returned verbatim (NOT coerced to default).
        $this->manager->setUserThrottle('u-unl', 0);
        self::assertSame(0, $this->manager->getUserThrottleBps('u-unl'));

        // An unconfigured user (no durable row) falls back to the 3 Mbps default.
        self::assertSame(
            RelaySessionManager::DEFAULT_THROTTLE_BPS,
            $this->manager->getUserThrottleBps('u-unknown'),
        );
        self::assertSame(3_000_000, RelaySessionManager::DEFAULT_THROTTLE_BPS);

        // The upsert overwrites in place (keyed by user_id alone), so re-setting a
        // user's throttle — including to Unlimited — updates the single durable row.
        $this->manager->setUserThrottle('u-rt', 0);
        self::assertSame(0, $this->manager->getUserThrottleBps('u-rt'));
        self::assertSame(1, $this->settingsRowCount('u-rt'), 'the upsert must keep exactly one row');
    }

    /**
     * hub-tunnel-049 (S-tunnel-032): the period-scoped rollup's dead
     * `throttle_bps` column (042) is dropped by migration 072 — the old, buggy
     * throttle home no longer exists in the schema at all, so the durable
     * `relay_user_settings` store is the ONLY place a throttle can live. This
     * replaces the earlier proof (seed the rollup, show the read ignores it):
     * with the column gone, the "seed the rollup" leg is physically impossible
     * and ignoring it is structural.
     */
    public function testRollupThrottleColumnIsGoneAndDurableStoreIsSoleHome(): void
    {
        self::assertFalse(
            $this->rollupThrottleColumnPresent(),
            'relay_user_quotas.throttle_bps must NOT survive the chain (migration 072 retires it)',
        );

        // The durable store round-trips normally against the post-072 schema:
        // default for an unconfigured user, exact value once set.
        self::assertSame(
            RelaySessionManager::DEFAULT_THROTTLE_BPS,
            $this->manager->getUserThrottleBps('u-sole-home'),
        );
        $this->manager->setUserThrottle('u-sole-home', 50_000_000);
        self::assertSame(50_000_000, $this->manager->getUserThrottleBps('u-sole-home'));
    }

    private function rollupThrottleColumnPresent(): bool
    {
        $rows = $this->db->query(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :tbl AND COLUMN_NAME = :col',
            [
                'schema' => self::testDatabaseName(),
                'tbl' => 'relay_user_quotas',
                'col' => 'throttle_bps',
            ],
        );

        return is_array($rows) && $rows !== [];
    }

    private function settingsRowCount(string $userId): int
    {
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM relay_user_settings WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
        if (!is_array($rows) || $rows === []) {
            return 0;
        }
        $row = $rows[0];
        return is_array($row) && is_numeric($row['c'] ?? null) ? (int) $row['c'] : 0;
    }
}
