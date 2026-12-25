<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@gmail.com>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\ClaimRequestHandler;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Shared\Hub\ClaimRequest;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * HUB-12: a crafted non-finite JWK member ({"use":1e999}) must map to the
 * existing SERVER_KEY_INVALID, and a stored unencodable JWK must never
 * fingerprint-match (no hash('') collision).
 */
final class ClaimJwkEncodeHardeningTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-hub12-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    private static function x(): string
    {
        return rtrim(strtr(base64_encode(str_repeat('k', 32)), '+/', '-_'), '=');
    }

    private function handler(Connection $db): ClaimRequestHandler
    {
        return new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService(
                new Ed25519KeyManager($this->tmpDir . '/key.pem'),
                'https://hub.example.com',
            ),
            $this->createMock(StructuredLogger::class),
            $this->createMock(AuditLogger::class),
            'https://hub.example.com',
        );
    }

    /**
     * @param array<string, mixed> $jwk
     */
    private function request(array $jwk): ClaimRequest
    {
        return new ClaimRequest(
            serverName: 'S',
            version: '0.12.0',
            publicKeysJwk: $jwk,
            hostnameCandidates: [],
            protocolVersion: 'v1',
        );
    }

    public function testNonFiniteMemberIsServerKeyInvalidBeforeAnyWrite(): void
    {
        /** @var array<string, mixed> $jwk */
        $jwk = json_decode(
            '{"kty":"OKP","crv":"Ed25519","x":"' . self::x() . '","use":1e999}',
            true,
        );
        self::assertIsFloat($jwk['use']);
        $inserted = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$inserted): array {
                $inserted = $inserted || str_contains($sql, 'INSERT');
                return [];
            },
        );
        try {
            $this->handler($db)->handleNewClaim($this->request($jwk));
            self::fail('Expected SERVER_KEY_INVALID');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('SERVER_KEY_INVALID', $e->getMessage());
        }
        self::assertFalse($inserted);
    }

    public function testStoredUnencodableJwkNeverMatchesAndFingerprintThrows(): void
    {
        $valid = ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => self::x()];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql): array {
                if (str_contains($sql, 'FROM server_claims') && str_contains($sql, 'ORDER BY')) {
                    return [['public_key_jwk' => '{"kty":"OKP","use":1e999}', 'id' => 'x']];
                }
                return [];
            },
        );
        $h = $this->handler($db);
        $m = new \ReflectionMethod($h, 'jwkFingerprint');
        try {
            $m->invoke($h, ['use' => INF]);
            self::fail('jwkFingerprint must throw, not hash empty string');
        } catch (\JsonException) {
            self::addToAssertionCount(1);
        }
        $f = new \ReflectionMethod($h, 'findExistingPendingClaim');
        self::assertNull($f->invoke($h, $valid));
    }

    /**
     * S-tunnel-20 (review phlix-hub-tunnel-049): peer-chosen extras never
     * reach storage. The persisted server_claims bytes are exactly the
     * whitelist rebuild — `d`, `use` and `crit` are stripped, the two
     * harmless identifiers (`kid`, `alg`) survive.
     */
    public function testExtraMembersAreStrippedFromThePersistedClaim(): void
    {
        /** @var array<string, mixed> $jwk */
        $jwk = json_decode(
            '{"kty":"OKP","crv":"Ed25519","x":"' . self::x() . '","kid":"k1","alg":"EdDSA",'
            . '"use":"sig","d":"cHJpdmF0ZS1zY2FsYXI","crit":["bogus"]}',
            true,
        );
        /** @var list<array<string, mixed>> $claimInserts */
        $claimInserts = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, $params = null) use (&$claimInserts): array {
                if (str_contains($sql, 'INSERT INTO server_claims')) {
                    $claimInserts[] = is_array($params) ? $params : [];
                }
                return [];
            },
        );

        $this->handler($db)->handleNewClaim($this->request($jwk));

        self::assertCount(1, $claimInserts);
        /** @var string $stored */
        $stored = $claimInserts[0]['public_key_jwk'];
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($stored, true);
        self::assertIsArray($decoded);
        self::assertSame(['kty', 'crv', 'x', 'kid', 'alg'], array_keys($decoded));
        self::assertSame('EdDSA', $decoded['alg']);
        foreach (['"use"', '"d"', '"crit"'] as $smuggled) {
            self::assertStringNotContainsString($smuggled, $stored);
        }
        self::assertStringNotContainsString('cHJpdmF0ZS1zY2FsYXI', $stored);
        self::assertStringNotContainsString('bogus', $stored);
    }

    /**
     * S-tunnel-20 (tunnel-049): an `alg` member is not peer-negotiable —
     * when present it must state the validated key type. alg:'none' is
     * refused as SERVER_KEY_INVALID before any write (reuses the HUB-12
     * pre-write law shape; rides the existing 400 server.key_invalid).
     */
    public function testNonEdDsaAlgMemberIsServerKeyInvalidBeforeAnyWrite(): void
    {
        /** @var array<string, mixed> $jwk */
        $jwk = json_decode(
            '{"kty":"OKP","crv":"Ed25519","x":"' . self::x() . '","alg":"none"}',
            true,
        );
        $inserted = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$inserted): array {
                $inserted = $inserted || str_contains($sql, 'INSERT');
                return [];
            },
        );
        try {
            $this->handler($db)->handleNewClaim($this->request($jwk));
            self::fail('Expected SERVER_KEY_INVALID');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('SERVER_KEY_INVALID', $e->getMessage());
        }
        self::assertFalse($inserted);
    }

    /**
     * S-tunnel-20 (tunnel-049) round-trip pin: the bytes written by the
     * strip-and-persist path are exactly what the dedupe window re-matches
     * for the SAME (extra-carrying) retry — rotation, never a second row.
     */
    public function testCanonicalStorageRoundTripsThroughTheDedupeWindow(): void
    {
        /** @var array<string, mixed> $jwk */
        $jwk = json_decode(
            '{"kty":"OKP","crv":"Ed25519","x":"' . self::x() . '","kid":"k1","alg":"EdDSA","use":"sig"}',
            true,
        );
        /** @var string|null $stored */
        $stored = null;
        /** @var list<array<string, mixed>> $firstInserts */
        $firstInserts = [];
        $db1 = $this->createMock(Connection::class);
        $db1->method('query')->willReturnCallback(
            static function (string $sql, $params = null) use (&$firstInserts, &$stored): array {
                if (str_contains($sql, 'INSERT INTO server_claims')) {
                    $params = is_array($params) ? $params : [];
                    $firstInserts[] = $params;
                    $stored = is_string($params['public_key_jwk'] ?? null) ? $params['public_key_jwk'] : null;
                }
                return [];
            },
        );
        $first = $this->handler($db1)->handleNewClaim($this->request($jwk));
        self::assertIsString($stored, 'first call persisted the canonical JWK');

        // Retry: the window now holds exactly the bytes the first call wrote.
        $secondInserts = 0;
        $db2 = $this->createMock(Connection::class);
        $db2->method('query')->willReturnCallback(
            static function (string $sql) use ($stored, $first, &$secondInserts) {
                if (str_contains($sql, 'FROM server_claims') && str_contains($sql, 'ORDER BY')) {
                    return [['id' => $first->claimId, 'expires_at' => time() + 300, 'public_key_jwk' => $stored]];
                }
                if (str_contains($sql, 'UPDATE server_claims')) {
                    return 1; // hub-tunnel-037: the guarded rotation matches its live row
                }
                if (str_contains($sql, 'INSERT')) {
                    $secondInserts++;
                }
                return [];
            },
        );
        $second = $this->handler($db2)->handleNewClaim($this->request($jwk));

        self::assertSame(0, $secondInserts, 'canonical stored bytes must dedupe-match the raw retry');
        self::assertSame($first->claimId, $second->claimId);
    }

    /**
     * S-tunnel-20 (tunnel-049) legacy pin: a row stored BEFORE the whitelist
     * carries peer extras; the dedupe window canonicalises the STORED side
     * too, so the retry rotates onto its own row instead of pile-up-INSERTing.
     */
    public function testLegacyStoredExtrasStillDedupeMatch(): void
    {
        /** @var array<string, mixed> $jwk */
        $jwk = json_decode(
            '{"kty":"OKP","crv":"Ed25519","x":"' . self::x() . '","use":"sig","d":"ZXh0cmEtZC1zY2FsYXI"}',
            true,
        );
        $inserts = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql) use (&$inserts) {
                if (str_contains($sql, 'FROM server_claims') && str_contains($sql, 'ORDER BY')) {
                    // Verbatim legacy bytes: extras present at rest.
                    return [[
                        'id' => 'claim-legacy-pre-whitelist',
                        'expires_at' => time() + 300,
                        'public_key_jwk' => '{"kty":"OKP","crv":"Ed25519","x":"' . self::x()
                            . '","use":"sig","d":"ZXh0cmEtZC1zY2FsYXI"}',
                    ]];
                }
                $inserts += str_contains($sql, 'INSERT') ? 1 : 0;
                if (str_contains($sql, 'UPDATE server_claims')) {
                    return 1; // hub-tunnel-037: the guarded rotation matches its live row
                }
                return [];
            },
        );

        $response = $this->handler($db)->handleNewClaim($this->request($jwk));

        self::assertSame(0, $inserts, 'extras on the stored side must not defeat dedupe');
        self::assertSame('claim-legacy-pre-whitelist', $response->claimId);
    }

    /**
     * S-tunnel-20 (tunnel-049): the claim-code path COPIES the stored column
     * into `servers` — a legacy row written before the whitelist is rebuilt
     * canonically, so extras never migrate into the long-lived table.
     */
    public function testClaimCodeRebuildsServersColumnFromLegacyStoredRow(): void
    {
        $legacy = '{"kty":"OKP","crv":"Ed25519","x":"' . self::x() . '","kid":"k1","use":"sig","d":"c2VjcmV0"}';
        /** @var array<string, mixed>|null $serversInsert */
        $serversInsert = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, $params = null) use ($legacy, &$serversInsert): array {
                if (str_contains($sql, 'FOR UPDATE')) {
                    return [[
                        'id' => 'claim-legacy-1',
                        'expires_at' => time() + 600,
                        'claimed_by' => null,
                        'public_key_jwk' => $legacy,
                        'hostname_candidates_json' => '[]',
                        'server_name' => 'Legacy Server',
                        'version' => '0.12.0',
                    ]];
                }
                if (str_contains($sql, 'INSERT INTO servers')) {
                    $serversInsert = is_array($params) ? $params : [];
                }
                return [];
            },
        );
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService(
                new Ed25519KeyManager($this->tmpDir . '/key.pem'),
                'https://hub.example.com',
            ),
            $this->createMock(StructuredLogger::class),
            $this->createMock(AuditLogger::class),
            'https://hub.example.com',
        );

        $handler->handleClaimCode('ABCD-2345', 'user-legacy-1');

        self::assertIsArray($serversInsert, 'the claim completed');
        /** @var string $servedJwk */
        $servedJwk = $serversInsert['public_key_jwk'];
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($servedJwk, true);
        self::assertIsArray($decoded);
        self::assertSame(['kty', 'crv', 'x', 'kid'], array_keys($decoded));
        self::assertStringNotContainsString('"use"', $servedJwk);
        self::assertStringNotContainsString('"d"', $servedJwk);
        self::assertStringNotContainsString('c2VjcmV0', $servedJwk);
    }

    /**
     * S-tunnel-20 (tunnel-049): a stored column that is not a JSON object
     * fails CLOSED as SERVER_KEY_INVALID (transaction rolled back, server
     * row never created) instead of copying garbage into `servers`.
     */
    public function testClaimCodeFailsClosedOnUnparsableStoredKey(): void
    {
        $rolledBack = false;
        $insertedServer = false;
        $db = $this->createMock(Connection::class);
        $db->method('rollBackTrans')->willReturnCallback(
            static function () use (&$rolledBack): void {
                $rolledBack = true;
            },
        );
        $db->method('query')->willReturnCallback(
            static function (string $sql) use (&$insertedServer): array {
                if (str_contains($sql, 'FOR UPDATE')) {
                    return [[
                        'id' => 'claim-garbage-1',
                        'expires_at' => time() + 600,
                        'claimed_by' => null,
                        'public_key_jwk' => 'not-json',
                        'hostname_candidates_json' => '[]',
                        'server_name' => 'Garbage Server',
                        'version' => '0.12.0',
                    ]];
                }
                $insertedServer = $insertedServer || str_contains($sql, 'INSERT INTO servers');
                return [];
            },
        );
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService(
                new Ed25519KeyManager($this->tmpDir . '/key.pem'),
                'https://hub.example.com',
            ),
            $this->createMock(StructuredLogger::class),
            $this->createMock(AuditLogger::class),
            'https://hub.example.com',
        );

        try {
            $handler->handleClaimCode('ABCD-2345', 'user-garbage-1');
            self::fail('Expected SERVER_KEY_INVALID');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('SERVER_KEY_INVALID', $e->getMessage());
        }
        self::assertTrue($rolledBack, 'the claim transaction must be rolled back');
        self::assertFalse($insertedServer);
    }
}
