<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use InvalidArgumentException;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Hub\ClaimRequestHandler;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Hub\HeartbeatHandler;
use Phlix\Hub\Tests\Support\Narrow;
use Phlix\Shared\Hub\ClaimRequest;
use Phlix\Shared\Hub\HeartbeatDto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * W5 enforcement tests for `server.max_servers_per_user` at the claim choke
 * ({@see ClaimRequestHandler::handleClaimCode()}).
 *
 * The defaults-preservation law is pinned first: with no resolver wired (or a
 * 0/unlimited answer) the handler must issue EXACTLY the pre-W5 statement set —
 * not even a counting SELECT. Then the cap itself: refusal inside the FOR
 * UPDATE transaction, rollback, no server row.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class ClaimServerCapTest extends TestCase
{
    private string $tmpDir;

    private Connection&MockObject $db;

    /** @var list<string> Every SQL statement the handler issued, in order. */
    private array $statements = [];

    /** @var callable(string, array<string, mixed>): mixed */
    private $responder;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-claimcap-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);

        $this->statements = [];
        $this->responder = static fn (string $sql, array $params): array => [];

        $this->db = $this->createMock(Connection::class);
        $this->db->method('query')
            ->willReturnCallback(function (string $sql, $params = null) {
                $this->statements[] = $sql;

                return ($this->responder)($sql, (array) $params);
            });
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }

        parent::tearDown();
    }

    private function handler(?callable $maxServersResolver): ClaimRequestHandler
    {
        return new ClaimRequestHandler(
            $this->db,
            new EnrollmentJwtService(
                new Ed25519KeyManager($this->tmpDir . '/key.pem'),
                'https://hub.example.com',
            ),
            $this->createMock(StructuredLogger::class),
            $this->createMock(AuditLogger::class),
            'https://hub.example.com',
            $maxServersResolver,
        );
    }

    /**
     * Live unclaimed claim row; COUNT answers come from $count.
     */
    private function seedFlow(?int $ownedCount): void
    {
        $this->responder = function (string $sql, array $params) use ($ownedCount) {
            // R19-01 → SH-049: the claim lookup moved from REPLACE(claim_code,'-','')
            // (non-sargable, full-table FOR UPDATE lock storm) to the indexed
            // generated column, and now to the sha256 hash column — matcher
            // follows the current predicate shape.
            if (str_contains($sql, 'FROM server_claims WHERE claim_code_hash')) {
                return [[
                    'id'                        => 'claim-row-1',
                    'expires_at'                => time() + 600,
                    'claimed_by'                => null,
                    'public_key_jwk'            => '{"kty":"OKP","crv":"Ed25519","x":"aaa"}',
                    'hostname_candidates_json'  => '[]',
                    'server_name'               => 'Test Server',
                    'version'                   => '0.12.0',
                ]];
            }
            if ($ownedCount !== null && str_contains($sql, 'COUNT(*) AS cnt FROM servers')) {
                return [['cnt' => $ownedCount]];
            }

            // hub_settings SELECT (enrollment TTL) and everything else: empty.
            return [];
        };
    }

    /** @return list<string> Statements that are the W5 server-cap COUNT query. */
    private function countQueries(): array
    {
        return array_values(array_filter(
            $this->statements,
            static fn (string $sql): bool => str_contains($sql, 'COUNT(*) AS cnt FROM servers'),
        ));
    }

    public function testNoResolverIssuesNoCountQueryAndClaims(): void
    {
        $this->seedFlow(null);

        $result = $this->handler(null)->handleClaimCode('DR4Q-7AXB', 'user-1');

        self::assertSame([], $this->countQueries(), 'pre-W5 statement set preserved at default');
        self::assertArrayHasKey('server_id', $result);
        self::assertSame(2, substr_count($result['enrollment_jwt'], '.'), 'JWT minted (3 segments)');
    }

    public function testUnlimitedCapZeroShortCircuitsBeforeAnyQuery(): void
    {
        $this->seedFlow(50);

        $result = $this->handler(static fn (): int => 0)->handleClaimCode('DR4Q-7AXB', 'user-1');

        self::assertSame([], $this->countQueries(), 'cap 0 = unlimited: not even a counting SELECT');
        self::assertArrayHasKey('server_id', $result);
    }

    public function testCapReachedRefusesInsideTransactionAndRollsBack(): void
    {
        $this->seedFlow(2);

        $handler = $this->handler(static fn (): int => 2);
        $this->db->expects(self::never())->method('commitTrans');
        $this->db->expects(self::once())->method('rollBackTrans');

        try {
            $handler->handleClaimCode('DR4Q-7AXB', 'user-1');
            self::fail('expected SERVER_CAP_REACHED');
        } catch (InvalidArgumentException $e) {
            self::assertSame('SERVER_CAP_REACHED', $e->getMessage());
        }

        self::assertCount(1, $this->countQueries());
        foreach ($this->statements as $sql) {
            self::assertStringNotContainsString('INSERT INTO servers', $sql, 'no server row may land on refusal');
        }
    }

    public function testCapNotReachedClaimsAndCountedLive(): void
    {
        $this->seedFlow(1);

        $result = $this->handler(static fn (): int => 2)->handleClaimCode('DR4Q-7AXB', 'user-1');

        self::assertCount(1, $this->countQueries());
        self::assertArrayHasKey('server_id', $result);
    }

    public function testCapReadIsLivePerClaimNotMemoisedValue(): void
    {
        $this->seedFlow(1);

        $calls  = 0;
        $handle = static function () use (&$calls): int {
            $calls++;

            return $calls === 1 ? 5 : 1; // admin tightens the quota between claims
        };

        $handler = $this->handler($handle);
        self::assertArrayHasKey('server_id', $handler->handleClaimCode('DR4Q-7AXB', 'user-1'));

        // Second claim: fresh resolver read says cap 1, owned is still 1 -> refuse.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_CAP_REACHED');
        $handler->handleClaimCode('DR4Q-7AXB', 'user-1');
    }

    /**
     * M-HUB-24: the capped path must take the per-user serialization lock
     * (`SELECT id FROM users … FOR UPDATE`) AFTER the claim-row lock and
     * BEFORE the server-count SELECT. An implementation that counts first and
     * locks after would keep the cross-code overshoot this lock exists to
     * close while still issuing every statement — only the ORDER is the law.
     */
    public function testCappedClaimLocksUserRowAfterClaimRowAndBeforeCount(): void
    {
        $this->seedFlow(1);

        $this->handler(static fn (): int => 2)->handleClaimCode('DR4Q-7AXB', 'user-1');

        $claimIdx  = -1;
        $lockIdx   = -1;
        $countIdx  = -1;
        foreach ($this->statements as $i => $sql) {
            if ($claimIdx === -1 && str_contains($sql, 'FROM server_claims WHERE claim_code_hash')) {
                $claimIdx = $i;
            }
            if ($lockIdx === -1 && str_contains($sql, 'FROM users WHERE id = :uid FOR UPDATE')) {
                $lockIdx = $i;
            }
            if ($countIdx === -1 && str_contains($sql, 'COUNT(*) AS cnt FROM servers')) {
                $countIdx = $i;
            }
        }

        self::assertGreaterThanOrEqual(0, $claimIdx, 'claim-row lock statement issued');
        self::assertGreaterThanOrEqual(0, $lockIdx, 'users-row serialization lock issued');
        self::assertGreaterThanOrEqual(0, $countIdx, 'server count issued');
        self::assertGreaterThan($claimIdx, $lockIdx, 'user lock follows the claim-row lock (claim → user order)');
        self::assertGreaterThan($lockIdx, $countIdx, 'the count runs strictly AFTER the serialization lock');
    }

    /**
     * M-HUB-24 defaults law, lock half: with no resolver (or cap 0) the cap
     * machinery must stay statement-invisible — not even the users lock.
     */
    public function testUnlimitedPathsIssueNoUserLockStatement(): void
    {
        $this->seedFlow(null);
        $this->handler(null)->handleClaimCode('DR4Q-7AXB', 'user-1');
        foreach ($this->statements as $sql) {
            self::assertStringNotContainsString('FROM users', $sql, 'no-resolver path is lock-free');
        }

        $this->statements = [];
        $this->seedFlow(50);
        $this->handler(static fn (): int => 0)->handleClaimCode('DR4Q-7AXB', 'user-1');
        foreach ($this->statements as $sql) {
            self::assertStringNotContainsString('FROM users', $sql, 'cap-0 path is lock-free');
        }
    }

    /**
     * S-tunnel-23 (hub__tunnel-007): the claim gate and the heartbeat belt
     * share ONE constant — ClaimRequestHandler::MAX_HOSTNAME_CANDIDATES.
     * The same over-cap advertise list is REFUSED at the claim boundary
     * (M-HUB-13, behavior unchanged) and TRIMMED to exactly that count at
     * the heartbeat boundary, so the column a heartbeat rewrites can never
     * grow longer than any claim could have seeded. Pinned by the constant,
     * never a duplicated literal: moving the cap must keep both boundaries
     * reading the same source.
     */
    public function testHeartbeatBeltAndClaimGateShareTheHostnameCap(): void
    {
        $cap = ClaimRequestHandler::MAX_HOSTNAME_CANDIDATES;
        $over = [];
        for ($i = 0; $i <= $cap; $i++) {
            $over[] = 'host-' . $i . '.lan';
        }

        // Claim path: over-cap refuses with zero writes (unchanged).
        $this->responder = static fn (string $sql, array $params): array => [];
        try {
            $this->handler(null)->handleNewClaim(new ClaimRequest(
                serverName: 'Cap Parity Server',
                version: '0.12.0',
                publicKeysJwk: ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'aaa'],
                hostnameCandidates: $over,
                protocolVersion: 'v1',
            ));
            self::fail('Expected HOSTNAME_CANDIDATES_INVALID for an over-cap claim.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('HOSTNAME_CANDIDATES_INVALID', $e->getMessage());
        }
        foreach ($this->statements as $sql) {
            self::assertStringNotContainsString('INSERT INTO server_claims', $sql, 'claim refusal precedes any write');
        }

        // Heartbeat path: the identical over-cap list trims to exactly the
        // shared cap on both hostname-carrying writes.
        $serverId = 'server-cap-parity';
        $writes = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use ($serverId, &$writes): mixed {
                if (str_contains($sql, 'FOR UPDATE')) {
                    return [['id' => $serverId]];
                }
                if (str_contains($sql, 'UPDATE servers') || str_contains($sql, 'INSERT INTO server_heartbeats')) {
                    self::assertIsArray($params);
                    $writes[] = $params;
                }
                return [];
            },
        );
        $jwtService = new EnrollmentJwtService(
            new Ed25519KeyManager($this->tmpDir . '/key.pem'),
            'https://hub.example.com',
        );
        $heartbeatHandler = new HeartbeatHandler(
            $db,
            $jwtService,
            $this->createMock(StructuredLogger::class),
            new RateLimiter(60, 30),
        );
        $heartbeatHandler->handle($serverId, $jwtService->createEnrollmentJwt($serverId), new HeartbeatDto(
            serverId: $serverId,
            version: '0.12.0',
            timestamp: time(),
            uptimeSeconds: 100,
            activeSessions: 0,
            activeTranscodes: 0,
            hostnameCandidates: $over,
            libraries: [],
        ));

        self::assertCount(2, $writes, 'both hostname-carrying writes must land');
        foreach ($writes as $params) {
            $persisted = json_decode(
                Narrow::castString($params['hostname_candidates_json']),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            self::assertSame(
                array_slice($over, 0, $cap),
                $persisted,
                'heartbeat must persist exactly the shared cap many candidates, no longer',
            );
        }
    }
}
