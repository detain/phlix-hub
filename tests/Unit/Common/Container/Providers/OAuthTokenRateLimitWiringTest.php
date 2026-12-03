<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Container\Providers;

use DI\ContainerBuilder;
use DI\Definition\FactoryDefinition;
use DI\Definition\Reference;
use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Http\Controllers\OAuthController;
use PHPUnit\Framework\TestCase;
use ReflectionNamedType;
use ReflectionProperty;

use function dirname;
use function is_array;
use function sprintf;

/**
 * S-hub-identity-11 — the token endpoint can never ship its limiter UNWIRED.
 *
 * Same PHP-DI optional-parameter trap M-HUB-12 pinned for the claim surfaces:
 * OAuthController::$limiter defaults to null so hand-built harnesses keep
 * compiling, which also means a deleted `->parameter('limiter', ...)` line
 * would leave PRODUCTION serving POST /oauth/token with no credential budget
 * while every unit test stayed green. Only reading the provider's definition
 * at the container boundary sees it (no DB, no worker boot).
 *
 * @package Phlix\Hub\Tests\Unit\Common\Container\Providers
 */
final class OAuthTokenRateLimitWiringTest extends TestCase
{
    /**
     * @return array<string, mixed> Parameter name => raw definition value.
     */
    private static function factoryParametersFor(string $id): array
    {
        $builder = new ContainerBuilder();
        (new HubServicesProvider())->register($builder, []);

        $sources = new ReflectionProperty(ContainerBuilder::class, 'definitionSources');
        /** @var mixed $rawSources */
        $rawSources = $sources->getValue($builder);
        if (!is_array($rawSources)) {
            return [];
        }

        foreach ($rawSources as $source) {
            if (!is_array($source) || !isset($source[$id])) {
                continue;
            }
            /** @var mixed $helper */
            $helper = $source[$id];
            if (!$helper instanceof \DI\Definition\Helper\FactoryDefinitionHelper) {
                continue;
            }
            $definition = $helper->getDefinition($id);
            self::assertInstanceOf(FactoryDefinition::class, $definition);

            return $definition->getParameters();
        }

        return [];
    }

    public function testOAuthTokenRateLimitTheDefinitionLookupWorksBeforeAssertingAnything(): void
    {
        // Non-vacuity: a broken lookup returns [] and every assertion below
        // would measure nothing.
        $params = self::factoryParametersFor(OAuthController::class);
        self::assertArrayHasKey(
            'clients',
            $params,
            'Could not read the OAuthController factory definition from HubServicesProvider — '
            . 'either the binding moved or PHP-DI internals changed. Fix the lookup, do not delete this suite.',
        );
    }

    public function testOAuthTokenRateLimitEveryNullableControllerDependencyIsWiredToTheRightEntry(): void
    {
        $params = self::factoryParametersFor(OAuthController::class);

        $nullableServiceParameters = [];
        $constructor = (new \ReflectionClass(OAuthController::class))->getConstructor();
        self::assertNotNull($constructor);
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin() || !$type->allowsNull()) {
                continue;
            }
            $nullableServiceParameters[] = $parameter->getName();
        }

        self::assertSame(
            ['limiter'],
            $nullableServiceParameters,
            'OAuthController was expected to carry exactly the one optional S-hub-identity-11 collaborator; '
            . 'a further nullable service dependency needs its own wiring pin here.',
        );

        foreach ($nullableServiceParameters as $name) {
            self::assertArrayHasKey(
                $name,
                $params,
                sprintf(
                    'OAuthController::$%s is an optional dependency the container never supplies — PHP-DI '
                    . 'skips defaulted parameters, so production would resolve it to null and POST /oauth/token '
                    . "would answer with NO credential budget (finding phlix-hub-identity-009). Add "
                    . "`->parameter('%s', get(...))` to the OAuthController definition.",
                    $name,
                    $name,
                ),
            );
        }

        $limiterRef = $params['limiter'];
        self::assertInstanceOf(
            Reference::class,
            $limiterRef,
            'limiter must be a get() reference to the shared per-worker instance, not a re-built definition',
        );
        self::assertSame(
            RateLimitProfiles::OAUTH_TOKEN,
            $limiterRef->getTargetEntryName(),
            'the token endpoint must draw from the dedicated OAUTH_TOKEN bucket family — wiring the '
            . 'login-grade (5/900) or a shared anonymous limiter here silently mis-shapes the budget',
        );
    }

    public function testOAuthTokenRateLimitSurfaceIsRegisteredThroughTheProfileCatalogue(): void
    {
        $defaults = RateLimitProfiles::defaults();
        self::assertArrayHasKey(RateLimitProfiles::OAUTH_TOKEN, $defaults);
        self::assertSame('oauth_token', $defaults[RateLimitProfiles::OAUTH_TOKEN]['key']);
    }

    public function testOAuthTokenRateLimitConfigServerCarriesTheMatchingOverrideSurface(): void
    {
        /** @var array<string, mixed> $config */
        $config = require dirname(__DIR__, 5) . '/config/server.php';
        $rateLimit = $config['rate_limit'] ?? null;
        self::assertIsArray($rateLimit);
        $surface = $rateLimit['oauth_token'] ?? null;
        self::assertIsArray($surface, 'config/server.php lost the rate_limit.oauth_token surface');
        self::assertSame(10, $surface['max'] ?? null);
        self::assertSame(60, $surface['window'] ?? null);
    }
}
