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
use Phlix\Hub\Common\Container\ServiceProviderInterface;
use Phlix\Hub\Common\RateLimit\DbRateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Hub\HubSettingsResolvers;
use Phlix\Hub\Health\MaintenanceHeartbeat;
use Workerman\MySQL\Connection;

use function DI\factory;
use function DI\get;

/**
 * Registers cross-cutting "common" primitives that are not tied to a
 * single subsystem.
 *
 * Binds one limiter instance PER SURFACE (HB-4.6a) — the historical single
 * login-grade limiter (5 / 900s) was mis-injected into proxy, heartbeat and
 * JWKS, which would trip normal operation. Each surface named in
 * {@see RateLimitProfiles} is registered under its own container id
 * (`rate_limiter.login`, `rate_limiter.proxy`, …) with its own
 * `{max, window}` sourced from `config/server.php`'s `rate_limit` section
 * (see {@see RateLimitProfiles::defaults()} for the per-worker defaults).
 * Every id resolves to a DISTINCT instance so no two surfaces share a window.
 *
 * The `login` surface is the ONE exception: it resolves to the shared,
 * DB-backed {@see DbRateLimiter} (migration 040 `login_rate_limit`) so the
 * brute-force counter is unified across all `HUB_WORKERS` HTTP workers
 * (HB-4.6 Option B) — the per-worker in-memory limiter left the effective
 * login budget at ~`max × HUB_WORKERS`. Signup joined that set with the auth
 * audit fix (3): an anonymous 64 MiB-Argon2id surface must not get
 * `max × HUB_WORKERS` tries either. The remaining twelve surfaces (server_claims
 * joined with the M-HUB-12 pairing cure, the two federation surfaces with
 * M-HUB-14's :8805 limits, and `syncplay_mount` with M-HUB-37's :8804 pre-auth
 * connect budget) stay on the in-memory {@see RateLimiter}. For the four
 * count=1 WebSocket surfaces among them (`:8802`/`:8803`/`:8804`/`:8805`) the
 * worker-local counter IS the global one, so there is nothing to unify; on the
 * HTTP-side surfaces the deliberate per-worker weakening remains acceptable.
 *
 * Back-compat: the legacy {@see RateLimiterInterface} binding is aliased to the
 * `login` profile so services that inject the interface directly (notably
 * {@see \Phlix\Hub\Auth\AuthManager}) keep resolving — now to the DB-backed
 * limiter. The concrete {@see RateLimiter}-class alias is deliberately dropped:
 * the login profile is a {@see DbRateLimiter}, so aliasing the concrete class to
 * it would be a type lie, and no call site injects the concrete class.
 *
 * Config shape (mirrors the `metrics` block in `config/server.php`):
 * ```php
 * 'rate_limit' => [
 *     'cap'   => 10000,                       // shared key-count ceiling
 *     'login' => ['max' => 5,   'window' => 900],
 *     'proxy' => ['max' => 600, 'window' => 60],
 *     // … one entry per surface; each falls back to RateLimitProfiles defaults
 * ],
 * ```
 *
 * @package Phlix\Hub\Common\Container\Providers
 */
final class CommonServicesProvider implements ServiceProviderInterface
{
    /** Default ceiling on retained keys per worker. */
    private const int DEFAULT_CAP = 10000;

    /**
     * @inheritDoc
     */
    #[\Override]
    public function register(ContainerBuilder $builder, array $appConfig): void
    {
        /**
         * @var mixed $section
         * @psalm-suppress MixedAssignment
         */
        $section = $appConfig['rate_limit'] ?? null;
        $rateLimit = is_array($section) ? $section : [];

        // server.rate_limit (W5, restart:true): SPARSE json override blob
        // (e.g. {"login":{"max":10},"cap":5000}); unknown keys are ignored by
        // the merge below, not merged. The HubSettingsResolvers::array closure
        // reads the EFFECTIVE value once per factory invocation — factories
        // run at FIRST PER-WORKER RESOLVE (PHP-DI caches the instance after),
        // which is the worker's boot read. Limiter instances are per-worker
        // singletons by design, so mid-tick swaps would orphan counters;
        // admin edits apply to new workers via the graceful restart.
        // Precedence at resolve: override blob → config/server.php section →
        // RateLimitProfiles spec. Blob values must be ints > 0 to count (a
        // hand-corrupted row degrades the chain, never the limiter).
        $rateLimitOverride = HubSettingsResolvers::array('server.rate_limit', []);

        $definitions = [];

        foreach (RateLimitProfiles::defaults() as $id => $spec) {
            /**
             * @var array{key: string, max: int, window: int} $spec
             */
            if (
                $id === RateLimitProfiles::LOGIN
                || $id === RateLimitProfiles::MCP
                || $id === RateLimitProfiles::SIGNUP
                || $id === RateLimitProfiles::CLIENT_SHARE_CREATE
            ) {
                // HB-4.6 (Option B) + S62 + auth-audit fix 3 + S-edge-010: the
                // bearer-CREDENTIAL / ANONYMOUS-ABUSE surfaces — password login,
                // MCP personal-access-token auth, and account signup — are the
                // ones where per-worker weakening (~max × HUB_WORKERS) is a real
                // concern, so all four are backed by the shared,
                // DB-backed limiter (migration 040 `login_rate_limit`, whose
                // `rate_key` column is an OPAQUE bucket key, not an IP, precisely
                // so more than one surface can share the store) that unifies the
                // counter across every HTTP worker. They keep SEPARATE profiles
                // (`rate_limit.login` vs `rate_limit.mcp` vs `rate_limit.signup`
                // vs `rate_limit.client_share_create`)
                // so an operator can tune them apart; the mechanism is one, not
                // four. The Connection is the
                // pooled 'mysql' one (autowired via Connection::class — bound to
                // ConnectionPool::getConnection('mysql') in CoreServicesProvider),
                // NOT the dedicated 'txn' connection: these are single-statement
                // reads/writes, not a multi-statement transaction. The other
                // fourteen surfaces stay worker-local in-memory below — server_claims
                // among them deliberately (its guesser is an authenticated,
                // account-metered user against a ~2^40/600s space; see the
                // SERVER_CLAIMS const docblock for the full alexa-posture law).
                // invite_redeem joins the server_claims class when it landed
                // (minors campaign M-HUB-21): authenticated, member-keyed.
                // oauth_token (S-hub-identity-11) stays worker-local by the same
                // FEDERATION_CONNECT law: its guard must not route through the
                // DB it exists to protect. client_share_create (S-edge-010)
                // joins the DB-backed side for the opposite reason: its budget
                // bounds a probe RATE, so the worker multiplier is the attack.
                $definitions[$id] = factory(
                    static function (Connection $db) use ($spec, $rateLimit, $rateLimitOverride): DbRateLimiter {
                        /** @var array{max: int, window: int} $eff */
                        $eff = self::effectiveSurface($spec, $rateLimit, $rateLimitOverride());

                        return new DbRateLimiter($db, $eff['window'], $eff['max']);
                    }
                );
                continue;
            }

            // Factory closure runs at first per-worker resolve: effective max/
            // window/cap are computed there (see the W5 block comment), not
            // captured at definition time.
            $definitions[$id] = factory(
                static function () use ($spec, $rateLimit, $rateLimitOverride): RateLimiter {
                    /** @var array<array-key, mixed> $override */
                    $override = $rateLimitOverride();
                    /** @var array{max: int, window: int} $eff */
                    $eff = self::effectiveSurface($spec, $rateLimit, $override);
                    $cap = self::overrideIntOr($override, 'cap', self::intOr($rateLimit, 'cap', self::DEFAULT_CAP));

                    return new RateLimiter($eff['window'], $eff['max'], $cap);
                }
            );
        }

        // Back-compat: legacy consumers still inject the RateLimiterInterface
        // directly (notably AuthManager's login limiter); alias it to the login
        // profile — now the shared DB-backed limiter. The concrete-class alias is
        // intentionally NOT registered: the login profile is a DbRateLimiter, not
        // a RateLimiter, so aliasing RateLimiter::class to it would be a type lie;
        // no call site injects the concrete class (all use the named profiles or
        // the interface), and PHP-DI can still autowire a default RateLimiter if
        // one is ever requested directly.
        $definitions[RateLimiterInterface::class] = get(RateLimitProfiles::LOGIN);

        // S312 — the maintenance worker's cross-process liveness record.
        //
        // Registered HERE, and not in HubServicesProvider, because BOTH forks
        // need it from the same definition: the maintenance worker WRITES it
        // from inside its guarded sweep, and the HTTP workers READ it to answer
        // /health. Every fork builds its own container from the same providers,
        // so one registration serves both.
        //
        // Explicit `factory()` rather than autowiring: the constructor takes a
        // path, an int and a bool, none of which PHP-DI can invent, and this
        // repository has been bitten before by `autowire()` silently SKIPPING
        // optional constructor parameters and leaving a dependency null.
        $heartbeatPath = self::stringOr(
            $appConfig,
            'maintenance_heartbeat_file',
            dirname(__DIR__, 4) . '/var/maintenance-heartbeat.json',
        );
        $staleAfter = self::intOr(
            $appConfig,
            'maintenance_stale_seconds',
            MaintenanceHeartbeat::DEFAULT_STALE_AFTER_SECONDS,
        );
        $maintenanceEnabled = self::maintenanceEnabled($appConfig);

        $definitions[MaintenanceHeartbeat::class] = factory(
            static fn (): MaintenanceHeartbeat => new MaintenanceHeartbeat(
                $heartbeatPath,
                $staleAfter,
                $maintenanceEnabled,
            )
        );

        $builder->addDefinitions($definitions);
    }

    /**
     * Whether `config/process.php` enables the dedicated maintenance worker.
     *
     * The path is injected by `start.php` as `process_config_path` (the same
     * idiom as `db_config_path` / `logger_config_path`). When it is absent — a
     * unit test building a container from a bare config array, say — the answer
     * is the shipped default, `true`, which is also the conservative one: it
     * makes an absent heartbeat record a DOWN verdict rather than a silent
     * `disabled` that could never fail.
     *
     * @param array<array-key, mixed> $appConfig Application config.
     */
    private static function maintenanceEnabled(array $appConfig): bool
    {
        /** @var mixed $path */
        $path = $appConfig['process_config_path'] ?? null;
        if (!is_string($path) || $path === '' || !is_file($path)) {
            return true;
        }

        /**
         * @psalm-suppress UnresolvableInclude
         * @var mixed $process
         */
        $process = require $path;
        if (!is_array($process)) {
            return true;
        }

        /** @var mixed $maintenance */
        $maintenance = $process['maintenance'] ?? null;
        if (!is_array($maintenance)) {
            return true;
        }

        return ($maintenance['enabled'] ?? true) === true;
    }

    /**
     * @param array<array-key, mixed> $config  Config array.
     * @param string                  $key     Field name.
     * @param string                  $default Fallback.
     */
    private static function stringOr(array $config, string $key, string $default): string
    {
        /**
         * @var mixed $value
         * @psalm-suppress MixedAssignment
         */
        $value = $config[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function intOr(array $config, string $key, int $default): int
    {
        /**
         * @var mixed $value
         * @psalm-suppress MixedAssignment
         */
        $value = $config[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        return $default;
    }

    /**
     * Override-aware int read: a value counts only when numeric AND > 0.
     *
     * Used for the DB-backed sparse blob only — the config-file chain keeps
     * the historical intOr semantics (an operator editing config may
     * legitimately set any int; a hand-corrupted settings row may not).
     */
    /**
     * @param array<array-key, mixed> $override Sparse admin blob (may hold junk).
     */
    private static function overrideIntOr(array $override, string $key, int $default): int
    {
        /**
         * @var mixed $value
         * @psalm-suppress MixedAssignment
         */
        $value = $override[$key] ?? null;
        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * Merge one surface's effective max/window: override blob → boot config
     * section → RateLimitProfiles spec.
     *
     * @param array{key: string, max: int, window: int} $spec     Profile spec.
     * @param array<array-key, mixed>                   $bootRateLimit Boot config 'rate_limit' section.
     * @param array<array-key, mixed>                   $override  Effective server.rate_limit blob.
     *
     * @return array{max: int, window: int}
     */
    private static function effectiveSurface(array $spec, array $bootRateLimit, array $override): array
    {
        $key = $spec['key'];
        /** @var mixed $bootSurface */
        $bootSurface = $bootRateLimit[$key] ?? null;
        $boot = is_array($bootSurface) ? $bootSurface : [];
        /** @var mixed $overSurface */
        $overSurface = $override[$key] ?? null;
        $over = is_array($overSurface) ? $overSurface : [];

        return [
            'max'    => self::overrideIntOr($over, 'max', self::intOr($boot, 'max', $spec['max'])),
            'window' => self::overrideIntOr($over, 'window', self::intOr($boot, 'window', $spec['window'])),
        ];
    }
}
