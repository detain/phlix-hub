<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use PDO;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Migration 059 against the REAL MySQL venue (phlix-hub-tunnel-031).
 *
 * Pins the shipped shape of `servers.subdomain`:
 *  - the column stays VARCHAR(63) NULL — 059 alters the INDEX, never the
 *    column; NULL remains the shared "not yet allocated" state;
 *  - a UNIQUE index over precisely the subdomain column (uk_servers_subdomain)
 *    is what makes DnsAliasManager's allocation-side existence probe
 *    (subdomainExists()/ensureUnique()) a single-row lookup by database
 *    guarantee rather than planner luck, and turns the check-then-act race in
 *    ensureUnique() into a loud 1062 instead of a silently duplicated public
 *    hostname;
 *  - the old plain (non-unique) ix_servers_subdomain index is GONE — the
 *    UNIQUE key serves every equality access path it did.
 *
 * Also proves live that a second row with the same non-NULL subdomain is
 * rejected with errno 1062 naming the new key, and that two NULL (unallocated)
 * subdomains coexist freely.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set.
 *
 */
#[Group('integration')]
final class SubdomainUniqueRealDbTest extends RealDatabaseTestCase
{
    public function testSubdomainColumnStaysVarchar63Nullable(): void
    {
        // PDO::query() yields PDOStatement|false and fetch() yields mixed —
        // both are parsed at this boundary (estate precedent: phlix-plugin-trakt
        // d477b85 typed boundary parsers) so every assertion below reads a
        // trusted scalar instead of re-casting driver output.
        $statement = $this->pdo()->query(
            "SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE"
                . " FROM information_schema.COLUMNS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'servers'"
                . " AND COLUMN_NAME = 'subdomain'",
        );
        self::assertNotFalse($statement, 'the information_schema probe must execute');

        $row = self::parseRow($statement->fetch(PDO::FETCH_ASSOC));
        self::assertSame('varchar', strtolower(self::stringField($row, 'DATA_TYPE')));
        self::assertSame(63, self::intField($row, 'CHARACTER_MAXIMUM_LENGTH'));
        self::assertSame(
            'YES',
            self::stringField($row, 'IS_NULLABLE'),
            'subdomain must stay NULLable — unallocated servers share it',
        );
    }

    public function testUniqueIndexOnSubdomainAloneAndNoPlainIndexRemains(): void
    {
        $statement = $this->pdo()->query(
            "SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols"
                . " FROM information_schema.STATISTICS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'servers'"
                . " GROUP BY INDEX_NAME, NON_UNIQUE",
        );
        self::assertNotFalse($statement, 'the STATISTICS probe must execute');

        $rows = self::parseRows($statement->fetchAll(PDO::FETCH_ASSOC));

        $unique = [];
        $plain = [];
        foreach ($rows as $row) {
            $shape = strtolower(self::stringField($row, 'cols'));
            if ($shape === 'subdomain') {
                if (self::intField($row, 'NON_UNIQUE') === 0) {
                    $unique[] = self::stringField($row, 'INDEX_NAME');
                } else {
                    $plain[] = self::stringField($row, 'INDEX_NAME');
                }
            }
        }

        self::assertSame(['uk_servers_subdomain'], $unique);
        self::assertSame([], $plain, 'the pre-059 plain subdomain index must be dropped');
    }

    public function testDuplicateSubdomainInsertIsRejectedByTheUniqueKey(): void
    {
        $userId = $this->insertUser();
        $this->insertServer($userId, 'collidea');

        try {
            $this->insertServer($userId, 'collidea');
        } catch (\Throwable $throwable) {
            $message = $throwable->getMessage();
            self::assertStringContainsString('1062', $message);
            self::assertStringContainsString('uk_servers_subdomain', $message);

            return;
        }

        self::fail('a duplicate non-NULL subdomain row must violate uk_servers_subdomain');
    }

    public function testNullSubdomainsCoexistFreely(): void
    {
        $userId = $this->insertUser();
        $first = $this->insertServer($userId, null);
        $second = $this->insertServer($userId, null);

        $statement = $this->pdo()->query(
            "SELECT COUNT(*) AS nulls FROM servers"
                . " WHERE subdomain IS NULL AND id IN ('{$first}', '{$second}')",
        );
        self::assertNotFalse($statement, 'the NULL multiplicity probe must execute');

        $row = self::parseRow($statement->fetch(PDO::FETCH_ASSOC));
        self::assertSame(
            2,
            self::intField($row, 'nulls'),
            'MySQL unique semantics admit multiple NULLs — the unallocated state stays shared',
        );
    }

    /**
     * Parse one raw PDO fetch result into a trusted associative row.
     *
     * PDOStatement::fetch() is `mixed` to PHPStan (and literally `false` when
     * the result set is empty) — a missing row here means the schema object
     * under test is absent, which must fail LOUD by name, never coerce.
     *
     * @return array<array-key, mixed>
     */
    private static function parseRow(mixed $row): array
    {
        if (!is_array($row)) {
            throw new \RuntimeException(
                'Expected one associative row from PDO, got ' . get_debug_type($row)
                . ' — the schema object this test pins is missing.',
            );
        }

        return $row;
    }

    /**
     * Parse a raw PDO fetchAll result into trusted associative rows.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function parseRows(mixed $rows): array
    {
        if (!is_array($rows)) {
            throw new \RuntimeException(
                'Expected a result set from PDO, got ' . get_debug_type($rows),
            );
        }

        $parsed = [];
        foreach ($rows as $row) {
            $parsed[] = self::parseRow($row);
        }

        return $parsed;
    }

    /**
     * Typed boundary parse for a string column off a raw DB row (estate
     * precedent: phlix-plugin-trakt d477b85). Scalars normalise exactly as
     * the previous `(string)` casts did; non-scalars fail loud.
     *
     * @param array<array-key, mixed> $row
     */
    private static function stringField(array $row, string $field): string
    {
        $value = $row[$field];

        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new \RuntimeException(sprintf(
            'Expected a scalar string column %s, got %s.',
            $field,
            get_debug_type($value),
        ));
    }

    /**
     * Typed boundary parse for an integer column off a raw DB row: MySQL
     * delivers numerics as strings under emulated prepares and ints under
     * native ones; anything else fails loud.
     *
     * @param array<array-key, mixed> $row
     */
    private static function intField(array $row, string $field): int
    {
        $value = $row[$field];

        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new \RuntimeException(sprintf(
            'Expected a numeric column %s, got %s.',
            $field,
            get_debug_type($value),
        ));
    }

    private function insertUser(): string
    {
        $id = $this->uuid();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash)'
                . ' VALUES (:id, :username, :email, :pwd)',
            [
                'id' => $id,
                'username' => 'tunnel28-user-' . substr($id, 0, 8),
                'email' => 'tunnel28-' . substr($id, 0, 8) . '@example.com',
                'pwd' => password_hash('irrelevant', PASSWORD_ARGON2ID),
            ],
        );

        return $id;
    }

    private function insertServer(string $userId, ?string $subdomain): string
    {
        $id = $this->uuid();
        $now = date('Y-m-d H:i:s');
        $this->db->query(
            'INSERT INTO servers'
                . ' (id, user_id, server_name, version, public_key_jwk, last_seen_at, status,'
                . '  hostname_candidates_json, created_at, subdomain)'
                . ' VALUES'
                . ' (:id, :user_id, :server_name, :version, :public_key_jwk, :last_seen_at,'
                . '  :status, :hostname_candidates_json, :created_at, :subdomain)',
            [
                'id' => $id,
                'user_id' => $userId,
                'server_name' => 'tunnel28-server',
                'version' => '1.0.0',
                'public_key_jwk' => json_encode([
                    'kty' => 'OKP',
                    'crv' => 'Ed25519',
                    'x' => rtrim(strtr(base64_encode(str_repeat("\x01", 32)), '+/', '-_'), '='),
                ], JSON_THROW_ON_ERROR),
                'last_seen_at' => $now,
                'status' => 'online',
                'hostname_candidates_json' => json_encode(['tunnel28.example.com'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'subdomain' => $subdomain,
            ],
        );

        return $id;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function pdo(): PDO
    {
        return new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) getenv('HUB_TEST_DB_HOST'),
                (int) getenv('HUB_TEST_DB_PORT'),
                (string) getenv('HUB_TEST_DB_NAME'),
            ),
            (string) getenv('HUB_TEST_DB_USER'),
            (string) getenv('HUB_TEST_DB_PASSWORD') ?: null,
        );
    }
}
