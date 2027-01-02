<?php

/**
 * Phlix hub component: Providers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Container\Providers;

use DI\ContainerBuilder;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\SignupWindow;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Container\ServiceProviderInterface;
use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Hub\CookiePolicy;
use Phlix\Hub\Hub\ServerInfoHandler;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Health\HealthController;
use Phlix\Hub\Relay\RelayProxyProtocol;
use Phlix\Hub\Health\MaintenanceHeartbeat;
use Phlix\Hub\Http\Controllers\AuthController;
use Phlix\Hub\Http\Controllers\MeController;
use Phlix\Hub\Http\Controllers\ServerListController;
use Phlix\Hub\Http\Controllers\ServerManageController;
use Phlix\Hub\Http\Middleware\AdminMiddleware;
use Phlix\Hub\Http\Middleware\AuthMiddleware;
use Psr\Container\ContainerInterface;
use Workerman\MySQL\Connection;

use function DI\factory;
use function DI\get;

/**
 * Registers the HTTP layer (JSON controllers + auth/admin middleware) with
 * the container. The legacy Smarty SSR stack (renderer, page controller,
 * CSRF middleware, and the template directories) has been retired — the Vue
 * SPA is now the only UI.
 *
 * @package Phlix\Hub\Common\Container\Providers
 */
final class HttpServicesProvider implements ServiceProviderInterface
{
    /**
     * @inheritDoc
     */
    #[\Override]
    public function register(ContainerBuilder $builder, array $appConfig): void
    {
        $builder->addDefinitions([
            // S312 — EXPLICIT, and the explicitness is the point.
            //
            // HealthController used to be pure autowiring (no registration at
            // all). It now takes a MaintenanceHeartbeat, and PHP-DI's
            // `autowire()` SKIPS optional constructor parameters: left
            // unregistered, the parameter would resolve to `null`, the probe
            // would fall back to its pre-S312 payload, and /health would report
            // `ok` for a crash-looping maintenance worker — the exact defect
            // S312 exists to remove, silently reinstated by an omission that
            // reads like working code.
            //
            // S-hub-edge-33 — same law for the admin gate: an omitted gate would
            // silently reinstate the anonymous version disclosure that edge-042
            // reports, so it is wired explicitly. The two DB-backed repos are
            // DEFERRED behind the container lookup on first bearer attempt (see
            // HealthController::deferredBearerAdminGate()): eager typed params
            // would resolve UserRepository/TokenSessionRepository -> Connection
            // at get(HealthController::class) time, which throws in a
            // pool-uninitialized container (the S312 wiring test proves the
            // boot-order contract: health must be constructible before any DB).
            // JwtHandler is config-only and safe to resolve eagerly.
            HealthController::class => factory(static function (
                MaintenanceHeartbeat $maintenance,
                JwtHandler $jwt,
                ContainerInterface $container,
                SignupWindow $signupWindow,
            ) use ($appConfig): HealthController {
                // HUB-28: surface the channel broker's bind health.
                /** @var mixed $portRaw */
                $portRaw = $appConfig['channel_port'] ?? RelayProxyProtocol::DEFAULT_CHANNEL_PORT;
                $port = is_int($portRaw)
                    ? $portRaw
                    : (int) (is_numeric($portRaw) ? $portRaw : RelayProxyProtocol::DEFAULT_CHANNEL_PORT);

                return new HealthController(
                    $maintenance,
                    HealthController::tcpChannelProbe('127.0.0.1', $port),
                    HealthController::deferredBearerAdminGate(
                        $jwt,
                        static function () use ($container): UserRepository {
                            $users = $container->get(UserRepository::class);
                            if (!$users instanceof UserRepository) {
                                throw new \RuntimeException('Container returned an unexpected UserRepository instance');
                            }
                            return $users;
                        },
                        static function () use ($container): TokenSessionRepository {
                            $sessions = $container->get(TokenSessionRepository::class);
                            if (!$sessions instanceof TokenSessionRepository) {
                                throw new \RuntimeException(
                                    'Container returned an unexpected TokenSessionRepository instance'
                                );
                            }
                            return $sessions;
                        },
                    ),
                    // S-hub-edge-35: the SAME container node AuthManager got,
                    // so /health's `signup_window` cannot name a deadline the
                    // gate disagrees with (PHP-DI caches the factory).
                    $signupWindow,
                );
            })->parameter('maintenance', get(MaintenanceHeartbeat::class)),

            // CP-011: the ONE auth-cookie policy instance. Singleton so the
            // classify / attach / clear seams inside AuthController can never
            // disagree, and so any future consumer (the CP-012 Origin guard
            // rides the same scheme/class primitives) shares the same live
            // settings reads. Resolvers default to the canonical
            // HubSettingsResolvers idiom inside the class.
            CookiePolicy::class => factory(static function (): CookiePolicy {
                return new CookiePolicy();
            }),

            AuthController::class => factory(static function (
                AuthManager $auth,
                CookiePolicy $cookiePolicy,
            ): AuthController {
                return new AuthController($auth, $cookiePolicy);
            }),

            MeController::class => factory(static function (
                AuthManager $auth,
                ServerInfoHandler $serverInfo,
            ): MeController {
                return new MeController($auth, $serverInfo);
            }),

            ServerListController::class => factory(static function (
                ServerInfoHandler $serverInfo,
            ): ServerListController {
                return new ServerListController($serverInfo);
            }),

            ServerManageController::class => factory(static function (
                ServerInfoHandler $serverInfo,
                Connection $db,
                ClientRelayTokenService $tokens,
            ): ServerManageController {
                // hub-tunnel-008 (S-tunnel-008): $tokens is the credential-sever
                // leg of DELETE /api/v1/me/servers/{id}. It is NULLABLE on the
                // constructor (the test posture) and so is exactly the parameter
                // PHP-DI would skip — pinned at the definition by
                // ServerManageTokenSeverWiringTest (the S62 law).
                return new ServerManageController($serverInfo, $db, $tokens);
            })->parameter('tokens', get(ClientRelayTokenService::class)),

            // CP-029 (D-1a hub twin): the middleware gains the session-family
            // store so an access token carrying a `sid` claim can be checked
            // against LIVE family state on every request. PHP-DI resolves the
            // typed closure parameter from the AuthServicesProvider binding —
            // the SAME container-cached instance AuthManager received, which
            // tests/Integration/Auth/AuthTokenSessionWiringGuardTest.php pins
            // by object identity (one store, one SSOT).
            AuthMiddleware::class => factory(static function (
                JwtHandler $jwt,
                UserRepository $users,
                TokenSessionRepository $tokenSessions,
            ): AuthMiddleware {
                return new AuthMiddleware($jwt, $users, $tokenSessions);
            }),

            AdminMiddleware::class => factory(static function (
                UserRepository $users,
                AuditLogger $audit,
            ): AdminMiddleware {
                return new AdminMiddleware($users, $audit);
            }),
        ]);
    }
}
