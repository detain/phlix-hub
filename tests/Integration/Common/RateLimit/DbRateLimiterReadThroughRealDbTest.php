<?php

/**
 * Phlix hub component: tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Common\RateLimit;

use Phlix\Hub\Common\RateLimit\DbRateLimiter;
use Phlix\Hub\Tests\Support\RateLimit\TappingMySQLConnection;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Real-MySQL proof of the S-edge-005 read-through leg, and of the things a
 * behavioural fake structurally cannot show.
 *
 * The unit file's fake ANSWERS the pack because that test's author wrote it to
 * answer the pack — it proves the PHP decoder, not the SQL. Only a real engine
 * can prove the four claims the leg actually rests on:
 *
 *  1. MySQL 8 accepts the appended fourth leg at all (the statement is not 1064
 *     syntax, and `DIV` binds the way the concatenation implies).
 *  2. `LAST_INSERT_ID(expr)` REMEMBERS the pack, so the statement's own
 *     OK-packet insert-id carries the post-write window — the single round trip
 *     the step is about.
 *  3. The leg does not CORRUPT the column: `attempts` still stores the true
 *     counter, because the pack is divided back down inside the same statement.
 *     A leg that shipped the right value and stored the wrong one would pass any
 *     fake and survive every read-back; the stored row is where it is caught.
 *  4. Left-to-right assignment order still holds WITH the fourth leg present, so
 *     the pack sees the POST-`IF()` window — which is the whole game on the
 *     expired-window restart
 *     ({@see DbRateLimiterIntegrationTest::testHitAfterWindowExpiryRestartsAtOne()}).
 *
 * ## The differential
 *
 * The load-bearing half is arm-vs-arm, compared BY VALUE on one real server:
 * the shipped statement, and the SAME statement with the leg removed. The
 * shorter arm is DERIVED from the bytes the limiter actually sent (a
 * `str_replace` on the capture), never retyped, so the fixture cannot quietly
 * disagree with production. With the leg the insert-id decodes to the stored
 * row; without it the insert-id carries no window at all. That is the proof the
 * leg is load-bearing rather than decorative, and no unit-level SQL-shape pin
 * can supply it.
 *
 * Each arm runs on its OWN connection: MySQL's session `last_insert_id` is
 * exactly the state under test, so sharing a session between arms could let arm
 * B inherit arm A's pack and false-green the comparison.
 *
 * Everything else is behavioural — stored counter values and insert-id values —
 * so these proofs keep standing if the statement is consolidated further. Clocks
 * are injected, so no test compares PHP time against MySQL `NOW()`; the estate's
 * 00:00-04:00Z date-skew flake class is structurally out of reach here.
 *
 * Skips through {@see RealDatabaseTestCase} when `HUB_TEST_DB_*` is unset. ⚠ A
 * skip is NOT a pass: `scripts/assert-integration-tests-ran.php` reds the build
 * on it, and CI runs this against a real `mysql:8.0` service.
 *
 * @package Phlix\Hub\Tests\Integration\Common\RateLimit
 */
#[Group('integration')]
final class DbRateLimiterReadThroughRealDbTest extends RealDatabaseTestCase
{
    private const string TABLE = 'login_rate_limit';

    /** The appended leg, as it must appear in the statement the wire sees. */
    private const string LEG = ', attempts = LAST_INSERT_ID(attempts * 4294967296 + reset_at) DIV 4294967296';

    /** Radix of the pack (2^32) — a literal on purpose, see the unit twin. */
    private const int PACK_BASE = 4294967296;

    private const string KEY = 'auth:login:203.0.113.11';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->query('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->db->query($this->migrationCreateStatement());
    }

    /**
     * THE DIFFERENTIAL: the shipped statement's insert-id carries the window;
     * the same statement minus the leg carries nothing.
     */
    public function testTheLegIsWhatCarriesTheWindowOnTheWire(): void
    {
        $now = 41_000_000;

        $tap = self::newTap();
        $limiter = new DbRateLimiter($tap, 900, 5, static fn (): int => $now);

        // Warm the row so the capture is an UPDATE-arm statement: a fresh INSERT
        // never evaluates the UPDATE clause and answers 0 in BOTH arms, which is
        // the vacuous comparison this test exists to avoid.
        $limiter->hit(self::KEY);
        self::assertSame(1, $this->storedRow(self::KEY)['attempts']);

        [$shipped, $params] = $tap->lastUpsert();

        self::assertStringContainsString(
            self::LEG,
            $shipped,
            'the shipped statement must carry the leg this file exists to prove'
        );
        self::assertSame(
            ['rateKey', 'freshReset', 'nowCheck', 'nowReset', 'renewReset'],
            array_keys($params),
            'the leg must bind NOTHING new — the named-param set is unchanged by the append, '
            . 'which is what keeps the hub no-reused-placeholder law intact over four legs.'
        );

        // Arm A — the captured statement, as shipped.
        $armA = $this->runArm($shipped, 'diff:with-leg', $now);

        // Arm B — the SAME bytes with the leg stripped off.
        $withoutLeg = str_replace(self::LEG, '', $shipped);
        self::assertNotSame($shipped, $withoutLeg, 'stripping the leg must actually change the statement');
        self::assertStringNotContainsString('LAST_INSERT_ID', $withoutLeg);

        $armB = $this->runArm($withoutLeg, 'diff:without-leg', $now);

        // Both arms write the SAME row state: the leg is a read-through, not a
        // second mutation. If it corrupted `attempts`, this is where it shows.
        self::assertSame(
            $armA['stored'],
            $armB['stored'],
            'the leg must not change what the row stores — only what the wire carries',
        );

        // …and only the arm WITH the leg can answer the window without a read.
        self::assertSame(
            $armA['stored'],
            $armA['decoded'],
            'with the leg, the statement\'s own insert-id must decode to the stored window',
        );
        self::assertNull(
            $armB['decoded'],
            'without the leg the insert-id carries no window — this is the round trip the leg buys',
        );
        self::assertContains(
            $armB['rawSlot'],
            [0, '0'],
            'this table has no AUTO_INCREMENT column, so the leg-less arm answers the fresh-insert zero',
        );
    }

    /**
     * The increment path end to end against a real row: three hits through the
     * limiter report 1, 2, 3 with no read-back, and the stored row agrees with
     * every one of them (the column is the counter, never the pack).
     */
    public function testRepeatedHitsAccumulateThroughTheWireProtocolAlone(): void
    {
        $now = 42_000_000;
        $tap = self::newTap();
        $limiter = new DbRateLimiter($tap, 900, 5, static fn (): int => $now);

        $observed = [];
        for ($i = 0; $i < 3; $i++) {
            $observed[] = $limiter->hit(self::KEY)->count;
        }

        self::assertSame([1, 2, 3], $observed, 'each hit must read its window off its own statement');

        $stored = $this->storedRow(self::KEY);
        self::assertSame(3, $stored['attempts'], 'the stored column is the counter, never the pack');
        self::assertSame($now + 900, $stored['reset_at']);
    }

    /**
     * The restart path, where assignment order is everything: past expiry the
     * pack must carry the RESTARTED window (1, new reset_at), which is only true
     * if the leg sees the post-`IF()` values. A leg placed before the two `IF()`
     * legs, or an engine that evaluated right-to-left, packs the stale counter
     * and reddens here.
     */
    public function testTheExpiredWindowRestartReportsTheRestartedWindow(): void
    {
        $now = 43_000_000;
        $clock = $now;
        $tap = self::newTap();
        $limiter = new DbRateLimiter($tap, 100, 5, static function () use (&$clock): int {
            return $clock;
        });

        $limiter->hit(self::KEY);
        $limiter->hit(self::KEY);
        self::assertSame(2, $this->storedRow(self::KEY)['attempts']);

        // Exactly on the boundary: `reset_at <= now` is the restart arm.
        $clock = $now + 100;
        $restarted = $limiter->hit(self::KEY);

        self::assertSame(1, $restarted->count, 'an expired window must restart at 1 through the protocol');
        self::assertSame($clock + 100, $restarted->resetAt, 'and carry the NEW window, not the one it replaced');

        $stored = $this->storedRow(self::KEY);
        self::assertSame(1, $stored['attempts']);
        self::assertSame($clock + 100, $stored['reset_at']);
    }

    /**
     * The low half of the pack spans a full 32-bit UNSIGNED range, so a window
     * in the 2106-era band must survive the round trip. This is the boundary the
     * `INT UNSIGNED` column actually permits, and the one a signed-only pack
     * would silently truncate.
     */
    public function testAPastBoundaryWindowSurvivesThePack(): void
    {
        $now = 44_000_000;
        $highReset = 4_294_967_200; // < 2^32, the column's own ceiling
        $tap = self::newTap();
        $limiter = new DbRateLimiter($tap, 900, 5, static fn (): int => $now);

        $limiter->hit(self::KEY);
        $this->db->query(
            'UPDATE ' . self::TABLE . ' SET reset_at = :high WHERE rate_key = :key',
            ['high' => $highReset, 'key' => self::KEY],
        );

        $next = $limiter->hit(self::KEY);

        self::assertSame(2, $next->count);
        self::assertSame(
            $highReset,
            $next->resetAt,
            'the low 32 bits must carry a window above 2^31 unharmed',
        );
        self::assertSame($highReset, $this->storedRow(self::KEY)['reset_at']);
    }

    /**
     * Cross-session proof of the point of the whole class: two separate MySQL
     * sessions, each ONE statement, and the second sees the first's increment —
     * no per-connection counter, no lost update.
     */
    public function testTheWindowReadsBackAcrossSeparateConnections(): void
    {
        $now = 45_000_000;

        $first = new DbRateLimiter(
            self::newTap(),
            600,
            50,
            static fn (): int => $now,
        );
        $second = new DbRateLimiter(
            self::newTap(),
            600,
            50,
            static fn (): int => $now,
        );

        self::assertSame(1, $first->hit(self::KEY)->count);
        self::assertSame(2, $second->hit(self::KEY)->count, 'a different session must see the shared row');
        self::assertSame(2, $this->storedRow(self::KEY)['attempts']);
    }

    /**
     * Run one arm of the differential on its OWN session and report both halves
     * of the comparison: what the statement's insert-id carried, and what the
     * row actually stores.
     *
     * @return array{stored: array{attempts: int, reset_at: int},
     *               decoded: array{attempts: int, reset_at: int}|null,
     *               rawSlot: mixed}
     */
    private function runArm(string $sql, string $key, int $now): array
    {
        $db = self::newTap();

        $binds = [
            'rateKey' => $key,
            'freshReset' => $now + 900,
            'nowCheck' => $now,
            'nowReset' => $now,
            'renewReset' => $now + 900,
        ];

        // First statement opens the window (INSERT arm; no UPDATE clause runs).
        $db->query($sql, $binds);

        // Second statement takes the UPDATE arm — the only one that can carry a pack.
        $slot = $db->query($sql, $binds);

        $decoded = self::decode($slot);

        return [
            'stored' => $this->storedRow($key),
            'decoded' => $decoded === null ? null : ['attempts' => $decoded[0], 'reset_at' => $decoded[1]],
            'rawSlot' => $slot,
        ];
    }

    /**
     * @return array{attempts: int, reset_at: int}
     */
    private function storedRow(string $key): array
    {
        $rows = $this->db->query(
            'SELECT attempts, reset_at FROM ' . self::TABLE . ' WHERE rate_key = :key',
            ['key' => $key],
        );
        self::assertIsArray($rows, 'the stored window must be readable');
        self::assertNotEmpty($rows, 'the bucket row for ' . $key . ' must exist');

        /** @var array<string, mixed> $row */
        $row = $rows[0];

        return [
            'attempts' => self::asInt($row['attempts'] ?? null),
            'reset_at' => self::asInt($row['reset_at'] ?? null),
        ];
    }

    /**
     * A query-result cell is `mixed` under strict analysis; narrow it the way
     * the class under test does rather than casting blind.
     */
    private static function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : -1;
    }

    /**
     * The pack decoder as a wire consumer applies it, kept independent here so
     * the differential compares VALUES rather than letting the class under test
     * grade its own arithmetic.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function decode(mixed $slot): ?array
    {
        if (is_int($slot)) {
            $value = $slot;
        } elseif (is_string($slot) && preg_match('/^\d{1,19}$/', $slot) === 1) {
            $value = (int) $slot;
        } else {
            return null;
        }

        if ($value < self::PACK_BASE) {
            return null;
        }

        return [intdiv($value, self::PACK_BASE), $value % self::PACK_BASE];
    }

    /**
     * A fresh tap on the SAME credentials {@see RealDatabaseTestCase} builds
     * `$this->db` from, in the hub's own env spelling.
     *
     * Explicit positional arguments, not a spread of a credentials list: the
     * parent constructor is untyped, so psalm cannot size a spread and flags
     * every required parameter as missing. The five positions mirror
     * `Connection::__construct($host, $port, $user, $password, $db_name)`.
     */
    private static function newTap(): TappingMySQLConnection
    {
        return new TappingMySQLConnection(
            (string) getenv('HUB_TEST_DB_HOST'),
            (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
            (string) (getenv('HUB_TEST_DB_USER') ?: 'root'),
            (string) (getenv('HUB_TEST_DB_PASSWORD') ?: ''),
            (string) getenv('HUB_TEST_DB_NAME'),
        );
    }

    /**
     * The deployed DDL for this table, read out of migration 040 (comments and
     * the trailing `;` stripped) — the same statement the runner applies, so a
     * schema change here is a schema change in the proof.
     */
    private function migrationCreateStatement(): string
    {
        $path = dirname(__DIR__, 4) . '/migrations/040_login_rate_limit.sql';
        $sql = file_get_contents($path);
        self::assertIsString($sql, 'migration 040 must be present to build the scratch store');

        $lines = array_filter(
            explode("\n", $sql),
            static fn (string $line): bool => !str_starts_with(ltrim($line), '--'),
        );

        return rtrim(trim(implode("\n", $lines)), ';');
    }
}
