<?php

/**
 * Phlix hub test: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Config;

use Phlix\Hub\Common\Container\Providers\HubServicesProvider;
use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Http\Controllers\InviteLinkController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Hub\HubSettingsResolvers;
use Phlix\Hub\Hub\InviteLink;
use Phlix\Hub\Hub\InviteLinkHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Real-file pins for `config/invite.php` (phlix-hub-edge-052).
 *
 * The pre-existing coverage was synthetic at every layer:
 * `InviteExpirySettingTest` drives the controller with hand-written closures
 * (`static fn (): int => 3600`) — it proves the controller honors a resolver
 * but never that the shipped config/env produce one; and the admin-settings
 * routes suite fabricates an inline `invite.php` fixture whose literal was
 * typed by hand. Neither reddens if the REAL config file changes.
 *
 * This suite is the antidote:
 *  - every leg `require`s the actual `config/invite.php` (no eval'd array
 *    fixture), pinning the shipped default literal and the
 *    HUB_INVITE_DEFAULT_EXPIRY env-override arms (documented `0` and
 *    non-numeric fallback spellings included);
 *  - the resolver legs walk the same live consumer chain production wires —
 *    real config value → `HubSettingsResolvers::int` (pool uninitialised →
 *    boot fallback) → real `InviteLinkController` create with an omitted
 *    `expires_in` — so the env override is proven to REACH the expiry the
 *    handler is handed;
 *  - the wiring leg statically pins that {@see HubServicesProvider} requires
 *    the real file and feeds it to the resolver factory under the exact
 *    allow-listed key, closing the "tests pass, production drifts" gap.
 *
 * Mutation teeth: changing the 604800 default in config/invite.php reddens
 * the shipped-default and shipped-default-resolver legs; renaming or
 * dropping the env knob reddens the override legs; rewiring the provider to
 * a literal reddens the wiring leg.
 *
 * @package Phlix\Hub\Tests\Unit\Config
 */
final class InviteDefaultExpiryConfigTest extends TestCase
{
    /** The 7-day literal the file has shipped with since creation. */
    private const SHIPPED_DEFAULT_SECONDS = 604800;

    private InviteLinkHandler&MockObject $handler;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** @var int|null */
    private ?int $capturedExpiresAt = null;

    /** @var bool */
    private bool $handlerReached = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->savedEnv = ['HUB_INVITE_DEFAULT_EXPIRY' => getenv('HUB_INVITE_DEFAULT_EXPIRY')];
        putenv('HUB_INVITE_DEFAULT_EXPIRY');

        $this->capturedExpiresAt = null;
        $this->handlerReached    = false;
        $this->handler           = $this->createMock(InviteLinkHandler::class);
        $this->handler->method('createInviteLink')
            ->willReturnCallback(function (
                string $ownerId,
                string $serverId,
                ?string $libraryId,
                string $permission,
                int $maxUses,
                ?int $expiresAt,
            ): InviteLink {
                $this->handlerReached    = true;
                $this->capturedExpiresAt = $expiresAt;

                return new InviteLink(
                    id: 'link-1',
                    ownerUserId: $ownerId,
                    serverId: $serverId,
                    libraryId: $libraryId,
                    permission: $permission,
                    maxUses: $maxUses,
                    useCount: 0,
                    expiresAt: $expiresAt,
                    createdAt: time(),
                    url: 'https://hub.example.com/invite/token123',
                    token: 'token123',
                );
            });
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
        parent::tearDown();
    }

    /**
     * The REAL shipped file, re-`require`d per call (the file is a pure
     * `getenv()`-reading array return, so each require re-evaluates the env
     * arm — same re-read production would do at boot).
     *
     * @return array<string, mixed>
     */
    private function inviteConfig(): array
    {
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/../../../config/invite.php';

        return $config;
    }

    /**
     * Walk the production consumer chain for the current env: real config
     * file → HubSettingsResolvers::int (uninitialised pool ⇒ boot fallback,
     * the documented unit-test contract) → real controller create with the
     * body omitting `expires_in`.
     */
    private function createThroughRealChain(): \Phlix\Hub\Http\Response
    {
        self::assertNull(
            ConnectionPool::getInstance(),
            'precondition: pool uninitialised, so the resolver answers from the boot fallback',
        );

        $config = $this->inviteConfig();
        self::assertIsNumeric($config['default_expiry_seconds'] ?? null);

        // Mirrors HubServicesProvider's factory: the config value IS the boot
        // default; bounds are the documented 0..31536000.
        $resolver = HubSettingsResolvers::int(
            'invite.default_expiry_seconds',
            (int) $config['default_expiry_seconds'],
            0,
            31536000,
        );

        $controller = new InviteLinkController($this->handler, $resolver);

        $request         = new Request();
        $request->path   = '/api/v1/me/invite-links';
        $request->method = 'POST';
        $request->userId = 'user-1';
        // `expires_in` deliberately omitted — the resolver is the answer.
        $request->body   = ['server_id' => 'server-1', 'library_id' => 'lib-1'];

        return $controller->createInviteLink($request);
    }

    /**
     * The expiry epoch the handler was handed; fails loudly when the create
     * never reached it (wiring bug in the test, not a behavior claim).
     */
    private function capturedExpiresAt(): ?int
    {
        self::assertTrue($this->handlerReached, 'controller never reached the handler');

        return $this->capturedExpiresAt;
    }

    public function testShippedDefaultIsTheDocumentedSevenDayLiteral(): void
    {
        // Mutating config/invite.php's default literal reddens this leg.
        $config = $this->inviteConfig();

        self::assertSame(self::SHIPPED_DEFAULT_SECONDS, $config['default_expiry_seconds']);
    }

    public function testEnvOverrideReachesTheConfigLayer(): void
    {
        // Renaming/dropping HUB_INVITE_DEFAULT_EXPIRY reddens this leg.
        putenv('HUB_INVITE_DEFAULT_EXPIRY=3600');

        self::assertSame(3600, $this->inviteConfig()['default_expiry_seconds']);
    }

    public function testEnvZeroMeansNeverExpireAtTheConfigLayer(): void
    {
        // is_numeric('0') is true — the documented `0` spelling must land as
        // int 0 (an `?:`-style rewrite would silently resurrect 604800).
        putenv('HUB_INVITE_DEFAULT_EXPIRY=0');

        self::assertSame(0, $this->inviteConfig()['default_expiry_seconds']);
    }

    public function testJunkEnvFallsBackToTheShippedDefault(): void
    {
        // Non-numeric junk is "not configured" (is_numeric guard): the
        // shipped literal governs. A bare (int) cast would answer 0 here and
        // make every invite created without expires_in never expire.
        putenv('HUB_INVITE_DEFAULT_EXPIRY=maybe');

        self::assertSame(self::SHIPPED_DEFAULT_SECONDS, $this->inviteConfig()['default_expiry_seconds']);
    }

    public function testShippedDefaultReachesTheResolverAndTheHandler(): void
    {
        $before = time();
        $response = $this->createThroughRealChain();

        self::assertSame(201, $response->statusCode);
        $expiresAt = $this->capturedExpiresAt();
        self::assertIsInt($expiresAt);
        self::assertGreaterThanOrEqual($before + self::SHIPPED_DEFAULT_SECONDS, $expiresAt);
        self::assertLessThanOrEqual(time() + self::SHIPPED_DEFAULT_SECONDS, $expiresAt);
    }

    public function testEnvOverrideReachesTheResolverAndTheHandler(): void
    {
        putenv('HUB_INVITE_DEFAULT_EXPIRY=3600');

        $before = time();
        $response = $this->createThroughRealChain();

        self::assertSame(201, $response->statusCode);
        $expiresAt = $this->capturedExpiresAt();
        self::assertIsInt($expiresAt);
        self::assertGreaterThanOrEqual($before + 3600, $expiresAt);
        self::assertLessThanOrEqual(time() + 3600, $expiresAt);
    }

    public function testEnvZeroReachesTheResolverAsNeverExpiring(): void
    {
        // Full documented chain: `0` at the env ⇒ resolver answers 0 ⇒ the
        // controller's >0 guard turns it into the honest null (never-expire),
        // not an epoch-0 deadline.
        putenv('HUB_INVITE_DEFAULT_EXPIRY=0');

        $response = $this->createThroughRealChain();

        self::assertSame(201, $response->statusCode);
        self::assertNull($this->capturedExpiresAt(), '0 must reach the handler as never-expiring');
    }

    public function testOversizedEnvAnswerIsClampedByTheResolverBounds(): void
    {
        // A hand-edited / absurd deployment value (a year is the allow-list
        // ceiling) is clamped on every read — the same 0..31536000 the
        // provider's boot clamp and the resolver both enforce.
        putenv('HUB_INVITE_DEFAULT_EXPIRY=99999999999');

        $before = time();
        $response = $this->createThroughRealChain();

        self::assertSame(201, $response->statusCode);
        $expiresAt = $this->capturedExpiresAt();
        self::assertIsInt($expiresAt);
        self::assertLessThanOrEqual(time() + 31536000, $expiresAt);
        self::assertGreaterThanOrEqual($before + 31536000, $expiresAt);
    }

    public function testProductionWiringRequiresTheRealConfigFile(): void
    {
        // The synthetic layers above are honest only while production keeps
        // consulting the real file: pin the factory source (house precedent:
        // the provider-source str_contains pins in the relay posture suites).
        $file = (new ReflectionClass(HubServicesProvider::class))->getFileName();
        self::assertIsString($file);
        $source = file_get_contents($file);
        self::assertIsString($source);

        self::assertStringContainsString(
            "'/config/invite.php'",
            $source,
            'HubServicesProvider must require the real config/invite.php, not a literal',
        );
        self::assertStringContainsString(
            '$inviteExpiryBoot',
            $source,
            'the boot clamp consumes the required file value under this name',
        );
        self::assertStringContainsString(
            'HubSettingsResolvers::int(',
            $source,
            'the controller resolver is built through the canonical factory',
        );
        self::assertStringContainsString(
            "'invite.default_expiry_seconds'",
            $source,
            'the resolver is wired under the exact allow-listed key',
        );
    }
}
