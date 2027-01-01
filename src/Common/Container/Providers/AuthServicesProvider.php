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
use Phlix\Hub\Auth\RefreshTokenRevocationService;
use Phlix\Hub\Auth\SignupWindow;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Container\MissingJwtSecretException;
use Phlix\Hub\Common\Container\ServiceProviderInterface;
use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Common\Env\EnvConfig;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Hub\AuditLogRepository;
use Phlix\Hub\Hub\HubSettingsRepository;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workerman\MySQL\Connection;

use function DI\factory;
use function DI\get;

/**
 * Registers the auth stack with the container.
 *
 * Bindings:
 *  - {@see JwtHandler} → singleton built from `HUB_JWT_SECRET` (env) or
 *    `config('auth.secret')` (file), plus the optional kid → secret rotation
 *    map from `HUB_JWT_SECRETS` / `config('auth.secrets')`
 *    (S-hub-identity-20; unset → legacy single-secret mode).
 *  - {@see UserRepository} → autowired from {@see Connection}.
 *  - {@see AuditLogger} → singleton bound to {@see LogChannels::AUDIT} AND to
 *    the {@see AuditLogRepository} registered by {@see HubServicesProvider},
 *    so every event reaches both the log channel and the `audit_logs` table.
 *  - {@see AuthManager} → built from the repo/jwt/audit/logger plus THREE
 *    container-pinned collaborators: the shared DB-backed login limiter
 *    (`rate_limiter.login`), the shared DB-backed signup limiter
 *    (`rate_limiter.signup`, auth audit fix 3) — both pinned BY NAME because
 *    they share the {@see RateLimiterInterface} type — and the optional
 *    dispatcher. It also receives the 'txn' {@see Connection} (first-admin
 *    election transaction) and a {@see RefreshTokenRevocationService} so
 *    logout can genuinely invalidate refresh tokens.
 *
 * @package Phlix\Hub\Common\Container\Providers
 */
final class AuthServicesProvider implements ServiceProviderInterface
{
    /**
     * Env flag that explicitly opts a non-dev/local environment into the
     * insecure random dev-secret fallback. Set to a truthy value
     * ("1"/"true"/"yes"/"on") ONLY for local development. Production must
     * provide a real `HUB_JWT_SECRET`.
     */
    public const DEV_SECRET_ENV_FLAG = 'HUB_JWT_ALLOW_DEV_SECRET';

    /** Minimum accepted `HUB_JWT_SECRET` length in bytes (R14-08 boot guard). */
    public const MIN_SECRET_BYTES = 32;

    /**
     * Placeholder secrets shipped in documentation and examples
     * (R14-08, review finding: "hub boots with missing/placeholder
     * HUB_JWT_SECRET"). Copy-paste setups land on one of these, and at
     * 32+ bytes they would sail through the length gate and mint
     * publicly-forgeable HS256 tokens.
     *
     * This is a DENYLIST of the concrete literals this estate actually
     * publishes — deliberately narrow, because a denylist never catches
     * everything: the ≥ {@see self::MIN_SECRET_BYTES} entropy floor in
     * {@see self::secretViolation()} is the load-bearing defense, and this
     * list only closes the gap the floor leaves open (long, dumb, PUBLIC
     * strings). The `CHANGE-ME-run-openssl-rand-hex-32` member is verbatim
     * from README.md's env example (33 bytes — it passed the old gate).
     */
    public const PLACEHOLDER_JWT_SECRETS = [
        'CHANGE-ME-run-openssl-rand-hex-32',
        'default-secret-change-me',
        'change-me',
        'changeme',
        'your-secret-here',
        'secret-change-me',
        'replace-me',
    ];

    /**
     * Test seam for the loud dev-fallback warning. Defaults to the AUTH
     * channel logger; tests may swap in a spy so no output leaks under
     * PHPUnit's strict output checking.
     *
     * @var (callable(string): void)|null
     */
    private static $devFallbackWarner = null;

    /**
     * Override the dev-fallback warning sink (tests only).
     *
     * @param (callable(string): void)|null $warner
     *
     * @internal
     */
    public static function setDevFallbackWarner(?callable $warner): void
    {
        self::$devFallbackWarner = $warner;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function register(ContainerBuilder $builder, array $appConfig): void
    {
        $authConfig = self::resolveAuthConfig($appConfig);
        $secret = self::resolveSecret($authConfig);
        // kid → secret rotation map (S-hub-identity-20, finding
        // phlix-hub-identity-025). Empty when HUB_JWT_SECRETS / auth.secrets
        // are unset, which keeps JwtHandler in its legacy single-secret mode
        // byte-identically. The kid stamped on minted tokens is the map entry
        // whose secret IS the current signing secret; no matching entry →
        // kid-less minting (transitional state, documented).
        $keyedSecrets = self::resolveKeyedSecrets($authConfig);
        $currentKid = self::currentKidFor($secret, $keyedSecrets);
        // ⚠️ These key names MUST match config/auth.php verbatim. intOr()
        // falls back to its literal when the key is absent, so a rename there
        // does not fail loudly — it just silently ignores HUB_JWT_ACCESS_TTL /
        // HUB_JWT_REFRESH_TTL. Covered by AuthServicesProviderTest's
        // "env var reaches the minted token" regression tests.
        $accessTtl = self::intOr($authConfig, 'access_ttl', 3600);
        $refreshTtl = self::intOr($authConfig, 'refresh_ttl', 604800);
        // S-identity-015: dated retirement cutoff for the legacy silent-accept
        // refresh arms (hub-identity-017/018). intOr falls back to the
        // AuthManager constant — the SAME single source LegacyRefreshCutoffTest
        // pins against config/auth.php, so the provider carries no third
        // literal to drift. ⚠ load-bearing key name, same caveat as the TTLs.
        $legacyRefreshCutoff = self::intOr(
            $authConfig,
            'legacy_refresh_cutoff',
            AuthManager::LEGACY_REFRESH_CUTOFF_DEFAULT,
        );
        $issuer = self::stringOr($authConfig, 'issuer', 'phlix-hub');
        $audience = self::stringOr($authConfig, 'audience', 'hub');
        // ⚠ Same load-bearing-name caveat as the TTL keys: absent key defaults
        // to TRUE (signups open), so a rename in config/auth.php silently
        // disables HUB_SIGNUPS_ENABLED rather than failing loudly.
        $signupsEnabled = (bool) ($authConfig['signups_enabled'] ?? true);
        // S-hub-edge-35 (phlix-hub-edge-053): the signup TIME-BOX. Built once
        // here from the parsed config (env grammar already resolved in
        // config/auth.php) and handed to AuthManager, which treats it as a
        // ceiling in front of the flag + settings row. The same window is
        // published through the SignupWindow::class container node below so
        // HealthController's detail arm reports the deadline the gate
        // enforces — one object, so the banner, the gate and /health cannot
        // name three different instants.
        $signupWindow = SignupWindow::fromConfig($authConfig);

        $builder->addDefinitions([
            JwtHandler::class => factory(static function () use (
                $secret,
                $issuer,
                $audience,
                $accessTtl,
                $refreshTtl,
                $keyedSecrets,
                $currentKid,
            ): JwtHandler {
                return new JwtHandler(
                    $secret,
                    $issuer,
                    $audience,
                    $accessTtl,
                    $refreshTtl,
                    self::makeTtlResolver(),
                    $keyedSecrets,
                    $currentKid,
                );
            }),

            UserRepository::class => factory(static function (Connection $db): UserRepository {
                return new UserRepository($db);
            }),

            // S-hub-edge-35: the ONE signup time-box instance per container.
            // PHP-DI caches this factory, so HealthController's detail arm and
            // the AuthManager gate below resolve the same object and therefore
            // the same deadline — the shape the AuthTokenSessionWiringGuardTest
            // lineage pins for every "two readers must agree" node. Config-
            // only (no DB, no clock beyond time()), so unlike the repos beside
            // it this stays resolvable in a pool-uninitialised container.
            SignupWindow::class => factory(static function () use ($signupWindow): SignupWindow {
                return $signupWindow;
            }),

            // CP-029 / D-1a. The ONE session-family store instance: PHP-DI
            // caches this factory per container, and the AuthManager token
            // path, the AuthMiddleware access path and the AlexaAccountLink
            // seam all resolve THEIR parameter through this binding — so a
            // family revoked by the device endpoint is dead on the very next
            // request to any of them, with nothing memoized in between
            // (de573d6e live-read law; instance identity pinned by
            // AuthTokenSessionWiringGuardTest). The store rides the
            // container's Connection node — the same pattern and pool
            // semantics as the server twin's autowire binding and the
            // DbLoginRateLimitStore lineage: every family statement is a
            // single-statement autocommit, so no transaction ever spans it.
            // Deliberately NOT the 'txn' handle: a pool-gated factory here
            // would put ConnectionPool::init() on the dependency graph of
            // every container that resolves the middleware or Alexa seam
            // (unit-venue wiring tests build those containers DB-free, and
            // the real-DB integration tests that do NOT init the pool
            // resolved them green before CP-029 — the binding must stay as
            // DB-neutral as the UserRepository node beside it).
            TokenSessionRepository::class => factory(static function (Connection $db): TokenSessionRepository {
                return new TokenSessionRepository($db);
            }),

            // 🐛 S269. The second argument is NOT optional in practice.
            //
            // {@see AuditLogger::__construct()} declares
            // `?AuditLogRepository $auditRepo = null`, and this binding used to
            // pass only the logger. PHP-DI does NOT fill the gap: an explicit
            // `factory()` closure bypasses autowiring entirely, so `$auditRepo`
            // was `null` in every single resolution and each
            // `$this->auditRepo?->log(...)` inside AuditLogger short-circuited.
            // The `audit_logs` table, `GET /api/v1/me/audit-logs` and the admin
            // dashboard activity feed had therefore never seen an AuditLogger
            // event — an audit log that is empty because nothing was recorded
            // is indistinguishable from one that is empty because nothing
            // happened, which is why this was a security defect rather than a
            // missing feature.
            //
            // Do NOT drop the second constructor argument. tests/Integration/
            // Container/AuditLoggerContainerBindingTest.php resolves this very
            // binding out of a real container, and removing that argument reds
            // BOTH of its cases (measured: `Failed asserting that null is not
            // null`, and the endpoint answering `total: 0` after an event was
            // logged — which is exactly the pre-S269 production behaviour).
            //
            // ⚠ The `->parameter('auditRepo', …)` line below is NOT what makes
            // that work, and the test does NOT pin it — measured: deleting the
            // line on its own leaves both cases green, because PHP-DI resolves a
            // TYPE-HINTED factory-closure parameter by autowiring even though it
            // will not autowire an argument the closure never declares. It is
            // kept for explicitness and to match the sibling AuthManager binding
            // (whose `logger`/`dispatcher` parameters genuinely cannot be
            // inferred). Do not read it as the load-bearing part.
            AuditLogger::class => factory(static function (AuditLogRepository $auditRepo): AuditLogger {
                return new AuditLogger(LoggerFactory::get(LogChannels::AUDIT), $auditRepo);
            })->parameter('auditRepo', get(AuditLogRepository::class)),

            AuthManager::class => factory(static function (
                JwtHandler $jwt,
                AuditLogger $audit,
                StructuredLogger $logger,
                RateLimiterInterface $rateLimiter,
                ?EventDispatcherInterface $dispatcher,
                RateLimiterInterface $signupRateLimiter,
                TokenSessionRepository $tokenSessions,
                SignupWindow $signupWindow,
            ) use (
                $signupsEnabled,
                $legacyRefreshCutoff,
            ): AuthManager {
                // Dedicated 'txn' connection: AuthManager wraps login/register in
                // an explicit transaction (and now the first-admin election guard
                // insert), so isolate it from the cid<0 maintenance reapers on
                // 'mysql' that would otherwise trip 2014 / "already active
                // transaction" (see config/database.php). The SAME handle backs
                // the refresh-revocation registry: every statement on it is a
                // single-statement autocommit write/read, exactly like the
                // DbRateLimiter's use of 'mysql'.
                //
                // SH-051: the UserRepository is built ON THIS SAME $txn handle —
                // deliberately NOT the container's `UserRepository::class`
                // binding, which rides the 'mysql' pool. register() opens its
                // transaction on $txn and then writes the user row through the
                // repository; with the repo on 'mysql' the transaction wrapped
                // only the election guard, the INSERT auto-committed outside it,
                // and a rolled-back registration left an orphan non-admin user
                // (plus a released guard) behind — the docblock on
                // AuthManager::electFirstAdminAtomically and the class prose
                // here promised what the wiring did not deliver. Every read the
                // login path performs through this repository is a
                // single-statement autocommit on the txn facade, which is
                // exactly what the 'mysql' pool was doing for it.
                // tests/Unit/Auth/RegistrationTransactionWiringTest.php pins
                // handle identity; do not re-split them.
                //
                // Both limiter closures are pinned BY NAME: two parameters share
                // the RateLimiterInterface type, so type autowiring alone cannot
                // tell the login bucket from the signup bucket (the bare
                // interface alias resolves to LOGIN).
                $txn = ConnectionPool::getConnection('txn');

                return new AuthManager(
                    new UserRepository($txn),
                    $jwt,
                    $audit,
                    $logger,
                    $rateLimiter,
                    $dispatcher,
                    $txn,
                    $signupRateLimiter,
                    $signupsEnabled,
                    new RefreshTokenRevocationService($txn),
                    self::makeSignupsDisabledResolver(),
                    $tokenSessions,
                    // S-identity-015: the dated retirement cutoff travels from
                    // config/auth.php (env HUB_JWT_LEGACY_REFRESH_CUTOFF) to
                    // the refresh() guard — the named argument skips the
                    // passwordResets slot (the manager's lazy same-connection
                    // fallback is the documented production shape).
                    legacyRefreshCutoff: $legacyRefreshCutoff,
                    // S-hub-edge-35: the time-box on the open posture, read
                    // from the same parsed config the flag above came from.
                    // Positional after the named cutoff would be illegal, so
                    // it is named too — the constructor's final parameter.
                    signupWindow: $signupWindow,
                );
            })->parameter('logger', get('logger.' . LogChannels::AUTH))
                ->parameter('dispatcher', null)
                ->parameter('rateLimiter', get(RateLimitProfiles::LOGIN))
                ->parameter('signupRateLimiter', get(RateLimitProfiles::SIGNUP)),
        ]);
    }

    /**
     * Build the LIVE signup-gate resolver handed to {@see AuthManager}.
     *
     * This is the wiring that makes the `auth.signups_disabled` hub setting
     * genuinely live: the returned closure reads the EFFECTIVE value
     * ({@see HubSettingsRepository::getEffective()} — override row, else the
     * `config/auth.php` `signups_disabled` twin derived from
     * `HUB_SIGNUPS_ENABLED`) at register time, so an admin toggle applies to
     * the very next signup with no worker restart, and "no row yet" degrades
     * to exactly the boot-env behaviour the `$signupsEnabled` flag carries.
     *
     * Same construction rules as {@see makeTtlResolver()}: the repository is
     * built directly from the static {@see ConnectionPool} (never through
     * PHP-DI, to dodge the `entriesBeingResolved` coroutine race) and
     * memoised in the closure. Returns `null` — "no live answer" — when the
     * pool is not initialised (unit tests, CLI), leaving the caller on its
     * env-derived fallback; DB errors propagate and {@see
     * AuthManager::registrationsAreClosed()} catches them into the same
     * fallback.
     *
     * @return callable(): ?bool
     */
    private static function makeSignupsDisabledResolver(): callable
    {
        $repository = null;

        return static function () use (&$repository): ?bool {
            if (!$repository instanceof HubSettingsRepository) {
                // Not booted (unit tests, CLI smoke commands): there is no
                // store to consult, so the env-derived boot flag IS the
                // effective gate. Checked explicitly rather than caught,
                // because ConnectionPool::getConnection() on an uninitialised
                // pool emits warnings instead of throwing.
                if (ConnectionPool::getInstance() === null) {
                    return null;
                }
                $repository = new HubSettingsRepository(ConnectionPool::getConnection('mysql'));
            }

            /** @var mixed $value */
            $value = $repository->getEffective('auth.signups_disabled');

            return is_bool($value) ? $value : null;
        };
    }

    /**
     * Build the live-TTL resolver handed to {@see JwtHandler}.
     *
     * This is the wiring that makes the `auth.access_ttl` / `auth.refresh_ttl`
     * hub settings genuinely live: the returned closure reads the EFFECTIVE
     * value ({@see HubSettingsRepository::getEffective()} — override row, else
     * `config/auth.php` default) at token-mint time, so an admin edit applies
     * to the very next login with no worker restart.
     *
     * Deliberately does NOT resolve {@see HubSettingsRepository} out of the
     * PHP-DI container: first-time container resolution from inside a
     * coroutine can trip PHP-DI's `entriesBeingResolved` race. The repository
     * is a thin wrapper over a {@see Connection}, so it is built directly from
     * the static {@see ConnectionPool} and memoised in the closure instead.
     *
     * The memoised repository is shared *configuration* access, never
     * per-request state, so holding it in the closure is resident-memory-safe.
     * Every failure path (pool not initialised under PHPUnit, DB down, a
     * non-numeric override) degrades to the caller's boot-time fallback.
     *
     * @return callable(string, int): int
     */
    private static function makeTtlResolver(): callable
    {
        $repository = null;

        return static function (string $key, int $fallback) use (&$repository): int {
            if (!$repository instanceof HubSettingsRepository) {
                // Not booted (unit tests, CLI smoke commands): there is no
                // store to consult, so the config default IS the effective
                // value. Checked explicitly rather than caught, because
                // ConnectionPool::getConnection() on an uninitialised pool
                // emits warnings instead of throwing.
                if (ConnectionPool::getInstance() === null) {
                    return $fallback;
                }
                $repository = new HubSettingsRepository(ConnectionPool::getConnection('mysql'));
            }

            /** @var mixed $value */
            $value = $repository->getEffective($key);

            if (is_int($value)) {
                return $value;
            }

            return is_numeric($value) ? (int) $value : $fallback;
        };
    }

    /**
     * Pull the JWT secret from env first, then config.
     *
     * A value on the {@see self::PLACEHOLDER_JWT_SECRETS} denylist is refused
     * HERE too (R14-08), not just by the `start.php` pre-flight — every path
     * that builds the container (HTTP workers, the maintenance fork,
     * `bin/phlix` console commands) then hits the same wall before any token
     * is ever minted with a publicly-guessable key.
     *
     * When neither a `HUB_JWT_SECRET` env (≥32 bytes) nor a `secret` config
     * value (≥32 bytes) is present:
     *  - In production (the env is NOT dev/local and the dev-secret flag is
     *    not set) this THROWS {@see MissingJwtSecretException}, so the hub
     *    refuses to boot rather than silently minting a random per-process
     *    secret (which would invalidate tokens on restart and, with
     *    `workers > 1`, mint a different secret per worker → intermittent
     *    auth failures).
     *  - In development (env `dev`/`local`, or the explicit
     *    {@see self::DEV_SECRET_ENV_FLAG} truthy) it falls back to a random
     *    secret and logs a loud warning.
     *
     * @param array<string, mixed> $authConfig
     *
     * @throws MissingJwtSecretException When no secret is configured in a
     *                                   non-development environment.
     */
    private static function resolveSecret(array $authConfig): string
    {
        $env = getenv('HUB_JWT_SECRET');
        if (is_string($env) && strlen($env) >= self::MIN_SECRET_BYTES) {
            self::refusePlaceholder($env);
            return $env;
        }
        /**
         * @var mixed $configured
         * @psalm-suppress MixedAssignment
         */
        $configured = $authConfig['secret'] ?? null;
        if (is_string($configured) && strlen($configured) >= self::MIN_SECRET_BYTES) {
            self::refusePlaceholder($configured);
            return $configured;
        }

        if (!self::devFallbackAllowed()) {
            throw new MissingJwtSecretException(
                'No JWT secret configured: set the HUB_JWT_SECRET environment variable '
                . '(at least 32 bytes) or the auth.secret config value. The insecure '
                . 'random fallback is only available in development (APP_ENV/HUB_ENV '
                . 'dev|local, or ' . self::DEV_SECRET_ENV_FLAG . '=1).',
            );
        }

        self::warnDevFallback();
        return Ids::token(32);
    }

    /**
     * Pull the kid → secret rotation map (S-hub-identity-20) from env first
     * (`HUB_JWT_SECRETS`), then the `config/auth.php` 'secrets' twin; empty
     * when neither is configured, which keeps JwtHandler in its legacy
     * single-secret mode.
     *
     * Entry policy is STRICTER than the current-secret path by design: every
     * map value goes through {@see self::secretViolation()} with devMode
     * FALSE — empty, placeholder and < 32-byte values are all fatal here,
     * because unlike a missing current secret there is no fallback that could
     * redeem a bad entry (JwtHandler's own ctor would die on it anyway); a
     * refused kid is named in the message so an operator mid-rotation knows
     * exactly which line of the map to fix.
     *
     * @param array<string, mixed> $authConfig
     *
     * @return array<string, string> kid → secret, validated.
     *
     * @throws MissingJwtSecretException On a malformed entry or a refused
     *                                   kid/secret value.
     */
    private static function resolveKeyedSecrets(array $authConfig): array
    {
        $env = getenv('HUB_JWT_SECRETS');
        if (is_string($env) && trim($env) !== '') {
            return self::validateKeyedSecrets(self::parseKeyedSecretsEnv($env));
        }

        /**
         * @var mixed $configured
         * @psalm-suppress MixedAssignment
         */
        $configured = $authConfig['secrets'] ?? null;
        if (!is_array($configured)) {
            return [];
        }

        /** @var array<array-key, mixed> $map */
        $map = [];
        /** @psalm-suppress MixedAssignment entries are boundary-validated (string-or-refused) by validateKeyedSecrets() below */
        foreach ($configured as $kid => $secret) {
            // Numeric-string kids survive PHP array-key canonicalisation as
            // ints; hand them to the validator in their string form.
            $map[(string) $kid] = $secret;
        }

        return self::validateKeyedSecrets($map);
    }

    /**
     * `kid:secret` entries separated by commas and/or whitespace (the SAME
     * grammar config/auth.php documents at load); each entry splits on its
     * FIRST colon, so a secret may contain colons. A malformed entry is
     * fatal — never a silently-partial map.
     *
     * @return array<string, mixed> raw (unvalidated) kid → value pairs.
     *
     * @throws MissingJwtSecretException On a malformed entry.
     */
    private static function parseKeyedSecretsEnv(string $raw): array
    {
        $map = [];
        $entries = preg_split('/[,\s]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        if ($entries === false) {
            // Only an engine-level pattern failure can produce this; refuse
            // rather than hand back a silently-partial map.
            throw new MissingJwtSecretException('HUB_JWT_SECRETS could not be parsed (S-hub-identity-20).');
        }
        foreach ($entries as $entry) {
            $colon = strpos($entry, ':');
            $kid = $colon === false ? '' : substr($entry, 0, $colon);
            $secret = $colon === false ? '' : substr($entry, $colon + 1);
            if ($kid === '' || $secret === '') {
                throw new MissingJwtSecretException(
                    'HUB_JWT_SECRETS entry "' . $entry . '" is malformed; expected kid:secret (S-hub-identity-20).'
                );
            }
            $map[$kid] = $secret;
        }

        return $map;
    }

    /**
     * Validate a parsed kid → secret map: non-empty string kids, and every
     * value through the current-secret policy with devMode false (see
     * {@see self::resolveKeyedSecrets()} for why there is no dev
     * relaxation for entries).
     *
     * @param array<array-key, mixed> $map raw (unvalidated) kid → value pairs; keys may be
     *        canonicalised ints when the operator wrote a numeric-string kid.
     *
     * @return array<string, string> validated kid → secret.
     *
     * @throws MissingJwtSecretException naming the first refused kid.
     */
    private static function validateKeyedSecrets(array $map): array
    {
        $validated = [];
        foreach ($map as $kid => $secret) {
            $kid = (string) $kid;
            if ($kid === '' || trim($kid) === '') {
                throw new MissingJwtSecretException(
                    'HUB_JWT_SECRETS contains an entry with an empty kid (S-hub-identity-20).'
                );
            }
            if (!is_string($secret)) {
                throw new MissingJwtSecretException(
                    'HUB_JWT_SECRETS kid "' . $kid . '" must map to a string secret (S-hub-identity-20).'
                );
            }

            $violation = self::secretViolation($secret, false);
            if ($violation !== null) {
                throw new MissingJwtSecretException(
                    'HUB_JWT_SECRETS kid "' . $kid . '" is refused by the JWT secret policy: ' . $violation
                );
            }

            $validated[$kid] = $secret;
        }

        return $validated;
    }

    /**
     * Which kid (if any) stamps minted tokens: the map entry whose secret IS
     * the current signing secret, by strict value identity. `null` — kid-less
     * minting — is a legal transitional state (e.g. the map was seeded with
     * old keys only, before the current secret was labelled), never an error.
     *
     * @param array<array-key, string> $map validated kid → secret (numeric-string kids arrive
     *        canonicalised to int keys — the cast below restores their string form).
     */
    private static function currentKidFor(string $secret, array $map): ?string
    {
        $kid = array_search($secret, $map, true);

        return $kid === false ? null : (string) $kid;
    }

    /**
     * Hard-refuse a documented placeholder value (R14-08 tier that is fatal
     * in EVERY environment — dev boxes have the explicit random fallback
     * ({@see self::DEV_SECRET_ENV_FLAG}) and do not need a guessable key).
     *
     * @throws MissingJwtSecretException Always (by contract, on a hit).
     */
    private static function refusePlaceholder(string $value): void
    {
        if (in_array(strtolower(trim($value)), array_map('strtolower', self::PLACEHOLDER_JWT_SECRETS), true)) {
            throw new MissingJwtSecretException(
                'CRITICAL: HUB_JWT_SECRET is still a documented placeholder ("' . $value . '"). '
                . 'Refusing to mint tokens under a publicly-guessable signing key. '
                . 'Generate a real one with `openssl rand -hex 32` (64 chars) and re-export HUB_JWT_SECRET.',
            );
        }
    }

    /**
     * Pure JWT-secret policy (mirrors the phlix-server `secretViolation`
     * doctrine, R14-08): returns the fatal boot message for a bad secret, or
     * null when it is acceptable.
     *
     * Three tiers, in order:
     *   1. empty                     → fatal everywhere (unsigned/forgeable
     *                                  HS256 tokens);
     *   2. a documented placeholder  → fatal everywhere (publicly guessable,
     *                                  and ≥32 bytes long so the floor below
     *                                  would never catch it);
     *   3. shorter than
     *      {@see self::MIN_SECRET_BYTES} → fatal outside development. The dev
     *      relaxation covers ONLY the length floor — tiers 1 and 2 still
     *      refuse to boot a dev box, which has the explicit random fallback
     *      instead.
     *
     * Kept pure (no env reads, no exceptions) so the matrix is directly
     * unit-testable — {@see self::assertSecretConfigured()} can never run
     * under PHPUnit because its test-environment early-return exists
     * precisely so the suite boots without a real secret.
     *
     * @param string $value   The configured secret value.
     * @param bool   $devMode Whether the caller resolves to dev environment.
     *
     * @return string|null The RuntimeException message, or null when OK.
     */
    public static function secretViolation(string $value, bool $devMode = false): ?string
    {
        if ($value === '') {
            return 'CRITICAL: HUB_JWT_SECRET is set but empty. Refusing to start with an '
                . 'empty signing key — HS256 tokens would be forgeable. '
                . 'Set a high-entropy HUB_JWT_SECRET (e.g. `openssl rand -hex 32`) or unset it '
                . 'to reach the documented missing-secret path.';
        }

        if (in_array(strtolower(trim($value)), array_map('strtolower', self::PLACEHOLDER_JWT_SECRETS), true)) {
            return 'CRITICAL: HUB_JWT_SECRET is still a documented placeholder ("' . $value . '"). '
                . 'Refusing to start with a publicly-guessable signing key — every HS256 token '
                . 'it mints is forgeable by anyone who can read the README. '
                . 'Generate one with `openssl rand -hex 32` (64 chars) and re-export HUB_JWT_SECRET.';
        }

        if (!$devMode && strlen($value) < self::MIN_SECRET_BYTES) {
            return 'CRITICAL: HUB_JWT_SECRET is only ' . strlen($value) . ' bytes; at least '
                . self::MIN_SECRET_BYTES . ' are required outside development. '
                . 'A short HMAC key is offline-bruteforceable, forging every hub token. '
                . 'Generate one with `openssl rand -hex 32` (64 chars) and re-export HUB_JWT_SECRET.';
        }

        return null;
    }

    /**
     * Boot-time pre-flight (R14-08): called from `start.php` BEFORE the
     * container is built and before `Worker::runAll()` forks any worker, so a
     * misconfigured deployment dies once, loudly, on the console — instead of
     * per-worker inside each child's bootstrap (and instead of the old hole:
     * ANY ≥32-byte string, including the README's own placeholder, was
     * accepted silently).
     *
     * An UNSET secret deliberately passes here: the missing-secret verdict
     * belongs to {@see self::resolveSecret()} — production throws
     * {@see MissingJwtSecretException} at container build, dev/local falls
     * back to a random secret with a loud warning. Both paths continue to
     * work exactly as before; this seam only polices values that ARE set.
     *
     * Skipped in the test environment (PHPUnit constants defined or
     * `HUB_ENV`/`APP_ENV`/`PHLIX_ENV` === 'test') so the suite — which never
     * sets a real secret — is unaffected, mirroring the server doctrine.
     *
     * @param string|false|null $secret Override for the configured secret;
     *                                  defaults to `getenv('HUB_JWT_SECRET')`.
     *                                  `false`/`null` model an unset env var.
     *
     * @throws \RuntimeException When the secret violates
     *                           {@see self::secretViolation()}.
     */
    public static function assertSecretConfigured(string|false|null $secret = null): void
    {
        if (self::isTestEnvironment()) {
            return;
        }

        $raw = $secret ?? getenv('HUB_JWT_SECRET');
        if (!is_string($raw) || $raw === '') {
            return; // unset → resolveSecret owns the verdict (see docblock).
        }

        $violation = self::secretViolation($raw, self::devFallbackAllowed());
        if ($violation !== null) {
            throw new \RuntimeException($violation);
        }
    }

    /**
     * Running under PHPUnit? (test-env skip seam for
     * {@see self::assertSecretConfigured()}.)
     */
    private static function isTestEnvironment(): bool
    {
        foreach (['HUB_ENV', 'APP_ENV', 'PHLIX_ENV'] as $key) {
            if (getenv($key) === 'test') {
                return true;
            }
        }

        return defined('PHPUNIT_COMPOSER_INSTALL') || defined('__PHPUNIT_PHAR__');
    }

    /**
     * Is the insecure random dev-secret fallback permitted in this
     * environment? True only when the runtime env is `dev`/`local` or the
     * explicit {@see self::DEV_SECRET_ENV_FLAG} is truthy.
     */
    private static function devFallbackAllowed(): bool
    {
        if (self::isTruthyEnv(self::DEV_SECRET_ENV_FLAG)) {
            return true;
        }

        foreach (['APP_ENV', 'HUB_ENV'] as $key) {
            $value = getenv($key);
            if (is_string($value)) {
                $normalized = strtolower(trim($value));
                if ($normalized === 'dev' || $normalized === 'development' || $normalized === 'local') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Truthy-env test for boolean-ish flags ("1"/"true"/"yes"/"on").
     *
     * HUB-ENVBOOL: delegates to the estate bool law ({@see EnvConfig::bool})
     * — answer-identical to the former copy for EVERY input (same words, same
     * trim/case-fold, unset/empty/junk all false), with one addition: junk
     * now emits the reader's one-line warning. This gate admits an insecure
     * dev-only fallback, so the FALSE-leaning default is the fail-closed
     * direction and stays exactly as ratified.
     */
    private static function isTruthyEnv(string $key): bool
    {
        return EnvConfig::bool($key);
    }

    /**
     * Emit the loud warning for the dev-only random-secret fallback through
     * the test seam (default: AUTH-channel structured logger).
     */
    private static function warnDevFallback(): void
    {
        $message = 'HUB_JWT_SECRET is not set; using an insecure random per-process JWT '
            . 'secret. This is for development only — tokens will not survive a restart '
            . 'and will break across multiple workers. Set HUB_JWT_SECRET in production.';

        if (self::$devFallbackWarner !== null) {
            (self::$devFallbackWarner)($message);
            return;
        }

        LoggerFactory::get(LogChannels::AUTH)->warning($message);
    }

    /**
     * Load `config/auth.php` if it's referenced in the app config; else
     * return a defaults stub.
     *
     * @param array<string, mixed> $appConfig
     *
     * @return array<string, mixed>
     */
    private static function resolveAuthConfig(array $appConfig): array
    {
        /**
         * @var mixed $path
         * @psalm-suppress MixedAssignment
         */
        $path = $appConfig['auth_config_path'] ?? null;
        if (is_string($path) && is_file($path)) {
            /**
             * @psalm-suppress UnresolvableInclude
             * @var mixed $loaded
             */
            $loaded = include $path;
            if (is_array($loaded)) {
                $out = [];
                /**
                 * @var mixed $v
                 * @psalm-suppress MixedAssignment
                 */
                foreach ($loaded as $k => $v) {
                    if (is_string($k)) {
                        $out[$k] = $v;
                    }
                }
                return $out;
            }
        }
        return [];
    }

    /**
     * @param array<string, mixed> $config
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
     * @param array<string, mixed> $config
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
}
