<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\PasswordResetInvalidException;
use Phlix\Hub\Auth\PasswordResetService;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitState;

/**
 * Unit tests for the password-reset legs of {@see AuthManager}
 * (S-hub-once-16, finding phlix-hub-once-064).
 *
 * The laws pinned here are exactly the acceptance list: single-use (the
 * consume verdict gates the write), TTL (owned by the store's SQL — see
 * PasswordResetServiceTest), hashed-at-rest (store test), and NO USER
 * ENUMERATION on the request leg — which here means the unknown arm is
 * silent void AND costs the attacker one login-budget unit while the known
 * arm costs none. Rate-gate-first ordering, policy-before-spend, the audit
 * trail, and the post-rotation retirement sweep (other tokens + all device
 * sessions, stricter than the change/admin siblings on purpose) are pinned
 * alongside.
 *
 * The raw-secret outlet laws (phlix-hub-once-009 + phlix-hub-edge-052) get
 * their own cases at the bottom: no emitted log line may carry the spendable
 * token, and the operator's hand-off must be a 0600 file under the data path
 * whose name carries the fingerprint.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class AuthManagerPasswordResetTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';
    private const IP = '203.0.113.7';
    private const BUCKET = 'auth:login:203.0.113.7';

    /**
     * Scratch hand-off directory every test in this suite is pinned to.
     *
     * AuthManager's default is the install's own `var/password-resets`, and a
     * unit suite must never write into the checkout (finding
     * phlix-hub-edge-052 introduces that path). The env knob is set per test
     * and restored in tearDown, so no sibling suite inherits it.
     */
    private string $handoffDir = '';

    #[\Override]
    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-resetcap-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true), 'the hand-off scratch dir must be creatable');
        $this->handoffDir = $dir;
        putenv('HUB_RESET_HANDOFF_DIR=' . $dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('HUB_RESET_HANDOFF_DIR');
        if ($this->handoffDir !== '') {
            foreach (glob($this->handoffDir . '/*') ?: [] as $leftover) {
                unlink($leftover);
            }
            @rmdir($this->handoffDir);
            $this->handoffDir = '';
        }
    }

    /** @return array{AuthManager, UserRepository&MockObject, AuditLogger&MockObject, StructuredLogger&MockObject, RateLimiter} */
    private function manager(
        ?PasswordResetService $resets,
        ?TokenSessionRepository $sessions = null,
    ): array {
        $repo = $this->createMock(UserRepository::class);
        $audit = $this->createMock(AuditLogger::class);
        $logger = $this->createMock(StructuredLogger::class);
        $limiter = new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000);

        $manager = new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $audit,
            $logger,
            $limiter,
            null,
            null,
            null,
            true,
            null,
            null,
            $sessions,
            $resets,
        );

        return [$manager, $repo, $audit, $logger, $limiter];
    }

    private function limiterBlocking(): RateLimiterInterface&MockObject
    {
        $limiter = $this->createMock(RateLimiterInterface::class);
        $limiter->method('peek')->willReturn(new RateLimitState(
            count: 5,
            remaining: 0,
            resetAt: time() + 60,
            limited: true,
            limit: 5,
        ));

        return $limiter;
    }

    public function testRequestLegMintsForKnownAddressChargesSymmetricBudgetAndRetiresFirst(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $sequence = [];
        $resets->expects(self::once())->method('revokeOutstandingFor')
            ->with('u-1')
            ->willReturnCallback(function () use (&$sequence): void {
                $sequence[] = 'revoke:u-1';
            });
        $resets->expects(self::once())->method('issue')
            ->with('u-1')
            ->willReturnCallback(function () use (&$sequence): string {
                $sequence[] = 'issue:u-1';

                return 'raw-token-x';
            });

        [$manager, $repo, , $logger, $limiter] = $this->manager($resets);
        $repo->method('findByEmail')->with('member@example.test')->willReturn(['id' => 'u-1']);
        $logger->expects(self::once())->method('warning')->with(
            'Password reset token issued (no mail transport; hand-off file under the data path)',
            self::callback(function (array $context): bool {
                // phlix-hub-once-009 (HUB-OBS-003) + phlix-hub-edge-052: the
                // warning line carries the sha256 PREFIX of the minted secret
                // plus the PATH of the hand-off file, and never the secret
                // itself — a log shipper, backup or reader must not end up
                // holding a spendable credential. The strict shape below pins
                // that (a 'token' leg would fail it); the prefix is exact
                // rather than arbitrary because PasswordResetService::issue()
                // persists token_hash = hash('sha256', raw), so token_fp is the
                // leading 16 chars of the stored column and stays correlatable.
                $fp = substr(hash('sha256', 'raw-token-x'), 0, 16);
                $handoff = $context['handoff_file'] ?? null;

                return array_keys($context) === ['user_id', 'token_fp', 'handoff_file', 'ttl_seconds']
                    && $context['user_id'] === 'u-1'
                    && $context['token_fp'] === $fp
                    && $context['ttl_seconds'] === PasswordResetService::RESET_TTL_SECONDS
                    && is_string($handoff)
                    && str_starts_with($handoff, $this->handoffDir . '/')
                    && str_ends_with($handoff, '-' . $fp . '.txt')
                    && !str_contains(json_encode($context) ?: '', 'raw-token-x');
            }),
        );

        $manager->requestPasswordReset('member@example.test', self::IP);

        self::assertSame(
            ['revoke:u-1', 'issue:u-1'],
            $sequence,
            'at most one live token: the retire runs BEFORE the mint',
        );
        self::assertSame(1, $limiter->peek(self::BUCKET)->count, 'symmetric law: BOTH forgot arms charge one unit');
    }

    public function testUnknownAddressCollapsesToSilentVoidAndCostsOneBudgetUnit(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->expects(self::never())->method('issue');

        [$manager, $repo, $audit, $logger, $limiter] = $this->manager($resets);
        $repo->method('findByEmail')->willReturn(null);
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'password_reset_unknown_email',
            [
                'identifier_fp' => AuditLogger::identifierFingerprint('nobody@example.test'),
                'identifier_is_email' => true,
            ],
            self::IP,
        );
        $logger->expects(self::never())->method('warning');

        // Returns void — the controller answers the identical ack either way;
        // nothing here may throw or differ observably on the unknown arm.
        $manager->requestPasswordReset('nobody@example.test', self::IP);

        self::assertSame(1, $limiter->peek(self::BUCKET)->count, 'enumeration probing drains the login budget');
    }

    public function testFailedLoginAuditPseudonymizesNonEmailResetSubmission(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->expects(self::never())->method('issue');

        // S-hub-identity-22: the forgot-password arm mirrors login's unknown-user
        // row — fingerprint plus identifier_is_email=false for a bare username,
        // never the submitted string.
        [$manager, $repo, $audit] = $this->manager($resets);
        $repo->method('findByEmail')->willReturn(null);
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'password_reset_unknown_email',
            [
                'identifier_fp' => AuditLogger::identifierFingerprint('justausername'),
                'identifier_is_email' => false,
            ],
            self::IP,
        );

        $manager->requestPasswordReset('justausername', self::IP);
    }

    public function testEmptyAddressSkipsTheLookupEntirely(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->expects(self::never())->method('issue');

        [$manager, $repo, $audit, , $limiter] = $this->manager($resets);
        $repo->expects(self::never())->method('findByEmail');
        $audit->expects(self::once())->method('logFailedAuth')
            ->with('password_reset_unknown_email', self::anything(), self::IP);

        $manager->requestPasswordReset('', self::IP);

        self::assertSame(1, $limiter->peek(self::BUCKET)->count);
    }

    public function testRequestLegRunsTheRateGateBeforeAnyLookup(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects(self::never())->method('findByEmail');
        $resets = $this->createMock(PasswordResetService::class);
        $resets->expects(self::never())->method('issue');

        $manager = new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            $this->limiterBlocking(),
            null,
            null,
            null,
            true,
            null,
            null,
            null,
            $resets,
        );

        $this->expectException(RateLimitException::class);
        $manager->requestPasswordReset('member@example.test', self::IP);
    }

    public function testConfirmLegRotatesSpendsAndRetiresOnTheWinningVerdict(): void
    {
        // S-identity-002 re-pin, S-identity-005 widening: the retirement
        // sweep is the ONE revoke-all SSOT the delete seam already runs —
        // ONE UserRepository::revokeAllCredentialsForUser() with reason
        // 'password_reset', the same handoff changePassword() makes, darkening
        // OAuth + MCP + every session family — and ZERO row-by-row
        // revokeSession()/listActiveSessions() traffic and no direct session-
        // store call that would bypass the primitive. The old drain was capped
        // at the newest MAX_LISTED_SESSIONS page and silently spared every
        // family beyond it; the cap-free end-state proof moved to the
        // primitive's source (UserDeletionCredentialTeardownTest::
        // testPrimitiveSessionLegIsCapFreeAcrossTheWholeAccount), and the
        // door's contract is now the handoff pinned below.
        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('findByToken')->with('good-token')->willReturn(['id' => 'r-1', 'user_id' => 'u-1']);
        $resets->expects(self::once())->method('consume')->with('r-1')->willReturn(true);
        $resets->expects(self::once())->method('revokeOutstandingFor')->with('u-1');

        [$manager, $repo, $audit, $logger, $limiter] = $this->manager($resets, null);
        $order = [];
        $repo->expects(self::once())->method('update')
            ->with('u-1', ['password' => 'brand-new-secret'])
            ->willReturnCallback(
                static function () use (&$order): void {
                    $order[] = 'write';
                }
            );
        $repo->expects(self::once())->method('revokeAllCredentialsForUser')
            ->with('u-1', 'password_reset')
            ->willReturnCallback(
                static function () use (&$order): void {
                    $order[] = 'cut';
                }
            );
        $audit->expects(self::once())->method('logAdminAction')->with(
            'u-1',
            'user.reset_password',
            'u-1',
            ['self_service' => true, 'via' => 'reset_token'],
        );
        $logger->expects(self::once())->method('info')->with('Password reset completed', ['user_id' => 'u-1']);

        $manager->completePasswordReset('good-token', 'brand-new-secret', self::IP);

        self::assertSame(['write', 'cut'], $order, 'the SSOT handoff runs strictly AFTER the credential write');
        self::assertSame(0, $limiter->peek(self::BUCKET)->count, 'a successful recovery spends no budget');
    }

    /**
     * S-identity-002 (hub-identity-002) 201-family fixture, re-routed by
     * S-identity-005 through the revoke-all SSOT.
     *
     * The old drain iterated {@see TokenSessionRepository::listActiveSessions()},
     * whose SELECT is SQL-capped at MAX_LISTED_SESSIONS (newest 200) — so on an
     * account with 201 live families the 201st survived a "completed" reset.
     * The cure is the user-keyed bulk UPDATE {@see
     * TokenSessionRepository::revokeAllForUser()}, which carries no LIMIT;
     * S-identity-005 moved that leg inside {@see
     * UserRepository::revokeAllCredentialsForUser()}, so the door's whole
     * account-wide cut is now ONE handoff to that primitive.
     *
     * The repository double's revokeAllCredentialsForUser callback emulates
     * the primitive's session leg over ONE live row set, so the verdict
     * judges the END STATE a real store would hold — every family revoked —
     * not merely the list of calls the manager made, and it can only reach
     * that state through the SSOT handoff: a door that dropped the call (or
     * went back to a capped drain of its own) leaves s-201 active and reddens
     * the survivors assertion. The primitive's own cap-freeness is pinned at
     * its source in UserDeletionCredentialTeardownTest.
     */
    public function testResetSweepRevokesEveryFamilyBeyondTheListedPageCap(): void
    {
        /** @var array<string, string> $families id => status, the emulated rows */
        $families = [];
        for ($n = 1; $n <= 201; $n++) {
            $families['s-' . $n] = 'active';
        }

        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('findByToken')->with('good-token')->willReturn(['id' => 'r-1', 'user_id' => 'u-1']);
        $resets->method('consume')->with('r-1')->willReturn(true);
        $resets->expects(self::once())->method('revokeOutstandingFor')->with('u-1');

        [$manager, $repo] = $this->manager($resets, null);
        $repo->expects(self::once())->method('update')->with('u-1', ['password' => 'brand-new-secret']);
        $repo->expects(self::once())->method('revokeAllCredentialsForUser')
            ->with('u-1', 'password_reset')
            ->willReturnCallback(
                static function (string $userId, string $reason) use (&$families): void {
                    // Faithful to the primitive's session leg: user-keyed,
                    // NO LIMIT — the whole live account flips in one
                    // statement, and the reason rides through.
                    self::assertSame('password_reset', $reason);
                    foreach (array_keys($families) as $id) {
                        $families[$id] = 'revoked';
                    }
                }
            );

        $manager->completePasswordReset('good-token', 'brand-new-secret', self::IP);

        $survivors = array_keys(array_filter($families, static fn (string $s): bool => $s === 'active'));
        self::assertSame(
            [],
            $survivors,
            'no family of the account may outlive the reset — the 201st family beyond the old capped page included',
        );
        self::assertCount(201, array_filter($families, static fn (string $s): bool => $s === 'revoked'));
    }

    /**
     * S-identity-002, shell-017 law, re-pinned by S-identity-005: the
     * behavioral pins above cannot see a mutation that keeps the drain but
     * renames or re-types it, and a comment-only "fix" cannot pass a
     * code-shape grep. So the METHOD BODY itself is pinned after comment
     * removal through PHP's own lexer: no row-by-row revoke, no capped-list
     * read, and exactly ONE handoff to the revoke-all SSOT with the literal
     * reason string 'password_reset' (a variable laundered through the same
     * value fails the literal). The door's own session-store call is gone by
     * design — the body may not touch $this->tokenSessions at all, since the
     * complete cut now runs through the repository primitive, and the
     * unwired-store null-guard that call sat behind went with it.
     */
    public function testResetSweepSourceFormIsTheBulkRevokeNotTheCappedDrain(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/src/Auth/AuthManager.php');
        self::assertIsString($src);
        $stripped = self::stripComments($src);

        $signature = 'public function completePasswordReset(';
        $start = strpos($stripped, $signature);
        self::assertNotFalse($start, 'the confirm door must exist on the pinned surface');
        $rest = substr($stripped, $start + strlen($signature));
        $next = strpos($rest, 'public function ');
        self::assertNotFalse($next, 'the method body must be followed by another member (extraction guard)');
        $body = substr($rest, 0, $next);

        self::assertStringNotContainsString(
            'revokeSession',
            $body,
            'the row-by-row drain is dead code-shape, not just prose: no per-family revoke inside this method',
        );
        self::assertStringNotContainsString(
            'listActiveSessions',
            $body,
            'the capped page must never be read here again — a raised cap behind the same list read stays caught',
        );
        self::assertSame(
            1,
            preg_match('/revokeAllCredentialsForUser\(\s*\$userId\s*,\s*\'password_reset\'\s*\)/', $body),
            'exactly one SSOT handoff with the literal reason string, symmetric with changePassword\'s call shape',
        );
        self::assertStringNotContainsString(
            '$this->tokenSessions',
            $body,
            'the door no longer cuts sessions on its own — the complete cut rides the repository primitive',
        );
    }

    /**
     * Comment removal through PHP's own lexer (the estate's shell-017
     * idiom): comments are their OWN token types, so prose that merely
     * names a retired call can no longer satisfy — or launder — a
     * code-shape grep. String literals survive verbatim.
     */
    private static function stripComments(string $code): string
    {
        $out = '';
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    public function testSuccessfulResetClearsTheAccountLegNotTheSharedBucket(): void
    {
        // S-hub-identity-01 (r1 cure): a winning recovery clears the account
        // leg the REAL flows charge — fp(SUBMITTED identifier), i.e. the
        // email key (login failures and the reset door both ride it; only
        // changePassword ever touches fp(userId)). The old fp(userId)-only
        // clear left a just-recovered member at the email-budget ceiling on
        // the immediate next login — the promise broken, pinned here by
        // driving the real charge path instead of a synthetic pre-hit. The
        // shared per-IP bucket still keeps its charge: a reset must never
        // launder another member's failures recorded at the same address.
        $email = 'member@example.test';
        $acctKey = 'auth:login:acct:' . AuditLogger::identifierFingerprint($email);

        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('issue')->willReturn('good-token');
        $resets->method('findByToken')->with('good-token')->willReturn(['id' => 'r-1', 'user_id' => 'u-1']);
        $resets->method('consume')->with('r-1')->willReturn(true);

        [$manager, $repo, , , $limiter] = $this->manager($resets);
        $repo->method('findByEmail')->with($email)->willReturn(['id' => 'u-1']);
        $repo->method('findById')->with('u-1')->willReturn(['id' => 'u-1', 'username' => 'member', 'email' => $email]);
        $repo->method('verifyPassword')->willReturnCallback(
            static fn (string $id, string $password): bool => $id === 'u-1' && $password === 'brand-new-secret',
        );

        // The real charges: three failed logins (bad-password arm) from the
        // victim IP, then two reset-door requests from a second address.
        // The email-keyed leg lands on the 5-attempt ceiling; self::IP's
        // shared bucket stands at 3, under its own cap — the confirm door
        // (IP-leg gate only) must still pass from this address.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $manager->login($email, 'wrong-secret', self::IP);
                self::fail('expected the bad-password rejection');
            } catch (InvalidArgumentException) {
            }
        }

        $manager->requestPasswordReset($email, '203.0.113.9');
        $manager->requestPasswordReset($email, '203.0.113.9');

        self::assertSame(5, $limiter->peek($acctKey)->count, 'pre-condition: the email-keyed leg sits at the ceiling');
        self::assertSame(
            3,
            $limiter->peek(self::BUCKET)->count,
            "pre-condition: this IP's bucket carries three failures",
        );

        $manager->completePasswordReset('good-token', 'brand-new-secret', self::IP);

        self::assertSame(
            0,
            $limiter->peek($acctKey)->count,
            'the recovery clears the email-keyed account leg the real flows charge',
        );
        self::assertSame(
            3,
            $limiter->peek(self::BUCKET)->count,
            'the shared IP bucket keeps its charge across a recovery (S-hub-identity-01)',
        );

        // The pinned promise: the just-recovered member's immediate email
        // login passes — it is not met with a 429.
        $result = $manager->login($email, 'brand-new-secret', self::IP);
        self::assertArrayHasKey('access_token', $result);
    }

    public function testPolicyIsCheckedBeforeTheTokenIsSpent(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('findByToken')->willReturn(['id' => 'r-1', 'user_id' => 'u-1']);
        $resets->expects(self::never())->method('consume');

        [$manager, $repo, $audit, , $limiter] = $this->manager($resets);
        $repo->expects(self::never())->method('update');
        $audit->expects(self::never())->method('logFailedAuth');

        try {
            $manager->completePasswordReset('good-token', 'short', self::IP);
            self::fail('expected the public policy rejection');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Password must be at least 8 bytes', $e->getMessage());
        }

        // A typo must NOT burn the token or the budget: the owner retries.
        self::assertSame(0, $limiter->peek(self::BUCKET)->count);
    }

    public function testUnknownTokenCollapsesToTheOneMessageAndSpendsBudget(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('findByToken')->willReturn(null);
        $resets->expects(self::never())->method('consume');

        [$manager, $repo, $audit, , $limiter] = $this->manager($resets);
        $repo->expects(self::never())->method('update');
        $audit->expects(self::once())->method('logFailedAuth')->with('password_reset_token_invalid', [], self::IP);

        try {
            $manager->completePasswordReset('nope', 'brand-new-secret', self::IP);
            self::fail('expected the collapsed invalid-token rejection');
        } catch (PasswordResetInvalidException $e) {
            // Unknown / expired / spent are ONE sentence — no state oracle.
            self::assertSame('Invalid or expired reset token', $e->getMessage());
        }

        self::assertSame(1, $limiter->peek(self::BUCKET)->count);
    }

    public function testEmptyTokenNeverReachesTheStore(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->expects(self::never())->method('findByToken');
        $resets->expects(self::never())->method('consume');

        [$manager, $repo, $audit,] = $this->manager($resets);
        $repo->expects(self::never())->method('update');
        $audit->expects(self::once())->method('logFailedAuth')->with('password_reset_token_invalid', [], self::IP);

        $this->expectException(PasswordResetInvalidException::class);
        $manager->completePasswordReset('', 'brand-new-secret', self::IP);
    }

    public function testLosingTheSpendRaceIsTheSameCollapseWithNoWrite(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('findByToken')->willReturn(['id' => 'r-1', 'user_id' => 'u-1']);
        $resets->method('consume')->willReturn(false);

        [$manager, $repo, $audit, , $limiter] = $this->manager($resets);
        $repo->expects(self::never())->method('update');
        $audit->expects(self::once())->method('logFailedAuth')->with('password_reset_token_spent', [], self::IP);

        try {
            $manager->completePasswordReset('double-spent', 'brand-new-secret', self::IP);
            self::fail('expected the collapsed invalid-token rejection');
        } catch (PasswordResetInvalidException $e) {
            self::assertSame('Invalid or expired reset token', $e->getMessage());
        }

        self::assertSame(1, $limiter->peek(self::BUCKET)->count);
    }

    /**
     * S-identity-005 re-pin of the old "sweep skipped when no session store
     * is wired" law: the door no longer owns the store, so there is no
     * AuthManager-level null arm left to skip. The complete credential cut
     * rides the repository SSOT ({@see
     * UserRepository::revokeAllCredentialsForUser()}), which builds its own
     * OAuth/MCP/session stores over the connection the repository already
     * holds — so the handoff fires even when NO TokenSessionRepository was
     * injected into AuthManager. The rotation write and the token-retirement
     * leg stand as before; the sweep is now unconditional at the door.
     */
    public function testSweepHandsOffToTheSsotEvenWithNoSessionStoreInjectedInTheManager(): void
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('findByToken')->willReturn(['id' => 'r-1', 'user_id' => 'u-1']);
        $resets->method('consume')->willReturn(true);
        $resets->expects(self::once())->method('revokeOutstandingFor')->with('u-1');

        [$manager, $repo] = $this->manager($resets, null);
        $repo->expects(self::once())->method('update')->with('u-1', ['password' => 'brand-new-secret']);
        $repo->expects(self::once())->method('revokeAllCredentialsForUser')->with('u-1', 'password_reset');

        $manager->completePasswordReset('good-token', 'brand-new-secret', self::IP);
    }

    public function testLazyFallbackNeedsTheConnection(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByEmail')->willReturn(['id' => 'u-1']);

        // No injected store AND no $txn connection: the lazy rail must fail
        // LOUD (programming posture), never silently mint-less.
        $manager = new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('transactional connection');
        $manager->requestPasswordReset('member@example.test', self::IP);
    }

    /**
     * Drive the known arm through a REAL logger writing to a scratch stream,
     * so the assertion judges the lines the process emits rather than the
     * argument list a mock received (the estate's artefact law: a log line is
     * something you read back, not something you hope the code produced).
     */
    private function managerWithRealLogger(string $rawToken, string $captureFile): AuthManager
    {
        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('issue')->willReturn($rawToken);

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByEmail')->with('member@example.test')->willReturn(['id' => 'u-1']);

        return new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            new StructuredLogger('auth', [
                'handlers' => ['stream' => ['type' => 'stream', 'path' => $captureFile, 'level' => 'debug']],
                'processors' => [],
            ]),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
            null,
            null,
            null,
            true,
            null,
            null,
            null,
            $resets,
        );
    }

    public function testEmittedLogLinesCarryNoRawResetToken(): void
    {
        $raw = 'live-reset-secret-' . bin2hex(random_bytes(16));
        $capture = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-edge052-');

        try {
            $this->managerWithRealLogger($raw, $capture)
                ->requestPasswordReset('member@example.test', self::IP);

            $log = (string) file_get_contents($capture);

            // phlix-hub-edge-052: var/logs is a durable, tailable, backed-up
            // store, so the raw secret must never enter it at ANY level — the
            // fingerprint does, and it is what the hand-off file is named for.
            self::assertNotSame('', $log, 'the capture must actually hold the emitted lines');
            self::assertStringNotContainsString($raw, $log);
            self::assertStringContainsString('Password reset token issued', $log);
            self::assertStringContainsString(substr(hash('sha256', $raw), 0, 16), $log);
        } finally {
            unlink($capture);
        }
    }

    public function testHandoffFileLandsUnderTheDataPathAt0600CarryingTheSecret(): void
    {
        $raw = 'live-reset-secret-' . bin2hex(random_bytes(16));
        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('issue')->willReturn($raw);

        [$manager, $repo, , $logger] = $this->manager($resets);
        $repo->method('findByEmail')->willReturn(['id' => 'u-1']);

        $path = '';
        $logger->expects(self::once())->method('warning')->with(
            self::anything(),
            self::callback(function (array $context) use (&$path): bool {
                $path = (string) ($context['handoff_file'] ?? '');

                return $path !== '';
            }),
        );

        $manager->requestPasswordReset('member@example.test', self::IP);

        // Path pinned (acceptance): inside the configured data-path directory,
        // named with the token's fingerprint so the operator's file and the log
        // line pair up without either carrying the spendable value.
        self::assertStringStartsWith($this->handoffDir . '/', $path);
        self::assertStringEndsWith('-' . substr(hash('sha256', $raw), 0, 16) . '.txt', $path);
        self::assertFileExists($path);

        clearstatcache();
        self::assertSame(
            0600,
            (int) (fileperms($path) & 0777),
            'the hand-off holds a live credential: owner read/write only',
        );

        $body = (string) file_get_contents($path);
        self::assertStringContainsString($raw, $body, 'the operator door must carry the spendable value');
        self::assertStringContainsString('user_id: u-1', $body);
        self::assertStringContainsString(
            'expires_in_seconds: ' . PasswordResetService::RESET_TTL_SECONDS,
            $body,
        );

        // One file per mint, and nothing else dropped beside it (the tempnam
        // scratch must be renamed away, not left holding a second copy).
        self::assertCount(1, glob($this->handoffDir . '/*') ?: []);
    }

    public function testAnUnwritableHandoffPathNeverChangesTheAck(): void
    {
        // Point the knob at a path that cannot become a directory (a regular
        // file is in its way). The mint must still stand, the warning still
        // fire, and the failure still be shouted — but nothing may throw: a
        // distinguishable known-arm failure IS the enumeration oracle this
        // whole surface exists to avoid.
        $blocker = $this->handoffDir . '/blocker';
        self::assertIsInt(file_put_contents($blocker, ''));
        putenv('HUB_RESET_HANDOFF_DIR=' . $blocker . '/nested');

        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('issue')->willReturn('raw-token-x');

        [$manager, $repo, , $logger] = $this->manager($resets);
        $repo->method('findByEmail')->willReturn(['id' => 'u-1']);

        $logger->expects(self::once())->method('warning')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => ($context['handoff_file'] ?? null) === 'unavailable'),
        );
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('could not be written'),
            self::callback(static function (array $context): bool {
                return ($context['token_fp'] ?? null) === substr(hash('sha256', 'raw-token-x'), 0, 16)
                    && ($context['handoff_dir'] ?? null) !== ''
                    && !str_contains(json_encode($context) ?: '', 'raw-token-x');
            }),
        );

        $manager->requestPasswordReset('member@example.test', self::IP);
    }
}
