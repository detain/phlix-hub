<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\DeregisterHandler;
use Phlix\Hub\Hub\Ed25519KeyManager;
use Phlix\Hub\Hub\EnrollmentJwtService;
use Phlix\Hub\Tests\Support\Hub\InMemoryRelayGraphConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function str_contains;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Deregistration severs the relay credentials of the server it deletes
 * (phlix-hub-tunnel-008 / S-tunnel-008).
 *
 * The seat's own words: "test proves token death after deregister". Proving
 * that needs a store in which a token can actually still be alive after the
 * handler returns, so the double keeps both tables and the assertions read the
 * END STATE (`countActiveTokensInScope()`), not a mock's call count — a
 * `expects($this->once())->method('revokeForUserServer')` on a mocked service
 * would pass even if the revoke targeted the wrong (user, server) scope or ran
 * AFTER the servers row was already gone.
 *
 * The ordering half matters as much as the leg itself: revoke runs BEFORE the
 * DELETE, so there is no interleaving in which the row is dead and the token
 * is live. A failed revoke aborts the teardown instead of completing on top of
 * a live credential — the deliberate opposite of the two best-effort sever
 * legs below it, and pinned here.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class DeregisterHandlerCredentialSeverTest extends TestCase
{
    private const USER_ID = '11111111-2222-4333-8444-000000dereg00001';
    private const SERVER_ID = '22222222-2222-4333-8444-000000dereg00001';
    private const NEIGHBOUR_SERVER_ID = '22222222-2222-4333-8444-000000dereg00002';

    private string $tmpDir;

    private InMemoryRelayGraphConnection $db;

    private EnrollmentJwtService $jwtService;

    private ClientRelayTokenService $tokens;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-dereg-sever-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);

        $this->db = new InMemoryRelayGraphConnection();
        $this->db->seedServer(self::SERVER_ID, self::USER_ID);
        $this->db->seedServer(self::NEIGHBOUR_SERVER_ID, self::USER_ID);

        $keyManager = new Ed25519KeyManager($this->tmpDir . '/key.pem');
        $this->jwtService = new EnrollmentJwtService($keyManager, 'https://hub.example.com');
        $this->tokens = new ClientRelayTokenService($this->db);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ((array) glob($this->tmpDir . '/*') as $file) {
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    public function testDeregisterLeavesZeroActiveTokensInTheDeletedScope(): void
    {
        $token = $this->tokens->mint(self::USER_ID, self::SERVER_ID)['token'];
        self::assertSame(1, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));

        $handler = $this->handler(tokens: $this->tokens);
        $handler->handle(self::SERVER_ID, $this->jwtService->createEnrollmentJwt(self::SERVER_ID));

        self::assertSame(
            0,
            $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID),
            'the credential-sever leg must revoke the scope it deletes',
        );
        self::assertNull(
            $this->tokens->validate($token),
            'token death after deregister — the seat\'s own acceptance clause',
        );
        self::assertArrayNotHasKey(
            self::SERVER_ID,
            $this->db->serverRows,
            'the servers row itself must be gone (the leg is not a substitute for the delete)',
        );
    }

    public function testTheSeverOnlyTouchesTheDeletedScope(): void
    {
        $this->tokens->mint(self::USER_ID, self::SERVER_ID);
        $neighbourToken = $this->tokens->mint(self::USER_ID, self::NEIGHBOUR_SERVER_ID)['token'];

        $handler = $this->handler(tokens: $this->tokens);
        $handler->handle(self::SERVER_ID, $this->jwtService->createEnrollmentJwt(self::SERVER_ID));

        self::assertSame(0, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));
        self::assertSame(
            1,
            $this->db->countActiveTokensInScope(self::USER_ID, self::NEIGHBOUR_SERVER_ID),
            'one member\'s other server must survive its sibling\'s deregistration',
        );
        self::assertNotNull($this->tokens->validate($neighbourToken));
    }

    public function testTheRevokeIsIssuedBeforeTheServersDelete(): void
    {
        $this->tokens->mint(self::USER_ID, self::SERVER_ID);

        $handler = $this->handler(tokens: $this->tokens);
        $handler->handle(self::SERVER_ID, $this->jwtService->createEnrollmentJwt(self::SERVER_ID));

        $revokeAt = null;
        $deleteAt = null;
        foreach ($this->db->statements as $index => $statement) {
            if (
                $revokeAt === null
                && str_contains($statement, 'UPDATE client_relay_tokens SET revoked_at = NOW()')
                && str_contains($statement, 'user_id = :user_id')
            ) {
                $revokeAt = $index;
            }
            if ($deleteAt === null && str_contains($statement, 'DELETE FROM servers WHERE id = :id')) {
                $deleteAt = $index;
            }
        }

        self::assertIsInt($revokeAt, 'the scope revoke must actually be issued');
        self::assertIsInt($deleteAt, 'the servers delete must still run');
        self::assertLessThan(
            $deleteAt,
            $revokeAt,
            'revoking after the anchor is gone leaves a window in which a live token names a dead server',
        );
    }

    public function testAFailedRevokeAbortsTheDeregistrationRatherThanStrandingCredentials(): void
    {
        // The two best-effort legs (broker publish, session belt) swallow —
        // this one must not. A revoke that cannot run means the member's
        // teardown fails visibly and retries, instead of succeeding on top of
        // a live token.
        $this->tokens->mint(self::USER_ID, self::SERVER_ID);

        // The service is final, so the fault goes in one level lower: the
        // double refuses the revoke statement itself. The handler therefore
        // runs its REAL leg against a REAL service that genuinely fails, which
        // a hand-written fake of ClientRelayTokenService could not show.
        $this->db->throwOnStatementContaining = 'UPDATE client_relay_tokens SET revoked_at = NOW() WHERE user_id';

        $handler = $this->handler(tokens: $this->tokens);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('injected fault');
        try {
            $handler->handle(self::SERVER_ID, $this->jwtService->createEnrollmentJwt(self::SERVER_ID));
        } finally {
            self::assertArrayHasKey(
                self::SERVER_ID,
                $this->db->serverRows,
                'the row must survive an aborted revoke — nothing is half-torn-down',
            );
            self::assertSame(1, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));
        }
    }

    public function testAnUnwiredHandlerIssuesNoOwnerReadAtAll(): void
    {
        // The leg is optional (the test posture). Unwired must mean UNPAID: no
        // extra SELECT per deregistration. DeregisterTokenSeverWiringTest pins
        // that the container never ships this posture.
        $this->tokens->mint(self::USER_ID, self::SERVER_ID);

        $handler = $this->handler(tokens: null);
        $handler->handle(self::SERVER_ID, $this->jwtService->createEnrollmentJwt(self::SERVER_ID));

        foreach ($this->db->statements as $statement) {
            self::assertStringNotContainsString(
                'SELECT user_id FROM servers',
                $statement,
                'an unwired handler must not read the owner it has nobody to hand to',
            );
        }

        self::assertArrayNotHasKey(self::SERVER_ID, $this->db->serverRows, 'the delete itself still works');
    }

    public function testAMissingServerRowSkipsTheRevokeAndStillReportsNotFound(): void
    {
        // Refusals stay side-effect-free: an id with no owner row resolves to
        // nobody, so no revoke is issued, and the affected-row check below
        // reports SERVER_NOT_FOUND as before.
        $this->db->deleteServerRow(self::SERVER_ID);

        $handler = $this->handler(tokens: $this->tokens);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_NOT_FOUND');
        try {
            $handler->handle(self::SERVER_ID, $this->jwtService->createEnrollmentJwt(self::SERVER_ID));
        } finally {
            foreach ($this->db->statements as $statement) {
                self::assertStringNotContainsString(
                    'UPDATE client_relay_tokens SET revoked_at = NOW() WHERE user_id',
                    $statement,
                    'no owner, no revoke — the leg never fires on a scope it could not resolve',
                );
            }
        }
    }

    private function handler(?ClientRelayTokenService $tokens): DeregisterHandler
    {
        return new DeregisterHandler(
            $this->db,
            $this->jwtService,
            $this->createMock(StructuredLogger::class),
            null,
            static function (string $serverId): void {
            },
            null,
            $tokens,
        );
    }
}
