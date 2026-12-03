<?php

/**
 * B-06 hub twin — the executable half of the password-SSOT law.
 *
 * Ported from the server's PasswordHasherMintSiteCensusTest (4719fddb): the
 * primitives password_hash(), password_verify() and password_needs_rehash()
 * may be CALLED from exactly one first-party production file —
 * src/Auth/PasswordHasher.php. A new ad-hoc mint anywhere in src/ reddens
 * this census, which is what stops the scattered-bare-call history (the hub
 * had three mints and a lazily-minted random dummy) from re-forming after
 * the migration.
 *
 * Scope is src/ only, by design: tests must mint NON-canonical fixtures
 * (drifted-cost hashes cannot come from the SSOT class), and the census
 * itself quotes these function names. Quoted strings and comments never
 * register — the scan works on PHP tokens, where those are
 * T_CONSTANT_ENCAPSED_STRING / T_COMMENT / T_DOC_COMMENT, not the bare
 * function-call token shape.
 *
 * S-hub-identity-08 (findings phlix-hub-identity-006 / phlix-hub-identity-031)
 * extends this file's remit to the OTHER half of the same SSOT law: the
 * password length bounds live as constants next to the primitives in
 * PasswordHasher, and register() answers refusals in the seam's exact bytes
 * — so the CLI (UserCreateCommand parity tests) and the web signup cannot
 * drift into two different password contracts.
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use FilesystemIterator;
use InvalidArgumentException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\PasswordHasher;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class PasswordHasherMintSiteCensusTest extends TestCase
{
    private const SSOT_RELATIVE_PATH = 'Auth/PasswordHasher.php';

    /** @var list<string> */
    private const GUARDED_FUNCTIONS = ['password_hash', 'password_verify', 'password_needs_rehash'];

    /**
     * Whether a token is skipped when looking for the significant neighbour.
     *
     * @param array{int, string, int}|string $token
     */
    private function isInsignificant(array|string $token): bool
    {
        return is_array($token)
            && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }

    /**
     * @return array<string, list<int>> map of src-relative path => calling lines
     */
    private function collectPrimitiveCallSites(): array
    {
        $srcRoot = dirname(__DIR__, 3) . '/src';
        $this->assertDirectoryExists($srcRoot, 'The census must scan the real production tree.');

        $hits = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcRoot, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $tokens = token_get_all((string) file_get_contents($file->getPathname()));
            $relative = substr($file->getPathname(), strlen($srcRoot) + 1);

            for ($i = 0, $count = count($tokens); $i < $count; $i++) {
                $token = $tokens[$i];
                $isGuardedName = is_array($token)
                    && $token[0] === T_STRING
                    && in_array($token[1], self::GUARDED_FUNCTIONS, true);
                if (!$isGuardedName) {
                    continue;
                }

                // Nearest preceding significant token: a definition, member access,
                // or class constant declaration is not a global call.
                $prev = null;
                for ($j = $i - 1; $j >= 0; $j--) {
                    if (!$this->isInsignificant($tokens[$j])) {
                        $prev = $tokens[$j];
                        break;
                    }
                }
                $isMemberish = is_array($prev) && in_array(
                    $prev[0],
                    [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR, T_CONST],
                    true
                );
                if ($isMemberish) {
                    continue;
                }

                // Must be applied to an argument list to count as a call. A
                // T_NS_SEPARATOR immediately before (\password_hash(...)) is
                // still a global call.
                $next = null;
                for ($k = $i + 1; $k < $count; $k++) {
                    if (!$this->isInsignificant($tokens[$k])) {
                        $next = $tokens[$k];
                        break;
                    }
                }

                if ($next === '(') {
                    $hits[$relative][] = $token[2];
                }
            }
        }

        return $hits;
    }

    public function testThePasswordPrimitivesAreOnlyEverCalledInsideTheSsotClass(): void
    {
        $hits = $this->collectPrimitiveCallSites();

        $offenders = [];
        foreach ($hits as $relative => $lines) {
            if ($relative !== self::SSOT_RELATIVE_PATH) {
                $offenders[] = $relative . ':' . implode(',', $lines);
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'B-06 SSOT violation: password_hash()/password_verify()/password_needs_rehash() '
                . 'were called outside src/' . self::SSOT_RELATIVE_PATH . '. Route mint, '
                . 'verify and rehash through PasswordHasher::hash()/verify()/needsRehash() '
                . '(the three signatures are the estate contract shared with the server '
                . 'original).'
        );
    }

    public function testTheSsotClassHoldsTheThreePrimitiveCallsItPinsAway(): void
    {
        $hits = $this->collectPrimitiveCallSites();

        $this->assertArrayHasKey(
            self::SSOT_RELATIVE_PATH,
            $hits,
            'The scan must actually find PasswordHasher\'s own primitive calls — an empty '
                . 'census here means the token walk broke, not that the law holds.'
        );
        $this->assertCount(
            3,
            $hits[self::SSOT_RELATIVE_PATH],
            'PasswordHasher is exactly three primitive calls (hash/verify/needsRehash); a '
                . 'different count means the class shape drifted away from the estate contract.'
        );
    }

    /**
     * Unit-shaped AuthManager for the seam-equality probes below: invalid
     * field refusals happen BEFORE the limiter and any hashing, so bare
     * mocks suffice (mirrors the AuthManagerTest harness).
     */
    private function registrationManager(): AuthManager
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);

        return new AuthManager(
            $repository,
            new JwtHandler('an-extra-long-test-secret-with-32-bytes-min'),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
        );
    }

    /**
     * S-hub-identity-08: the password bounds live as constants beside the
     * primitives, register() throws the seam's exact bytes, and the CLI
     * (UserCreateCommandTest parity pins) prints the same seam — so both
     * account-creating paths answer out-of-bounds secrets identically.
     */
    public function testCliRegistrationFieldParityBoundsLiveInOneSeam(): void
    {
        $this->assertSame(8, PasswordHasher::MIN_PASSWORD_LENGTH);
        $this->assertSame(4096, PasswordHasher::MAX_PASSWORD_LENGTH);

        $this->assertSame(
            'Password must be at least 8 characters',
            PasswordHasher::lengthPolicyFailure('short7'),
        );
        $this->assertSame(
            'Password must be at most 4096 characters',
            PasswordHasher::lengthPolicyFailure(str_repeat('a', 4097)),
        );
        $this->assertNull(PasswordHasher::lengthPolicyFailure('abcdefgh'));

        $manager = $this->registrationManager();

        // register() is byte-equal to the seam, not merely similar: this is
        // the half of the parity the CLI pins cannot see.
        $tooShort = null;
        try {
            $manager->register('bob', 'bob@example.com', 'short');
        } catch (InvalidArgumentException $e) {
            $tooShort = $e->getMessage();
        }
        $this->assertSame(PasswordHasher::lengthPolicyFailure('short'), $tooShort);

        $tooLong = null;
        $oversized = str_repeat('a', 4097);
        try {
            $manager->register('bob', 'bob@example.com', $oversized);
        } catch (InvalidArgumentException $e) {
            $tooLong = $e->getMessage();
        }
        $this->assertSame(PasswordHasher::lengthPolicyFailure($oversized), $tooLong);

        // Field order stays username → email → password: a valid underscore
        // name with an out-of-bounds secret still reports the password seam.
        $ordering = null;
        try {
            $manager->register('bob_1', 'bob@example.com', 'short');
        } catch (InvalidArgumentException $e) {
            $ordering = $e->getMessage();
        }
        $this->assertSame(PasswordHasher::lengthPolicyFailure('short'), $ordering);

        // The shared username predicate (S-hub-identity-031): 'first.last'
        // — once web-creatable and CLI-refused — is now refused by register()
        // itself with the CLI's historical charset words (no trailing period;
        // that decoration belongs to the console renderer).
        $dotted = null;
        try {
            $manager->register('first.last', 'fl@example.com', 'secret123');
        } catch (InvalidArgumentException $e) {
            $dotted = $e->getMessage();
        }
        $this->assertSame('Username must be alphanumeric with underscores only', $dotted);
    }
}
