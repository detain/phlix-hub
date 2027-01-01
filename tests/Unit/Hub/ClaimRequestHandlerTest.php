<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\ClaimRequestHandler;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Shared\Hub\ClaimRequest;
use Phlix\Shared\Database\WriteResult;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see ClaimRequestHandler}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class ClaimRequestHandlerTest extends TestCase
{
    /**
     * Canonical RFC-4122 v4 UUID: 8-4-4-4-12 lowercase hex, version nibble
     * `4`, variant nibble one of 8/9/a/b. The claim `id` doubles as the
     * unguessable poll secret a headless server uses to fetch its enrollment
     * JWT, so it MUST be a >=128-bit CSPRNG value of this exact shape (S4).
     */
    private const string UUID_V4_REGEX =
        '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-claim-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        $files = glob($this->tmpDir . '/*');
        self::assertIsArray($files);
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    public function testGenerateClaimCodeReturns4Plus4Format(): void
    {
        $db = $this->createMock(Connection::class);
        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        $code = $handler->generateClaimCode();

        self::assertSame(9, strlen($code));
        self::assertSame('-', $code[4]);
        $parts = explode('-', $code);
        self::assertSame(4, strlen($parts[0]));
        self::assertSame(4, strlen($parts[1]));
        self::assertMatchesRegularExpression('/^[A-Z2-9]{4}$/', $parts[0]);
        self::assertMatchesRegularExpression('/^[A-Z2-9]{4}$/', $parts[1]);
    }

    public function testGenerateClaimCodeHasNoAmbiguousCharacters(): void
    {
        $db = $this->createMock(Connection::class);
        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        for ($i = 0; $i < 50; $i++) {
            $code = $handler->generateClaimCode();
            $parts = explode('-', $code);
            foreach ($parts as $part) {
                self::assertStringNotContainsString('0', $part);
                self::assertStringNotContainsString('O', $part);
                self::assertStringNotContainsString('I', $part);
                self::assertStringNotContainsString('1', $part);
            }
        }
    }

    public function testHandleNewClaimRejectsInvalidProtocolVersion(): void
    {
        $db = $this->createMock(Connection::class);
        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        $request = new ClaimRequest(
            serverName: 'Test Server',
            version: '0.11.0',
            publicKeysJwk: $this->validEd25519Jwk(),
            hostnameCandidates: ['https://localhost:32400'],
            protocolVersion: 'v2',
        );

        $this->expectException(\InvalidArgumentException::class);
        $handler->handleNewClaim($request);
    }

    public function testHandleNewClaimRejectsMalformedJwk(): void
    {
        $db = $this->createMock(Connection::class);
        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        $request = new ClaimRequest(
            serverName: 'Test Server',
            version: '0.11.0',
            publicKeysJwk: ['kty' => 'RSA'],
            hostnameCandidates: [],
            protocolVersion: 'v1',
        );

        $this->expectException(\InvalidArgumentException::class);
        $handler->handleNewClaim($request);
    }

    public function testHandleNewClaimInsertsPendingClaim(): void
    {
        $db = $this->createMock(Connection::class);
        $inserted = [];
        $db->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$inserted) {
                if (str_contains($sql, 'INSERT INTO server_claims')) {
                    $inserted = $params;
                }
                return [];
            });

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        $request = new ClaimRequest(
            serverName: 'My NAS',
            version: '0.11.0',
            publicKeysJwk: $this->validEd25519Jwk(),
            hostnameCandidates: ['https://192.168.1.100:32400'],
            protocolVersion: 'v1',
        );

        $response = $handler->handleNewClaim($request);

        self::assertNotEmpty($response->claimCode);
        self::assertSame(9, strlen($response->claimCode));
        self::assertSame(600, $response->expiresIn);
        self::assertNotEmpty($response->claimId);
        self::assertSame('https://hub.example.com', $response->hubBaseUrl);

        // S4: the claim id (the poll secret) must be a CSPRNG UUID v4 and the
        // value persisted to server_claims.id must be that same value.
        self::assertMatchesRegularExpression(self::UUID_V4_REGEX, $response->claimId);
        self::addToAssertionCount(1);
        self::assertSame($response->claimId, $inserted['id']);
        self::assertMatchesRegularExpression(self::UUID_V4_REGEX, (string) $inserted['id']);

        // SH-049 (review hub__secaudit #1): the pairing code is persisted ONLY
        // as a sha256 over its canonical normalised form (separators stripped,
        // uppercased) — the same normalisation the fingerprint law uses. The
        // plaintext display form rides the wire to the console once and never
        // touches the table, so a row dump cannot pair any server.
        self::assertArrayNotHasKey('claim_code', $inserted);
        self::assertSame(
            hash('sha256', strtoupper((string) preg_replace('/[^a-zA-Z0-9]/', '', $response->claimCode))),
            $inserted['claim_code_hash'] ?? null,
            'stored value must be sha256 of the normalised code the response carries',
        );
        self::assertSame(64, strlen((string) ($inserted['claim_code_hash'] ?? '')));
    }

    /**
     * S4 regression: the claim `id` poll secret is a high-entropy CSPRNG value.
     *
     * A non-crypto RNG (mt_rand/uniqid) or a sequential/low-entropy id would
     * let an attacker guess a pending claim's id and steal the freshly-minted
     * enrollment JWT. Mint a large sample and assert every id is a canonical
     * UUID v4 (128-bit, version/variant pinned) and that all draws are unique
     * — the observable signature of {@see \Phlix\Hub\Common\Support\Ids::uuidV4()}.
     */
    public function testHandleNewClaimMintsCsprngClaimIds(): void
    {
        $db = $this->createMock(Connection::class);
        $captured = [];
        $db->method('query')
            ->willReturnCallback(function (string $sql, array $params) use (&$captured) {
                if (str_contains($sql, 'INSERT INTO server_claims')) {
                    $captured[] = (string) $params['id'];
                }
                return [];
            });

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        $draws = 500;
        for ($i = 0; $i < $draws; $i++) {
            $request = new ClaimRequest(
                serverName: 'Server ' . $i,
                version: '0.11.0',
                publicKeysJwk: $this->validEd25519Jwk(),
                hostnameCandidates: [],
                protocolVersion: 'v1',
            );
            $response = $handler->handleNewClaim($request);
            self::assertMatchesRegularExpression(self::UUID_V4_REGEX, $response->claimId);
        }

        self::assertCount($draws, $captured);
        foreach ($captured as $id) {
            self::assertMatchesRegularExpression(self::UUID_V4_REGEX, $id);
        }
        self::assertCount(
            $draws,
            array_unique($captured),
            'Every claim id draw must be unique (CSPRNG, no collisions).',
        );
    }

    /**
     * SH-049 (review hub__secaudit #1): the duplicate-retry arm can no longer
     * re-deliver a stored code — the database holds only its one-way hash, so
     * the row is NEVER a bearer of display material. The honest shape is
     * ROTATION: the retry re-issues a FRESH code under the SAME claim id
     * (poll-continuity law preserved), an UPDATE rewrites the hash, nothing
     * INSERTs (no table growth under retry pile-up), and the remaining TTL is
     * carried forward untouched — re-issuing must not extend the pairing
     * window.
     */
    public function testHandleNewClaimRotatesCodeForDuplicateRequest(): void
    {
        $existingClaimId = 'claim-existing-123';
        $existingExpiresAt = time() + 300;

        $sharedJwk = $this->validEd25519Jwk();

        $db = $this->createMock(Connection::class);
        $updates = [];
        $inserts = 0;
        $db->method('query')
            ->willReturnCallback(function (
                string $sql,
                array $params,
            ) use (
                $existingClaimId,
                $existingExpiresAt,
                $sharedJwk,
                &$updates,
                &$inserts
) {
                if (str_contains($sql, 'SELECT') && str_contains($sql, 'claimed_by IS NULL')) {
                    return [[
                        'id' => $existingClaimId,
                        'expires_at' => $existingExpiresAt,
                        'public_key_jwk' => json_encode($sharedJwk),
                    ]];
                }
                if (str_contains($sql, 'UPDATE server_claims')) {
                    $updates[] = $params;

                    return 1; // hub-tunnel-037: the guarded rotation matches its live row
                }
                if (str_contains($sql, 'INSERT INTO server_claims')) {
                    $inserts++;
                }
                return [];
            });

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);
        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        $request = new ClaimRequest(
            serverName: 'Duplicate Server',
            version: '0.11.0',
            publicKeysJwk: $sharedJwk,
            hostnameCandidates: [],
            protocolVersion: 'v1',
        );

        $response = $handler->handleNewClaim($request);

        self::assertSame($existingClaimId, $response->claimId);
        self::assertSame(9, strlen($response->claimCode));
        self::assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $response->claimCode);
        self::assertCount(1, $updates, 'the rotated code must rewrite the stored hash');
        self::assertSame(
            hash('sha256', strtoupper((string) preg_replace('/[^a-zA-Z0-9]/', '', $response->claimCode))),
            $updates[0]['claim_code_hash'] ?? null,
        );
        self::assertSame($existingClaimId, $updates[0]['id'] ?? null);
        self::assertSame(0, $inserts, 'a retry must not grow the table');
        self::assertSame(
            max(0, $existingExpiresAt - time()),
            $response->expiresIn,
            'rotation carries the REMAINING ttl — it never extends the pairing window',
        );
    }

    /**
     * hub-tunnel-037 (S-tunnel-021): the rotation UPDATE is GUARDED — it
     * re-asserts the two liveness predicates the dedupe read tested, so a
     * pairing that completed (or aged out) between the read and the write
     * cannot be churned into a dead code. SQL-shape pin: the guard clause
     * and its bound cutoff must be visible in the statement, mirroring
     * findExistingPendingClaim's pair (and 070's index shape).
     */
    public function testRotationUpdateCarriesTheLivenessGuardClause(): void
    {
        $existingClaimId = 'claim-guard-1';
        $sharedJwk = $this->validEd25519Jwk();

        // The capture happens through by-reference closure binds the analyzers
        // cannot trace, so without these @var lines both vars stay typed null
        // and psalm calls the assertions below dead code (NoValue, psalm.dev/179).
        // The declarations state what the mock actually writes; the assertions
        // still do all the checking.
        /** @var string|null $rotationSql */
        $rotationSql = null;
        /** @var array<string, mixed>|null $rotationParams */
        $rotationParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (
                string $sql,
                array $params
            ) use (
                $existingClaimId,
                $sharedJwk,
                &$rotationSql,
                &$rotationParams
            ) {
                if (str_contains($sql, 'UPDATE server_claims')) {
                    $rotationSql = $sql;
                    $rotationParams = $params;

                    return 1; // the driver's rowCount contract for a matched UPDATE
                }
                if (str_contains($sql, 'SELECT') && str_contains($sql, 'claimed_by IS NULL')) {
                    return [[
                        'id' => $existingClaimId,
                        'expires_at' => time() + 300,
                        'public_key_jwk' => json_encode($sharedJwk),
                    ]];
                }

                return [];
            },
        );

        $handler = $this->makeHandler($db);
        $handler->handleNewClaim(new ClaimRequest(
            serverName: 'Guard Probe',
            version: '0.11.0',
            publicKeysJwk: $sharedJwk,
            hostnameCandidates: [],
            protocolVersion: 'v1',
        ));

        self::assertIsString($rotationSql, 'the duplicate arm must issue the rotation UPDATE');
        self::assertStringContainsString(
            'WHERE id = :id AND claimed_by IS NULL AND expires_at > :now',
            $rotationSql,
            'the guard must re-assert the dedupe read\'s liveness pair — an unguarded '
            . 'UPDATE (the hub-tunnel-037 defect) reddens here',
        );
        self::assertIsArray($rotationParams);
        self::assertArrayHasKey('now', $rotationParams, 'the expiry cutoff rides a bound time()');
        self::assertSame($existingClaimId, $rotationParams['id'] ?? null);
    }

    /**
     * hub-tunnel-037: lost race, already-claimed arm — the dedupe read saw a
     * live pending row, the guarded UPDATE matched zero rows (a user paired
     * the claim in the window), the unlocked re-read finds claimed_by set,
     * and the refusal is the existing registered marker (mapError → 409).
     * No INSERT, no delivered code.
     */
    public function testRotationRaceLostToClaimRefusesAlreadyClaimed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('CLAIM_CODE_ALREADY_CLAIMED');

        $existingClaimId = 'claim-race-1';
        $sharedJwk = $this->validEd25519Jwk();

        $inserted = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql) use ($existingClaimId, $sharedJwk, &$inserted) {
                if (str_contains($sql, 'UPDATE server_claims')) {
                    return 0; // the guard matched nothing: pairing closed mid-request
                }
                if (str_contains($sql, 'SELECT claimed_by, expires_at FROM server_claims WHERE id = :id')) {
                    return [['claimed_by' => 'user-x', 'expires_at' => time() + 300]];
                }
                if (str_contains($sql, 'INSERT INTO server_claims')) {
                    $inserted = true;

                    return [];
                }
                if (str_contains($sql, 'SELECT') && str_contains($sql, 'claimed_by IS NULL')) {
                    return [[
                        'id' => $existingClaimId,
                        'expires_at' => time() + 300,
                        'public_key_jwk' => json_encode($sharedJwk),
                    ]];
                }

                return [];
            },
        );

        $handler = $this->makeHandler($db);
        try {
            $handler->handleNewClaim(new ClaimRequest(
                serverName: 'Race Server',
                version: '0.11.0',
                publicKeysJwk: $sharedJwk,
                hostnameCandidates: [],
                protocolVersion: 'v1',
            ));
        } finally {
            self::assertFalse($inserted, 'a lost rotation race must not grow the table');
        }
    }

    /**
     * hub-tunnel-037: lost race, expiry-class arm — the row vanished (the
     * DELETE-first poll consumed it) or is still unclaimed-but-aged; either
     * way the re-read finds no claimed_by, and the refusal is
     * CLAIM_CODE_EXPIRED (mapError → 410), the same story the poll itself
     * tells for a missing id.
     */
    public function testRotationRaceLostToExpiryOrVanishedRowRefusesExpired(): void
    {
        $sharedJwk = $this->validEd25519Jwk();

        foreach (
            [
            'vanished' => [],
            'aged out' => [['claimed_by' => null, 'expires_at' => time() - 1]],
            ] as $label => $rereadRow
        ) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturnCallback(
                static function (string $sql) use ($sharedJwk, $rereadRow) {
                    if (str_contains($sql, 'UPDATE server_claims')) {
                        return 0;
                    }
                    if (str_contains($sql, 'SELECT claimed_by, expires_at FROM server_claims WHERE id = :id')) {
                        return $rereadRow;
                    }
                    if (str_contains($sql, 'SELECT') && str_contains($sql, 'claimed_by IS NULL')) {
                        return [[
                            'id' => 'claim-race-2',
                            'expires_at' => time() + 300,
                            'public_key_jwk' => json_encode($sharedJwk),
                        ]];
                    }

                    return [];
                },
            );

            $handler = $this->makeHandler($db);
            try {
                $handler->handleNewClaim(new ClaimRequest(
                    serverName: 'Race Server',
                    version: '0.11.0',
                    publicKeysJwk: $sharedJwk,
                    hostnameCandidates: [],
                    protocolVersion: 'v1',
                ));
                self::fail("Expected CLAIM_CODE_EXPIRED refusal for the '$label' arm.");
            } catch (\InvalidArgumentException $e) {
                self::assertSame('CLAIM_CODE_EXPIRED', $e->getMessage(), $label . ' arm');
            }
        }
    }

    public function testGetClaimStatusReturnsPendingForUnclaimedRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([[
            'id' => 'claim-1',
            'status' => 'pending',
            'claimed_by' => null,
            'paired_server_id' => null,
            'expires_at' => time() + 600,
        ]]);
        $handler = $this->makeHandler($db);

        self::assertSame(['status' => 'pending'], $handler->getClaimStatus('claim-1'));
    }

    public function testGetClaimStatusReturnsExpiredWhenMissing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);
        $handler = $this->makeHandler($db);

        self::assertSame(['status' => 'expired'], $handler->getClaimStatus('nope'));
    }

    public function testGetClaimStatusReturnsExpiredWhenPastExpiry(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([[
            'id' => 'claim-1',
            'status' => 'pending',
            'claimed_by' => null,
            'paired_server_id' => null,
            'expires_at' => time() - 1,
        ]]);
        $handler = $this->makeHandler($db);

        self::assertSame(['status' => 'expired'], $handler->getClaimStatus('claim-1'));
    }

    public function testGetClaimStatusReturnsEnrollmentWhenPaired(): void
    {
        $db = $this->createMock(Connection::class);
        // SH-049: consumption is DELETE-FIRST — the winning poll is the caller
        // whose DELETE reports one row. The follow-up DELETE answers 1 here.
        // Only server_claims traffic is ordered — minting the JWT reads its
        // TTL from hub_settings, and that SELECT belongs AFTER the win.
        $order = [];
        $db->method('query')->willReturnCallback(function (string $sql) use (&$order) {
            if (str_contains($sql, 'server_claims')) {
                $order[] = str_contains($sql, 'SELECT') ? 'select' : 'delete';
            }
            if (str_contains($sql, 'SELECT')) {
                return [[
                    'id' => 'claim-1',
                    'status' => 'paired',
                    'claimed_by' => 'user-1',
                    'paired_server_id' => 'server-1',
                    'expires_at' => time() + 600,
                ]];
            }
            return 1;
        });
        $handler = $this->makeHandler($db);

        $result = $handler->getClaimStatus('claim-1');

        self::assertSame('claimed', $result['status']);
        self::assertSame('server-1', $result['server_id'] ?? null);
        self::assertSame('https://hub.example.com/.well-known/jwks.json', $result['hub_jwks_url'] ?? null);
        self::assertNotEmpty($result['enrollment_jwt'] ?? '');
        // A signed JWT is three dot-separated segments (two dots).
        self::assertSame(2, substr_count((string) ($result['enrollment_jwt'] ?? ''), '.'));
        self::assertSame(
            ['select', 'delete'],
            $order,
            'consumption must be the SECOND statement — mint only after winning the DELETE',
        );
    }

    /**
     * SH-049 (review hub__secaudit #3, single-winner consumption): two
     * concurrent polls of one paired claim used to BOTH mint enrollment JWTs
     * (SELECT → mint → DELETE ordered nothing). The DELETE's affected-rows
     * answer is now the arbiter: the loser (zero rows — the row vanished under
     * the winner's DELETE) reports `expired` and mints NOTHING.
     */
    public function testGetClaimStatusLoserOfConcurrentPollMintsNothing(): void
    {
        $db = $this->createMock(Connection::class);
        $order = [];
        $db->method('query')->willReturnCallback(function (string $sql) use (&$order) {
            if (str_contains($sql, 'server_claims')) {
                $order[] = str_contains($sql, 'SELECT') ? 'select' : 'delete';
            }
            if (str_contains($sql, 'SELECT')) {
                return [[
                    'id' => 'claim-1',
                    'status' => 'paired',
                    'claimed_by' => 'user-1',
                    'paired_server_id' => 'server-1',
                    'expires_at' => time() + 600,
                ]];
            }
            return 0;
        });
        $handler = $this->makeHandler($db);

        $result = $handler->getClaimStatus('claim-1');

        self::assertSame(['status' => 'expired'], $result);
        self::assertSame(
            ['select', 'delete'],
            $order,
            'a lost consumption DELETE stops the flow — no JWT material is produced',
        );
    }

    /**
     * SH-049: the retry-dedupe window scan must not project any bearer form of
     * the pairing code either — the stored hash is a one-way secret-stand-in
     * and even IT has no reason to travel; the arm needs only id, TTL, and
     * the JWK to identify the retry.
     */
    public function testDuplicateLookupWindowProjectsNoCodeColumns(): void
    {
        $db = $this->createMock(Connection::class);
        $windowSql = null;
        $db->method('query')->willReturnCallback(function (string $sql, array $params) use (&$windowSql) {
            if (str_contains($sql, 'claimed_by IS NULL')) {
                $windowSql = $sql;
            }
            return [];
        });
        $handler = $this->makeHandler($db);

        $handler->handleNewClaim(new ClaimRequest(
            serverName: 'Projection Probe',
            version: '0.11.0',
            publicKeysJwk: $this->validEd25519Jwk(),
            hostnameCandidates: [],
            protocolVersion: 'v1',
        ));

        self::assertIsString($windowSql, 'the new-claim path must consult the dedupe window');
        self::assertStringNotContainsString('claim_code', $windowSql);
    }

    /**
     * R19-01 + R20-04 + SH-049 law pins, driven through one full claim:
     *
     *  1. The locking read matches the hash column (`claim_code_hash = :hash`
     *     — migration 052) with equality on a UNIQUE index — still a single
     *     const-access row lock, and no REPLACE() anywhere.
     *  2. The bind param carries sha256 of the NORMALISED (stripped +
     *     uppercased) input, so lenient display variants still hit the row —
     *     and the plaintext never appears in SQL or params.
     *  3. Neither the logger nor the audit trail ever receives the claim code
     *     in plaintext (raw or normalised) — only the sha256 fingerprint under
     *     `claim_code_fp`. The code is a pairing bearer secret; logs and
     *     audit_logs outlive its 10-minute TTL by months.
     */
    public function testClaimLookupUsesIndexedNormColumnAndNeverLeadsPlaintextCode(): void
    {
        /** @var list<array{sql: string, params: array<string, mixed>}> $selects */
        $selects = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, $params = null) use (&$selects) {
                if (str_contains($sql, 'FOR UPDATE')) {
                    $selects[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];

                    return [[
                        'id' => 'claim-norm-1',
                        'expires_at' => time() + 600,
                        'claimed_by' => null,
                        'public_key_jwk' => '{"kty":"OKP","crv":"Ed25519","x":"aaa"}',
                        'hostname_candidates_json' => '[]',
                        'server_name' => 'Norm Server',
                        'version' => '0.12.0',
                    ]];
                }
                return [];
            });

        /** @var list<array<string, mixed>> $logContexts */
        $logContexts = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('info')->willReturnCallback(
            static function (string $message, array $context = []) use (&$logContexts): void {
                $logContexts[] = $context;
            },
        );
        /** @var list<array{reason: string, context: array<string, mixed>}> $auditRecords */
        $auditRecords = [];
        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logFailedAuth')->willReturnCallback(
            static function (string $reason, array $context = []) use (&$auditRecords): void {
                $auditRecords[] = ['reason' => $reason, 'context' => $context];
            },
        );

        $handler = new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService(
                new Ed25519KeyManager($this->tmpDir . '/key.pem'),
                'https://hub.example.com',
            ),
            $logger,
            $audit,
            'https://hub.example.com',
        );

        // Lenient input: lowercase + dash + stray space must normalise to DR4Q7AXB.
        $handler->handleClaimCode('dr4q-7axb ', 'user-norm-1');

        self::assertCount(1, $selects, 'exactly one locking claim read');
        self::assertStringContainsString('WHERE claim_code_hash = :hash FOR UPDATE', $selects[0]['sql']);
        self::assertStringNotContainsString('REPLACE(', $selects[0]['sql']);
        self::assertStringNotContainsString('claim_code_norm', $selects[0]['sql']);
        $expectedHash = hash('sha256', 'DR4Q7AXB');
        self::assertSame(['hash' => $expectedHash], $selects[0]['params']);

        // No plaintext code anywhere in the SQL or the bind params — the
        // statement travels with the one-way form only (SH-049).
        self::assertStringNotContainsString('DR4Q', $selects[0]['sql']);

        // No plaintext code anywhere in the log or audit payloads.
        $haystack = json_encode(['logs' => $logContexts, 'audit' => $auditRecords], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('DR4Q-7AXB', $haystack);
        self::assertStringNotContainsString('DR4Q7AXB', $haystack);

        // The success record exists and carries exactly the fingerprint.
        self::assertNotEmpty($logContexts);
        $expectedFp = substr(hash('sha256', 'DR4Q7AXB'), 0, 8);
        self::assertSame(
            $expectedFp,
            ClaimRequestHandler::claimCodeFingerprint('dr4q-7axb '),
            'fingerprint is display-variant stable',
        );
        $found = false;
        foreach ($logContexts as $context) {
            if (($context['claim_code_fp'] ?? null) !== null) {
                self::assertSame($expectedFp, $context['claim_code_fp']);
                $found = true;
            }
        }
        self::assertTrue($found, 'success INFO must carry claim_code_fp');
    }

    /**
     * S-tunnel-53 (finding hub-tunnel-059): the stored-JSON reads ride the
     * shared {@see \Phlix\Shared\Support\Json::decodeInbound()} seam. A
     * malformed stored `public_key_jwk` column takes the seam's documented
     * NULL arm and lands in the existing fail-closed refusal — the same
     * 400 server.key_invalid envelope (via mapError) the bare decode's
     * `false` produced, so the wire contract holds while the parse gains
     * an explicit depth ceiling.
     */
    public function testClaimCodeRefusesMalformedStoredJwkViaSeamNullArm(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'FOR UPDATE')) {
                    return [[
                        'id' => 'claim-bad-jwk-1',
                        'expires_at' => time() + 600,
                        'claimed_by' => null,
                        'public_key_jwk' => '{"kty":"OKP",',
                        'hostname_candidates_json' => '[]',
                        'server_name' => 'Bad JWK',
                        'version' => '0.12.0',
                    ]];
                }
                return [];
            });
        $handler = $this->makeHandler($db);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_KEY_INVALID');
        $handler->handleClaimCode('dr4q-7axb', 'user-bad-jwk-1');
    }

    /**
     * The seam's SECOND class: a stored column nested past the named JWK
     * ceiling is a structural impossibility for legitimate key material, so
     * the seam RETHROWS JsonException — and this site maps it onto the same
     * fail-closed refusal (an unusable stored key is unusable whichever
     * class made it so; the JwtHeader adoption precedent).
     */
    public function testClaimCodeRefusesOverDeepStoredJwkViaSeamThrowArm(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(static function (string $sql) {
                if (str_contains($sql, 'FOR UPDATE')) {
                    return [[
                        'id' => 'claim-deep-jwk-1',
                        'expires_at' => time() + 600,
                        'claimed_by' => null,
                        // Four bracket levels — past the stored-JWK seam
                        // cap of 4 (k levels need a depth argument of k+1;
                        // PHP counts the root, so the cap admits three). The
                        // member NAME matches the whitelist, so a bare
                        // 512-depth decode would hand back an array whose
                        // 'kty' key survives canonicalJwk() and the claim
                        // would proceed on garbage key material; the seam
                        // answers it as the structural class instead.
                        'public_key_jwk' => '{"kty":{"a":{"b":{"c":1}}}}',
                        'hostname_candidates_json' => '[]',
                        'server_name' => 'Deep JWK',
                        'version' => '0.12.0',
                    ]];
                }
                return [];
            });
        $handler = $this->makeHandler($db);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_KEY_INVALID');
        $handler->handleClaimCode('dr4q-7axb', 'user-deep-jwk-1');
    }

    /**
     * The dedupe window scan reads every row's stored JWK column: rows whose
     * column is malformed (seam null arm) or over-deep (seam throw arm) must
     * be SKIPPED, not fatal and not a match — the scan then still finds the
     * well-formed twin later in the window and rotates its code instead of
     * growing the table.
     */
    public function testDuplicateLookupSkipsPoisonedStoredJwkRows(): void
    {
        $existingClaimId = 'claim-existing-456';
        $sharedJwk = $this->validEd25519Jwk();

        $db = $this->createMock(Connection::class);
        $inserts = 0;
        $db->method('query')
            ->willReturnCallback(function (string $sql) use ($existingClaimId, $sharedJwk, &$inserts) {
                if (str_contains($sql, 'SELECT') && str_contains($sql, 'claimed_by IS NULL')) {
                    return [
                        [
                            'id' => 'claim-poison-malformed',
                            'expires_at' => time() + 300,
                            'public_key_jwk' => 'not-json{',
                        ],
                        [
                            'id' => 'claim-poison-deep',
                            'expires_at' => time() + 300,
                            'public_key_jwk' => '[[[["kty"]]]]',
                        ],
                        [
                            'id' => $existingClaimId,
                            'expires_at' => time() + 300,
                            'public_key_jwk' => json_encode($sharedJwk),
                        ],
                    ];
                }
                if (str_contains($sql, 'INSERT INTO server_claims')) {
                    $inserts++;
                }
                if (str_contains($sql, 'UPDATE server_claims')) {
                    return 1; // hub-tunnel-037: the guarded rotation matches its live row
                }
                return [];
            });

        $handler = $this->makeHandler($db);
        $request = new ClaimRequest(
            serverName: 'Poisoned Window Server',
            version: '0.11.0',
            publicKeysJwk: $sharedJwk,
            hostnameCandidates: [],
            protocolVersion: 'v1',
        );

        $response = $handler->handleNewClaim($request);

        self::assertSame($existingClaimId, $response->claimId, 'poisoned rows skip; the scan must still find the twin');
        self::assertSame(0, $inserts, 'a matched retry never INSERTs, poisoned neighbours or not');
    }

    /**
     * hub-tunnel-059 grep extinction pin (S-tunnel-53): the four inventoried
     * bare `json_decode()` sites in the group paths now carry an explicit
     * depth via Json::decodeInbound; zero bare calls may remain in any of
     * the three files (the same-source pin idiom FrameDecoderTest uses).
     */
    public function testBareJsonDecodeIsExtinctFromTheGroupPaths(): void
    {
        $targets = [
            ClaimRequestHandler::class,
            \Phlix\Hub\Hub\LibrarySharingHandler::class,
            \Phlix\Hub\Federation\FederationPushDispatcher::class,
        ];

        foreach ($targets as $class) {
            $file = (new \ReflectionClass($class))->getFileName();
            self::assertIsString($file, $class . ': source path must resolve');
            $source = file_get_contents($file);
            self::assertIsString($source, $class . ': source must be readable');

            self::assertSame(
                0,
                substr_count($source, 'json_decode('),
                $class . ' still carries a bare json_decode() call; stored-JSON reads ride Json::decodeInbound.',
            );
        }
    }

    private function makeHandler(Connection $db): ClaimRequestHandler
    {
        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $logger = $this->createMock(StructuredLogger::class);
        $audit = $this->createMock(AuditLogger::class);

        return new ClaimRequestHandler(
            $db,
            new EnrollmentJwtService($keyManager, 'https://hub.example.com'),
            $logger,
            $audit,
            'https://hub.example.com',
        );
    }

    /**
     * Valid Ed25519 JWK for testing.
     *
     * @return array<string, mixed>
     */
    private function validEd25519Jwk(): array
    {
        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = substr($keyPair, 64);
        return [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => rtrim(strtr(base64_encode($publicKey), '+/', '-_'), '='),
            'kid' => date('c'),
            'use' => 'sig',
            'alg' => 'EdDSA',
        ];
    }

    /**
     * Adoption pin (v0.57 wave-A, M-28): the private `affectedRows()` twin
     * this class carried was retired to the shared
     * {@see WriteResult::affectedRows()} narrowing — the single-winner
     * arbiter in `getClaimStatus` (the DELETE affected-rows law) now reads
     * through the shared kernel, and the RequestManager twin it was
     * byte-identical to is gone too, so no second copy can drift.
     *
     * `affectedRows('0') === 0` is the load-bearing single sample: the
     * identity-testing arms of this narrowing are pinned exhaustively in
     * RequestManagerTest's accept-set provider; here we pin only that this
     * class no longer carries the twin and the shared kernel's falsy-string
     * semantics (trap 2 — the string '0' is a SUCCESSFUL insert) hold at
     * the narrowing this file's callers ride.
     */
    public function testTheAffectedRowsTwinIsRetiredToTheSharedKernel(): void
    {
        self::assertFalse(
            (new \ReflectionClass(ClaimRequestHandler::class))->hasMethod('affectedRows'),
            'The retired ClaimRequestHandler affectedRows twin has re-materialised; '
            . 'shared WriteResult::affectedRows is the sole narrowing.',
        );
        self::assertSame(0, WriteResult::affectedRows('0'));
    }
}
