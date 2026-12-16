<?php

/**
 * Phlix hub test: Auth.
 *
 * Real-MySQL pins for migration 060 (auth_password_resets).
 *
 * The mock-backed unit tests pin the service's statement SHAPES; this file
 * pins what only InnoDB can prove: the UNIQUE hash edge actually refuses a
 * duplicate, the single-use spend race loses against a real second writer,
 * the DB-clock TTL boundary refuses an expired row, ON DELETE CASCADE
 * retires tokens with the account, and the shipped DDL matches the frozen
 * fingerprint column-for-column — so a future edit to the migration table is
 * a deliberate act, not a silent drift.
 *
 * @package Phlix\Hub\Tests\Integration\Auth
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Phlix\Hub\Auth\PasswordResetService;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;

use function password_hash;
use function sprintf;

/**
 * @copyright Copyright (c) 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
#[Group('integration')]
final class PasswordResetMigration060RealDbTest extends RealDatabaseTestCase
{
    private PasswordResetService $service;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new PasswordResetService($this->db);
    }

    public function testTheTokenTableArrivesWithTheDdlFingerprint(): void
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE"
                . " FROM information_schema.COLUMNS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auth_password_resets'"
                . " ORDER BY ORDINAL_POSITION",
        );

        $shape = array_map(
            static fn (array $row): string => sprintf(
                '%s:%s:%s',
                (string) $row['COLUMN_NAME'],
                (string) $row['COLUMN_TYPE'],
                (string) $row['IS_NULLABLE'],
            ),
            Narrow::rows($rows),
        );

        self::assertSame([
            'id:char(36):NO',
            'user_id:char(36):NO',
            'token_hash:char(64):NO',
            'expires_at:timestamp:NO',
            'consumed_at:timestamp:YES',
            'created_at:timestamp:NO',
        ], $shape, 'auth_password_resets shipped column inventory');
    }

    public function testTheIndexAndCascadeInventory(): void
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auth_password_resets'"
                . " AND SEQ_IN_INDEX = 1 ORDER BY INDEX_NAME",
        );
        $indexes = array_map(
            static fn (array $row): string => (string) $row['INDEX_NAME'],
            Narrow::rows($rows),
        );
        self::assertSame(
            ['idx_apr_expires', 'idx_apr_user', 'PRIMARY', 'uq_apr_token_hash'],
            $indexes,
            'the hash lookup rides its UNIQUE edge; sweep arms ride their indexes',
        );

        /** @var mixed $fkRows */
        $fkRows = $this->db->query(
            "SELECT r.REFERENCED_TABLE_NAME, r.DELETE_RULE"
                . " FROM information_schema.KEY_COLUMN_USAGE k"
                . " JOIN information_schema.REFERENTIAL_CONSTRAINTS r"
                . " ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME"
                . " WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'auth_password_resets'",
        );
        self::assertSame(
            [['REFERENCED_TABLE_NAME' => 'users', 'DELETE_RULE' => 'CASCADE']],
            Narrow::rows($fkRows),
            'tokens retire with the account, not after it',
        );
    }

    public function testSpendIsSingleUseAgainstRealInnoDBRows(): void
    {
        $user = $this->seedUser('apr060-spend');
        $raw = $this->service->issue($user);

        $row = $this->service->findByToken($raw);
        self::assertIsArray($row);
        self::assertSame($user, $row['user_id']);
        self::assertSame(['id', 'user_id'], array_keys($row), 'the lookup surfaces the spend handle and owner only');

        self::assertTrue($this->service->consume((string) $row['id']), 'the first writer wins');
        self::assertFalse($this->service->consume((string) $row['id']), 'the second writer loses on the real verdict');
        self::assertNull($this->service->findByToken($raw), 'a spent token is invisible, not merely flagged');
    }

    public function testTheDatabaseClockRefusesExpiredTokens(): void
    {
        $user = $this->seedUser('apr060-expiry');
        $raw = $this->service->issue($user);

        // Backdate on the DB clock — same law as the refresh-grant tests: the
        // TTL is enforced by expires_at > NOW() in SQL, not by PHP time math.
        $this->db->query(
            'UPDATE auth_password_resets SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND)'
                . " WHERE user_id = :user_id",
            ['user_id' => $user],
        );

        self::assertNull($this->service->findByToken($raw), 'one second past the boundary is already dead');
    }

    public function testTheUniqueHashEdgeRefusesCollisions(): void
    {
        $user = $this->seedUser('apr060-unique');
        $this->service->issue($user);

        /** @var mixed $rows */
        $rows = $this->db->query(
            'SELECT token_hash FROM auth_password_resets WHERE user_id = :user_id',
            ['user_id' => $user],
        );
        $hash = $this->stringColumn($rows);
        self::assertNotSame('', $hash);

        try {
            $this->db->query(
                'INSERT INTO auth_password_resets (id, user_id, token_hash, expires_at)'
                    . ' VALUES (:id, :user_id, :token_hash, FROM_UNIXTIME(:expires_at))',
                [
                    'id' => Ids::uuidV4(),
                    'user_id' => $user,
                    'token_hash' => $hash,
                    'expires_at' => time() + 60,
                ],
            );
            self::fail('a duplicate hash must collide with uq_apr_token_hash');
        } catch (PDOException $e) {
            self::assertStringContainsString('Duplicate entry', $e->getMessage());
        }
    }

    public function testRevokeOutstandingRetiresEveryUnspentTokenOfTheAccount(): void
    {
        $user = $this->seedUser('apr060-revoke');
        $first = $this->service->issue($user);
        $second = $this->service->issue($user);

        self::assertIsArray($this->service->findByToken($first));
        self::assertIsArray($this->service->findByToken($second));

        $this->service->revokeOutstandingFor($user);

        self::assertNull($this->service->findByToken($first));
        self::assertNull($this->service->findByToken($second));
    }

    public function testDeletingTheUserCascadesResetTokens(): void
    {
        $user = $this->seedUser('apr060-cascade');
        $this->service->issue($user);
        self::assertSame(1, $this->countRows('auth_password_resets'));

        $this->db->query('DELETE FROM users WHERE id = :id', ['id' => $user]);

        self::assertSame(0, $this->countRows('auth_password_resets'), 'no orphan tokens survive the account');
    }

    private function seedUser(string $username): string
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin)'
                . ' VALUES (:id, :username, :email, :password_hash, :display_name, 0)',
            [
                'id' => $id,
                'username' => $username,
                'email' => $username . '@example.test',
                'password_hash' => password_hash('Str0ng-Passw0rd!', PASSWORD_ARGON2ID),
                'display_name' => ucfirst($username),
            ],
        );

        return $id;
    }

    private function countRows(string $table): int
    {
        /** @var mixed $rows */
        $rows = $this->db->query("SELECT COUNT(*) AS c FROM {$table}");

        return Narrow::castInt(Narrow::rows($rows)[0]['c'] ?? 0);
    }

    /**
     * The seeded token_hash read, narrowed without a mixed cast (the repo
     * phpstan posture forbids casting mixed; see the 055 twin's idiom).
     *
     * @param mixed $rows
     */
    private function stringColumn(mixed $rows): string
    {
        $value = Narrow::rows($rows)[0]['token_hash'] ?? null;

        if (!is_string($value)) {
            self::fail('seeded token row missing its hash');
        }

        return $value;
    }
}
