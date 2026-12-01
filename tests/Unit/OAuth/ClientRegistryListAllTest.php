<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\OAuth;

use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthScopes;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

use function array_filter;
use function array_key_exists;
use function array_values;
use function is_string;
use function json_encode;
use function ksort;
use function preg_match;
use function preg_split;
use function sprintf;
use function str_contains;
use function trim;

/**
 * S-hub-identity-16 (finding phlix-hub-identity-015) — listAll() keeps its
 * secret-hash promise IN THE SQL, not just in the prose above it.
 *
 * The registry docblock swore "`client_secret_hash` is never selected" while
 * the projection directly beneath that oath still listed the column. Harmless
 * today (listAll() never reads it), corrosive tomorrow: the next reader
 * trusts the sentence instead of the SELECT, and hauling a credential
 * verifier through every listing result widens the blast radius of any later
 * leak for zero consumer benefit.
 *
 * The distinction this suite pins runs BOTH directions:
 *  - `find()` still selects the hash. It must — the hash is exactly what an
 *    OAuthClient verifies client secrets against.
 *  - `listAll()` selects nothing of the sort, and gets nothing back.
 *
 * "Gets nothing back" cannot be proved with a mock that returns fixed rows:
 * such a mock hands the hash back even when the SQL never asked for it, so a
 * removed column would fake a pass and a re-added one could hide. The fake
 * below PROJECTS LIKE MYSQL — it parses the column list out of each SELECT
 * and returns exactly those keys per row. With that in place the two
 * acceptance arms are both real:
 *  1. grep arm: the captured listing SQL does not mention client_secret_hash;
 *  2. fetch arm: with projection semantics enforced, neither the column name
 *     nor any sentinel hash value appears anywhere in what listAll() returns.
 *
 * The consumer shape is asserted in full so the cure cannot smuggle a
 * projection change in alongside the column removal — the console command
 * that renders this listing keeps exactly the seven keys it always had.
 *
 * @package Phlix\Hub\Tests\Unit\OAuth
 */
final class ClientRegistryListAllTest extends TestCase
{
    /**
     * Distinctive 64-hex sentinels, one per confidential row, so a leak in a
     * failure message names its source row.
     */
    private const HASH_ALEXA   = 'f4a1e2c3d5b6a7c8e9f0a1b2c3d4e5f6' . '0718293a4b5c6d7e8f90a1b2c3d4e5f6';
    private const HASH_RETIRED = '0bdc9e8f7a6b5c4d3e2f10918273645f' . 'aebfdcfeddcbcba9876543210fedcba9';

    /**
     * The fixture table: three rows so every usable/disabled branch fires,
     * each carrying whatever secrets the real schema would hold.
     *
     *  - alexa-skill:  confidential WITH a hash → find() accepts → usable.
     *  - broken-conf:  confidential with NO hash → find() fails closed →
     *    listed but UNUSABLE (the exact row the listing exists to expose).
     *  - retired-tv:   public, disabled, a stale hash left in its column →
     *    disabled row, never looked up.
     *
     * @return array<string, array<string, mixed>> rows keyed by client_id
     */
    private static function table(): array
    {
        return [
            'alexa-skill' => [
                'id'                 => '11111111-1111-4111-8111-111111111111',
                'client_id'          => 'alexa-skill',
                'name'               => 'Phlix for Alexa',
                'redirect_uris'      => 'https://layla.amazon.com/api/skill/link/M2ABCDEFG'
                    . "\nhttps://pitangui.amazon.com/api/skill/link/M2ABCDEFG",
                'allowed_scopes'     => 'phlix:profile:read',
                'is_confidential'    => '1',
                'client_secret_hash' => self::HASH_ALEXA,
                'disabled_at'        => null,
            ],
            'broken-conf' => [
                'id'                 => '22222222-2222-4222-8222-222222222222',
                'client_id'          => 'broken-conf',
                'name'               => 'Misprovisioned Confidential',
                'redirect_uris'      => 'https://example.test/cb',
                'allowed_scopes'     => 'phlix:profile:read',
                'is_confidential'    => '1',
                'client_secret_hash' => null,
                'disabled_at'        => null,
            ],
            'retired-tv' => [
                'id'                 => '33333333-3333-4333-8333-333333333333',
                'client_id'          => 'retired-tv',
                'name'               => 'Retired TV App',
                'redirect_uris'      => 'com.example.tv://oauth',
                'allowed_scopes'     => 'phlix:profile:read',
                'is_confidential'    => '0',
                'client_secret_hash' => self::HASH_RETIRED,
                'disabled_at'        => '2026-01-02 03:04:05',
            ],
        ];
    }

    /**
     * A Connection that answers the two queries this registry issues the way
     * MySQL would: only the columns the SELECT actually lists come back, with
     * the WHERE/LIMIT/ORDER BY semantics of those exact shapes honoured.
     *
     * @param list<string> $sqlLog every SQL string submitted, in call order
     */
    private function projectingConnection(array &$sqlLog): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null) use (&$sqlLog): array {
                $params   = $params ?? [];
                $sqlLog[] = $sql;

                if (!str_contains($sql, 'FROM oauth_clients')) {
                    self::fail('fixture saw a query it does not model: ' . $sql);
                }

                $projection = self::projectionColumns($sql);
                $rows       = self::table();

                if (str_contains($sql, 'WHERE client_id = :client_id')) {
                    /** @var mixed $clientId */
                    $clientId = $params['client_id'] ?? null;
                    if (!is_string($clientId)) {
                        self::fail('the lookup query must bind a string client_id');
                    }

                    $row = $rows[$clientId] ?? null;
                    if ($row === null || $row['disabled_at'] !== null) {
                        return [];
                    }

                    return [self::project($row, $projection, $clientId)];
                }

                if (!str_contains($sql, 'ORDER BY client_id ASC')) {
                    self::fail('fixture saw an unmodelled oauth_clients query: ' . $sql);
                }

                ksort($rows);
                $out = [];
                foreach ($rows as $clientId => $row) {
                    $out[] = self::project($row, $projection, $clientId);
                }

                return $out;
            },
        );

        return $db;
    }

    /**
     * Parse the column list out of a SELECT the way the server would.
     *
     * @return list<string>
     */
    private static function projectionColumns(string $sql): array
    {
        if (preg_match('/^SELECT\s+(.+?)\s+FROM\s+oauth_clients\b/is', $sql, $m) !== 1) {
            self::fail('cannot parse the projection out of the fixture query: ' . $sql);
        }

        $columns = preg_split('/\s*,\s*/', trim($m[1]));
        if ($columns === false) {
            self::fail('the projection split failed for: ' . $sql);
        }

        return $columns;
    }

    /**
     * Project one table row onto the columns the query asked for — the step a
     * fixed-return fake would skip, and the step that makes "never selected"
     * a property of the FETCH rather than of this test's expectations.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     *
     * @return array<string, mixed>
     */
    private static function project(array $row, array $columns, string $label): array
    {
        $out = [];
        foreach ($columns as $column) {
            if (!array_key_exists($column, $row)) {
                self::fail(sprintf('the %s query selects the unknown column %s', $label, $column));
            }

            $out[$column] = $row[$column];
        }

        return $out;
    }

    /**
     * Arm 1, and its mirror: the listing SQL never mentions the hash, while
     * find() still does (twice — for the two non-disabled rows; the disabled
     * row short-circuits `usable` without a lookup).
     */
    public function testTheListingQueryNeverSelectsTheClientSecretHash(): void
    {
        /** @var list<string> $sqlLog */
        $sqlLog = [];
        $registry = new OAuthClientRegistry($this->projectingConnection($sqlLog));

        $registry->listAll();

        $listingQueries = array_values(array_filter(
            $sqlLog,
            static fn (string $sql): bool => !str_contains($sql, 'WHERE client_id = :client_id')
                && str_contains($sql, 'FROM oauth_clients'),
        ));
        self::assertCount(1, $listingQueries, 'exactly one listing SELECT must fire');
        self::assertStringContainsString('ORDER BY client_id ASC', $listingQueries[0]);
        self::assertStringNotContainsString('client_secret_hash', $listingQueries[0]);

        $hashReadingQueries = array_values(array_filter(
            $sqlLog,
            static fn (string $sql): bool => str_contains($sql, 'client_secret_hash'),
        ));
        self::assertCount(
            2,
            $hashReadingQueries,
            'find() legitimately selects the hash for the two non-disabled rows, and the disabled '
            . 'row must not be looked up at all — a cure that deleted the column EVERYWHERE would '
            . 'break the token path and would be caught by this pin',
        );
    }

    /**
     * Arm 2: with the fake honouring projection, nothing listAll() fetched or
     * returned can carry the column name or any sentinel hash value.
     */
    public function testNothingTheListingFetchedOrReturnsCarriesTheHash(): void
    {
        /** @var list<string> $sqlLog */
        $sqlLog = [];
        $registry = new OAuthClientRegistry($this->projectingConnection($sqlLog));

        $listing = $registry->listAll();

        self::assertNotSame([], $listing, 'anti-vacuity: there must be rows that could leak');

        $encoded = json_encode($listing);
        self::assertIsString($encoded);

        self::assertStringNotContainsString('client_secret_hash', $encoded);
        self::assertStringNotContainsString(self::HASH_ALEXA, $encoded);
        self::assertStringNotContainsString(self::HASH_RETIRED, $encoded);
    }

    /**
     * The projection consumers receive is exactly what it was, byte-for-byte,
     * key order included: the cure removed a column the listing never showed,
     * and shows nothing less for the removal.
     */
    public function testTheConsumerProjectionIsExactlyWhatItWas(): void
    {
        /** @var list<string> $sqlLog */
        $sqlLog = [];
        $registry = new OAuthClientRegistry($this->projectingConnection($sqlLog));

        self::assertSame([
            [
                'client_id'       => 'alexa-skill',
                'name'            => 'Phlix for Alexa',
                'redirect_uris'   => [
                    'https://layla.amazon.com/api/skill/link/M2ABCDEFG',
                    'https://pitangui.amazon.com/api/skill/link/M2ABCDEFG',
                ],
                'allowed_scopes'  => [OAuthScopes::PROFILE_READ],
                'is_confidential' => true,
                'disabled'        => false,
                'usable'          => true,
            ],
            [
                'client_id'       => 'broken-conf',
                'name'            => 'Misprovisioned Confidential',
                'redirect_uris'   => ['https://example.test/cb'],
                'allowed_scopes'  => [OAuthScopes::PROFILE_READ],
                'is_confidential' => true,
                'disabled'        => false,
                'usable'          => false,
            ],
            [
                'client_id'       => 'retired-tv',
                'name'            => 'Retired TV App',
                'redirect_uris'   => ['com.example.tv://oauth'],
                'allowed_scopes'  => [OAuthScopes::PROFILE_READ],
                'is_confidential' => false,
                'disabled'        => true,
                'usable'          => false,
            ],
        ], $registry->listAll());
    }
}
