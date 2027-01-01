<?php

/**
 * CP-029 / D-1a hub twin — session-family law suite.
 *
 * Mirrors the server's TokenSessionFamilyTest (413765b6) leg for leg where
 * the hub has the same seam, and pins the documented hub deviations by name:
 * the collapsed refusal text (no-probe law), the family-kill logout
 * (identity-002: carrier cut + presented family death, NOT the server's
 * account-wide sweep), the
 * absent watermark/nuclear choke, and the claims echo that never grows a
 * `sid` key (the fixed-field JwtClaims DTO is the reason — pinned here so a
 * future shared-DTO change cannot silently widen the wire).
 *
 * The family store is ALWAYS the collaborator double here: a real MySQL leg
 * lives in TokenSessionFamilyMigration055RealDbTest. What this suite owns is
 * the decision table — which arm fires, in which order, what gets written,
 * what must NEVER be touched, and what the caller sees.
 *
 * Phlix hub test: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\RefreshTokenRevocationService;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Http\Middleware\AuthMiddleware;
use Phlix\Hub\Http\Request;
use Phlix\Shared\Auth\JwtClaims;
use Phlix\Shared\Auth\SessionFamily;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * @internal
 */
final class TokenSessionFamilyTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';
    private const USER_ID = 'u-1';

    /**
     * S-identity-015 r1 cure: the family pins here assert genesis/rotation
     * law — the dated legacy-retirement cutoff is incidental to them, so the
     * seam is pinned to a far-future value instead of riding on
     * AuthManager::LEGACY_REFRESH_CUTOFF_DEFAULT staying in the future. The
     * cutoff boundary itself is pinned by LegacyRefreshCutoffTest.
     */
    private const FUTURE_LEGACY_CUTOFF = PHP_INT_MAX;

    #[\Override]
    protected function setUp(): void
    {
        AuthMiddleware::resetCache();
        // hub-identity-026: the mint-path sweep is latched per PROCESS, so the
        // fail-open pin below must start from an unclaimed window (it asserts
        // the sweep is ATTEMPTED and the mint survives).
        TokenSessionRepository::resetPruneLatchForTests();
    }

    // ------------------------------------------------------------------
    // Mint / rotation ceremony
    // ------------------------------------------------------------------

    public function testLegacyRotationOpensAFamilyAndRegistersTheMintedJti(): void
    {
        // Genesis: an UNWIRED manager mints the historical (claim-less) pair.
        $legacy = $this->manager(null)->refresh(
            $this->legacyRefreshToken(),
        );
        self::assertArrayNotHasKey('sid', $legacy['claims']);

        $grants = [];
        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('createSession')
            ->with(self::USER_ID)
            ->willReturn('fam-1');
        $store->expects(self::once())
            ->method('recordGrant')
            ->willReturnCallback(static function (string $jti, string $sid) use (&$grants): void {
                $grants[$jti] = $sid;
            });
        $store->expects(self::never())->method('touchSession');

        $rotated = $this->manager($store)->refresh($legacy['refresh_token']);

        // The family travels on BOTH new tokens …
        $jwt = new JwtHandler(self::SECRET);
        self::assertSame('fam-1', self::sessionOf($jwt->validateAccessTokenWithSession($rotated['access_token'])));
        self::assertSame('fam-1', self::sessionOf($jwt->validateRefreshTokenWithSession($rotated['refresh_token'])));
        // … and the grant registered is the ONE the handler actually signed
        // (read back from the minted token, never trusted from the builder).
        $mintedJti = self::jtiOf($jwt->validateTokenWithSession($rotated['refresh_token']));
        self::assertSame(['fam-1'], array_values($grants));
        self::assertArrayHasKey($mintedJti, $grants);
        // Wire envelope stays byte-ident: the DTO echo drops the sid claim.
        self::assertArrayNotHasKey('sid', $rotated['claims']);
    }

    public function testTheGrantRegistrationCarriesTheSignedTokensOwnExpiry(): void
    {
        // D1a cure twin limb 1 (hub): the mint path hands recordGrant the OWN
        // exp of the token it actually signed. The read-back is the single
        // source (the same authority law as the jti) — never a config guess,
        // because a future TTL edit must not retroactively move a live row's
        // sweep horizon. Red at the parent: the 2-arg mint passes no expiry,
        // the captured stamp stays null and the identity assert convicts.
        $legacy = $this->manager(null)->refresh($this->legacyRefreshToken());

        $recorded = [];
        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('createSession')
            ->with(self::USER_ID)
            ->willReturn('fam-exp');
        $store->expects(self::once())
            ->method('recordGrant')
            ->willReturnCallback(
                static function (string $jti, string $sid, ?int $expiresAt = null) use (&$recorded): void {
                    $recorded[] = [$jti, $sid, $expiresAt];
                }
            );

        $rotated = $this->manager($store)->refresh($legacy['refresh_token']);

        $jwt = new JwtHandler(self::SECRET);
        $lineage = $jwt->validateTokenWithSession($rotated['refresh_token']);
        self::assertIsArray($lineage);
        $signed = $lineage['claims'];

        self::assertCount(1, $recorded);
        [$jti, $sid, $expiresAt] = $recorded[0];
        self::assertSame('fam-exp', $sid);
        self::assertSame($signed->jti, $jti);
        self::assertSame(
            $signed->exp,
            $expiresAt,
            'the stamped expiry must BE the token\'s own baked exp, read back from the mint',
        );
        self::assertGreaterThan(time(), (int) $expiresAt, 'a freshly minted grant cannot already be expired');
    }

    public function testRotationContinuesInsideTheFamilyAndConsumesBeforeMinting(): void
    {
        $presented = $this->familyRefreshToken('fam-1');
        $jti = self::jtiOf((new JwtHandler(self::SECRET))->validateTokenWithSession($presented));

        $log = [];
        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects(self::never())->method('createSession');
        $store->method('findGrant')
            ->with($jti, 10)
            ->willReturn([
                'jti' => $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
                'consumed' => false, 'withinGrace' => false,
            ]);
        $store->method('markGrantConsumed')->willReturnCallback(
            static function () use (&$log): bool {
                $log[] = 'consumed';
                return true;
            }
        );
        $store->method('recordGrant')->willReturnCallback(
            static function () use (&$log): void {
                $log[] = 'granted';
            }
        );
        $store->method('touchSession')->willReturnCallback(
            static function (string $sid) use (&$log): void {
                $log[] = 'touched:' . $sid;
            }
        );
        $store->expects(self::never())->method('revokeSession');

        $rotated = $this->manager($store)->refresh($presented);

        // Consume-before-mint is the whole anti-theft timing law; the hub's
        // createAuthResponse then records and touches. Pin the measured
        // order exactly: ['consumed', 'granted', 'touched:fam-1'].
        self::assertSame(['consumed', 'granted', 'touched:fam-1'], $log);

        $jwt = new JwtHandler(self::SECRET);
        self::assertSame('fam-1', self::sessionOf($jwt->validateRefreshTokenWithSession($rotated['refresh_token'])));
    }

    /**
     * SRV-S16 twin — LOST CONSUME, winner IN WINDOW: the first read said
     * live, the atomic flip answered false — a concurrent rotation won the
     * row between read and write. The fresh re-read shows it consumed inside
     * the grace window: the benign multi-tab race. The presentation rotates
     * on inside the family — exactly one re-read, no second consume attempt,
     * no revocation, no audit entry.
     */
    public function testLostConsumeReadjudicatesAnInWindowWinnerAsTheBenignRace(): void
    {
        $presented = $this->familyRefreshToken('fam-1');
        $jti = self::jtiOf((new JwtHandler(self::SECRET))->validateTokenWithSession($presented));

        $live = ['jti' => $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => false, 'withinGrace' => false];
        $wonInWindow = ['jti' => $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => true, 'withinGrace' => true];

        $store = $this->createMock(TokenSessionRepository::class);
        $reads = [$live, $wonInWindow];
        $store->expects(self::exactly(2))
            ->method('findGrant')
            ->with($jti, 10)
            ->willReturnCallback(static function () use (&$reads): ?array {
                return array_shift($reads);
            });
        $store->expects(self::once())->method('markGrantConsumed')->with($jti)->willReturn(false);
        $store->expects(self::never())->method('revokeSession');
        $store->expects(self::once())->method('recordGrant');

        $audited = [];
        $rotated = $this->manager($store, auditSink: $audited)->refresh($presented);

        self::assertSame([], $audited, 'the benign lost race audits nothing');
        self::assertSame(
            'fam-1',
            self::sessionOf((new JwtHandler(self::SECRET))->validateRefreshTokenWithSession($rotated['refresh_token'])),
            'the benign race rotates INSIDE the family',
        );
    }

    /**
     * SRV-S16 twin — LOST CONSUME, winner OUTSIDE WINDOW: the re-read shows
     * the grant consumed long enough ago that the grace window closed — a
     * theft verdict, routed through the exact reuse arm a sequential replay
     * takes: family killed with 'refresh_token_reuse', presentation refused
     * with the hub's collapsed text, nothing minted.
     */
    public function testLostConsumeRoutesAnOutOfWindowWinnerThroughReuseRevocation(): void
    {
        $presented = $this->familyRefreshToken('fam-1');
        $jti = self::jtiOf((new JwtHandler(self::SECRET))->validateTokenWithSession($presented));

        $live = ['jti' => $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => false, 'withinGrace' => false];
        $wonOutside = ['jti' => $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => true, 'withinGrace' => false];

        $store = $this->createMock(TokenSessionRepository::class);
        $reads = [$live, $wonOutside];
        $store->method('findGrant')
            ->willReturnCallback(static function () use (&$reads): ?array {
                return array_shift($reads);
            });
        $store->expects(self::once())->method('markGrantConsumed')->willReturn(false);
        $store->expects(self::once())
            ->method('revokeSession')
            ->with('fam-1', 'refresh_token_reuse');
        $store->expects(self::never())->method('recordGrant');

        $audited = [];
        $this->expectExceptionMessage('Invalid or expired refresh token');
        try {
            $this->manager($store, auditSink: $audited)->refresh($presented);
        } finally {
            self::assertSame([['refresh_token_reuse', [
                'user_id' => self::USER_ID, 'context' => 'refresh', 'session_id' => 'fam-1', 'jti' => $jti,
            ]]], $audited);
        }
    }

    /**
     * SRV-S16 twin — LOST CONSUME ON A VANISHED GRANT: the row was swept
     * between the read and the flip. The re-read answers null and the
     * unknown-grant arm fails closed; nothing is minted, nothing revoked.
     */
    public function testLostConsumeOnAVanishedGrantFailsClosed(): void
    {
        $presented = $this->familyRefreshToken('fam-1');
        $jti = self::jtiOf((new JwtHandler(self::SECRET))->validateTokenWithSession($presented));

        $live = ['jti' => $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => false, 'withinGrace' => false];

        $store = $this->createMock(TokenSessionRepository::class);
        $reads = [$live, null];
        $store->method('findGrant')
            ->willReturnCallback(static function () use (&$reads): ?array {
                return array_shift($reads);
            });
        $store->expects(self::once())->method('markGrantConsumed')->willReturn(false);
        $store->expects(self::never())->method('revokeSession');
        $store->expects(self::never())->method('recordGrant');

        $audited = [];
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->manager($store, auditSink: $audited)->refresh($presented);
        } finally {
            self::assertSame('refresh_grant_unknown', $audited[0][0] ?? 'NOT-REACHED');
        }
    }

    /**
     * SRV-S16 twin — LOST CONSUME TWICE: every read says the grant is live
     * and every atomic flip still answers false. One re-adjudication is the
     * budget; losing again is a state the statement cannot vouch for, so it
     * mints NOTHING and refuses with the server arbiter's audit reason
     * 'refresh_grant_consume_lost' — the literal admin surfaces read
     * side-by-side with the server's — behind the hub's collapsed wire text.
     */
    public function testConsumeLostTwiceRefusesWithTheArbiterReason(): void
    {
        $presented = $this->familyRefreshToken('fam-1');
        $jti = self::jtiOf((new JwtHandler(self::SECRET))->validateTokenWithSession($presented));

        $live = ['jti' => $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => false, 'withinGrace' => false];

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('findGrant')->willReturn($live);
        $store->expects(self::exactly(2))->method('markGrantConsumed')->willReturn(false);
        $store->expects(self::never())->method('revokeSession');
        $store->expects(self::never())->method('recordGrant');

        $audited = [];
        $this->expectExceptionMessage('Invalid or expired refresh token');
        try {
            $this->manager($store, auditSink: $audited)->refresh($presented);
        } finally {
            self::assertSame([['refresh_grant_consume_lost', [
                'user_id' => self::USER_ID, 'context' => 'refresh', 'session_id' => 'fam-1', 'jti' => $jti,
            ]]], $audited);
        }
    }

    public function testUnwiredStoreMintsTheLegacyShapeExactly(): void
    {
        $legacy = $this->legacyRefreshToken();
        $rotated = $this->manager(null)->refresh($legacy);

        $jwt = new JwtHandler(self::SECRET);
        self::assertNull(self::sessionOf($jwt->validateAccessTokenWithSession($rotated['access_token'])));
        self::assertNull(self::sessionOf($jwt->validateRefreshTokenWithSession($rotated['refresh_token'])));
        self::assertArrayNotHasKey('sid', $rotated['claims']);
        // The historical six-key envelope stands untouched.
        self::assertSame(
            ['access_token', 'refresh_token', 'token_type', 'expires_in', 'user', 'claims'],
            array_keys($rotated),
        );
    }

    public function testLoginOpensAFamilyAndStampsBothTokens(): void
    {
        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('createSession')->with(self::USER_ID)->willReturn('fam-new');
        $store->expects(self::once())->method('recordGrant');

        [$repo, $jwt, $audit, $logger, $rateLimiter] = $this->deps();
        $repo->method('findByUsername')->willReturn(['id' => self::USER_ID, 'username' => 'nina']);
        $repo->method('verifyPassword')->willReturn(true);
        $manager = new AuthManager(
            $repo,
            $jwt,
            $audit,
            $logger,
            $rateLimiter,
            null,
            null,
            null,
            true,
            null,
            null,
            $store,
        );

        $response = $manager->login('nina', 'correct-pw', '203.0.113.9');

        self::assertSame('fam-new', self::sessionOf($jwt->validateAccessTokenWithSession($response['access_token'])));
        self::assertSame('fam-new', self::sessionOf($jwt->validateRefreshTokenWithSession($response['refresh_token'])));
        self::assertArrayNotHasKey('sid', $response['claims']);
    }

    // ------------------------------------------------------------------
    // Reuse detection — the decision table, arm by arm
    // ------------------------------------------------------------------

    public function testReuseOutsideGraceRevokesTheFamilyOnlyAndRefuses(): void
    {
        $audited = [];
        $presented = $this->familyRefreshToken('fam-1');
        $jti = self::jtiOf((new JwtHandler(self::SECRET))->validateTokenWithSession($presented));

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('findGrant')->willReturn([
            'jti' => (string) $jti, 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => true, 'withinGrace' => false,
        ]);
        $store->expects(self::once())->method('revokeSession')->with('fam-1', 'refresh_token_reuse');
        $store->expects(self::never())->method('markGrantConsumed');
        $store->expects(self::never())->method('createSession');

        $carrier = $this->createMock(RefreshTokenRevocationService::class);
        $carrier->method('isRevoked')->willReturn(false);
        $carrier->expects(self::never())->method('revoke');

        $this->expectExceptionMessage('Invalid or expired refresh token');
        try {
            $this->manager($store, $carrier, $audited)->refresh($presented);
        } finally {
            // Family death never reaches the carrier layer (COOKIE-DESIGN:
            // orthogonal jobs), and the audit reason is the ONLY place the
            // distinction lives (the wire text is collapsed by law).
            self::assertSame([['refresh_token_reuse', [
                'user_id' => self::USER_ID, 'context' => 'refresh', 'session_id' => 'fam-1', 'jti' => $jti,
            ]]], $audited);
        }
    }

    public function testReplayInsideGraceRotatesOnWithoutRevocation(): void
    {
        $presented = $this->familyRefreshToken('fam-1');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('findGrant')->willReturn([
            'jti' => 'anything', 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => true, 'withinGrace' => true,
        ]);
        $store->expects(self::never())->method('revokeSession');
        $store->expects(self::never())->method('markGrantConsumed');
        $store->expects(self::once())->method('recordGrant');
        $store->expects(self::once())->method('touchSession')->with('fam-1');

        $rotated = $this->manager($store)->refresh($presented);
        self::assertSame(
            'fam-1',
            self::sessionOf((new JwtHandler(self::SECRET))->validateRefreshTokenWithSession($rotated['refresh_token'])),
        );
    }

    public function testRevokedFamilyRefusesRefreshWithoutReRevoking(): void
    {
        $audited = [];
        $presented = $this->familyRefreshToken('fam-1');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('findGrant')->willReturn([
            'jti' => 'anything', 'sessionId' => 'fam-1', 'sessionStatus' => 'revoked',
            'consumed' => true, 'withinGrace' => false,
        ]);
        // A replay must not rewrite the kill that already happened.
        $store->expects(self::never())->method('revokeSession');
        $store->expects(self::never())->method('markGrantConsumed');

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->manager($store, null, $audited)->refresh($presented);
        } finally {
            self::assertSame('token_session_revoked', $audited[0][0] ?? 'NOT-REACHED');
        }
    }

    public function testUnknownGrantFailsClosed(): void
    {
        $audited = [];
        $presented = $this->familyRefreshToken('fam-1');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('findGrant')->willReturn(null);
        $store->expects(self::never())->method('markGrantConsumed');
        $store->expects(self::never())->method('revokeSession');
        $store->expects(self::never())->method('recordGrant');

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->manager($store, null, $audited)->refresh($presented);
        } finally {
            self::assertSame('refresh_grant_unknown', $audited[0][0] ?? 'NOT-REACHED');
        }
    }

    public function testGrantSessionMismatchDies(): void
    {
        $audited = [];
        $presented = $this->familyRefreshToken('fam-2');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('findGrant')->willReturn([
            'jti' => 'anything', 'sessionId' => 'fam-1', 'sessionStatus' => 'active',
            'consumed' => false, 'withinGrace' => false,
        ]);
        $store->expects(self::never())->method('markGrantConsumed');

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->manager($store, null, $audited)->refresh($presented);
        } finally {
            self::assertSame('refresh_grant_session_mismatch', $audited[0][0] ?? 'NOT-REACHED');
        }
    }

    public function testSidClaimAgainstUnwiredStoreFailsClosed(): void
    {
        $audited = [];
        $presented = $this->familyRefreshToken('fam-1');

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->manager(null, null, $audited)->refresh($presented);
        } finally {
            self::assertSame('token_store_unwired', $audited[0][0] ?? 'NOT-REACHED');
        }
    }

    public function testJtilessFamilyTokenFailsClosed(): void
    {
        $audited = [];
        // Hand-crafted below every builder: a refresh token that names a
        // family but carries no jti — the arm (b) degeneracy the store can
        // never see through the API, so the adjudicator must die on it.
        $token = $this->handcraftedRefreshToken('fam-hand', withJti: false);

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects(self::never())->method('findGrant');
        $store->expects(self::never())->method('markGrantConsumed');

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->manager($store, null, $audited)->refresh($token);
        } finally {
            self::assertSame('refresh_grant_jti_missing', $audited[0][0] ?? 'NOT-REACHED');
        }
    }

    // ------------------------------------------------------------------
    // Access-path family read (middleware seam)
    // ------------------------------------------------------------------

    public function testAccessFamilyReadIsLiveEveryRequest(): void
    {
        [$token] = $this->familyAccessPair('fam-1');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects(self::exactly(2))->method('isSessionActive')->with('fam-1')->willReturn(true);

        $middleware = $this->middleware($store);
        self::assertNull($middleware($this->apiRequest($token)));
        self::assertNull($middleware($this->apiRequest($token)));
    }

    public function testLegacyAccessNeverConsultsTheStoreAndShapeIsUntouched(): void
    {
        $token = $this->familyAccessPair(null)[0];

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects(self::never())->method('isSessionActive');

        $request = $this->apiRequest($token);
        self::assertNull($this->middleware($store)($request));
        self::assertSame(self::USER_ID, $request->userId);
        self::assertNull($request->tokenSessionId);
        self::assertInstanceOf(JwtClaims::class, $request->claims);
    }

    public function testAccessOnRevokedFamilyAnswersTheHistoricalUnauthorizedFrame(): void
    {
        [$token] = $this->familyAccessPair('fam-1');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('isSessionActive')->with('fam-1')->willReturn(false);

        $response = $this->middleware($store)($this->apiRequest($token));
        self::assertNotNull($response);
        self::assertSame(401, $response->statusCode);
        // Zero new wire codes: the SAME frame every dead credential gets.
        self::assertSame(
            ['error' => 'Unauthorized', 'code' => 'auth.invalid_token'],
            json_decode($response->body, true),
        );
    }

    public function testUnwiredStoreRefusesNamedFamilyWithSameChallengeOnly(): void
    {
        [$token] = $this->familyAccessPair('fam-1');

        $response = $this->middleware(null)($this->apiRequest($token));
        self::assertNotNull($response);
        self::assertSame(401, $response->statusCode);
        self::assertSame(
            ['error' => 'Unauthorized', 'code' => 'auth.invalid_token'],
            json_decode($response->body, true),
        );
    }

    public function testLiveFamilyHydratesTheRequestIdWithoutTouchingAnythingElse(): void
    {
        [$token] = $this->familyAccessPair('fam-9');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('isSessionActive')->willReturn(true);
        $store->expects(self::never())->method('findGrant');

        $request = $this->apiRequest($token);
        self::assertNull($this->middleware($store)($request));
        self::assertSame('fam-9', $request->tokenSessionId);
    }

    // ------------------------------------------------------------------
    // Per-device revocation + listing
    // ------------------------------------------------------------------

    public function testPerDeviceRevokeNarrowsToExactlyOneFamily(): void
    {
        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('sessionBelongsToUser')->with('fam-a', self::USER_ID)->willReturn(true);
        $store->expects(self::once())->method('revokeSession')->with('fam-a', 'logout');

        $audited = [];
        self::assertTrue($this->manager($store, auditSink: $audited)->revokeTokenSession(self::USER_ID, 'fam-a'));
        // The device's death is an audit logout for exactly that family —
        // logLogout is the historical sink, no new event shape.
        self::assertSame([['logout:' . self::USER_ID . ':fam-a', []]], $audited);
    }

    public function testForeignAndUnknownIdsBothRefuseWithoutWriting(): void
    {
        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('sessionBelongsToUser')->willReturn(false);
        $store->expects(self::never())->method('revokeSession');

        $manager = $this->manager($store);
        self::assertFalse($manager->revokeTokenSession(self::USER_ID, 'fam-other-user'));
        self::assertFalse($manager->revokeTokenSession(self::USER_ID, 'fam-never-minted'));
    }

    public function testBlankInputsAndUnwiredStoreReturnFalse(): void
    {
        self::assertFalse($this->manager(null)->revokeTokenSession(self::USER_ID, 'fam-1'));
        self::assertSame([], $this->manager(null)->listTokenSessions(self::USER_ID));

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects(self::never())->method('sessionBelongsToUser');
        self::assertFalse($this->manager($store)->revokeTokenSession('', 'fam-1'));
        self::assertFalse($this->manager($store)->revokeTokenSession(self::USER_ID, ''));
    }

    public function testListTokenSessionsDelegatesAndDegenerates(): void
    {
        $rows = [
            ['id' => 'fam-1', 'created_at' => 'x', 'last_used_at' => 'y', 'device_type' => null, 'device_name' => null],
        ];
        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects(self::once())->method('listActiveSessions')->with(self::USER_ID)->willReturn($rows);
        self::assertSame($rows, $this->manager($store)->listTokenSessions(self::USER_ID));
        self::assertSame([], $this->manager($store)->listTokenSessions(''));
    }

    // ------------------------------------------------------------------
    // Family-kill logout (identity-002): carrier cut + family death together.
    // The hub deliberately kills exactly the PRESENTED device's family (the
    // server's logout() is account-wide); the per-device DELETE seam stays
    // revokeTokenSession(). Pinned three ways below — access JWT liveness,
    // live-sibling rotation, within-grace replay — plus the arms that must
    // NOT move: legacy no-sid tokens stay carrier-only, and a foreign family
    // claim writes nothing.
    // ------------------------------------------------------------------

    public function testLogoutOfFamilyTokenKillsTheFamilyAndCutsTheCarrierTogether(): void
    {
        $token = $this->familyRefreshToken('fam-1');

        $carrier = $this->createMock(RefreshTokenRevocationService::class);
        $carrier->expects(self::once())->method('revoke');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('sessionBelongsToUser')->with('fam-1', self::USER_ID)->willReturn(true);
        $store->expects(self::once())->method('revokeSession')->with('fam-1', 'logout');
        // Logout is a cut, not an adjudication: it must never consult the
        // grant table (the presented jti may already be consumed — that is
        // exactly the finding's worst case) nor flip a consume.
        $store->expects(self::never())->method('findGrant');
        $store->expects(self::never())->method('markGrantConsumed');

        $audited = [];
        $this->manager($store, $carrier, $audited)->logout(self::USER_ID, 'ip-slot', 'explicit', $token);

        self::assertSame([['logout:' . self::USER_ID . ':ip-slot', []]], $audited);
    }

    public function testLogoutOfLegacyTokenWithoutSidNeverConsultsTheFamilyStore(): void
    {
        $token = $this->legacyRefreshToken();

        $carrier = $this->createMock(RefreshTokenRevocationService::class);
        $carrier->expects(self::once())->method('revoke');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects(self::never())->method('sessionBelongsToUser');
        $store->expects(self::never())->method('revokeSession');
        $store->expects(self::never())->method('findGrant');

        $audited = [];
        $this->manager($store, $carrier, $audited)->logout(self::USER_ID, 'ip-slot', 'explicit', $token);

        self::assertSame([['logout:' . self::USER_ID . ':ip-slot', []]], $audited);
    }

    public function testLogoutRefusesToKillAFamilyTheSignedSubjectDoesNotOwn(): void
    {
        // A validly signed family-naming token is still not a license to
        // revoke a family the signer does not own — the ownership gate runs
        // before the kill; the orthogonal carrier cut still lands.
        $token = $this->familyRefreshToken('fam-victim');

        $carrier = $this->createMock(RefreshTokenRevocationService::class);
        $carrier->expects(self::once())->method('revoke');

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('sessionBelongsToUser')->willReturn(false);
        $store->expects(self::never())->method('revokeSession');

        $this->manager($store, $carrier)->logout(self::USER_ID, 'ip-slot', 'explicit', $token);
    }

    public function testLogoutFamilyKillDeniesTheAccessJwtThroughTheSessionGate(): void
    {
        $sessions = [];
        $grants = [];
        $audited = [];
        $carrierRevoke = [];
        [$store, $manager, $pair1, , $pair3] = $this->familyKillCeremony($sessions, $grants, $audited, $carrierRevoke);

        // Control premise: the newest pair authenticates while the family lives.
        // Assigned before the assertion so the post-logout probe below is a
        // fresh expression, not a narrowed repeat of this one.
        $liveProbe = $this->middleware($store)($this->apiRequest($pair3['access_token']));
        self::assertNull($liveProbe);

        // Logout presented with the STALE first pair — the finding's worst
        // case: the carrier cut alone lands on an already-consumed jti while
        // the live device keeps sailing. Only the family kill closes the hole.
        $manager->logout(self::USER_ID, 'ip-slot', 'explicit', $pair1['refresh_token']);

        $response = $this->middleware($store)($this->apiRequest($pair3['access_token']));
        self::assertNotNull($response);
        self::assertSame(401, $response->statusCode);
        self::assertSame(
            ['error' => 'Unauthorized', 'code' => 'auth.invalid_token'],
            json_decode($response->body, true),
            'identity-002: a logged-out family must die at once, not at token expiry',
        );
    }

    public function testLogoutFamilyKillRefusesTheLiveSiblingGrant(): void
    {
        $sessions = [];
        $grants = [];
        $audited = [];
        $carrierRevoke = [];
        [, $manager, $pair1, , $pair3] = $this->familyKillCeremony($sessions, $grants, $audited, $carrierRevoke);

        $jwt = new JwtHandler(self::SECRET);
        $siblingJti = self::jtiOf($jwt->validateRefreshTokenWithSession($pair3['refresh_token']));

        $manager->logout(self::USER_ID, 'ip-slot', 'explicit', $pair1['refresh_token']);

        try {
            $manager->refresh($pair3['refresh_token']);
            self::fail('the live sibling of a killed family must not rotate');
        } catch (InvalidArgumentException $refusal) {
            self::assertSame('Invalid or expired refresh token', $refusal->getMessage());
        }

        $final = $audited[count($audited) - 1];
        self::assertSame('token_session_revoked', $final[0], 'the refusal must name the family death');
        self::assertSame(
            ['user_id' => self::USER_ID, 'context' => 'refresh', 'session_id' => 'fam-1', 'jti' => $siblingJti],
            $final[1],
        );
        self::assertCount(3, $grants, 'a refused rotation mints no fresh grant');
        self::assertSame('revoked', $sessions['fam-1']['status']);
        self::assertSame('logout', $sessions['fam-1']['reason']);
        self::assertSame(
            [self::jtiOf($jwt->validateRefreshTokenWithSession($pair1['refresh_token']))],
            $carrierRevoke,
            'the carrier still cuts exactly the presented jti — one kill, one bank row',
        );
    }

    public function testLogoutFamilyKillRefusesTheWithinGraceReplay(): void
    {
        $sessions = [];
        /** @var array<string, array{sid: string, consumedAt: int|null}> $grants */
        $grants = [];
        $audited = [];
        $carrierRevoke = [];
        [, $manager, $pair1, $pair2] = $this->familyKillCeremony($sessions, $grants, $audited, $carrierRevoke);

        $jwt = new JwtHandler(self::SECRET);
        $consumedJti = self::jtiOf($jwt->validateRefreshTokenWithSession($pair2['refresh_token']));
        // Premise pins: the replayed grant really is a consumed one inside
        // the grace window of a STILL-ACTIVE family — the exact state the
        // rotate-on arm (g) serves. The cure must not break that arm in
        // general (pinned alive by testReplayInsideGraceRotatesOnWithoutRevocation);
        // it must die only when the family itself is already killed.
        self::assertNotNull($grants[$consumedJti]['consumedAt'], 'premise: the replayed grant is already consumed');
        self::assertGreaterThanOrEqual(
            time() - SessionFamily::ROTATION_GRACE_SECONDS,
            $grants[$consumedJti]['consumedAt'],
            'premise: inside the grace window',
        );
        self::assertSame('active', $sessions['fam-1']['status']);

        $manager->logout(self::USER_ID, 'ip-slot', 'explicit', $pair1['refresh_token']);
        self::assertSame('revoked', $sessions['fam-1']['status']);

        try {
            $manager->refresh($pair2['refresh_token']);
            self::fail('a within-grace replay must die with its family, not mint a fresh pair after logout');
        } catch (InvalidArgumentException $refusal) {
            self::assertSame('Invalid or expired refresh token', $refusal->getMessage());
        }

        $final = $audited[count($audited) - 1];
        self::assertSame('token_session_revoked', $final[0]);
        self::assertSame(
            ['user_id' => self::USER_ID, 'context' => 'refresh', 'session_id' => 'fam-1', 'jti' => $consumedJti],
            $final[1],
        );
        self::assertCount(3, $grants, 'the grace-window arm must mint no fresh pair after logout');
    }

    public function testMintSurvivesPruneOutageAndLogsItLoudly(): void
    {
        // HUB-5.2 (bug #8): the estate's janitor law — housekeeping may
        // never become a login dependency. When the sweep inside
        // recordGrant() raises, the mint must still write the grant row
        // exactly as it would have, and the failure must surface — never
        // as an exception out of the credential write. identity-014 says
        // it now surfaces LOUD on the AUTH channel (captured through the
        // same temp-config idiom as the revocation suite), not via the raw
        // builtin, whose line escaped HUB_LOG_LEVEL / HUB_LOG_DIR routing.
        $grants = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<string, mixed>|null $params
             */
            static function (string $sql, ?array $params = null) use (&$grants): int {
                if (str_starts_with(ltrim($sql), 'SELECT jti FROM auth_refresh_grants')) {
                    throw new RuntimeException('simulated sweep outage: deadlock 1213');
                }
                if (str_starts_with(ltrim($sql), 'INSERT INTO auth_refresh_grants')) {
                    /** @var array<string, mixed> $params */
                    $grants[] = self::asGrantJti($params['jti'] ?? null);
                    return 1;
                }
                throw new RuntimeException('unexpected SQL in fake: ' . $sql);
            }
        );
        $store = new TokenSessionRepository($db);

        $tmp = sys_get_temp_dir() . '/phlix-hub-tsf-logger-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700, true);
        file_put_contents(
            $tmp . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => '" . $tmp . "/capture.log', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($tmp . '/logger.php');
        // Build the AUTH channel logger before arming the raw-error-log
        // witness file: first-get() chatter must not pollute the empty pin.
        LoggerFactory::get(LogChannels::AUTH);

        $previousLog = ini_get('error_log');
        $rawFile = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-014-');
        ini_set('error_log', $rawFile);
        try {
            $store->recordGrant('j-mint', 'fam-1', 1_800_000_000);
            $capture = is_file($tmp . '/capture.log') ? (string) file_get_contents($tmp . '/capture.log') : '';
            $rawWritten = (string) file_get_contents($rawFile);
        } finally {
            ini_set('error_log', (string) $previousLog);
            LoggerFactory::reset();
            foreach ([$tmp . '/logger.php', $tmp . '/capture.log', $rawFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($tmp);
        }

        self::assertSame(
            ['j-mint'],
            $grants,
            'a failing sweep must not swallow the grant mint',
        );
        self::assertStringContainsString(
            'auth.WARNING',
            $capture,
            'identity-014: the sweep hiccup is a WARNING on the AUTH channel',
        );
        self::assertStringContainsString('expiry prune failed during grant mint', $capture);
        self::assertStringContainsString('simulated sweep outage', $capture);
        self::assertSame('', $rawWritten, 'identity-014: nothing reaches the raw error log any more');
    }

    /**
     * The consume arbiter now rides the shared GrantConsume vocabulary (v0.59
     * bank row 5). Every answer-shape the driver — or a swapped one — can
     * hand back is pinned: int 1 WINS, int 0 LOSES, the unvouchable shapes
     * (null/false/array) fail closed, and a numeric string reads as the row
     * count it claims — the exact convergence with the server twin's
     * arbiter the seam docblock records.
     */
    public function testMarkGrantConsumedDecidesThroughTheSharedVerdictVocabulary(): void
    {
        $shapes = [
            'int 1 (this call flipped the row)' => [1, true],
            'int 0 (grant already spent or gone)' => [0, false],
            'null (unvouchable — fail closed)' => [null, false],
            'false (defensive driver shape)' => [false, false],
            'array (not an answer to an UPDATE)' => [[], false],
            'numeric string (server-twin convergence)' => ['1', true],
        ];

        foreach ($shapes as $label => [$answer, $expected]) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturn($answer);
            $store = new TokenSessionRepository($db);

            self::assertSame($expected, $store->markGrantConsumed('jti-shaped'), $label);
        }
    }

    public function testTheStoreShipsNoPublicPrimitiveWithoutAnSrcCaller(): void
    {
        // HUB-5.4 (bug #14): an account-wide primitive with no production
        // caller is a trap — it reads as available surface while nothing
        // exercises it. The ONLY account-wide revocation triggers are
        // exactly three: user deletion, the member's own password change
        // and the member's own token reset — plus, since S-edge-015, the
        // ADMIN reset door, which fires the same primitive with reason
        // 'admin_reset' through AuthManager::revokeAllSessionsForUser().
        // Since S-hub-identity-03b the delete seam fires
        // TokenSessionRepository::revokeAllForUser() as the service-level
        // first cut, with the 055 FK CASCADE (sessions.user_id and
        // grants.session_id both cascade) demoted to the storage-level
        // belt; since S-hub-identity-21 the member's own changePassword()
        // fires the same primitive as the account-wide 'password_changed'
        // cut (acting family included). No "disabled-but-alive" state
        // exists to revoke (users carries no status column), so no further
        // primitive may accrete behind us.
        $methods = (new ReflectionClass(TokenSessionRepository::class))
            ->getMethods(ReflectionMethod::IS_PUBLIC);
        $srcRoot = dirname(__DIR__, 3) . '/src';
        $offenders = [];

        foreach ($methods as $method) {
            $name = $method->getName();
            if ($method->isConstructor() || $method->isStatic()) {
                continue;
            }

            $needle = '->' . $name . '(';
            $called = false;
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcRoot));
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                    $called = true;
                    break;
                }
            }

            if (!$called) {
                $offenders[] = $name;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'every public TokenSessionRepository primitive must have a production caller in src/.',
        );
    }

    private static function asGrantJti(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * @param array<int, array{0:string,1:array<string,mixed>}> $auditSink
     */
    private function manager(
        ?TokenSessionRepository $store,
        ?RefreshTokenRevocationService $carrier = null,
        array &$auditSink = [],
    ): AuthManager {
        [$repo, $jwt, $audit, $logger, $rateLimiter] = $this->deps();
        $audit
            ->method('logFailedAuth')
            ->willReturnCallback(static function (string $reason, array $context) use (&$auditSink): void {
                $auditSink[] = [$reason, $context];
            });
        $audit
            ->method('logLogout')
            ->willReturnCallback(static function (string $userId, string $sessionId) use (&$auditSink): void {
                $auditSink[] = ['logout:' . $userId . ':' . $sessionId, []];
            });

        return new AuthManager(
            $repo,
            $jwt,
            $audit,
            $logger,
            $rateLimiter,
            null,
            null,
            null,
            true,
            $carrier,
            null,
            $store,
            legacyRefreshCutoff: self::FUTURE_LEGACY_CUTOFF,
        );
    }

    /**
     * @return array{0: UserRepository&MockObject, 1: JwtHandler,
     *               2: AuditLogger&MockObject, 3: StructuredLogger&MockObject,
     *               4: RateLimiter}
     */
    private function deps(): array
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn(['id' => self::USER_ID, 'username' => 'nina', 'password_hash' => 'hash']);
        $jwt = new JwtHandler(self::SECRET);
        return [
            $repo,
            $jwt,
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
        ];
    }

    /**
     * The family claim of a validated lineage, failing loudly when a fixture
     * token did not validate at all (null lineage is a broken test, never a
     * silent null family). Typed narrowing for the analyzer: the manager and
     * middleware read the same claim through these seams.
     *
     * @param array{claims: JwtClaims, session_id: ?string}|null $lineage
     */
    private static function sessionOf(?array $lineage): ?string
    {
        if ($lineage === null) {
            self::fail('twin fixture token must validate through the lineage seam');
        }

        return $lineage['session_id'];
    }

    /**
     * The jti of a validated lineage, fail-loud on absence — premise pins
     * read back the EXACT minted token's id instead of trusting a fixture.
     *
     * @param array{claims: JwtClaims, session_id: ?string}|null $lineage
     */
    private static function jtiOf(?array $lineage): string
    {
        if ($lineage === null) {
            self::fail('twin fixture token must validate through the lineage seam');
        }

        $jti = $lineage['claims']->jti;
        if (!is_string($jti)) {
            self::fail('twin fixture refresh token must carry a jti');
        }

        return $jti;
    }

    /** A pre-055 (no sid claim) refresh token: minted by an unwired manager. */
    private function legacyRefreshToken(): string
    {
        return $this->manager(null)
            ->refresh($this->handcraftedRefreshToken(null))['refresh_token'];
    }

    /**
     * A refresh token of family $family, minted through a genesis store that
     * registers its jti — the presented artifact for adjudication legs.
     */
    private function familyRefreshToken(string $family): string
    {
        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('createSession')->willReturn($family);
        return $this->manager($store)
            ->refresh($this->handcraftedRefreshToken(null))['refresh_token'];
    }

    /**
     * @return array{0:string,1:string} [access token, refresh token] of $family
     *     (null family mints through an UNWIRED manager — the legacy pair).
     */
    private function familyAccessPair(?string $family): array
    {
        if ($family === null) {
            $response = $this->manager(null)->refresh($this->handcraftedRefreshToken(null));
            return [$response['access_token'], $response['refresh_token']];
        }

        $mintStore = $this->createMock(TokenSessionRepository::class);
        $mintStore->method('createSession')->willReturn($family);
        $response = $this->manager($mintStore)->refresh($this->handcraftedRefreshToken(null));
        return [$response['access_token'], $response['refresh_token']];
    }

    /**
     * Hand-craft an HS256 refresh JWT (optionally with a sid claim) signed
     * with the test secret — the shape NO hub builder produces (jti-less,
     * or family-naming without a grant), which is exactly why the
     * adjudicator needs arms for it.
     */
    private function handcraftedRefreshToken(?string $family, bool $withJti = true): string
    {
        $now = time();
        $payload = [
            'iss' => 'phlix-hub',
            'aud' => 'hub',
            'sub' => self::USER_ID,
            'iat' => $now,
            'exp' => $now + 600,
            'type' => 'refresh',
        ];
        if ($withJti) {
            $payload['jti'] = 'jti-' . bin2hex(random_bytes(8));
        }
        if ($family !== null) {
            $payload['sid'] = $family;
        }

        $encode = static fn (string $part): string => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');
        $flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        $header = $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], $flags));
        $signingInput = $header
            . '.' . $encode(json_encode($payload, $flags));

        return $signingInput . '.' . $encode(hash_hmac('sha256', $signingInput, self::SECRET, true));
    }

    private function middleware(?TokenSessionRepository $store): AuthMiddleware
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('userExists')->willReturn(true);
        return new AuthMiddleware(new JwtHandler(self::SECRET), $repo, $store);
    }

    private function apiRequest(string $bearerToken): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = '/api/v1/me';
        $request->bearerToken = $bearerToken;
        return $request;
    }

    /**
     * A family store with real rotating state, built on the mock seam:
     * sessions/grants live in the CALLER's arrays (bound by reference into
     * the stub callbacks) so tests can pin premises and effects directly.
     * The shapes mirror the real repository's vocabulary exactly — same
     * `fam-` style ids, same findGrant tuple semantics, the session status
     * JOINED into the grant read like the SQL twin does.
     *
     * @param array<string, array{user: string, status: string, reason: string|null}> $sessions
     * @param array<string, array{sid: string, consumedAt: int|null}>                 $grants
     */
    private function statefulStore(array &$sessions, array &$grants): TokenSessionRepository
    {
        $store = $this->createMock(TokenSessionRepository::class);

        $store->method('createSession')->willReturnCallback(
            /**
             * @param string|null $deviceName intentionally unused — the fake
             *     does not model device columns; rotation only needs the id.
             */
            static function (
                string $userId,
                ?string $deviceType = null,
                ?string $deviceName = null
            ) use (&$sessions): string {
                $sessionId = 'fam-' . (count($sessions) + 1);
                $sessions[$sessionId] = ['user' => $userId, 'status' => 'active', 'reason' => null];
                return $sessionId;
            }
        );
        $store->method('isSessionActive')->willReturnCallback(
            static function (string $sessionId) use (&$sessions): bool {
                return ($sessions[$sessionId]['status'] ?? null) === 'active';
            }
        );
        $store->method('findGrant')->willReturnCallback(
            /**
             * @return array{jti: string, sessionId: string, sessionStatus: string,
             *     consumed: bool, withinGrace: bool}|null
             */
            static function (string $jti, int $graceSeconds) use (&$sessions, &$grants): ?array {
                $grant = $grants[$jti] ?? null;
                if ($grant === null) {
                    return null;
                }

                return [
                    'jti' => $jti,
                    'sessionId' => $grant['sid'],
                    'sessionStatus' => $sessions[$grant['sid']]['status'] ?? 'revoked',
                    'consumed' => $grant['consumedAt'] !== null,
                    'withinGrace' => $grant['consumedAt'] !== null
                        && $grant['consumedAt'] >= time() - $graceSeconds,
                ];
            }
        );
        $store->method('recordGrant')->willReturnCallback(
            /**
             * @param int|null $expiresAt intentionally unused — the fake
             *     needs no sweep horizon, only the grant roster.
             */
            static function (string $jti, string $sessionId, ?int $expiresAt = null) use (&$grants): void {
                $grants[$jti] = ['sid' => $sessionId, 'consumedAt' => null];
            }
        );
        $store->method('markGrantConsumed')->willReturnCallback(
            static function (string $jti) use (&$grants): bool {
                if (!isset($grants[$jti]) || $grants[$jti]['consumedAt'] !== null) {
                    return false;
                }

                $grants[$jti]['consumedAt'] = time();
                return true;
            }
        );
        $store->method('touchSession')->willReturnCallback(
            static function (string $sessionId) use (&$sessions): void {
                self::assertArrayHasKey($sessionId, $sessions, 'a rotation must only touch a family that exists');
            }
        );
        $store->method('revokeSession')->willReturnCallback(
            static function (string $sessionId, string $reason) use (&$sessions): void {
                if (isset($sessions[$sessionId])) {
                    $sessions[$sessionId]['status'] = 'revoked';
                    $sessions[$sessionId]['reason'] = $reason;
                }
            }
        );
        $store->method('sessionBelongsToUser')->willReturnCallback(
            static function (string $sessionId, string $userId) use (&$sessions): bool {
                return ($sessions[$sessionId]['user'] ?? null) === $userId;
            }
        );

        return $store;
    }

    /**
     * Genesis→rotate→rotate through the stateful store: a three-generation
     * family (grant j1 consumed by the j2 mint, j2 consumed within grace by
     * the j3 mint, j3 live). Returns the players; the caller performs the
     * logout and its chosen kill-probe leg.
     *
     * @param array<string, array{user: string, status: string, reason: string|null}> $sessions
     * @param array<string, array{sid: string, consumedAt: int|null}>                 $grants
     * @param array<int, array{0: string, 1: array<string, mixed>}>                   $audited
     * @param list<string>                                                            $carrierRevoke
     *
     * @return array{0: TokenSessionRepository, 1: AuthManager,
     *     2: array{access_token: string, refresh_token: string, token_type: string,
     *         expires_in: int, user: array<string, mixed>, claims: array<string, mixed>},
     *     3: array{access_token: string, refresh_token: string, token_type: string,
     *         expires_in: int, user: array<string, mixed>, claims: array<string, mixed>},
     *     4: array{access_token: string, refresh_token: string, token_type: string,
     *         expires_in: int, user: array<string, mixed>, claims: array<string, mixed>}}
     */
    private function familyKillCeremony(array &$sessions, array &$grants, array &$audited, array &$carrierRevoke): array
    {
        $store = $this->statefulStore($sessions, $grants);

        $carrier = $this->createMock(RefreshTokenRevocationService::class);
        $carrier->method('revoke')->willReturnCallback(
            static function (string $jti, string $userId, int $expiresAt) use (&$carrierRevoke): bool {
                $carrierRevoke[] = $jti;
                return true;
            }
        );
        $carrier->method('isRevoked')->willReturnCallback(
            static function (string $jti) use (&$carrierRevoke): bool {
                return in_array($jti, $carrierRevoke, true);
            }
        );

        $manager = $this->manager($store, $carrier, $audited);

        $pair1 = $manager->refresh($this->handcraftedRefreshToken(null));
        $pair2 = $manager->refresh($pair1['refresh_token']);
        $pair3 = $manager->refresh($pair2['refresh_token']);

        return [$store, $manager, $pair1, $pair2, $pair3];
    }
}
