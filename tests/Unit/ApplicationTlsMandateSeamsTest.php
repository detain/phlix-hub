<?php

/**
 * Phlix hub component: Application tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Application;
use Phlix\Hub\Federation\FederationPeerManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * S-tunnel-003 fix wave — review r1 [minor]: the flipped absent-key fallbacks
 * at the boot seams must be CONVICTABLE, not invisible.
 *
 * ## Why this file exists
 *
 * The flip moved `(bool) ($this->config['relay_require_tls'] ?? false)` to
 * `?? true` (and the two SH-064 siblings with it) inside `Application::boot()`,
 * in a region no test reaches: boot() forks workers, so the seams are only ever
 * exercised by the container smoke gate, which pins the plaintext leg on purpose.
 * Reviewer mutation (b) — flipping any of the three back to `?? false` — kept
 * the whole suite green. Only the federation seam was guarded, and by a
 * source-form grep of the provider, not by a resolution.
 *
 * ## The cure pinned here
 *
 * Each seam now resolves through a named pure static
 * ({@see Application::relayRequireTlsFromConfig()},
 * {@see Application::clientRelayRequireTlsFromConfig()},
 * {@see Application::syncplayRequireTlsFromConfig()}), which these tests execute
 * over the shapes an operator config can hold:
 *
 *   1. an ABSENT key reads the ARMED shipped default (this is the exact arm
 *      mutation (b) reddens — `?? false` fails it);
 *   2. an explicit `false` still disarms (the pinned opt-out is untouched);
 *   3. the `(bool)` cast semantics of the original expression survive the move
 *      — including its asymmetry: `'0'` and `0` disarm, while a non-empty
 *      string like `'false'` and a `null` value (which `??` coalesces to the
 *      default) both ARM. The r1 info item records the same shape at the
 *      opt-out token; pinning it here keeps the seam honest about what it does,
 *      not what the docs wish it did;
 *   4. a fresh `config/server.php` read with every env unset arms all FOUR
 *      mandates at once, through the same resolvers boot uses — the half-flip
 *      class the step exists to prevent;
 *   5. boot() actually routes through the resolvers (wiring, not theater).
 *
 * @package Phlix\Hub\Tests\Unit
 */
final class ApplicationTlsMandateSeamsTest extends TestCase
{
    /** Sentinel for "the key is not in the array at all" (the fresh-config arm). */
    private const ABSENT = '@@absent@@';

    /** The four mandate envs — unset for each test so the template reads fresh. */
    private const MANAGED_ENV = [
        'HUB_RELAY_REQUIRE_TLS',
        'HUB_CLIENT_RELAY_REQUIRE_TLS',
        'HUB_SYNCPLAY_REQUIRE_TLS',
        'HUB_FEDERATION_REQUIRE_TLS',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::MANAGED_ENV as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }

        // The federation dial mirror is process-static too: leave it unpublished
        // so the fresh-template pin reads the shipped default, not a foreign
        // test's export.
        FederationPeerManager::resetDialMandateFromConfig();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }

        FederationPeerManager::resetDialMandateFromConfig();

        parent::tearDown();
    }

    /**
     * Every shape an operator's hand-edited file can hold, with the bool the
     * seam's `(bool) (... ?? true)` expression must answer.
     *
     * @return array<string, array{mixed, bool}>
     */
    public static function mandateShapeProvider(): array
    {
        return [
            'absent key -> ARMED shipped default' => [self::ABSENT, true],
            'true -> armed' => [true, true],
            'false -> disarmed (the pinned opt-out)' => [false, false],
            // The seam's `?? true` cannot tell null from absent: a null value
            // coalesces into the shipped ARMED default.
            'null -> ARMED (?? coalesces it to the default)' => [null, true],
            // (bool) cast semantics of the original inlined expression: "0"
            // and int 0 are the only falsey non-bool shapes PHP casts to
            // false — 'false' is a non-empty string and casts TRUE. The r1
            // info item records the same asymmetry at the opt-out token.
            "'0' -> disarmed (the cast)" => ['0', false],
            '0 -> disarmed (the cast)' => [0, false],
            "'false' -> ARMED (non-empty string casts true)" => ['false', true],
            "'1' -> armed (the cast)" => ['1', true],
            '1 -> armed (the cast)' => [1, true],
        ];
    }

    #[DataProvider('mandateShapeProvider')]
    public function testRelaySeamResolvesTheFlippedDefault(mixed $shape, bool $expected): void
    {
        self::assertSame(
            $expected,
            Application::relayRequireTlsFromConfig(self::configWith('relay_require_tls', $shape)),
            ':8802 mandate: an absent key is the ARMED shipped default since S-tunnel-003',
        );
    }

    #[DataProvider('mandateShapeProvider')]
    public function testClientRelaySeamResolvesTheFlippedDefault(mixed $shape, bool $expected): void
    {
        self::assertSame(
            $expected,
            Application::clientRelayRequireTlsFromConfig(self::configWith('client_relay_require_tls', $shape)),
            ':8803 mandate: an absent key is the ARMED shipped default since S-tunnel-003',
        );
    }

    #[DataProvider('mandateShapeProvider')]
    public function testSyncplaySeamResolvesTheFlippedDefault(mixed $shape, bool $expected): void
    {
        self::assertSame(
            $expected,
            Application::syncplayRequireTlsFromConfig(self::configWith('syncplay_require_tls', $shape)),
            ':8804 mandate: an absent key is the ARMED shipped default since S-tunnel-003',
        );
    }

    /**
     * The both-ends law, executed: one fresh `config/server.php` (every mandate
     * env unset) must arm all four surfaces through the very resolvers boot()
     * and the dial mirror use. A template default moved back to false anywhere
     * in this set reddens this pin.
     */
    public function testFreshTemplateArmsAllFourMandatesAtOnce(): void
    {
        /** @var array<string, mixed> $fresh */
        $fresh = require dirname(__DIR__, 2) . '/config/server.php';

        self::assertTrue(Application::relayRequireTlsFromConfig($fresh), ':8802 fresh config');
        self::assertTrue(Application::clientRelayRequireTlsFromConfig($fresh), ':8803 fresh config');
        self::assertTrue(Application::syncplayRequireTlsFromConfig($fresh), ':8804 fresh config');
        self::assertTrue(
            FederationPeerManager::federationMandateFromConfig($fresh),
            ':8805 fresh config (the value boot() publishes to the dial mirror)',
        );
    }

    /**
     * Wiring pin: boot() must resolve through the seams above, exactly once
     * each. The resolvers are pure and executable, so unlike the pre-fix
     * source grep this guards a value, not a spelling — but a boot() that
     * stopped calling them would be theater again.
     */
    public function testBootSeamsRouteThroughTheResolvers(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Application.php');
        self::assertIsString($source);

        foreach (
            [
                'self::relayRequireTlsFromConfig($this->config)',
                'self::clientRelayRequireTlsFromConfig($this->config)',
                'self::syncplayRequireTlsFromConfig($this->config)',
            ] as $call
        ) {
            self::assertSame(
                1,
                substr_count($source, $call),
                $call . ' must be the seam boot() actually uses',
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function configWith(string $key, mixed $shape): array
    {
        return $shape === self::ABSENT ? [] : [$key => $shape];
    }
}
