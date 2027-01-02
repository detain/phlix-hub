<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\CurrentPasswordInvalidException;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see AuthManager::changePassword()} (M-HUB-07).
 *
 * The contract under test is PROOF-FIRST: the current password is verified
 * before policy, before any write, and failed proofs drain the shared login
 * budget exactly like failed logins. The messages pinned here are the wire
 * text of the 400/401 frames — byte-stable.
 *
 * S-hub-identity-21 extends the contract with the FAMILY law and
 * S-identity-005 widens it to the COMPLETE-CUT law: a successful change
 * darkens every credential the account minted — OAuth grants, MCP tokens
 * and every device family — through the ONE revoke-all SSOT on the
 * repository ({@see UserRepository::revokeAllCredentialsForUser()}). The
 * FULL-CUT posture documented on {@see AuthManager::changePassword()} is
 * unchanged (acting device included; the door carries no session id to
 * spare) and no refusal path cuts anything. The primitive's own three-leg
 * firing is pinned at its source in UserDeletionCredentialTeardownTest;
 * the law pinned here is the door's handoff: the SSOT call, the door's
 * reason, ordered strictly after the credential write.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class AuthManagerPasswordChangeTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';

    /**
     * @return array{
     *     0: UserRepository&\PHPUnit\Framework\MockObject\MockObject,
     *     1: JwtHandler,
     *     2: AuditLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     3: StructuredLogger&\PHPUnit\Framework\MockObject\MockObject,
     *     4: RateLimiter
     * }
     */
    private function deps(): array
    {
        $repo = $this->createMock(UserRepository::class);
        $jwt = new JwtHandler(self::SECRET);
        $audit = $this->createMock(AuditLogger::class);
        $logger = $this->createMock(StructuredLogger::class);
        $rateLimiter = new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000);
        return [$repo, $jwt, $audit, $logger, $rateLimiter];
    }

    public function testWrongCurrentPasswordThrowsTypedExceptionAndWritesNothing(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->expects(self::once())->method('verifyPassword')->with('u-1', 'wrong')->willReturn(false);
        $repo->expects(self::never())->method('update');
        $audit->expects(self::once())->method('logFailedAuth')
            ->with('password_change_current_invalid', ['user_id' => 'u-1']);

        $this->expectException(CurrentPasswordInvalidException::class);
        $this->expectExceptionMessage('Current password is incorrect');
        $mgr->changePassword('u-1', 'wrong', 'brand-new-secret', '203.0.113.7');
    }

    /**
     * No account oracle: an unknown user id fails with the exact same frame
     * text as a wrong password (verifyPassword() false collapses both).
     */
    public function testUnknownUserIdFailsIndistinguishablyFromWrongPassword(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->method('verifyPassword')->willReturn(false);

        try {
            $mgr->changePassword('u-ghost', 'whatever', 'brand-new-secret', '203.0.113.7');
            self::fail('Expected CurrentPasswordInvalidException');
        } catch (CurrentPasswordInvalidException $e) {
            self::assertSame('Current password is incorrect', $e->getMessage());
        }
        $repo->expects(self::never())->method('update');
    }

    public function testEmptyUserIdIsRefusedWithoutConsultingRepository(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->expects(self::never())->method('verifyPassword');
        $repo->expects(self::never())->method('update');

        $this->expectException(CurrentPasswordInvalidException::class);
        $mgr->changePassword('', 'whatever', 'brand-new-secret');
    }

    /**
     * The heart of the cure: policy runs AFTER the proof, so a caller who
     * holds a token but not the secret learns nothing about the policy and
     * can never reach the write. Both wrong at once → proof error wins.
     */
    public function testPolicyIsCheckedAfterTheProof(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->method('verifyPassword')->willReturn(false);

        try {
            $mgr->changePassword('u-1', 'wrong', 'short');
            self::fail('Expected CurrentPasswordInvalidException, not the policy error');
        } catch (CurrentPasswordInvalidException $e) {
            self::assertSame('Current password is incorrect', $e->getMessage());
        }
    }

    public function testTooShortNewPasswordKeepsTheRegistrationMessage(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->method('verifyPassword')->willReturn(true);
        $repo->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Password must be at least 8 bytes');
        $mgr->changePassword('u-1', 'current-secret', 'short');
    }

    public function testTooLongNewPasswordKeepsTheRegistrationMessage(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->method('verifyPassword')->willReturn(true);
        $repo->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Password must be at most 4096 bytes');
        $mgr->changePassword('u-1', 'current-secret', str_repeat('a', 4097));
    }

    public function testSuccessWritesThroughUpdateOnceForThatUserOnly(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->method('verifyPassword')->with('u-1', 'current-secret')->willReturn(true);
        // The write is id-scoped and password-keyed — the one shape that
        // makes UserRepository mint an Argon2ID hash. `once()` for this
        // exact user is the other-accounts-unaffected pin: no other id can
        // be touched by this call, and the method performs no other write.
        $repo->expects(self::once())->method('update')
            ->with('u-1', ['password' => 'brand-new-secret']);
        $audit->expects(self::once())->method('logAdminAction')
            ->with('u-1', 'user.password_changed', 'u-1', ['self_service' => true]);

        $mgr->changePassword('u-1', 'current-secret', 'brand-new-secret', '203.0.113.7');
    }

    public function testFailedProofsDrainTheSharedLoginBudget(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->method('verifyPassword')->willReturn(false);

        $ip = '203.0.113.9';
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $mgr->changePassword('u-1', 'wrong', 'brand-new-secret', $ip);
                self::fail('Expected CurrentPasswordInvalidException on attempt ' . $attempt);
            } catch (CurrentPasswordInvalidException) {
                // expected — five failures = the login profile's maxAttempts
            }
        }

        // The 6th call must be refused BEFORE the proof is even attempted:
        // peek() runs first, so verifyPassword is never consulted again.
        $repo->expects(self::never())->method('verifyPassword');
        $this->expectException(RateLimitException::class);
        $mgr->changePassword('u-1', 'wrong', 'brand-new-secret', $ip);
    }

    /**
     * A successful change must NOT reset the per-IP login bucket — the
     * budget is a brute-force defence, not a courtesy. Discriminating:
     * 1 failure + 1 success + 4 failures = 5 consumed units; the next call
     * is refused by the pre-proof peek (RateLimitException) even though it
     * carries the CORRECT proof. Had the success cleared the bucket, only 4
     * units would count and the correct proof would instead succeed.
     */
    public function testSuccessDoesNotClearTheLoginBudget(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();
        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $repo->method('verifyPassword')->willReturnCallback(
            static fn (string $id, string $pw): bool => $pw === 'current-secret'
        );

        $ip = '203.0.113.11';
        try {
            $mgr->changePassword('u-1', 'wrong', 'brand-new-secret', $ip);
        } catch (CurrentPasswordInvalidException) {
            // one consumed unit
        }
        $mgr->changePassword('u-1', 'current-secret', 'brand-new-secret', $ip);
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            try {
                $mgr->changePassword('u-1', 'wrong-' . $attempt, 'brand-new-secret', $ip);
            } catch (CurrentPasswordInvalidException) {
                // expected
            }
        }

        $this->expectException(RateLimitException::class);
        $mgr->changePassword('u-1', 'current-secret', 'brand-new-secret', $ip);
    }

    /**
     * S-hub-identity-21 + S-identity-005, the success cut: exactly one
     * handoff to the revoke-all SSOT on the repository
     * (revokeAllCredentialsForUser) with reason 'password_changed', strictly
     * AFTER the credential write — and no per-family revokeSession (the
     * primitive is the full-cut shape: acting family included, nothing
     * spared, and OAuth + MCP ride the same call).
     */
    public function testPasswordChangeFamilyRevocationSuccessCutsAllFamiliesOnceAfterTheWrite(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();

        $order = [];
        $repo->method('verifyPassword')->with('u-1', 'current-secret')->willReturn(true);
        $repo->expects(self::once())->method('update')
            ->with('u-1', ['password' => 'brand-new-secret'])
            ->willReturnCallback(
                static function (string $id, array $data) use (&$order): void {
                    $order[] = 'write';
                }
            );

        $repo->expects(self::once())->method('revokeAllCredentialsForUser')
            ->with('u-1', 'password_changed')
            ->willReturnCallback(
                static function (string $id, string $reason) use (&$order): void {
                    $order[] = 'cut';
                }
            );

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        $mgr->changePassword('u-1', 'current-secret', 'brand-new-secret', '203.0.113.7');

        self::assertSame(['write', 'cut'], $order);
    }

    /**
     * A failed current-password proof cuts NOTHING — wrong-proof spam can
     * never become a remote sign-out weapon against the victim's devices.
     */
    public function testPasswordChangeFamilyRevocationSkippedOnFailedProof(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();

        $repo->method('verifyPassword')->willReturn(false);
        $repo->expects(self::never())->method('update');
        $repo->expects(self::never())->method('revokeAllCredentialsForUser');

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        try {
            $mgr->changePassword('u-1', 'wrong', 'brand-new-secret', '203.0.113.7');
            self::fail('Expected CurrentPasswordInvalidException');
        } catch (CurrentPasswordInvalidException) {
            // expected — the never() expectations above hold by teardown
        }
    }

    /**
     * Same law on the policy gate: a rejected NEW secret never reaches the
     * write, so no credential may die either.
     */
    public function testPasswordChangeFamilyRevocationSkippedOnPolicyFailure(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();

        $repo->method('verifyPassword')->willReturn(true);
        $repo->expects(self::never())->method('update');
        $repo->expects(self::never())->method('revokeAllCredentialsForUser');

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl);

        try {
            $mgr->changePassword('u-1', 'current-secret', 'short');
            self::fail('Expected the policy InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Password must be at least 8 bytes', $e->getMessage());
        }
    }

    /**
     * The end-to-end sibling law: after a successful change, the OTHER
     * device's still-valid refresh token is refused — and refused through
     * the family decision table's revoked-session arm (audit reason
     * 'token_session_revoked', with the findById pre-gate stubbed alive),
     * collapsing to the hub's historical wire text. The repository mock
     * shares a live family ledger with the assertions: the SSOT handoff
     * (revokeAllCredentialsForUser) flips EVERY family (both devices) via
     * its session leg exactly as the account-wide UPDATE does.
     */
    public function testPasswordChangeFamilyRevocationMakesSiblingDeviceRefreshRefuse(): void
    {
        [$repo, $jwt, $audit, $logger, $rl] = $this->deps();

        $families = ['fam-acting' => 'active', 'fam-sib' => 'active'];

        $siblingToken = $jwt->createRefreshToken('u-1', 'fam-sib');
        $lineage = $jwt->validateRefreshTokenWithSession($siblingToken);
        if ($lineage === null) {
            self::fail('a freshly minted refresh token must validate against its own handler');
        }
        $siblingJti = $lineage['claims']->jti;
        if ($siblingJti === null || $siblingJti === '') {
            self::fail('a minted refresh token must carry a jti');
        }

        $repo->method('verifyPassword')->willReturn(true);
        // refresh()'s account gate PASSES — the refusal below can only be
        // the family table speaking, not a gone-user early exit.
        $repo->method('findById')->with('u-1')->willReturn(['id' => 'u-1']);
        // S-identity-005: the door cuts through the repository SSOT; the
        // callback stands in for the primitive's session leg (its real
        // three-leg firing is pinned in UserDeletionCredentialTeardownTest),
        // flipping the whole family set the way the bulk UPDATE does.
        $repo->method('revokeAllCredentialsForUser')
            ->willReturnCallback(
                static function (string $id, string $reason) use (&$families): void {
                    foreach (array_keys($families) as $family) {
                        $families[$family] = 'revoked';
                    }
                }
            );

        $store = $this->createMock(TokenSessionRepository::class);
        $store->method('findGrant')
            ->willReturnCallback(
                /** @return array{jti: string, sessionId: string, sessionStatus: string, consumed: bool, withinGrace: bool}|null */
                static function (string $jti, int $graceSeconds) use (&$families, $siblingJti): ?array {
                    if ($jti !== $siblingJti) {
                        return null;
                    }

                    return [
                        'jti' => $jti,
                        'sessionId' => 'fam-sib',
                        'sessionStatus' => $families['fam-sib'],
                        'consumed' => false,
                        'withinGrace' => false,
                    ];
                }
            );

        $mgr = new AuthManager($repo, $jwt, $audit, $logger, $rl, tokenSessions: $store);

        self::assertSame('active', $families['fam-sib']);

        $mgr->changePassword('u-1', 'current-secret', 'brand-new-secret', '203.0.113.7');

        // Full-cut posture, pinned on shared state: BOTH families — the
        // acting device included — are dark after the rotation.
        self::assertSame('revoked', $families['fam-sib']);
        self::assertSame('revoked', $families['fam-acting']);

        $audit->expects(self::once())->method('logFailedAuth')
            ->with('token_session_revoked', [
                'user_id'    => 'u-1',
                'context'    => 'refresh',
                'session_id' => 'fam-sib',
                'jti'        => $siblingJti,
            ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid or expired refresh token');
        $mgr->refresh($siblingToken);
    }
}
