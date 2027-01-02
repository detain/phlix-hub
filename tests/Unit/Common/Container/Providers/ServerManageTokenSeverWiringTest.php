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
use Phlix\Hub\Common\Container\Providers\HttpServicesProvider;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Http\Controllers\ServerManageController;
use PHPUnit\Framework\TestCase;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * The container can never ship the member server-delete WITHOUT its
 * credential-sever leg again (phlix-hub-tunnel-008 / S-tunnel-008).
 *
 * The S62 law again, on the other delete surface:
 * {@see ServerManageController}'s `$tokens` is nullable (the test posture) and
 * PHP-DI skips defaulted constructor parameters, so a provider that loses its
 * `->parameter('tokens', ...)` line resolves the leg to null in production
 * while every hand-wired controller test — including
 * {@see \Phlix\Hub\Tests\Unit\Http\Controllers\ServerManageControllerCredentialSeverTest},
 * which passes the service explicitly — stays green. `DELETE
 * /api/v1/me/servers/{id}` would then remove the row and leave its relay
 * tokens validating.
 *
 * Read from the real provider's definitions; no container is built.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Container\Providers
 */
final class ServerManageTokenSeverWiringTest extends TestCase
{
    /**
     * @return array<string, mixed> Parameter name => raw definition value.
     */
    private static function factoryParametersFor(string $id): array
    {
        $builder = new ContainerBuilder();
        (new HttpServicesProvider())->register($builder, []);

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

    public function testTheDefinitionLookupWorksBeforeAssertingAnything(): void
    {
        // Non-vacuity: the lookup must find THIS controller's definition
        // (serverInfo/db are positional ctor params the closure takes by type,
        // so `tokens` is the one named parameter the definition carries).
        $params = self::factoryParametersFor(ServerManageController::class);
        self::assertArrayHasKey(
            'tokens',
            $params,
            'Could not read the ServerManageController factory definition from HttpServicesProvider — '
                . 'either the binding moved or PHP-DI internals changed. Fix the lookup, do not delete this suite.',
        );
    }

    public function testTheCredentialSeverLegIsExplicitlyWiredToTheRelayTokenService(): void
    {
        $params = self::factoryParametersFor(ServerManageController::class);

        $tokensRef = $params['tokens'] ?? null;
        self::assertInstanceOf(
            Reference::class,
            $tokensRef,
            'tokens must be a get() reference to the shared service instance, not a per-entry definition',
        );
        self::assertSame(
            ClientRelayTokenService::class,
            $tokensRef->getTargetEntryName(),
            'the delete surface must revoke through the relay-token service itself — the same shared '
                . 'instance the mint controller uses, so one scope law cannot drift between surfaces',
        );
    }

    public function testTokensIsTheSingleOptionalCollaboratorOnThisController(): void
    {
        // Drift tripwire: every nullable service dependency on this
        // constructor is a parameter PHP-DI can skip, so a new one needs its
        // own pin in this suite.
        $nullable = [];
        $constructor = (new \ReflectionClass(ServerManageController::class))->getConstructor();
        self::assertNotNull($constructor);
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && $type->allowsNull()) {
                $nullable[] = $parameter->getName();
            }
        }

        self::assertSame(
            ['tokens'],
            $nullable,
            'ServerManageController gained or lost a nullable service collaborator; pin its wiring here '
                . 'instead of relaxing this list on its own.',
        );
    }
}
