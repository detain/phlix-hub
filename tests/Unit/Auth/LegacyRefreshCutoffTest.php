<?php

/**
 * S-identity-015 — dated retirement of the two legacy silent-accept refresh
 * arms (findings hub-identity-017 / hub-identity-018).
 *
 * Pins the contract in both directions:
 *  - INSIDE the window the jti-less and pre-055 sid-less arms stay
 *    byte-identical skip-and-accept (the registry is still skipped, the
 *    genesis family is still minted) — these legs are green at the parent
 *    commit and must stay green;
 *  - PAST the window both arms refuse with the hub's historical collapsed
 *    text while the audit carries the precise missing-claim reason (the
 *    fail-closed law of the family table, mirrored: no arm identity ever
 *    reaches the wire).
 *
 * The cutoff is driven by construction (the AuthManager seam), never by
 * sleeping: the comparison is wall-clock time() against a dated calendar
 * cutoff — the correct tool for an absolute date (the estate's hrtime law
 * governs durations; nothing here measures one). The one exception is the
 * default-cutoff boundary pin below, which IS the disclosed 2027-06-01
 * retirement alarm: the suite's incidental legacy pins no longer ride on
 * the default's future-ness (S-identity-015 r1), so this suite alone owns
 * the date.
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
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 */
final class LegacyRefreshCutoffTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';
    private const USER_ID = 'u-1';

    /** A cutoff the real wall clock is always past (retirement armed). */
    private const PAST_CUTOFF = 1;

    /** A cutoff the real wall clock is always inside (legacy honored). */
    private const INSIDE_CUTOFF = PHP_INT_MAX;

    private const COLLAPSED_TEXT = 'Invalid or expired refresh token';

    #[\Override]
    protected function setUp(): void
    {
        TokenSessionRepository::resetPruneLatchForTests();
    }

    // ------------------------------------------------------------------
    // Arm 1 (hub-identity-017): jti-less refresh retires past the cutoff
    // ------------------------------------------------------------------

    public function testJtiLessRefreshIsRefusedPastTheCutoff(): void
    {
        $audited = [];
        $grants = [];
        $sessions = [];
        $store = $this->statefulStore($sessions, $grants);

        // Carrier registry wired and consulted for nothing: a jti-less token
        // can never be revoked, which is exactly the hole the cutoff closes.
        $carrier = $this->createMock(RefreshTokenRevocationService::class);
        $carrier->expects(self::never())->method('isRevoked');

        $mgr = $this->manager($store, self::PAST_CUTOFF, $audited, $carrier);

        try {
            $mgr->refresh($this->handcraftedRefreshToken(null, withJti: false));
            self::fail('a jti-less refresh past the dated cutoff must be refused');
        } catch (InvalidArgumentException $e) {
            self::assertSame(self::COLLAPSED_TEXT, $e->getMessage(), 'the wire text stays collapsed');
        }

        self::assertSame('refresh_grant_jti_missing', $audited[0][0] ?? 'NOT-REACHED');
        self::assertSame(self::USER_ID, $audited[0][1]['user_id']);
        self::assertSame('refresh', $audited[0][1]['context']);
        self::assertSame(self::PAST_CUTOFF, $audited[0][1]['cutoff']);
        // No mint happened: the refusal precedes createAuthResponse.
        self::assertSame([], $sessions);
        self::assertSame([], $grants);
    }

    public function testJtiLessRefreshStillSkipsTheRegistryInsideWindow(): void
    {
        // Byte-identical control, differing from the refusal leg ONLY in the
        // clock side: inside the window today's skip-and-accept must run
        // exactly as it does at the parent commit — registry untouched,
        // pair minted, nothing audited.
        $audited = [];
        $grants = [];
        $sessions = [];
        $store = $this->statefulStore($sessions, $grants);

        $carrier = $this->createMock(RefreshTokenRevocationService::class);
        $carrier->expects(self::never())->method('isRevoked');

        $mgr = $this->manager($store, self::INSIDE_CUTOFF, $audited, $carrier);

        $result = $mgr->refresh($this->handcraftedRefreshToken(null, withJti: false));

        self::assertArrayHasKey('access_token', $result);
        self::assertArrayHasKey('refresh_token', $result);
        self::assertSame([], $audited, 'an accepted legacy refresh audits nothing');
        // The minted replacement is a tracked family grant — the historical
        // genesis-through-rotation shape, unchanged inside the window.
        self::assertSame(['fam-1'], array_keys($sessions));
        self::assertCount(1, $grants);
    }

    // ------------------------------------------------------------------
    // Arm 2 (hub-identity-018): sid-less refresh stops minting past the cutoff
    // ------------------------------------------------------------------

    public function testSidLessRefreshStopsMintingAFamilyPastTheCutoff(): void
    {
        $audited = [];
        $grants = [];
        $sessions = [];
        $store = $this->statefulStore($sessions, $grants);

        $mgr = $this->manager($store, self::PAST_CUTOFF, $audited);

        // A REAL pre-055-shape token: jti stamped (every builder mint has
        // carried one since the auth MVP), no sid.
        $token = $this->mintLegacyPair()['refresh_token'];

        try {
            $mgr->refresh($token);
            self::fail('a sid-less refresh past the dated cutoff must no longer mint a family');
        } catch (InvalidArgumentException $e) {
            self::assertSame(self::COLLAPSED_TEXT, $e->getMessage(), 'the wire text stays collapsed');
        }

        self::assertSame('refresh_legacy_sid_missing', $audited[0][0] ?? 'NOT-REACHED');
        self::assertSame(self::USER_ID, $audited[0][1]['user_id']);
        self::assertSame(self::PAST_CUTOFF, $audited[0][1]['cutoff']);
        self::assertSame([], $sessions, 'no new family may be opened past the cutoff');
        self::assertSame([], $grants, 'no grant may be recorded past the cutoff');
    }

    public function testSidLessRefreshStillOpensAGenesisFamilyInsideWindow(): void
    {
        // Byte-identical control, differing ONLY in the clock side: inside
        // the window the sid-less arm still mints its genesis family exactly
        // as at the parent commit.
        $audited = [];
        $grants = [];
        $sessions = [];
        $store = $this->statefulStore($sessions, $grants);

        $mgr = $this->manager($store, self::INSIDE_CUTOFF, $audited);
        $token = $this->mintLegacyPair()['refresh_token'];

        $result = $mgr->refresh($token);

        self::assertArrayHasKey('refresh_token', $result);
        self::assertSame([], $audited);
        self::assertSame(['fam-1'], array_keys($sessions));
        self::assertCount(1, $grants);
    }

    // ------------------------------------------------------------------
    // The default itself: the suite's one deliberate clock dependency
    // ------------------------------------------------------------------

    public function testDefaultCutoffKeepsTheWindowOpenUntilTheRetirementDate(): void
    {
        // The relocated teeth (S-identity-015 r1): the estate's incidental
        // legacy pins no longer ride on the default being in the future —
        // they pass an explicit far-future cutoff through the seam — so
        // THIS pin is the suite's only clock-dependent leg, and it is the
        // disclosed retirement alarm: a manager built on production's own
        // default must still accept the sid-less legacy shape until the
        // dated cutoff fires. On 2027-06-01T00:00:01Z this pin reddens —
        // that is the alarm WORKING, and the booked fix is to delete the
        // legacy arms, their pins and this control together, never to
        // quietly move the constant.
        $audited = [];
        $grants = [];
        $sessions = [];
        $store = $this->statefulStore($sessions, $grants);

        $mgr = $this->manager($store, AuthManager::LEGACY_REFRESH_CUTOFF_DEFAULT, $audited);
        $token = $this->mintLegacyPair()['refresh_token'];

        $result = $mgr->refresh($token);

        self::assertArrayHasKey('refresh_token', $result);
        self::assertSame([], $audited);
        self::assertSame(['fam-1'], array_keys($sessions));
        self::assertCount(1, $grants);
    }

    // ------------------------------------------------------------------
    // Arm identity is audit-only: distinct reasons, identical wire text
    // ------------------------------------------------------------------

    public function testTheTwoRetirementArmsAuditDistinctReasonsBehindOneWireText(): void
    {
        $jtiLess = $this->refusalOfPastCutoff($this->handcraftedRefreshToken(null, withJti: false));
        $sidLess = $this->refusalOfPastCutoff($this->mintLegacyPair()['refresh_token']);

        self::assertSame(self::COLLAPSED_TEXT, $jtiLess['message']);
        self::assertSame(self::COLLAPSED_TEXT, $sidLess['message']);
        self::assertSame('refresh_grant_jti_missing', $jtiLess['reason']);
        self::assertSame('refresh_legacy_sid_missing', $sidLess['reason']);
    }

    public function testJtiLessFamilyTokenPastCutoffStillDiesOnArmBNotTheNewGuard(): void
    {
        // A jti-less token that DOES name a family never reaches the retired
        // silent-accept branch — adjudicateRefreshFamily arm (b) has always
        // executed it, before and after the cutoff alike. The reason is the
        // same literal; the CONTEXT is the proof of which code fired: arm (b)
        // carries the session_id, the retirement guard cannot (no sid).
        $audited = [];
        $grants = [];
        $sessions = [];
        $store = $this->statefulStore($sessions, $grants);

        $mgr = $this->manager($store, self::PAST_CUTOFF, $audited);

        $this->expectException(InvalidArgumentException::class);
        try {
            $mgr->refresh($this->handcraftedRefreshToken('fam-hand', withJti: false));
        } finally {
            self::assertSame('refresh_grant_jti_missing', $audited[0][0] ?? 'NOT-REACHED');
            self::assertSame('fam-hand', $audited[0][1]['session_id'] ?? 'NO-SESSION-CONTEXT');
            self::assertArrayNotHasKey('cutoff', $audited[0][1], 'arm (b) is not the retirement guard');
        }
    }

    // ------------------------------------------------------------------
    // Config / wiring census for the cutoff key
    // ------------------------------------------------------------------

    public function testConfigSuppliesTheCutoffKeyMatchingTheManagerDefault(): void
    {
        /** @var array<string, mixed> $authConfig */
        $authConfig = require dirname(__DIR__, 3) . '/config/auth.php';

        self::assertIsArray($authConfig);
        self::assertArrayHasKey(
            'legacy_refresh_cutoff',
            $authConfig,
            'config/auth.php must ship the dated cutoff the provider reads verbatim',
        );
        self::assertSame(
            AuthManager::LEGACY_REFRESH_CUTOFF_DEFAULT,
            $authConfig['legacy_refresh_cutoff'],
            'the config default and the AuthManager literal must not drift (intOr falls back silently)',
        );
    }

    public function testManagerConstructorSeamDefaultsToTheDatedCutoff(): void
    {
        $params = (new ReflectionClass(AuthManager::class))->getConstructor()?->getParameters() ?? [];
        $cutoff = null;
        foreach ($params as $param) {
            if ($param->getName() === 'legacyRefreshCutoff') {
                $cutoff = $param;
            }
        }

        self::assertNotNull($cutoff, 'AuthManager must expose the injectable dated-cutoff seam');
        self::assertTrue($cutoff->isDefaultValueAvailable());
        self::assertSame(AuthManager::LEGACY_REFRESH_CUTOFF_DEFAULT, $cutoff->getDefaultValue());
        self::assertSame('int', (string) $cutoff->getType());
    }

    // ------------------------------------------------------------------
    // Harness
    // ------------------------------------------------------------------

    /**
     * @param array<int, array{0:string,1:array<string,mixed>}> $auditSink
     */
    private function manager(
        ?TokenSessionRepository $store,
        int $cutoff,
        array &$auditSink = [],
        ?RefreshTokenRevocationService $carrier = null,
    ): AuthManager {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn(['id' => self::USER_ID, 'username' => 'nina', 'password_hash' => 'hash']);
        $audit = $this->createMock(AuditLogger::class);
        $audit
            ->method('logFailedAuth')
            ->willReturnCallback(static function (string $reason, array $context) use (&$auditSink): void {
                $auditSink[] = [$reason, $context];
            });

        return new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $audit,
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
            null,
            null,
            null,
            true,
            $carrier,
            null,
            $store,
            null,
            $cutoff,
        );
    }

    /**
     * The pre-055 mint shape produced by a real builder: jti stamped (as
     * every builder mint has been since the auth MVP), NO sid claim (store
     * unwired). Minted through an inside-window
     * manager — the artifact a legacy holder would present.
     *
     * @return array{access_token:string,refresh_token:string,token_type:string,expires_in:int,user:array<string,mixed>,claims:array<string,mixed>}
     */
    private function mintLegacyPair(): array
    {
        $audited = [];

        return $this->manager(null, self::INSIDE_CUTOFF, $audited)
            ->refresh($this->handcraftedRefreshToken(null));
    }

    /**
     * Past-cutoff refusal probe: collapses the exception and the first audit
     * row into one comparable record.
     *
     * @return array{message:string,reason:string}
     */
    private function refusalOfPastCutoff(string $token): array
    {
        $audited = [];
        $grants = [];
        $sessions = [];
        $mgr = $this->manager($this->statefulStore($sessions, $grants), self::PAST_CUTOFF, $audited);

        try {
            $mgr->refresh($token);
        } catch (InvalidArgumentException $e) {
            return ['message' => $e->getMessage(), 'reason' => (string) ($audited[0][0] ?? 'NOT-REACHED')];
        }

        self::fail('expected the past-cutoff refusal');
    }

    /**
     * Hand-craft an HS256 refresh JWT (optionally with a sid claim, optionally
     * without a jti) signed with the test secret — the shapes NO hub builder
     * produces anymore, which is exactly the population the dated cutoffs
     * retire. Mirrors the family suite's fixture idiom.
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

    /**
     * Rotating family store on the mock seam (same vocabulary as the family
     * suite): sessions/grants live in the caller's arrays so the pins convict
     * "no mint past the cutoff" by direct observation, not by message text.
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
}
