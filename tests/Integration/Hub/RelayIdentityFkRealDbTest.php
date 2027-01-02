<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use PDO;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/**
 * Migration 063 against the REAL MySQL venue (phlix-hub-tunnel-008).
 *
 * Pins the shipped shape of the relay-identity hardening:
 *  - fk_client_relay_tokens_user, fk_relay_user_quotas_user and
 *    fk_federation_admin_delegations_user all exist, point at users(id),
 *    and carry DELETE_RULE = CASCADE (UPDATE_RULE stays NO ACTION — users.id
 *    is an immutable UUID);
 *  - deleting a users row CASCADEs the token and quota rows away with zero
 *    residue in either child table, while another user's rows survive;
 *  - the app half agrees: UserRepository::delete() against a real database
 *    leaves zero rows behind WITHOUT leaning on the cascade (the purge legs
 *    run first — the observation is the row count, not who deleted them);
 *  - the constraint bites: a client_relay_tokens row naming a user that does
 *    not exist is rejected with errno 1452 naming the new key, so no path —
 *    restore, repair script or future code — can strand an orphan again.
 *
 * The static shape of the file itself is pinned by
 * {@see \Phlix\Hub\Tests\Unit\Migrations\RelayIdentityFkMigrationTest}.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set.
 */
#[Group('integration')]
final class RelayIdentityFkRealDbTest extends RealDatabaseTestCase
{
    public function testTheThreeForeignKeysExistAndCascadeOnDelete(): void
    {
        $statement = $this->pdo()->query(
            "SELECT CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE"
                . " FROM information_schema.REFERENTIAL_CONSTRAINTS"
                . " WHERE CONSTRAINT_SCHEMA = DATABASE()"
                . " AND CONSTRAINT_NAME IN ("
                . " 'fk_client_relay_tokens_user',"
                . " 'fk_relay_user_quotas_user',"
                . " 'fk_federation_admin_delegations_user')",
        );
        self::assertNotFalse($statement, 'the REFERENTIAL_CONSTRAINTS probe must execute');

        $rows = self::parseRows($statement->fetchAll(PDO::FETCH_ASSOC));
        self::assertCount(3, $rows, 'migration 063 must have attached all three relay-identity FKs');

        $byName = [];
        foreach ($rows as $row) {
            $byName[self::stringField($row, 'CONSTRAINT_NAME')] = $row;
        }

        $expected = [
            'fk_client_relay_tokens_user' => 'client_relay_tokens',
            'fk_relay_user_quotas_user' => 'relay_user_quotas',
            'fk_federation_admin_delegations_user' => 'federation_admin_delegations',
        ];
        foreach ($expected as $name => $table) {
            self::assertArrayHasKey($name, $byName);
            $row = $byName[$name];
            self::assertSame($table, self::stringField($row, 'TABLE_NAME'));
            self::assertSame('users', self::stringField($row, 'REFERENCED_TABLE_NAME'));
            self::assertSame(
                'CASCADE',
                self::stringField($row, 'DELETE_RULE'),
                "{$name} must cascade — the database is the floor, not the app's good intentions",
            );
            self::assertSame(
                'NO ACTION',
                self::stringField($row, 'UPDATE_RULE'),
                'users.id is immutable; no update propagation is configured',
            );
        }
    }

    public function testDatabaseCascadeLeavesZeroRelayIdentityRowsBehind(): void
    {
        $userId = $this->insertUser();
        $survivorId = $this->insertUser();
        $this->insertRelayToken($userId);
        $this->insertRelayToken($survivorId);
        $this->insertQuota($userId);
        $this->insertQuota($survivorId);

        $this->db->query('DELETE FROM users WHERE id = :id', ['id' => $userId]);

        self::assertSame(0, $this->countRows('client_relay_tokens', $userId));
        self::assertSame(0, $this->countRows('relay_user_quotas', $userId));
        self::assertSame(1, $this->countRows('client_relay_tokens', $survivorId));
        self::assertSame(1, $this->countRows('relay_user_quotas', $survivorId));
    }

    public function testUserRepositoryDeleteLeavesZeroRelayIdentityRowsBehind(): void
    {
        // The app half, observed on a real database: after the purge legs
        // the user's relay identity is gone from every child table (the FK
        // cascade is the belt underneath, not the actor being measured).
        $userId = $this->insertUser();
        $survivorId = $this->insertUser();
        $this->insertRelayToken($userId);
        $this->insertRelayToken($userId);
        $this->insertQuota($userId);
        $this->insertRelayToken($survivorId);
        $this->insertQuota($survivorId);

        (new UserRepository($this->db))->delete($userId);

        self::assertSame(0, $this->countRows('client_relay_tokens', $userId));
        self::assertSame(0, $this->countRows('relay_user_quotas', $userId));
        self::assertSame(0, $this->countRows('users', $userId, 'id'));
        self::assertSame(1, $this->countRows('client_relay_tokens', $survivorId));
        self::assertSame(1, $this->countRows('relay_user_quotas', $survivorId));
    }

    public function testOrphanRelayTokenInsertIsRejectedByTheForeignKey(): void
    {
        $ghostId = $this->uuid();

        // Seed a LEGAL server (real owner) so the only thing wrong with the
        // token row below is its user_id — otherwise 079's server FK would
        // reject the row first and this would measure the wrong constraint.
        $ownerId = $this->insertUser();
        $serverId = $this->insertServer($ownerId);

        try {
            $this->insertRelayToken($ghostId, $serverId);
        } catch (Throwable $throwable) {
            $message = $throwable->getMessage();
            self::assertStringContainsString('1452', $message);
            self::assertStringContainsString('fk_client_relay_tokens_user', $message);

            return;
        }

        self::fail('a client_relay_tokens row without its user must violate fk_client_relay_tokens_user');
    }

    /**
     * Parse one raw PDO fetch result into a trusted associative row.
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
     * precedent: phlix-plugin-trakt d477b85).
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
     * @param string $userId  the user id (or survivor id) to count rows for
     * @param string $column  the identity column to match; the relay-identity
     *                        children key on user_id, users itself keys on id
     */
    private function countRows(string $table, string $userId, string $column = 'user_id'): int
    {
        $statement = $this->pdo()->query(
            sprintf(
                "SELECT COUNT(*) AS n FROM `%s` WHERE `%s` = '%s'",
                $table,
                $column,
                $userId,
            ),
        );
        self::assertNotFalse($statement, "the {$table} count probe must execute");

        $row = self::parseRow($statement->fetch(PDO::FETCH_ASSOC));

        $value = $row['n'];
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new \RuntimeException(
            'Expected a numeric COUNT column, got ' . get_debug_type($value),
        );
    }

    private function insertUser(): string
    {
        $id = $this->uuid();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash)'
                . ' VALUES (:id, :username, :email, :pwd)',
            [
                'id' => $id,
                'username' => 'tunnel25-user-' . substr($id, 0, 8),
                'email' => 'tunnel25-' . substr($id, 0, 8) . '@example.com',
                'pwd' => password_hash('irrelevant', PASSWORD_ARGON2ID),
            ],
        );

        return $id;
    }

    private function insertRelayToken(string $userId, ?string $serverId = null): string
    {
        $id = $this->uuid();
        // Migration 079 added FK client_relay_tokens.server_id -> servers(id),
        // so the scope's server must be a real row owned by this user (063's
        // user FK is already satisfied by $userId). The relay-token rows this
        // suite measures are still minted against a fresh uuid per call; only
        // the server half stopped being invented. A caller that needs a
        // specific server (to keep one constraint the ONLY wrong thing about a
        // row) passes it explicitly.
        $this->db->query(
            'INSERT INTO client_relay_tokens (id, token_hash, user_id, server_id, expires_at)'
                . ' VALUES (:id, :token_hash, :user_id, :server_id, :expires_at)',
            [
                'id' => $id,
                'token_hash' => hash('sha256', $id),
                'user_id' => $userId,
                'server_id' => $serverId ?? $this->insertServer($userId),
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            ],
        );

        return $id;
    }

    /**
     * Seed a `servers` row owned by $userId and return its id.
     */
    private function insertServer(string $userId): string
    {
        $id = $this->uuid();
        $now = date('Y-m-d H:i:s');
        $this->db->query(
            'INSERT INTO servers
                (id, user_id, server_name, version, public_key_jwk, last_seen_at, status,
                 hostname_candidates_json, created_at)
             VALUES
                (:id, :user_id, :server_name, :version, :public_key_jwk, :last_seen_at,
                 :status, :hostname_candidates_json, :created_at)',
            [
                'id' => $id,
                'user_id' => $userId,
                'server_name' => 'tunnel008-server',
                'version' => '1.0.0',
                'public_key_jwk' => json_encode([
                    'kty' => 'OKP',
                    'crv' => 'Ed25519',
                    'x' => rtrim(strtr(base64_encode(str_repeat("\x01", 32)), '+/', '-_'), '='),
                ], JSON_THROW_ON_ERROR),
                'last_seen_at' => $now,
                'status' => 'online',
                'hostname_candidates_json' => json_encode(['tunnel008.example.com'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ],
        );

        return $id;
    }

    private function insertQuota(string $userId): string
    {
        $period = date('Y-m-01');
        $this->db->query(
            'INSERT INTO relay_user_quotas (user_id, period_start)'
                . ' VALUES (:user_id, :period_start)',
            [
                'user_id' => $userId,
                'period_start' => $period,
            ],
        );

        return $userId;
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
