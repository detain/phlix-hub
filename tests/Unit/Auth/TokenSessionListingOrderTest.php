<?php

/**
 * hub-identity-025 — the device picker's page ORDER.
 *
 * `listActiveSessions()` is the payload behind GET /api/v1/auth/sessions and
 * the list the password-reset drain walks, and it is capped at
 * {@see TokenSessionRepository::MAX_LISTED_SESSIONS} rows. A sort keyed on the
 * bare `last_used_at` column therefore pushes a family that has never rotated
 * off that page: MySQL treats NULL as the smallest value, so on a DESC page a
 * NULL key lands LAST. The laptop that signed in a minute ago becomes the one
 * row a user pruning "old" devices cannot see — and the reset drain iterates
 * exactly this list, so an invisible family is also an un-drained one. The
 * ORDER BY keys on COALESCE(last_used_at, created_at) instead: creation is the
 * only activity a never-used family has, and it is the honest fallback.
 *
 * Two legs, both under test rather than narrated:
 *   - the statement itself, pinned verbatim, so a reversion to the bare column
 *     reddens on the literal;
 *   - the page itself, answered by a driver fake that HONOURS the ORDER BY and
 *     LIMIT it is handed (NULL-last DESC semantics included) and reads the sort
 *     expression out of the SQL rather than assuming it — so the same
 *     reversion also reddens the ordering assertions. A control leg runs the
 *     legacy statement through that same fake and shows the new device
 *     vanishing, which is what proves the ordering leg is not vacuous.
 *
 * Phlix hub test: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use Phlix\Hub\Auth\TokenSessionRepository;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * @internal
 */
final class TokenSessionListingOrderTest extends TestCase
{
    /** The published page ceiling (openapi: "at most 200 per page"). */
    private const PAGE = 200;

    private const USER_ID = 'u-1';

    /**
     * The listing statement as ONE literal — not rebuilt from the src
     * fragments — so that any change to the column list, the predicate, the
     * sort expression or the LIMIT reddens here before anything else.
     */
    private const LISTING_SQL = "SELECT id, created_at, last_used_at, device_type, device_name"
        . " FROM auth_token_sessions WHERE user_id = :user_id AND status = 'active'"
        . " ORDER BY COALESCE(last_used_at, created_at) DESC"
        . " LIMIT 200";

    /** The same statement before hub-identity-025; drives the control leg. */
    private const LEGACY_SQL = "SELECT id, created_at, last_used_at, device_type, device_name"
        . " FROM auth_token_sessions WHERE user_id = :user_id AND status = 'active'"
        . " ORDER BY last_used_at DESC"
        . " LIMIT 200";

    public function testThePinnedLimitLiteralIsStillThePublishedCeiling(): void
    {
        // Both statements above write `LIMIT 200` as a literal. This is the
        // pin that stops that literal from going stale behind a moved const.
        self::assertSame(
            self::PAGE,
            TokenSessionRepository::MAX_LISTED_SESSIONS,
            'the page cap the SQL literals carry must stay the published ceiling',
        );
    }

    public function testListActiveSessionsIssuesTheCoalescedOrderingVerbatim(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->willReturnCallback(static function (string $sql, ?array $params = null): array {
                self::assertSame(self::LISTING_SQL, $sql);
                self::assertSame(['user_id' => self::USER_ID], $params, 'the id rides a named placeholder');

                return [];
            });

        self::assertSame([], (new TokenSessionRepository($db))->listActiveSessions(self::USER_ID));
    }

    public function testANeverUsedFamilySortsAboveOldUsedOnesAndKeepsItsSeat(): void
    {
        $rows = self::seededFamilies();

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<array<string, string|null>> $rows */
            static function (string $sql, ?array $params = null) use ($rows): array {
                return self::pageFor($sql, $rows);
            },
        );

        $listed = (new TokenSessionRepository($db))->listActiveSessions(self::USER_ID);
        /** @var list<string> $ids */
        $ids = array_column($listed, 'id');

        self::assertCount(self::PAGE, $ids, 'the fake honours the LIMIT, so the page really is capped');
        self::assertSame(
            'fam-new',
            $ids[0],
            'a zero-rotation family is placed by its creation, above every stale-used row',
        );
        self::assertSame('fam-000', $ids[1], 'the freshest genuinely-used family follows it');
        self::assertNotContains(
            'fam-199',
            $ids,
            'the truncated tail is still the least-ACTIVE row — the cure reorders, it does not lift the ceiling',
        );
        self::assertContains('fam-198', $ids, 'one seat above the tail survives');
    }

    /**
     * Control leg: the SAME fake, handed the pre-identity-025 statement, drops
     * the never-used family off the page entirely. Without this the ordering
     * assertions above could be satisfied by a fake that ignored NULL
     * semantics, and the finding's defect would be unproven.
     */
    public function testTheLegacyStatementSortsTheNeverUsedFamilyOffThePage(): void
    {
        /** @var list<string> $ids */
        $ids = array_column(self::pageFor(self::LEGACY_SQL, self::seededFamilies()), 'id');

        self::assertCount(self::PAGE, $ids);
        self::assertNotContains(
            'fam-new',
            $ids,
            'with the bare column NULL sorts last on DESC — the just-logged-in device is the truncated row',
        );
        self::assertContains(
            'fam-199',
            $ids,
            'and the oldest used family keeps a seat it does not deserve — the page is wrong at both ends',
        );
    }

    /**
     * Answer $sql the way MySQL would: read the sort expression and the LIMIT
     * out of the statement itself, then sort DESC with NULL as the smallest
     * value (so a NULL key lands LAST) and cut the page. Nothing here knows
     * which shape src emits — that independence is the point.
     *
     * @param list<array<string, string|null>> $rows
     *
     * @return list<array<string, string|null>>
     */
    private static function pageFor(string $sql, array $rows): array
    {
        /** @var list<string> $matches */
        $matches = [];
        if (preg_match('/ORDER BY (.+) DESC LIMIT (\d+)$/', $sql, $matches) === 1) {
            $expression = $matches[1];
            $limit = (int) $matches[2];

            /** @param array<string, string|null> $row */
            $key = static function (array $row) use ($expression): ?string {
                if ($expression === 'COALESCE(last_used_at, created_at)') {
                    return $row['last_used_at'] ?? $row['created_at'];
                }

                self::assertSame('last_used_at', $expression, 'the fake knows only the two shapes under test');

                return $row['last_used_at'];
            };

            usort($rows, static function (array $a, array $b) use ($key): int {
                // '' is NULL's stand-in: below every 'Y-m-d H:i:s' value.
                return strcmp($key($b) ?? '', $key($a) ?? '');
            });

            return array_slice($rows, 0, $limit);
        }

        self::fail(
            'the listing must be one DESC sort with a trailing numeric LIMIT, got: ' . $sql,
        );
    }

    /**
     * One never-used family created right NOW behind a full page of used
     * families whose last use is an hour ago and older — the account shape the
     * finding describes.
     *
     * @return list<array<string, string|null>>
     */
    private static function seededFamilies(): array
    {
        $now = time();

        /** @var list<array<string, string|null>> $rows */
        $rows = [[
            'id' => 'fam-new',
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'last_used_at' => null,
            'device_type' => 'laptop',
            'device_name' => null,
        ]];

        for ($slot = 0; $slot < self::PAGE; $slot++) {
            $rows[] = [
                'id' => sprintf('fam-%03d', $slot),
                'created_at' => gmdate('Y-m-d H:i:s', $now - 400 * 86400),
                'last_used_at' => gmdate('Y-m-d H:i:s', $now - 3600 - $slot),
                'device_type' => null,
                'device_name' => null,
            ];
        }

        return $rows;
    }
}
