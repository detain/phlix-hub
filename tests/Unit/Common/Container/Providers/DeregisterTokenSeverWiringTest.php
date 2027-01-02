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
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\DeregisterHandler;
use PHPUnit\Framework\TestCase;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * The container can never ship deregistration WITHOUT the credential-sever
 * leg again (phlix-hub-tunnel-008 / S-tunnel-008).
 *
 * Same PHP-DI optional-parameter trap the M-HUB-22 mint limiter,
 * SERVER_CLAIMS and INVITE_REDEEM precedents had to write their own guards
 * for (the S62 law): {@see DeregisterHandler}'s `$tokens` carries a `null`
 * default and PHP-DI SKIPS defaulted constructor parameters. Delete the
 * provider's `->parameter('tokens', get(ClientRelayTokenService::class))`
 * line and every hand-wired unit test still passes — including
 * {@see \Phlix\Hub\Tests\Unit\Hub\DeregisterHandlerCredentialSeverTest}, which
 * injects the service explicitly — while production silently deregisters
 * servers and leaves their relay tokens ACTIVE. That is precisely the defect
 * S-tunnel-008 exists to close, reintroduced by one deleted line.
 *
 * So the check runs at the DEFINITION, without building a container, and pins
 * the TARGET too: `tokens` must reference the shared
 * {@see ClientRelayTokenService} binding, not some other service that happens
 * to answer the parameter name.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Container\Providers
 */
final class DeregisterTokenSeverWiringTest extends TestCase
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

    public function testTheDefinitionLookupWorksBeforeAssertingAnything(): void
    {
        // Non-vacuity: a broken lookup returns [] and every assertion below
        // would measure nothing.
        $params = self::factoryParametersFor(DeregisterHandler::class);
        self::assertArrayHasKey(
            'audit',
            $params,
            'Could not read the DeregisterHandler factory definition from HubServicesProvider — '
                . 'either the binding moved or PHP-DI internals changed. Fix the lookup, do not delete this suite.',
        );
    }

    public function testTheCredentialSeverLegIsExplicitlyWired(): void
    {
        $params = self::factoryParametersFor(DeregisterHandler::class);

        self::assertArrayHasKey(
            'tokens',
            $params,
            'DeregisterHandler::$tokens is an optional dependency the container never supplies — PHP-DI '
                . 'skips defaulted parameters, so production would deregister a server and leave every '
                . 'relay token minted for it ACTIVE. Add '
                . "`->parameter('tokens', get(ClientRelayTokenService::class))` to the DeregisterHandler definition.",
        );

        $tokensRef = $params['tokens'];
        self::assertInstanceOf(
            Reference::class,
            $tokensRef,
            'tokens must be a get() reference to the shared service, not a per-entry object definition — '
                . 'a second instance would mint against its own connection',
        );
        self::assertSame(
            ClientRelayTokenService::class,
            $tokensRef->getTargetEntryName(),
            'the sever leg must draw from the relay-token service itself; anything else wired here by a '
                . 'careless merge would pass a names-only check and revoke nothing',
        );
    }

    public function testTheSeverLegIsTheOnlyOptionalCollaboratorLeftUnpinned(): void
    {
        // Drift tripwire: a NEW nullable service dependency on this
        // constructor is a new PHP-DI skip vector and needs its own pin here,
        // exactly as mintLimiter needed one in ClientRelayTokenMintWiringTest.
        // $tunnelSeverer (a callable seam) and $audit/$sessionManager are the
        // known test seams already accounted for by their own suites.
        $nullable = [];
        $constructor = (new \ReflectionClass(DeregisterHandler::class))->getConstructor();
        self::assertNotNull($constructor);
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && $type->allowsNull()) {
                $nullable[] = $parameter->getName();
            }
        }

        self::assertSame(
            ['sessionManager', 'audit', 'tokens'],
            $nullable,
            'DeregisterHandler gained or lost a nullable service collaborator; each one is a parameter '
                . 'PHP-DI can skip, so update the pins in this suite rather than the expected list alone.',
        );
    }
}
