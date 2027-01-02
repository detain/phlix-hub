<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Container;

use Closure;
use DI\ContainerBuilder;
use DI\Definition\FactoryDefinition;
use DI\Definition\Reference;
use Phlix\Hub\Common\Container\ContainerFactory;
use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Federation\FederationAdminDelegationConsent;
use Phlix\Hub\Federation\FederationAdminDelegationRequestRepository;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Tests\Support\Container\FixedConnectionProvider;
use Phlix\Hub\Tests\Support\LoggerFactoryIsolation;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use Workerman\MySQL\Connection;

/**
 * S-tunnel-011 wiring guard: the container-resolved FederationPeerManager MUST
 * carry both halves of the leaf-side consent gate — the pending-request store
 * and the leaf-local auto-consent resolver.
 *
 * This is the venue that can catch it, for the same reason
 * {@see FederationUserProbeWiringTest} exists: BOTH failure modes are silent.
 * Forget the store and the manager fails closed forever (every inbound grant
 * refused with `admin_delegation_consent_store_unwired`, nothing crashing);
 * forget the resolver and the manager reads the DENY side, which is the safe
 * default but still means the operator's documented opt-in does nothing. The
 * unit tests construct the manager directly with named seams, so only the
 * production definition proves the slots are threaded through — and slot 11 and
 * slot 12 sit immediately after four other optional closures, where an
 * off-by-one is exactly the mistake on offer.
 *
 * The resolver's ARITY is pinned too, not just its presence: a zero-arg flag and
 * a one-arg user probe are interchangeable to PHP at the call site, and the
 * probe riding into the consent slot would make every inbound grant read as
 * auto-consented.
 *
 * Deliberately narrow: no DB, no key material — the Connection entry arrives via
 * the estate's FixedConnectionProvider stand-in and Ed25519KeyManager is passive
 * at construction, so resolving the graph side-effect-free is the whole
 * assertion surface.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Container
 */
final class FederationAdminDelegationConsentWiringTest extends TestCase
{
    use LoggerFactoryIsolation;

    private string $dir = '';

    private string|false $origAutoConsent = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-hub-t011-wire-' . uniqid('', true);
        mkdir($this->dir, 0700, true);
        file_put_contents(
            $this->dir . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($this->dir . '/logger.php');

        // The flag is read from the environment when the provider registers, so
        // pin it per test rather than inheriting whatever the surrounding shell
        // exports — otherwise "the shipped default is deny" is a claim about the
        // developer's machine, not about the code.
        $this->origAutoConsent = getenv('HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->origAutoConsent === false) {
            putenv('HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT');
        } else {
            putenv('HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT=' . $this->origAutoConsent);
        }
        LoggerFactory::reset();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        // AuthServicesProvider resolves the HS256 secret EAGERLY at register()
        // time — same shape as FederationUserProbeWiringTest. Nothing here
        // reads it.
        $authPath = $this->dir . '/auth.php';
        file_put_contents(
            $authPath,
            "<?php return ['secret' => 't011-consent-wiring-test-secret-0123456789'];",
        );

        return [
            'auth_config_path' => $authPath,
            'logger_config_path' => $this->dir . '/logger.php',
            'hub_signing_key_path' => $this->dir . '/fed-ed25519.pem',
            'public_root' => dirname(__DIR__, 3) . '/public',
        ];
    }

    /**
     * Resolve the graph and hand back its peer manager.
     *
     * FixedConnectionProvider substitutes the container's Connection entry so
     * the federation graph resolves without a live schema (the vendor
     * Connection constructor connects eagerly). This guard never issues a query;
     * it only inspects what the container threaded through.
     */
    private function peerManager(?Connection $db = null): FederationPeerManager
    {
        $manager = $this->container($db)->get(FederationPeerManager::class);
        self::assertInstanceOf(FederationPeerManager::class, $manager);

        return $manager;
    }

    /**
     * A container built on the stand-in Connection, so the federation graph can
     * be resolved without a live schema. What each leg pulls out of it is
     * narrowed by an assertion at the point of use.
     */
    private function container(?Connection $db = null): ContainerInterface
    {
        return ContainerFactory::create(
            $this->config(),
            [...ContainerFactory::defaultProviders(), new FixedConnectionProvider($db ?? $this->standInConnection())],
        );
    }

    private function standInConnection(): Connection
    {
        return (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
    }

    public function testTheContainerThreadsThePendingRequestStoreIntoThePeerManager(): void
    {
        $db = $this->standInConnection();
        $manager = $this->peerManager($db);
        $property = new ReflectionProperty($manager, 'delegationRequests');

        /** @var mixed $store */
        $store = $property->getValue($manager);

        // instanceof guard, not PHPUnit::assertInstanceOf: psalm (tests at L5)
        // does not carry the assertion's narrowing forward, and the guard states
        // the same law with an early-exit while typing $store for analysis.
        if (!$store instanceof FederationAdminDelegationRequestRepository) {
            self::fail(
                'S-tunnel-011: production MUST wire the pending-request store — the'
                . ' grant path fails closed when it is null, so a missing wiring'
                . ' degrades silently into "this hub never accepts a delegation"',
            );
        }

        // The store is built on THIS container's connection, not a second one:
        // an ask recorded over the federation socket has to be claimable by the
        // door an admin handler resolves from the same graph.
        $storeDb = (new ReflectionProperty($store, 'db'))->getValue($store);
        self::assertSame($db, $storeDb, 'the store rides the container Connection');
    }

    /**
     * Slot 11 must be the zero-arg consent flag. Arity is the tell: the
     * neighbouring seams are the one-arg `localUserProbe` (R17-07) and the
     * zero-arg tls/enable probes, and a slot-ordering slip that moved the user
     * probe into the consent position would leave the manager reading a
     * candidate user id as a boolean.
     */
    public function testTheContainerWiresAZeroArgConsentResolverOnThePeerManager(): void
    {
        $manager = $this->peerManager();
        $property = new ReflectionProperty($manager, 'adminDelegationConsentResolver');

        /** @var mixed $resolver */
        $resolver = $property->getValue($manager);

        if (!$resolver instanceof Closure) {
            self::fail(
                'S-tunnel-011: production MUST wire the leaf-local consent flag — an'
                . ' unwired resolver is the DENY arm, so the documented opt-in would'
                . ' be inert without anything ever noticing',
            );
        }

        self::assertSame(
            0,
            (new ReflectionFunction($resolver))->getNumberOfParameters(),
            'the consent flag takes no argument; a 1-arity closure here is the'
            . ' R17-07 user probe riding into the wrong slot',
        );
    }

    /**
     * The shipped posture, end to end: unset env ⇒ the gate is CLOSED, so an
     * inbound grant cannot write a privilege. This is the only leg that proves
     * config/federation.php and the provider slot agree — a key-name typo in
     * either half reads as `null`, which is deny, which is exactly the value
     * this test expects, so the reverse leg below is what makes the pair
     * meaningful.
     */
    public function testTheShippedDefaultResolvesToTheGatedPosture(): void
    {
        putenv('HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT');

        self::assertFalse($this->consentFlag(), 'unset must never be the permissive answer');
    }

    /**
     * The opt-in, end to end: `true` reaches the manager's slot. Without this
     * leg the pair above is vacuous — reading a key that does not exist yields
     * the same false the correct default yields.
     */
    public function testTheDocumentedOptInReachesThePeerManager(): void
    {
        putenv('HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT=true');

        self::assertTrue($this->consentFlag(), 'the operator\'s explicit yes must arrive');
    }

    /**
     * A near-miss value is not a yes: the HUB_ENVBOOL accept-set is
     * '1','true','yes','on', so 'truthy' — which a looser filter_var parse would
     * have accepted — stays gated.
     */
    public function testAnUnrecognisedValueStaysGated(): void
    {
        putenv('HUB_FEDERATION_ADMIN_DELEGATION_AUTO_CONSENT=truthy');

        self::assertFalse($this->consentFlag());
    }

    /** What the container-wired manager's consent resolver answers. */
    private function consentFlag(): bool
    {
        $manager = $this->peerManager();
        $property = new ReflectionProperty($manager, 'adminDelegationConsentResolver');

        /** @var mixed $resolver */
        $resolver = $property->getValue($manager);
        if (!$resolver instanceof Closure) {
            self::fail('the consent resolver is not wired, so its answer cannot be read');
        }

        $answer = $resolver();

        return $answer === true;
    }

    /**
     * The confirm door itself must be resolvable and fully threaded: it is the
     * surface an admin handler reaches for, and if its own factory forgot a
     * parameter the gate would have a lock with no key. Built from the
     * container, not by hand, for the same slot-ordering reason as above — and
     * inspected rather than exercised, since the stand-in Connection has no
     * socket behind it.
     */
    public function testTheConsentDoorResolvesFromTheContainer(): void
    {
        $consent = $this->container()->get(FederationAdminDelegationConsent::class);

        self::assertInstanceOf(FederationAdminDelegationConsent::class, $consent);

        // Every seam the door needs to answer at all — the store it claims from,
        // the table it writes, and the trail it records the decision on. A null
        // here would be a factory whose ->parameter() list drifted from its
        // constructor's.
        foreach (['requests', 'delegations', 'audit'] as $seam) {
            $property = new ReflectionProperty($consent, $seam);
            self::assertNotNull(
                $property->getValue($consent),
                "the consent door's {$seam} seam is unwired",
            );
        }

        self::assertInstanceOf(
            FederationAdminDelegationRequestRepository::class,
            (new ReflectionProperty($consent, 'requests'))->getValue($consent),
            'the door must claim from the SAME store the peer manager writes to',
        );
    }

    /**
     * The wiring ITSELF, not the resolved slot.
     *
     * PHP-DI autowires the factory's typed `$delegationRequests` parameter to
     * the same container entry the explicit `->parameter(...)` line names, so
     * deleting that line is behaviour-preserving at resolve time: the slot is
     * still filled and every slot-level leg above stays green (reviewer
     * mutation M6 reproduced exactly that). The disclosed hole is that the
     * removal of the binding is then undetectable by any test. This leg closes
     * it at the one venue that can see the difference — the definition — by
     * reading the provider's factory definition WITHOUT building a container
     * (the same `definitionSources` reflection idiom as
     * RequestCreateLimiterWiringTest and
     * HubServicesProviderTest::factoryParameterNamesFor) and asserting the
     * explicit Reference is present. It answers 1 at HEAD and 0 under M6, so
     * it bites precisely where resolution cannot.
     */
    public function testTheProviderDefinitionCarriesTheExplicitDelegationRequestsBinding(): void
    {
        $params = self::peerManagerFactoryParameters();

        // Non-vacuity: a lookup that silently returns [] would make the pin
        // below measure nothing. hubRepo is a required binding that predates
        // this step, so its presence proves we are reading the real definition.
        self::assertArrayHasKey(
            'hubRepo',
            $params,
            'Could not read the FederationPeerManager factory definition from HubServicesProvider '
                . '— either the binding moved or PHP-DI internals changed. Fix the lookup, do not delete this leg.',
        );

        self::assertArrayHasKey(
            'delegationRequests',
            $params,
            'S-tunnel-011: the peer-manager definition MUST carry an explicit'
                . " ->parameter('delegationRequests', ...) binding. PHP-DI autowires the typed"
                . ' constructor parameter to the same entry, so a green resolved-slot guard does'
                . ' NOT prove the line exists — deleting it must redden here.',
        );

        $binding = $params['delegationRequests'];

        // instanceof guard, not PHPUnit::assertInstanceOf: psalm (tests at L5)
        // does not carry the assertion's narrowing forward, and the guard states
        // the same law with an early-exit while typing $binding for analysis —
        // so the getTargetEntryName() call below is proven safe to both static
        // analysers. This is the file's own idiom (see
        // testTheContainerThreadsThePendingRequestStoreIntoThePeerManager).
        if (!$binding instanceof Reference) {
            self::fail(
                'delegationRequests must be an explicit container Reference, not an inline value.',
            );
        }

        self::assertSame(
            FederationAdminDelegationRequestRepository::class,
            $binding->getTargetEntryName(),
            'delegationRequests must reference the pending-request store the door claims from — '
                . 'an inline or mis-targeted binding would hand the peer manager a different store '
                . 'than the one an admin handler resolves.',
        );
    }

    /**
     * Read the FederationPeerManager factory definition's explicit parameters
     * straight out of the provider, without building a container. Resolving
     * these services would need a live database, so we inspect the definition
     * the provider registered and stop there.
     *
     * @return array<string, mixed> Parameter name => raw definition value.
     */
    private static function peerManagerFactoryParameters(): array
    {
        $builder = new ContainerBuilder();
        (new HubServicesProvider())->register($builder, []);

        $sources = new ReflectionProperty(ContainerBuilder::class, 'definitionSources');
        /** @var mixed $rawSources */
        $rawSources = $sources->getValue($builder);
        if (!is_array($rawSources)) {
            return [];
        }

        /** @var mixed $source */
        foreach ($rawSources as $source) {
            if (!is_array($source) || !isset($source[FederationPeerManager::class])) {
                continue;
            }
            /** @var mixed $helper */
            $helper = $source[FederationPeerManager::class];
            if (!$helper instanceof \DI\Definition\Helper\FactoryDefinitionHelper) {
                continue;
            }
            $definition = $helper->getDefinition(FederationPeerManager::class);
            self::assertInstanceOf(FactoryDefinition::class, $definition);

            return $definition->getParameters();
        }

        return [];
    }
}
