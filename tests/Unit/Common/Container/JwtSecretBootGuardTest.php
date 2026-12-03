<?php

/**
 * R14-08 boot-guard tests: the JWT secret pre-flight (placeholder denylist,
 * empty-value refusal, short-key floor) in AuthServicesProvider and its
 * start.php wiring.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Container
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Container;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Common\Container\MissingJwtSecretException;
use Phlix\Hub\Common\Container\Providers\AuthServicesProvider;
use ReflectionMethod;

/**
 * Policy matrix for {@see AuthServicesProvider::secretViolation()} (pure
 * seam), the placeholder fold inside the private resolveSecret (reflection,
 * mirroring AuthServicesProviderTest's isTruthyEnv style), the PHPUnit
 * early-return of assertSecretConfigured, and the start.php pre-flight pin.
 */
final class JwtSecretBootGuardTest extends TestCase
{
    /**
     * The exact literal README.md's env example ships (line
     * `HUB_JWT_SECRET=CHANGE-ME-run-openssl-rand-hex-32`). 33 bytes — the
     * proof that the old ≥32-byte-only gate accepted it verbatim.
     */
    private const README_PLACEHOLDER = 'CHANGE-ME-run-openssl-rand-hex-32';

    public function testTheReadmePlaceholderIsThirtyThreeBytesAndListed(): void
    {
        self::assertSame(
            33,
            strlen(self::README_PLACEHOLDER),
            'the README example is long enough to pass a pure length gate'
        );
        self::assertContains(self::README_PLACEHOLDER, AuthServicesProvider::PLACEHOLDER_JWT_SECRETS);
    }

    public function testEmptyValueIsFatalInEveryMode(): void
    {
        self::assertNotNull(AuthServicesProvider::secretViolation('', false));
        self::assertNotNull(
            AuthServicesProvider::secretViolation('', true),
            'the empty tier is absolute — dev has the random fallback instead'
        );
    }

    public function testEveryPlaceholderIsFatalEvenInDevMode(): void
    {
        foreach (AuthServicesProvider::PLACEHOLDER_JWT_SECRETS as $placeholder) {
            self::assertNotNull(
                AuthServicesProvider::secretViolation($placeholder, true),
                'placeholder ' . $placeholder . ' must never mint tokens, dev included'
            );
        }
    }

    public function testPlaceholderMatchingIgnoresCaseAndSurroundingSpace(): void
    {
        $shouty = '  CHANGE-ME-RUN-OPENSSL-RAND-HEX-32 ';
        self::assertNotNull(AuthServicesProvider::secretViolation($shouty, false));
    }

    public function testShortValueIsFatalOnlyOutsideDev(): void
    {
        $short = str_repeat('a', AuthServicesProvider::MIN_SECRET_BYTES - 1);
        self::assertNotNull(AuthServicesProvider::secretViolation($short, false));
        self::assertNull(
            AuthServicesProvider::secretViolation($short, true),
            'the relaxation covers ONLY the length floor'
        );
        self::assertStringContainsString(
            (string) AuthServicesProvider::MIN_SECRET_BYTES,
            (string) AuthServicesProvider::secretViolation($short, false)
        );
    }

    public function testRealHexSecretsPassAtTheFloorAndAbove(): void
    {
        $atFloor = str_repeat('f', AuthServicesProvider::MIN_SECRET_BYTES);
        $generated = bin2hex(random_bytes(32));
        self::assertNull(AuthServicesProvider::secretViolation($atFloor, false));
        self::assertNull(AuthServicesProvider::secretViolation($generated, false));
    }

    public function testResolveSecretRefusesAPlaceholderFromConfig(): void
    {
        $resolve = new ReflectionMethod(AuthServicesProvider::class, 'resolveSecret');
        $resolve->setAccessible(true);

        $this->expectException(MissingJwtSecretException::class);
        $this->expectExceptionMessageMatches('/placeholder/i');

        $resolve->invoke(null, ['secret' => self::README_PLACEHOLDER]);
    }

    public function testResolveSecretRefusesAPlaceholderFromEnv(): void
    {
        $previous = getenv('HUB_JWT_SECRET');
        putenv('HUB_JWT_SECRET=' . self::README_PLACEHOLDER);
        try {
            $resolve = new ReflectionMethod(AuthServicesProvider::class, 'resolveSecret');
            $resolve->setAccessible(true);

            $this->expectException(MissingJwtSecretException::class);
            $this->expectExceptionMessageMatches('/placeholder/i');

            $resolve->invoke(null, []);
        } finally {
            if ($previous === false) {
                putenv('HUB_JWT_SECRET');
            } else {
                putenv('HUB_JWT_SECRET=' . $previous);
            }
        }
    }

    public function testResolveSecretStillAcceptsARealEnvSecret(): void
    {
        $previous = getenv('HUB_JWT_SECRET');
        $secret = bin2hex(random_bytes(32));
        putenv('HUB_JWT_SECRET=' . $secret);
        try {
            $resolve = new ReflectionMethod(AuthServicesProvider::class, 'resolveSecret');
            $resolve->setAccessible(true);

            self::assertSame($secret, $resolve->invoke(null, []));
        } finally {
            if ($previous === false) {
                putenv('HUB_JWT_SECRET');
            } else {
                putenv('HUB_JWT_SECRET=' . $previous);
            }
        }
    }

    public function testAssertSecretConfiguredIsInertUnderPhpunitByDesign(): void
    {
        // The test-env early-return is what lets the whole suite boot without
        // a real secret; assertSecretConfigured can therefore never throw here
        // — the pure secretViolation seam carries the matrix instead (same
        // doctrine as phlix-server). A placeholder override must NOT throw.
        AuthServicesProvider::assertSecretConfigured(self::README_PLACEHOLDER);
        $this->expectNotToPerformAssertions();
    }

    public function testStartPhpCallsThePreFlightBeforeTheContainerIsBuilt(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../../start.php');

        $guard = strpos($source, 'AuthServicesProvider::assertSecretConfigured()');
        $container = strpos($source, 'ContainerFactory::create($serverConfig)');
        self::assertNotFalse($guard, 'start.php must keep the R14-08 pre-flight call');
        self::assertNotFalse($container);
        self::assertLessThan($container, $guard, 'the pre-flight must run BEFORE the container builds');
        self::assertStringContainsString('exit(1)', $source, 'the violation path exits non-zero');
        self::assertStringContainsString(
            'fwrite(STDERR',
            $source,
            'the message goes to the console, not into a swallowed log'
        );
    }

    /*
     * S-hub-identity-20 — the kid → secret rotation map reuses the SAME
     * guard: every HUB_JWT_SECRETS entry goes through secretViolation with
     * devMode FALSE (there is no fallback that could redeem a bad entry, so
     * the dev length relaxation deliberately does NOT apply to map values).
     * The single-secret matrix above is untouched; these pins only prove
     * the new map arm cannot smuggle a weak key past the boot wall and
     * that the current-kid derivation never invents a kid.
     */

    public function testJwtKidRotationBootGuardRefusesShortMapSecrets(): void
    {
        $short = str_repeat('a', AuthServicesProvider::MIN_SECRET_BYTES - 1);

        $caught = $this->captureKeyedSecretsFailure(['secrets' => ['v1' => $short]]);

        self::assertNotNull($caught, 'a < 32-byte map entry must never reach a live JwtHandler');
        self::assertStringContainsString('kid "v1"', (string) $caught->getMessage());
        self::assertStringContainsString(
            (string) AuthServicesProvider::MIN_SECRET_BYTES,
            (string) $caught->getMessage(),
            'the refusal carries the same floor message as the single-secret guard',
        );
    }

    public function testJwtKidRotationBootGuardRefusesPlaceholderMapSecrets(): void
    {
        $caught = $this->captureKeyedSecretsFailure(
            ['secrets' => ['old' => bin2hex(random_bytes(32)), 'oops' => self::README_PLACEHOLDER]],
        );

        self::assertNotNull($caught);
        self::assertStringContainsString('kid "oops"', (string) $caught->getMessage());
        self::assertStringContainsString('placeholder', strtolower((string) $caught->getMessage()));
    }

    public function testJwtKidRotationBootGuardRefusesEmptyMapSecrets(): void
    {
        $caught = $this->captureKeyedSecretsFailure(['secrets' => ['v1' => '']]);

        self::assertNotNull($caught, 'the empty tier is absolute for map entries too');
    }

    public function testJwtKidRotationBootGuardAcceptsRealMapSecrets(): void
    {
        $s1 = bin2hex(random_bytes(32));
        $s2 = bin2hex(random_bytes(32));

        $map = $this->invokeResolveKeyedSecrets(['secrets' => ['v1' => $s1, 'v2' => $s2]]);

        self::assertSame(['v1' => $s1, 'v2' => $s2], $map);
    }

    public function testJwtKidRotationEnvMapParsesAndBeatsTheConfigArm(): void
    {
        $s1 = bin2hex(random_bytes(32));
        $s2 = bin2hex(random_bytes(32));
        // Colons inside a secret survive the FIRST-colon split; entries
        // separate on commas and/or whitespace.
        $raw = 'v1:' . $s1 . ', v2:' . $s2 . ':still-v2';

        $map = $this->invokeResolveKeyedSecretsWithEnv(
            $raw,
            ['secrets' => ['ignored' => bin2hex(random_bytes(32))]],
        );

        self::assertSame(['v1' => $s1, 'v2' => $s2 . ':still-v2'], $map, 'env arm must shadow config');
    }

    public function testJwtKidRotationEnvMalformedEntryIsFatal(): void
    {
        $caught = null;
        $secret = bin2hex(random_bytes(32));
        try {
            $this->invokeResolveKeyedSecretsWithEnv('v1:' . $secret . ', broken-entry');
        } catch (MissingJwtSecretException $e) {
            $caught = $e;
        }

        self::assertNotNull($caught, 'a silently-partial map is the rotation foot-gun; refuse loudly');
        self::assertStringContainsString('malformed', (string) $caught->getMessage());
    }

    public function testJwtKidRotationCurrentKidDerivationMatchesByValueIdentity(): void
    {
        $current = bin2hex(random_bytes(32));
        $old = bin2hex(random_bytes(32));
        $resolve = new ReflectionMethod(AuthServicesProvider::class, 'currentKidFor');
        $resolve->setAccessible(true);

        self::assertSame(
            'v2',
            $resolve->invoke(null, $current, ['v1' => $old, 'v2' => $current]),
            'the kid stamped on minted tokens is the entry whose secret IS the signing key',
        );
        self::assertNull(
            $resolve->invoke(null, 'an-unlabelled-secret-' . $current, ['v1' => $old]),
            'no matching entry → kid-less transitional minting, never a fabricated kid',
        );
    }

    /**
     * @param array<string, mixed> $authConfig
     *
     * @return array<string, string>
     */
    private function invokeResolveKeyedSecrets(array $authConfig): array
    {
        $previous = getenv('HUB_JWT_SECRETS');
        putenv('HUB_JWT_SECRETS');
        try {
            $resolve = new ReflectionMethod(AuthServicesProvider::class, 'resolveKeyedSecrets');
            $resolve->setAccessible(true);
            /** @var array<string, string> $map */
            $map = $resolve->invoke(null, $authConfig);
            return $map;
        } finally {
            if ($previous === false) {
                putenv('HUB_JWT_SECRETS');
            } else {
                putenv('HUB_JWT_SECRETS=' . $previous);
            }
        }
    }

    /**
     * @param array<string, mixed> $authConfig
     *
     * @return array<string, string>
     */
    private function invokeResolveKeyedSecretsWithEnv(string $raw, array $authConfig = []): array
    {
        $previous = getenv('HUB_JWT_SECRETS');
        putenv('HUB_JWT_SECRETS=' . $raw);
        try {
            $resolve = new ReflectionMethod(AuthServicesProvider::class, 'resolveKeyedSecrets');
            $resolve->setAccessible(true);
            /** @var array<string, string> $map */
            $map = $resolve->invoke(null, $authConfig);
            return $map;
        } finally {
            if ($previous === false) {
                putenv('HUB_JWT_SECRETS');
            } else {
                putenv('HUB_JWT_SECRETS=' . $previous);
            }
        }
    }

    /**
     * @param array<string, mixed> $authConfig
     */
    private function captureKeyedSecretsFailure(array $authConfig): ?MissingJwtSecretException
    {
        try {
            $this->invokeResolveKeyedSecrets($authConfig);
        } catch (MissingJwtSecretException $e) {
            return $e;
        }

        return null;
    }
}
