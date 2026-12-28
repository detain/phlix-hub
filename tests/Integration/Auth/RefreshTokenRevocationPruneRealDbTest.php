<?php

/**
 * Phlix hub component: Auth tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use Phlix\Hub\Auth\RefreshTokenRevocationService;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

use function is_string;
use function time;

/**
 * The revoked-jti self-prune law proven against REAL MySQL
 * (phlix-hub-identity-032). The unit twin
 * {@see \Phlix\Hub\Tests\Unit\Auth\RefreshTokenRevocationServiceTest} models
 * the table on a fake and pins the SQL SHAPE of the sweep; this file is the
 * semantic proof on the real InnoDB and the real clock of what
 * {@see RefreshTokenRevocationService::revoke()} does before it writes:
 *
 *  - a row whose own token expired PAST the 86400-second prune grace is
 *    deleted by the self-prune fired from a real revoke() call (the two-phase
 *    KeySweeper, keyed on this table's natural PK `jti` — SH-053);
 *  - a row that expired INSIDE the grace window survives — the grace is real,
 *    not decorative (the same boundary law TokenPruneRealDbTest proves for the
 *    relay/MCP stores);
 *  - unexpired rows survive, and the freshly revoked jti lands and answers
 *    through {@see RefreshTokenRevocationService::isRevoked()} on the real
 *    clock;
 *  - the second real revoke converges to a clean zero — the tail already
 *    collected does not re-collect, and live rows are never re-touched;
 *  - the identity-028 null arm is proven against the REAL vendored driver,
 *    not the fake: re-revoke of an expired-but-unpruned jti answers false
 *    (zero-row INSERT IGNORE returns null; isRevoked()'s expiry cutoff judges
 *    the dead lineage), while re-revoke of a live jti answers true through
 *    that same null arm — both leaving exactly one row behind.
 *
 * Deliberately NOT asserted: whether the sweep's phase-1 SELECT uses
 * `idx_auth_revoked_refresh_expires_at` — at these row counts a full scan is
 * legitimate (TokenPruneRealDbTest law).
 *
 * Gated on `HUB_TEST_DB_*` environment variables; the suite runs through the
 * shared harness, which owns the scratch schema (RealDatabaseTestCase).
 *
 * @package Phlix\Hub\Tests\Integration\Auth
 */
#[Group('integration')]
final class RefreshTokenRevocationPruneRealDbTest extends RealDatabaseTestCase
{
    private const USER_ID = '11111111-2222-4333-8444-dddddddddddd';

    /** Expired 2 days and 10 s ago — past the 86400 s grace: must die. */
    private const PAST_GRACE_JTI = 'shi25-00-past-grace';

    /** Expired 12 h ago — INSIDE the grace: must survive. */
    private const IN_GRACE_JTI = 'shi25-01-in-grace';

    /** Still live (+1 h): must survive. */
    private const LIVE_JTI = 'shi25-02-live';

    /** Presented by the first real revoke() — the self-prune trigger row. */
    private const NEW_JTI = 'shi25-03-revoke';

    /** Presented by the second real revoke() — the convergence trigger row. */
    private const SECOND_JTI = 'shi25-04-second';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // hub-identity-026: the registry prune is latched per PROCESS, so each
        // case here must start from an unclaimed window — otherwise the first
        // test's revoke would latch every later sweep assertion.
        RefreshTokenRevocationService::resetPruneLatchForTests();
    }

    public function testRefreshRevocationPruneRunsOnARealRevokeCallAndSparesTheInGraceRows(): void
    {
        $this->insertRevokedRow(self::PAST_GRACE_JTI, -2 * 86400 - 10);
        $this->insertRevokedRow(self::IN_GRACE_JTI, -12 * 3600);
        $this->insertRevokedRow(self::LIVE_JTI, 3600);

        $service = new RefreshTokenRevocationService($this->db);

        self::assertTrue(
            $service->revoke(self::NEW_JTI, self::USER_ID, time() + 7200),
            'a first revoke of a live jti is a one-row INSERT — the driver answers numerically',
        );
        self::assertSame(
            [self::IN_GRACE_JTI, self::LIVE_JTI, self::NEW_JTI],
            $this->remainingJtis(),
            'the revoke-path self-prune collected exactly the past-grace row',
        );
        self::assertTrue(
            $service->isRevoked(self::NEW_JTI),
            'the registry answers the just-revoked live jti through the real-clock cutoff',
        );
    }

    public function testRefreshRevocationPruneConvergesToACleanZeroOnTheSecondRevoke(): void
    {
        $this->insertRevokedRow(self::PAST_GRACE_JTI, -2 * 86400 - 10);
        $this->insertRevokedRow(self::IN_GRACE_JTI, -12 * 3600);
        $this->insertRevokedRow(self::LIVE_JTI, 3600);

        $service = new RefreshTokenRevocationService($this->db);

        self::assertTrue($service->revoke(self::NEW_JTI, self::USER_ID, time() + 7200));
        self::assertSame([self::IN_GRACE_JTI, self::LIVE_JTI, self::NEW_JTI], $this->remainingJtis());

        // Second real revoke: the prune tail is already collected — a clean
        // zero that must not disturb any surviving row, and the new jti lands.
        self::assertTrue($service->revoke(self::SECOND_JTI, self::USER_ID, time() + 7200));
        self::assertSame(
            [self::IN_GRACE_JTI, self::LIVE_JTI, self::NEW_JTI, self::SECOND_JTI],
            $this->remainingJtis(),
            'the second self-prune is a no-op: grace rows and live rows stay untouched',
        );
    }

    public function testRefreshRevocationPruneAnswersFalseForAnExpiredUnprunedRevokeThroughTheRealNullArm(): void
    {
        // identity-028 on the real driver: the seeded row is expired but
        // inside the prune grace, so the sweep leaves it, the INSERT IGNORE
        // collides with the real PRIMARY KEY and returns the driver's null,
        // and isRevoked()'s `expires_at > NOW()` cutoff pronounces the dead
        // lineage false. The mock models this; here it is witnessed.
        $this->insertRevokedRow(self::IN_GRACE_JTI, -12 * 3600);

        $service = new RefreshTokenRevocationService($this->db);

        self::assertFalse(
            $service->revoke(self::IN_GRACE_JTI, self::USER_ID, time() - 12 * 3600),
            'a dead lineage cannot be killed twice — the null arm answers through the expiry cutoff',
        );
        self::assertSame(
            [self::IN_GRACE_JTI],
            $this->remainingJtis(),
            'the in-grace row survives both the sweep and the ignored duplicate insert',
        );
        self::assertFalse($service->isRevoked(self::IN_GRACE_JTI), 'the cutoff keeps isRevoked honest between prunes');
    }

    public function testRefreshRevocationPruneAnswersTrueForALiveDuplicateThroughTheRealNullArm(): void
    {
        // The positive parity arm: re-logout of a still-live jti walks the
        // same zero-row INSERT IGNORE null path, but the row sits above the
        // expiry cutoff, so the registry vouches and revoke() returns true.
        $service = new RefreshTokenRevocationService($this->db);

        self::assertTrue($service->revoke(self::NEW_JTI, self::USER_ID, time() + 7200));
        self::assertTrue(
            $service->revoke(self::NEW_JTI, self::USER_ID, time() + 7200),
            're-logout of a live jti is still revoked — the null arm falls back to a live isRevoked row',
        );
        self::assertSame([self::NEW_JTI], $this->remainingJtis(), 'the IGNORE kept exactly one registry row');
    }

    private function insertRevokedRow(string $jti, int $expiresOffsetSeconds): void
    {
        // Seeded directly (bypassing revoke's own pre-prune) on the DATABASE
        // clock — the same NOW() ± INTERVAL idiom TokenPruneRealDbTest uses,
        // so the sweep predicate and the fixtures share one time source.
        $this->db->query(
            'INSERT INTO auth_revoked_refresh_tokens (jti, user_id, expires_at)'
                . ' VALUES (:jti, :uid, NOW() + INTERVAL :exp SECOND)',
            [
                'jti' => $jti,
                'uid' => self::USER_ID,
                'exp' => $expiresOffsetSeconds,
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function remainingJtis(): array
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT jti FROM auth_revoked_refresh_tokens ORDER BY jti');

        $ids = [];
        foreach (Narrow::rows($rows) as $row) {
            $jti = $row['jti'] ?? null;
            if (!is_string($jti)) {
                throw new \RuntimeException('registry jti column must be a string, got: ' . gettype($jti));
            }
            $ids[] = $jti;
        }

        return $ids;
    }
}
