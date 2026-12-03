<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Hub;

use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * S-tunnel-16 r1 MINOR-1 pin: the live-mount revalidation sweep consumes
 * {@see ClientRelayTokenService::validateActiveHashes()} row shapes through
 * the SQL `token_hash` column key, and every unit twin keys its own fake map
 * by the PHP-side hash instead. That leaves the one contract the sweep trusts
 * — MySQL returns the CHAR(64) hex digest VERBATIM (no 0x-hex, no padding,
 * no type coercion) — proven only against fakes.
 *
 * Against a real InnoDB with the real 032 schema this test mints two live
 * tokens, asserts the batch map comes back keyed by the column value itself
 * (the conviction arm: any column-shape drift makes the returned key differ
 * from the PHP hash the map is indexed against, reddening this assertion and
 * — the same mechanism production would hit — severing every live mount on
 * the first sweep), then revokes one token and asserts the batch map shrinks
 * by exactly that key. A row the batch never returns means a mount the sweep
 * closes with 4401, so this is the mass-severance guard.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set (CI runs it against the
 * MySQL service; scripts/assert-integration-tests-ran.php reds on skips).
 *
 */
#[Group('integration')]
final class ValidateActiveHashesRealDbTest extends RealDatabaseTestCase
{
    public function testBatchedRevalidationKeysRowsByTheVerbatimColumnValueAndShrinksOnRevocation(): void
    {
        $service = new ClientRelayTokenService($this->db);

        // client_relay_tokens.user_id carries an FK onto users — seed the two
        // owning users (and their servers) so mint() lands on a legal graph.
        $userA = $this->insertUser();
        $userB = $this->insertUser();
        $serverA = $this->insertServer($userA);
        $serverB = $this->insertServer($userB);

        $mintedA = $service->mint($userA, $serverA);
        $mintedB = $service->mint($userB, $serverB);
        $plainA = $mintedA['token'];
        $plainB = $mintedB['token'];
        $hashA = hash('sha256', $plainA);
        $hashB = hash('sha256', $plainB);

        $active = $service->validateActiveHashes([$hashA, $hashB, hash('sha256', 'never-minted')]);

        self::assertEqualsCanonicalizing(
            [$hashA, $hashB],
            array_keys($active),
            'both live tokens must return keyed by the SQL token_hash column verbatim — '
                . 'the sweep indexes its identity map by these keys',
        );
        self::assertSame(
            [$serverA, $serverB],
            array_map(
                static fn (array $bound): string => $bound['server_id'],
                [$active[$hashA], $active[$hashB]],
            ),
            'bound server ids must echo the UUID column values verbatim',
        );
        self::assertSame(
            64,
            strlen((string) array_key_first($active)),
            'the column key is the unpadded 64-char hex digest (CHAR(64) round-trip)',
        );
        self::assertSame(
            $hashA,
            $this->columnValueFor($hashA),
            'a raw SELECT of the same column agrees with the key the batch returned',
        );
        self::assertArrayNotHasKey(
            hash('sha256', 'never-minted'),
            $active,
            'an unknown hash is absent (absent = sever direction, pinned here too)',
        );

        // Revocation shrinks the batch by exactly one key: the swept mount for
        // the revoked hash closes 4401, the other rides on.
        $service->revoke($plainA);
        $after = $service->validateActiveHashes([$hashA, $hashB]);

        self::assertSame([$hashB], array_keys($after));
    }

    /**
     * Raw column probe — the batch method's own keys must agree with what a
     * plain SELECT hands back for the same row.
     */
    private function columnValueFor(string $hash): ?string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT token_hash FROM client_relay_tokens WHERE token_hash = :token_hash LIMIT 1',
            ['token_hash' => $hash],
        );
        $value = $rows[0]['token_hash'] ?? null;

        return is_string($value) ? $value : null;
    }

    private function insertUser(): string
    {
        $id = $this->uuid();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash)'
                . ' VALUES (:id, :username, :email, :pwd)',
            [
                'id' => $id,
                'username' => 's16-pin-user-' . substr($id, 0, 8),
                'email' => 's16-pin-' . substr($id, 0, 8) . '@example.com',
                'pwd' => password_hash('irrelevant', PASSWORD_ARGON2ID),
            ],
        );

        return $id;
    }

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
                'server_name' => 's16-pin-server',
                'version' => '1.0.0',
                'public_key_jwk' => json_encode([
                    'kty' => 'OKP',
                    'crv' => 'Ed25519',
                    'x' => rtrim(strtr(base64_encode(str_repeat("\x01", 32)), '+/', '-_'), '='),
                ], JSON_THROW_ON_ERROR),
                'last_seen_at' => $now,
                'status' => 'online',
                'hostname_candidates_json' => json_encode(['s16-pin.example.com'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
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
}
