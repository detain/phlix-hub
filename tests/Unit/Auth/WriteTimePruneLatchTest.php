<?php

/**
 * hub-identity-026 — the write-time prune sweeps get a once-per-minute latch.
 *
 * Both auth stores self-prune on their write path: {@see
 * TokenSessionRepository::recordGrant()} sweeps the grants ledger and {@see
 * RefreshTokenRevocationService::revoke()} sweeps the revoked-jti registry
 * before the row that actually carries the security meaning. That posture is
 * deliberate (a write-time prune cannot silently stop firing the way a
 * cadence-owned sweep can) but it priced the sweep per WRITE: every login,
 * every rotation, every logout paid one or two extra bounded SELECTs against a
 * predicate that in steady state matches nothing, on the busiest moments of the
 * auth path, duplicating work the maintenance worker already does on its own
 * 60-second cycle.
 *
 * The cure keeps the semantics and drops the per-write price: a monotonic
 * per-PROCESS latch, one claimed sweep window per minute. This suite pins the
 * acceptance legs against a pinnable clock so nothing sleeps:
 *
 *  1. N mints inside one window run AT MOST ONE sweep (query-recorder count),
 *     and N revokes inside one window likewise;
 *  2. once the window elapses the sweep runs again — the latch throttles, it
 *     does not disable, and the first write after boot always sweeps;
 *  3. the latch is process-wide, not per-instance: two stores share one window
 *     (the container hands out one repository but {@see UserRepository}
 *     builds its own, and the finding counts round-trips per worker);
 *  4. fail-open law survives the latch: a throwing sweep still lets the write
 *     land, still announces on the AUTH channel, and still CONSUMES the window
 *     — a broken sweep must not turn into a per-write retry storm.
 *
 * Phlix hub test: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use Phlix\Hub\Auth\RefreshTokenRevocationService;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

use function array_filter;
use function bin2hex;
use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function ltrim;
use function mkdir;
use function random_bytes;
use function rmdir;
use function str_starts_with;
use function strtoupper;
use function sys_get_temp_dir;
use function trim;
use function unlink;

/**
 * @internal
 */
final class WriteTimePruneLatchTest extends TestCase
{
    /** The window both stores latch to: 60 s expressed in monotonic nanoseconds. */
    private const LATCH_NS = 60_000_000_000;

    /** Where the fake clock starts; only differences of readings are ever consumed. */
    private const CLOCK_START_NS = 1_000_000_000;

    private const USER_ID = 'u-1';

    /**
     * @var list<array{sql: string, params: array<string, mixed>}> Captured queries.
     */
    private array $log = [];

    private int $clockNs = self::CLOCK_START_NS;

    #[\Override]
    protected function setUp(): void
    {
        $this->log     = [];
        $this->clockNs = self::CLOCK_START_NS;

        // Both latches are process-wide statics: start every case from an
        // unclaimed window and a clock this suite drives by hand.
        TokenSessionRepository::resetPruneLatchForTests(fn (): int => $this->clockNs);
        RefreshTokenRevocationService::resetPruneLatchForTests(fn (): int => $this->clockNs);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Never leave a fake clock installed for the rest of the process.
        TokenSessionRepository::resetPruneLatchForTests();
        RefreshTokenRevocationService::resetPruneLatchForTests();
    }

    // ------------------------------------------------------------------
    // Leg 1 + 2: the grants ledger (mint path)
    // ------------------------------------------------------------------

    public function testGrantMintsInsideOneWindowRunASingleSweepAndResweepAfterTheWindow(): void
    {
        $store = new TokenSessionRepository($this->makeGrantsDb());

        for ($i = 0; $i < 10; $i++) {
            $store->recordGrant('jti-' . $i, 'fam-1', 1_800_000_000);
        }

        // One claimed sweep = the ledger's two arms (precise + grandfather),
        // each a phase-1 key SELECT; the empty result means no phase-2 DELETE.
        self::assertSame(2, $this->countSweeps('auth_refresh_grants'), 'ten mints must pay one sweep, not ten');
        self::assertSame(10, $this->countStatements('INSERT INTO auth_refresh_grants'), 'every mint still writes');

        // Still inside the window: the eleventh mint adds a write, no sweep.
        $this->advance(self::LATCH_NS - 1);
        $store->recordGrant('jti-inside', 'fam-1', 1_800_000_000);
        self::assertSame(2, $this->countSweeps('auth_refresh_grants'), 'the window is not elastic');
        self::assertSame(11, $this->countStatements('INSERT INTO auth_refresh_grants'));

        // Past the window: the sweep runs again — throttled, never disabled.
        $this->advance(2);
        $store->recordGrant('jti-after', 'fam-1', 1_800_000_000);
        self::assertSame(4, $this->countSweeps('auth_refresh_grants'), 'the expired window must re-arm the sweep');
        self::assertSame(12, $this->countStatements('INSERT INTO auth_refresh_grants'));
    }

    public function testFirstGrantMintAfterBootAlwaysSweeps(): void
    {
        // The bound the D1a cure promised is "the write path sweeps", and the
        // latch must not hollow it out at steady state: a fresh process's very
        // first mint sweeps before it writes.
        $store = new TokenSessionRepository($this->makeGrantsDb());

        $store->recordGrant('jti-first', 'fam-1', 1_800_000_000);

        self::assertSame(2, $this->countSweeps('auth_refresh_grants'));
        self::assertSame(
            ['SELECT', 'SELECT', 'INSERT'],
            $this->statementKinds(),
            'the sweep must precede the grant write, exactly as before the latch',
        );
    }

    // ------------------------------------------------------------------
    // Leg 1 + 2: the revoked-jti registry (logout path)
    // ------------------------------------------------------------------

    public function testRevokesInsideOneWindowRunASingleSweepAndResweepAfterTheWindow(): void
    {
        $service = new RefreshTokenRevocationService($this->makeRegistryDb());

        for ($i = 0; $i < 10; $i++) {
            self::assertTrue($service->revoke('jti-' . $i, self::USER_ID, 1_800_000_000));
        }

        self::assertSame(1, $this->countSweeps('auth_revoked_refresh_tokens'), 'ten logouts must pay one sweep');
        self::assertSame(
            10,
            $this->countStatements('INSERT IGNORE INTO auth_revoked_refresh_tokens'),
            'every logout still lands its revocation row',
        );

        $this->advance(self::LATCH_NS - 1);
        self::assertTrue($service->revoke('jti-inside', self::USER_ID, 1_800_000_000));
        self::assertSame(1, $this->countSweeps('auth_revoked_refresh_tokens'));

        $this->advance(2);
        self::assertTrue($service->revoke('jti-after', self::USER_ID, 1_800_000_000));
        self::assertSame(2, $this->countSweeps('auth_revoked_refresh_tokens'), 'the expired window re-arms');
    }

    public function testFirstRevokeAfterBootAlwaysSweeps(): void
    {
        $service = new RefreshTokenRevocationService($this->makeRegistryDb());

        self::assertTrue($service->revoke('jti-first', self::USER_ID, 1_800_000_000));

        self::assertSame(
            ['SELECT', 'INSERT'],
            $this->statementKinds(),
            'the registry sweep precedes the revocation write, exactly as before the latch',
        );
    }

    // ------------------------------------------------------------------
    // Leg 3: the latch is process-wide
    // ------------------------------------------------------------------

    public function testTheGrantsLatchIsSharedAcrossInstancesOfTheStore(): void
    {
        // The container hands out one TokenSessionRepository, but UserRepository
        // builds its own for the deletion teardown. The finding counts DB
        // round-trips per worker, so a per-object latch would not cure it.
        $first  = new TokenSessionRepository($this->makeGrantsDb());
        $second = new TokenSessionRepository($this->makeGrantsDb());

        $first->recordGrant('jti-a', 'fam-1', 1_800_000_000);
        $second->recordGrant('jti-b', 'fam-1', 1_800_000_000);

        self::assertSame(2, $this->countSweeps('auth_refresh_grants'), 'the second store inherits the held window');
        self::assertSame(2, $this->countStatements('INSERT INTO auth_refresh_grants'));
    }

    public function testTheRegistryLatchIsSharedAcrossInstancesOfTheService(): void
    {
        $first  = new RefreshTokenRevocationService($this->makeRegistryDb());
        $second = new RefreshTokenRevocationService($this->makeRegistryDb());

        self::assertTrue($first->revoke('jti-a', self::USER_ID, 1_800_000_000));
        self::assertTrue($second->revoke('jti-b', self::USER_ID, 1_800_000_000));

        self::assertSame(1, $this->countSweeps('auth_revoked_refresh_tokens'));
        self::assertSame(2, $this->countStatements('INSERT IGNORE INTO auth_revoked_refresh_tokens'));
    }

    // ------------------------------------------------------------------
    // Leg 4: fail-open law survives the latch
    // ------------------------------------------------------------------

    public function testAThrowingSweepStillMintsStillAnnouncesAndStillConsumesTheWindow(): void
    {
        // HUB-5.2 (bug #8) + identity-014 stay in force: the sweep is
        // housekeeping, so its failure may never preempt the credential write,
        // and it is announced LOUD on the AUTH channel. hub-identity-026 adds
        // one more law: the failed attempt spent the window, so the next mint
        // inside it must NOT re-attempt — a broken sweep must not degrade into
        // a per-write retry storm.
        $tmp = sys_get_temp_dir() . '/phlix-hub-wtpl-logger-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700, true);
        file_put_contents(
            $tmp . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $tmp . "/capture.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($tmp . '/logger.php');
        LoggerFactory::get(LogChannels::AUTH);

        try {
            $store = new TokenSessionRepository($this->makeOutageDb());

            $store->recordGrant('jti-broken', 'fam-1', 1_800_000_000);
            $store->recordGrant('jti-quiet', 'fam-1', 1_800_000_000);

            self::assertSame(1, $this->countSweeps('auth_refresh_grants'), 'the failed sweep spent the window');
            self::assertSame(2, $this->countStatements('INSERT INTO auth_refresh_grants'), 'both mints landed');

            $capture = is_file($tmp . '/capture.log') ? (string) file_get_contents($tmp . '/capture.log') : '';
            self::assertStringContainsString('auth.WARNING', $capture);
            self::assertStringContainsString('expiry prune failed during grant mint', $capture);
            self::assertStringContainsString('simulated sweep outage', $capture);
        } finally {
            LoggerFactory::reset();
            foreach ([$tmp . '/logger.php', $tmp . '/capture.log'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($tmp);
        }
    }

    public function testAThrowingSweepStillRevokesAndStillConsumesTheWindow(): void
    {
        // The registry twin of the leg above: the revocation row is the
        // security-bearing write, the sweep behind it is not.
        $tmp = sys_get_temp_dir() . '/phlix-hub-wtpl-reg-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700, true);
        file_put_contents(
            $tmp . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $tmp . "/capture.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($tmp . '/logger.php');
        LoggerFactory::get(LogChannels::AUTH);

        try {
            $service = new RefreshTokenRevocationService($this->makeOutageDb());

            self::assertTrue($service->revoke('jti-broken', self::USER_ID, 1_800_000_000));
            self::assertTrue($service->revoke('jti-quiet', self::USER_ID, 1_800_000_000));

            self::assertSame(1, $this->countSweeps('auth_revoked_refresh_tokens'), 'the failed sweep spent the window');
            self::assertSame(
                2,
                $this->countStatements('INSERT IGNORE INTO auth_revoked_refresh_tokens'),
                'both revocations landed',
            );

            $capture = is_file($tmp . '/capture.log') ? (string) file_get_contents($tmp . '/capture.log') : '';
            self::assertStringContainsString('auth.WARNING', $capture);
            self::assertStringContainsString('expiry prune failed during revoke', $capture);
        } finally {
            LoggerFactory::reset();
            foreach ([$tmp . '/logger.php', $tmp . '/capture.log'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($tmp);
        }
    }

    // ------------------------------------------------------------------
    // Direct prune calls stay unthrottled
    // ------------------------------------------------------------------

    public function testDirectPruneCallsAreNeverLatched(): void
    {
        // The latch belongs to the WRITE PATH only. pruneExpired() keeps its
        // honest contract for direct callers — the maintenance worker, tests,
        // operators — so calling it twice in a row must sweep twice. The row
        // COUNTS those calls return are pinned by the prune suites already on
        // file; this leg pins that the latch never intercepts them.
        $store = new TokenSessionRepository($this->makeGrantsDb());

        $store->pruneExpired();
        $store->pruneExpired();

        self::assertSame(4, $this->countSweeps('auth_refresh_grants'), 'two calls, both arms, no latch');

        $service = new RefreshTokenRevocationService($this->makeRegistryDb());

        $service->pruneExpired();
        $service->pruneExpired();

        self::assertSame(2, $this->countSweeps('auth_revoked_refresh_tokens'));
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    private function advance(int $nanos): void
    {
        $this->clockNs += $nanos;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function record(string $sql, array $params): void
    {
        $this->log[] = ['sql' => $sql, 'params' => $params];
    }

    /**
     * Count phase-1 key SELECTs against one table — one per sweep arm.
     */
    private function countSweeps(string $table): int
    {
        $needle = 'SELECT jti FROM ' . $table;

        return count(array_filter(
            $this->log,
            static fn (array $entry): bool => str_starts_with(ltrim($entry['sql']), $needle),
        ));
    }

    private function countStatements(string $needle): int
    {
        return count(array_filter(
            $this->log,
            static fn (array $entry): bool => str_starts_with(ltrim($entry['sql']), $needle),
        ));
    }

    /**
     * The captured statements reduced to their SQL verb, in order.
     *
     * @return list<string>
     */
    private function statementKinds(): array
    {
        $kinds = [];
        foreach ($this->log as $entry) {
            $kinds[] = strtoupper(explode(' ', trim($entry['sql']), 2)[0]);
        }

        return $kinds;
    }

    /**
     * Grants-ledger fake: every sweep arm matches nothing (so KeySweeper never
     * reaches phase 2) and the grant INSERT is accepted.
     */
    private function makeGrantsDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             * @return list<array<string, mixed>>|int
             */
            function (string $sql, ?array $params = null): array|int {
                $params ??= [];
                /** @var array<string, mixed> $params */
                $this->record($sql, $params);

                if (str_starts_with(ltrim($sql), 'SELECT jti FROM auth_refresh_grants')) {
                    return [];
                }
                if (str_starts_with(ltrim($sql), 'INSERT INTO auth_refresh_grants')) {
                    return 1;
                }

                $this->fail('unexpected SQL in fake: ' . $sql);
            }
        );

        return $db;
    }

    /**
     * Revoked-jti registry fake, same semantics: the sweep arm matches
     * nothing, the INSERT IGNORE reports a one-row insert.
     */
    private function makeRegistryDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             * @return list<array<string, mixed>>|int
             */
            function (string $sql, ?array $params = null): array|int {
                $params ??= [];
                /** @var array<string, mixed> $params */
                $this->record($sql, $params);

                if (str_starts_with(ltrim($sql), 'SELECT jti FROM auth_revoked_refresh_tokens')) {
                    return [];
                }
                if (str_starts_with(ltrim($sql), 'INSERT IGNORE INTO auth_revoked_refresh_tokens')) {
                    return 1;
                }

                $this->fail('unexpected SQL in fake: ' . $sql);
            }
        );

        return $db;
    }

    /**
     * Outage fake: the phase-1 key SELECT of EITHER store throws (the deadlock
     * shape the janitor guard exists for) while every write still lands, so
     * the fail-open legs can tell sweep attempts apart from sweep successes.
     */
    private function makeOutageDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             */
            function (string $sql, ?array $params = null): int {
                $params ??= [];
                /** @var array<string, mixed> $params */
                $this->record($sql, $params);

                if (str_starts_with(ltrim($sql), 'SELECT jti FROM auth_refresh_grants')) {
                    throw new RuntimeException('simulated sweep outage: deadlock 1213');
                }
                if (str_starts_with(ltrim($sql), 'SELECT jti FROM auth_revoked_refresh_tokens')) {
                    throw new RuntimeException('simulated sweep outage: deadlock 1213');
                }
                if (str_starts_with(ltrim($sql), 'INSERT')) {
                    return 1;
                }

                $this->fail('unexpected SQL in fake: ' . $sql);
            }
        );

        return $db;
    }
}
