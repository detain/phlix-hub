<?php

declare(strict_types=1);

use Phlix\Hub\Common\Env\EnvConfig;

// Config files load EnvConfig by path, not through the composer autoloader:
// estate doctrine keeps a config file loadable without class autoload
// (tests/Unit/Config/DatabaseConfigTest proves it with `env -i` children).
// require_once dedupes against the PSR-4 loader on the long-running path.
require_once __DIR__ . '/../src/Common/Env/EnvConfig.php';

/**
 * Hub auth configuration. Override via env vars in production.
 *
 * Required env:
 *   HUB_JWT_SECRET — ≥32-byte secret. The provider falls back to a
 *                    process-local random secret in dev when missing,
 *                    but production deployments MUST set this.
 *
 * Optional env:
 *   HUB_JWT_SECRETS      — kid → secret map enabling ZERO-DOWNTIME HS256
 *                          rotation (S-hub-identity-20): comma-or-space
 *                          separated `kid:secret` entries (the secret may
 *                          contain further colons; each secret must clear
 *                          the same ≥32-byte floor as HUB_JWT_SECRET).
 *                          HUB_JWT_SECRET stays the CURRENT signing secret,
 *                          and its map entry is the kid stamped on minted
 *                          tokens; old kids verify until removed from the
 *                          map — retire a key only after the refresh-TTL
 *                          horizon has passed for every pre-rotation grant.
 *                          Unset/empty keeps single-secret operation,
 *                          byte-identical to the pre-rotation shape.
 *   HUB_JWT_ACCESS_TTL   — access token TTL in seconds (default 3600).
 *   HUB_JWT_REFRESH_TTL  — refresh token TTL in seconds (default 604800).
 *   HUB_JWT_LEGACY_REFRESH_CUTOFF — wall-clock unix instant retiring the
 *                          legacy silent-accept refresh arms
 *                          (S-identity-015, hub-identity-017/018): past it,
 *                          a refresh token carrying neither `jti` nor `sid`
 *                          is refused instead of skipping the revocation
 *                          registry / minting an untracked family. Default
 *                          1811808000 (2027-06-01T00:00:00Z) — later than
 *                          one full refresh-TTL after BOTH claims entered
 *                          the mint (`jti` on every hub mint since the
 *                          auth MVP 9d242e5e, 2026-05-17 — migration 047
 *                          2026-09-28 shipped the revocation registry,
 *                          not the stamp — `sid` at 055, 2026-11-10), so
 *                          every pre-claim credential has expired
 *                          naturally before the retirement
 *                          executes anyone; same horizon law the key-
 *                          rotation note above already cites.
 *   HUB_SIGNUPS_ENABLED  — "false"/"0"/"no"/"off" closes self-service
 *                          registration (auth audit fix 3); default true.
 *                          When false, POST /api/v1/auth/{register,signup}
 *                          answers 403 auth.signups_disabled BEFORE any
 *                          hashing work.
 *                          The true default is a deliberate open-by-default
 *                          posture: a fresh hub must let the first operator
 *                          account through /signup (it is auto-promoted to
 *                          admin). install.sh emits the key explicitly in the
 *                          generated env file and its post-install banner
 *                          tells the operator to set it to false once that
 *                          account exists; the admin settings row
 *                          (auth.signups_disabled) is the live override that
 *                          needs no restart.
 *
 * @package Phlix\Hub
 */

/*
 * ⚠️  KEY NAMES ARE LOAD-BEARING.
 *
 * `access_ttl` / `refresh_ttl` are read verbatim by
 * {@see \Phlix\Hub\Common\Container\Providers\AuthServicesProvider::register()}
 * (src/Common/Container/Providers/AuthServicesProvider.php). That reader
 * silently falls back to its own hardcoded literals when the key is missing,
 * so renaming a key here does NOT fail loudly — it disables the matching
 * `HUB_JWT_*_TTL` env var in production. (That is exactly what happened when
 * these were briefly renamed to `access_token_ttl` / `refresh_token_ttl`.)
 *
 * The hub-settings allow-list key is the DOTTED CONFIG PATH
 * (`auth.access_ttl` / `auth.refresh_ttl` / `auth.signups_disabled`) — see
 * {@see \Phlix\Hub\Hub\HubSettingsRepository::ALLOWED_KEYS}. If a settings key
 * ever looks "orphaned", fix the ALLOW-LIST, never this file.
 */
// S-hub-edge-34 (phlix-hub-edge-043): open signups are FIRST-BOOT UX, not a
// steady state — the header above says how to close them (env deny-list, or
// the live auth.signups_disabled settings row), and docs/operator-hardening.md
// is the full operator checklist binding that choice into the rest of the
// posture (binds, TLS mandates, JWT secret). While this default still reads
// true, boot says so out loud in the consolidated [phlix-hub] BOOT-POSTURE
// line (src/Runtime/BootPosture.php — advisory only).
// HUB-2.1 (bug #5, fail-open): this read was `getenv(...) ?: 'true'` — and
// `?:` treats the STRING "0" as falsy, so an explicit HUB_SIGNUPS_ENABLED=0
// evaluated to 'true' and left self-service registration OPEN, exactly the
// opposite of the documented deny-list in the header above. EnvConfig::text
// lets "0" survive to the deny-list; trim/lower-case semantics are unchanged.
$signupsEnabled = !in_array(
    strtolower(trim(EnvConfig::text('HUB_SIGNUPS_ENABLED', 'true'))),
    ['0', 'false', 'no', 'off'],
    true,
);

/*
 * HUB_JWT_SECRETS grammar (S-hub-identity-20): `kid:secret` entries,
 * separated by commas and/or whitespace; each entry splits on its FIRST
 * colon, so a secret may itself contain colons. A malformed entry throws at
 * config LOAD — an operator mid-rotation gets a loud refusal, never a
 * silently-partial map (a dropped old kid revokes live credentials exactly
 * like a retired one, so guessing is unsafe). The ≥32-byte secret floor and
 * placeholder refusals stay the provider's/JwtHandler's boundary check
 * (single grammar for every HS256 secret, legacy or keyed).
 */
$jwtSecretsRaw = EnvConfig::nullableText('HUB_JWT_SECRETS');
$jwtKeyedSecrets = [];
if ($jwtSecretsRaw !== null) {
    $jwtEntries = preg_split('/[,\s]+/', trim($jwtSecretsRaw), -1, PREG_SPLIT_NO_EMPTY);
    if ($jwtEntries === false) {
        // Engine-level split failure must not degrade into a silently-empty
        // map — the whole point of the grammar check is loud refusal.
        throw new InvalidArgumentException('HUB_JWT_SECRETS could not be parsed (S-hub-identity-20).');
    }
    foreach ($jwtEntries as $entry) {
        $colon = strpos($entry, ':');
        $kid = $colon === false ? '' : substr($entry, 0, $colon);
        $secret = $colon === false ? '' : substr($entry, $colon + 1);
        if ($kid === '' || $secret === '') {
            throw new InvalidArgumentException(
                'HUB_JWT_SECRETS entry "' . $entry . '" is malformed; expected kid:secret (S-hub-identity-20).'
            );
        }
        $jwtKeyedSecrets[$kid] = $secret;
    }
}

return [
    // nullableText: unset/empty → null (the provider's dev-fallback gate
    // reads the absence); an explicit HUB_JWT_SECRET=0 now arrives verbatim
    // and is refused by resolveSecret()'s ≥32-byte gate — the same refusal
    // path null takes, but the config no longer pretends it is unset.
    'secret'      => EnvConfig::nullableText('HUB_JWT_SECRET'),
    // kid → secret verification map for zero-downtime rotation
    // (S-hub-identity-20; see the header above for the HUB_JWT_SECRETS
    // grammar). Empty array = legacy single-secret operation.
    // Load-bearing: AuthServicesProvider::resolveKeyedSecrets() reads this
    // key verbatim after its own env limb — a rename here silently disables
    // config-file-delivered rotation maps (the file grammar above still
    // applies when the env var is set).
    'secrets'     => $jwtKeyedSecrets,
    'issuer'      => 'phlix-hub',
    'audience'    => 'hub',
    // integer(): the `?:` arms here swallowed explicit 0 TTLs into the
    // defaults (HUB-2.1); 0 now forwards — a dial the operator set.
    'access_ttl'  => EnvConfig::integer('HUB_JWT_ACCESS_TTL', 3600),
    'refresh_ttl' => EnvConfig::integer('HUB_JWT_REFRESH_TTL', 604800),
    // Dated retirement of the legacy silent-accept refresh arms
    // (S-identity-015, hub-identity-017/018): wall-clock unix instant past
    // which a refresh token carrying neither `jti` nor `sid` is refused.
    // Load-bearing name, same caveat as the TTL keys above:
    // AuthServicesProvider::register() reads this verbatim and its intOr
    // falls back to the AuthManager constant when absent — a rename here
    // silently pins the default, never fails loudly. The default literal is
    // AuthManager::LEGACY_REFRESH_CUTOFF_DEFAULT (2027-06-01T00:00:00Z);
    // LegacyRefreshCutoffTest::
    // testConfigSuppliesTheCutoffKeyMatchingTheManagerDefault convicts any
    // drift between the two.
    'legacy_refresh_cutoff' => EnvConfig::integer('HUB_JWT_LEGACY_REFRESH_CUTOFF', 1811808000),
    // Load-bearing for the same reason as the TTL keys above:
    // AuthServicesProvider reads this key verbatim and defaults to TRUE when
    // absent — a rename here silently disables HUB_SIGNUPS_ENABLED.
    'signups_enabled' => $signupsEnabled,
    // DOTTED-TWIN of `auth.signups_disabled` in
    // {@see \Phlix\Hub\Hub\HubSettingsRepository::ALLOWED_KEYS}: getDefault()
    // resolves this key, and HubSettingsAllowListTest rule 4 goes RED (loudly,
    // in CI) if the key is ever removed or renamed. Live consumer: the signup
    // gate consults the settings row through the resolver installed by
    // AuthServicesProvider and falls back to the env-derived value carried
    // here, so `signups_disabled` is always exactly `!signups_enabled` at
    // config level — the DB override row is the only thing that can diverge.
    'signups_disabled' => !$signupsEnabled,
    // The auth.cookie.* twins admitted to
    // {@see \Phlix\Hub\Hub\HubSettingsRepository::ALLOWED_KEYS} (rule 4:
    // getDefault() must resolve both to non-null booleans). These are the
    // shipped fallbacks the settings rows override; every live read goes
    // through CookiePolicy's resolvers.
    'cookie' => [
        // Fail-OPEN master switch: CookiePolicy::cookieModeEnabled() treats
        // anything other than an explicit false as enabled, so the shipped
        // default is true — mirroring the resolver's boot default literal.
        'enabled' => true,
        // Fail-CLOSED insecure opt-in. The HUB_COOKIE_INSECURE env limb is
        // deliberately NOT mirrored here: CookiePolicy::insecureOverride()
        // keeps its strict exact-'1'/'true' accept-set (ratified-security,
        // HUB-ENVBOOL census row) — deriving this from the env via
        // EnvConfig would widen a security knob's grammar.
        'insecure' => false,
    ],
];
