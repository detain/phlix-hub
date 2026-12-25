<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Shared\Settings\SettingsCodec;
use Workerman\MySQL\Connection;
use Phlix\Shared\Database\RowMap;

/**
 * Hub-wide settings store (Step H.5a).
 *
 * Persists hub-admin-editable *overrides* on top of the read-only
 * `config/*.php` files. The runtime contract is identical to the server
 * {@see \Phlix\Admin\SettingsRepository}:
 *
 *   - **default**  — the value baked into `config/<file>.php` (boot-time).
 *   - **override** — a row in the `hub_settings` table written via the
 *     hub admin settings API (H.5b).
 *   - **effective** — the override when present, else the default.
 *
 * Keys are *dotted*: the first segment names the config file and the
 * remaining segments walk into the array it returns. For example
 * `server.enrollment_ttl` resolves the `enrollment_ttl` key of
 * `config/server.php`.
 *
 * Storage notes:
 *   - `setting_value` is always stored as text; `value_type`
 *     (string|int|bool|float|json) records how to decode it back into a
 *     PHP value. The codec is the shared kernel (v0.57 leg M-32):
 *     {@see SettingsCodec::encode()} / {@see SettingsCodec::decode()}; the
 *     kernel docblocks carry the strict-throw encode posture this repo
 *     wrote (an unencodable value never persists) and the HUB-ENVBOOL
 *     persisted-format decode law (a storage round-trip, not an env read).
 *   - Upserts use `INSERT ... ON DUPLICATE KEY UPDATE` against the
 *     `uq_hub_settings_key` unique index, mirroring the server
 *     {@see \Phlix\Admin\SettingsRepository} pattern.
 *
 * Database access is exclusively through the async
 * {@see \Workerman\MySQL\Connection} client with parameterised queries in
 * the named `:param` dialect (positional `?` lists break the vendored
 * bindMore()/bindParam path) — never PDO/mysqli, never string-interpolated
 * SQL — per the hub runtime rules.
 *
 * @package Phlix\Hub\Hub
 * @since   H.5a (Hub settings store infrastructure)
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class HubSettingsRepository
{
    /**
     * Allowed setting keys and their value types.
     *
     * Maps dotted setting keys to their serialisable type. The key IS the
     * dotted path into `config/<file>.php` — `auth.access_ttl` resolves
     * `config/auth.php`'s `access_ttl`. The controller (H.5b) validates
     * incoming keys against this list; the repository itself does not enforce
     * it (keeps it simple and aligned with the server SettingsRepository
     * pattern).
     *
     * ## Admission rules — read before adding a key
     *
     * 1. **A real runtime consumer must read the EFFECTIVE value.** Not the
     *    config default — the effective value, via {@see getEffective()}. Cite
     *    the consumer by name — `File::method()` plus its path, not a raw line
     *    number: this block's own `file:line` cites drifted (review
     *    hub__ipd / hub__docmaint) while name anchors stay greppable. A key
     *    with no such consumer is a toggle that does nothing and must NOT be
     *    listed.
     *    Adding a fresh `config/*.php` entry so the key "resolves" does not
     *    count: that only makes it read `null` instead of nothing.
     * 2. **Never rename a config key to make an allow-list key resolve.** The
     *    dotted key here is the thing that is wrong; fix it here. Renaming
     *    `config/auth.php`'s `access_ttl` → `access_token_ttl` silently
     *    disabled `HUB_JWT_ACCESS_TTL` in production once already.
     * 3. **Do not expose boot-bound infrastructure or secrets.** Deliberately
     *    excluded, and NOT to be re-added: `secret` (HUB_JWT_SECRET),
     *    `relay_tls_cert` / `relay_tls_key`, the Sonarr/Radarr `api_key`s,
     *    `hub_base_url` / `public_domain` / `domain` (baked into enrollment
     *    JWTs and the JWKS URL — editing them breaks the enrolled estate),
     *    `tls_enabled` and `subdomain_auto_claim` (ACME/TLS provisioning; a
     *    lockout foot-gun), and `host` / `port` / `workers`.
     * 4. **`getDefault()` must not return `null`** for any listed key — see
     *    `tests/Unit/Hub/HubSettingsAllowListTest.php`, which asserts exactly
     *    this against the real `config/` directory.
     *
     * @var array<string, string>
     */
    public const array ALLOWED_KEYS = [
        // config/server.php
        // LIVE: EnrollmentJwtService::createEnrollmentJwt() reads the effective
        // value per mint — src/Hub/EnrollmentJwtService.php.
        'server.enrollment_ttl' => 'int',
        // config/auth.php
        // LIVE: JwtHandler::getAccessTtl()/getRefreshTtl()
        // (src/Auth/JwtHandler.php) resolve the effective value per token
        // mint through the resolver AuthServicesProvider::makeTtlResolver()
        // wires into the JwtHandler definition
        // (src/Common/Container/Providers/AuthServicesProvider.php).
        'auth.access_ttl'  => 'int',
        'auth.refresh_ttl' => 'int',
        // config/auth.php ('signups_disabled' twin of 'signups_enabled').
        // LIVE: AuthManager::registrationsAreClosed() (src/Auth/AuthManager.
        // php — consulted by AuthManager::register()) checks the effective
        // value per signup through the resolver
        // AuthServicesProvider::makeSignupsDisabledResolver() wires into the
        // AuthManager definition (src/Common/Container/Providers/
        // AuthServicesProvider.php). Degrades to the boot-time
        // HUB_SIGNUPS_ENABLED flag when no row / no pool / settings read
        // fails.
        'auth.signups_disabled' => 'bool',
        // config/auth.php ('cookie' section twins).
        // LIVE: CookiePolicy::cookieModeEnabled() (src/Hub/CookiePolicy.php)
        // reads the effective master switch per cookie decision through the
        // HubSettingsResolvers::bool() default resolver — fail-OPEN (an
        // absent row or store outage reads ENABLED, the AuthController
        // issuance gates never strand a working browser login).
        'auth.cookie.enabled' => 'bool',
        // LIVE: CookiePolicy::insecureOverride() (src/Hub/CookiePolicy.php)
        // consults the strict HUB_COOKIE_INSECURE env limb first, then this
        // stored twin fail-CLOSED; the pair drives the Secure attribute and
        // the scheme-gate bypass (and the production-misconfig warning).
        // Admitted in lockstep with the shared schema pair (S-shared-08);
        // the env limb deliberately stays inside CookiePolicy — its strict
        // exact-'1'/'true' accept-set is ratified-security (HUB-ENVBOOL).
        'auth.cookie.insecure' => 'bool',

        // ---- Phase-6 settings program (W5, 2026-10-03) -------------------
        // Consumer citations below name the file that reads the EFFECTIVE
        // value per use via a HubSettingsResolvers closure wired at the
        // class's construction site; all degrade to the wire-time boot
        // default on outage (src/Hub/HubSettingsResolvers.php contract).

        // config/hub.php
        // LIVE: MaintenanceGate::enabled() live-reads (1s memo) at the HTTP
        // dispatch choke — src/Application.php (MaintenanceMiddleware wiring
        // note: gate is consulted pre-dispatch in the HTTP onMessage path).
        'hub.maintenance_mode' => 'bool',
        // config/federation.php
        // LIVE: FederationController mutators (409 provider.not_configured), FederationFrameHandler inbound
        // dispatch, FederationPeerManager outbound dial — src/Federation/.
        'federation.enabled' => 'bool',
        // config/requests.php
        // LIVE: RequestManager::createRequest() post-insert best-effort
        // approve — src/Requests/RequestManager.php.
        'requests.auto_approve' => 'bool',
        // config/invite.php
        // LIVE: InviteLinkController::handleCreate() when the body omits
        // `expires_in` — src/Http/Controllers/InviteLinkController.php.
        'invite.default_expiry_seconds' => 'int',

        // config/server.php (flat quota keys)
        // LIVE: ClaimRequestHandler::handleClaimCode() pre-INSERT per-user
        // count — src/Hub/ClaimRequestHandler.php.
        'server.max_servers_per_user' => 'int',
        // LIVE: LibrarySharingHandler::shareLibrary() INSERT-branch distinct
        // collaborator count — src/Hub/LibrarySharingHandler.php.
        'server.max_users_per_server' => 'int',

        // config/server.php 'metrics' section.
        // BOOT per worker: MetricsServicesProvider collector factory closure
        // live-reads at first per-worker resolve (HTTP workers arm the flush
        // timer in onWorkerStart) — src/Common/Container/Providers/
        // MetricsServicesProvider.php. Changing via the API applies to NEW
        // workers (graceful restart picks it up); restart:true in meta.
        'server.metrics.enabled' => 'bool',
        // LIVE: MetricsFlushService::prune() re-reads per prune tick (count=1
        // relay worker timer) — src/Stats/Metrics/MetricsFlushService.php.
        'server.metrics.retention_days' => 'int',

        // config/server.php 'relay' section.
        // LIVE: TunnelManager displacement sites call the resolver at
        // beginDrain time — src/Relay/TunnelManager.php.
        'server.relay.reconnect_drain_grace_seconds' => 'float',

        // config/server.php 'rate_limit' section (sparse-json override blob:
        // only listed surface keys override; unknown keys are ignored by the
        // merge, not merged).
        // BOOT per worker: CommonServicesProvider limiter factory closures
        // merge the effective blob over the static section at first per-worker
        // resolve — src/Common/Container/Providers/CommonServicesProvider.php;
        // restart:true in meta (limiter instances are per-worker singletons).
        'server.rate_limit' => 'json',

        // config/server.php 'arr' section. api_keys are NOT exposed — see
        // DENIED_KEYS (secret rule 3). url/enabled only.
        // The two url keys are admission-validated, not free strings: every
        // write goes through the ARR_URL_SETTING_KEYS policy in set()
        // (scheme + structure only; loopback/RFC1918 stay admitted — see
        // {@see arrUrlAdmissionError()} for which arm landed and why).
        // LIVE: RequestManager approve paths rebuild the ArrClientFactory
        // config per call through the arrConfigResolver —
        // src/Requests/RequestManager.php (wired in HubServicesProvider).
        'server.arr.sonarr.enabled' => 'bool',
        'server.arr.sonarr.url'     => 'string',
        'server.arr.radarr.enabled' => 'bool',
        'server.arr.radarr.url'     => 'string',
    ];

    /**
     * Config paths that must NEVER be added to {@see ALLOWED_KEYS}.
     *
     * Secrets and boot-bound infrastructure whose values are baked into
     * already-issued enrollment JWTs, or that would lock an operator out of
     * their own hub if edited from the web UI. Asserted by
     * `tests/Unit/Hub/HubSettingsAllowListTest.php` so a future "just expose
     * one more knob" change cannot quietly reintroduce them.
     *
     * @var list<string>
     */
    public const array DENIED_KEYS = [
        'auth.secret',
        'server.hub_base_url',
        'server.public_domain',
        'server.domain',
        'server.tls_enabled',
        'server.subdomain_auto_claim',
        'server.relay_tls_cert',
        'server.relay_tls_key',
        'server.host',
        'server.port',
        'server.workers',
        'server.arr.sonarr.api_key',
        'server.arr.radarr.api_key',
    ];

    /**
     * Allow-listed keys whose value is a base URL and is therefore subject to
     * the {@see arrUrlAdmissionError()} policy enforced inside {@see set()}.
     *
     * Exact key match only — the neighbouring `*.enabled` booleans are NOT
     * URL-validated. Adding a new URL-typed key means adding it here so it
     * cannot join {@see ALLOWED_KEYS} as an unvalidated plain string.
     *
     * @var list<string>
     */
    public const array ARR_URL_SETTING_KEYS = [
        'server.arr.sonarr.url',
        'server.arr.radarr.url',
    ];

    /**
     * Schemes admitted for every key in {@see ARR_URL_SETTING_KEYS}.
     *
     * Deliberately a constant (not an inline list) so the rejection prose,
     * the tests, and any future tightening cite one source. `https` is the
     * posture the finding pushes toward; `http` remains admitted because
     * the boot defaults in `config/server.php` are plaintext loopback arr
     * endpoints — rejecting it would strand every existing hub.
     *
     * @var list<string>
     */
    public const array ARR_URL_ALLOWED_SCHEMES = ['http', 'https'];

    /**
     * Admission policy for the *arr base-URL settings (finding
     * phlix-hub-edge-044): an admin-writable arr URL previously flowed as a
     * plain string into ArrClientFactory, so a crafted value (e.g.
     * `file:///…`, or a bare host redirect bait) steered hub-origin requests.
     *
     * ## Which arm landed (recorded per the finding's own request)
     *
     * The SCHEME + STRUCTURAL leg landed. A value is admitted iff it is a
     * string that parses as a URL with a scheme in
     * {@see ARR_URL_ALLOWED_SCHEMES} (compared case-insensitively), a
     * non-empty host, no userinfo, no fragment, no surrounding whitespace, no
     * whitespace/control bytes anywhere in the value, and — when a port is
     * given — a port in 1..65535. The host itself is then trusted VERBATIM:
     * loopback, link-local, and RFC1918 addresses are deliberately NOT rejected.
     *
     * Why the host-allowlist / RFC1918-blocking arm did NOT land: admin-
     * intended-local is the PRIMARY deployment shape, not an accident to
     * police — `config/server.php`'s own boot defaults are
     * `http://localhost:8989` / `http://localhost:7878`, and the arr stack
     * normally runs on the hub host or its private LAN. A blocklist there
     * would reject every intended value while the write path is already
     * admin-gated (AuthMiddleware + AdminMiddleware on both
     * `/api/v1/me/hub-settings` and the `/api/v1/admin/settings` mirror —
     * see `registerAdminSettingsRoutes()` in src/Application.php). The
     * residual the list would have mitigated (a compromised admin token
     * steering hub-origin requests) is mitigated at the gate and at
     * key-granting, not at the URL grammar. A future tightening extends
     * this function; callers do not change.
     *
     * Scope honesty: the law guards every write through {@see set()} — the
     * PUT admission path and direct writers alike. Rows planted by raw SQL
     * bypass the store-level law (no store can police a writer that skips
     * it; the read-path backstop is deliberately NOT added here — the
     * vendor-side transport posture is out of the finding's group, and a
     * read clamp would silently rewrite operator data).
     *
     * @param string $key   The setting key under admission.
     * @param mixed  $value The proposed value.
     *
     * @return null|string `null` when the value may be admitted; otherwise a
     *                     human-readable rejection carrying a machine code
     *                     (`arr_url_scheme_not_allowed` or `arr_url_invalid`)
     *                     and naming the governing constants.
     */
    public static function arrUrlAdmissionError(string $key, mixed $value): ?string
    {
        if (!is_string($value)) {
            return sprintf(
                '[arr_url_invalid] %s rejected: an arr base URL must be a string, got %s'
                . ' (keys in ARR_URL_SETTING_KEYS are admission-validated).',
                $key,
                gettype($value),
            );
        }

        if ($value === '' || $value !== trim($value)) {
            return sprintf(
                '[arr_url_invalid] %s rejected: value must be a non-empty URL without'
                . ' surrounding whitespace (governed by ARR_URL_SETTING_KEYS /'
                . ' ARR_URL_ALLOWED_SCHEMES).',
                $key,
            );
        }

        // RFC 3986 admits no raw whitespace or control byte in any component,
        // yet parse_url() folds such bytes into the host instead of refusing
        // (verified: "http://ho\r\nst:8989" parses "cleanly"), so an embedded
        // byte would persist verbatim and fail opaquely at the vendored
        // transport — reject it loudly at admission. Byte-class scan without
        // the /u modifier: control bytes must convict even in non-UTF-8 input.
        if (preg_match('/[\s\x00-\x1F\x7F]/', $value) === 1) {
            return sprintf(
                '[arr_url_invalid] %s rejected: a URL may contain no whitespace or'
                . ' control bytes anywhere in the value (governed by'
                . ' ARR_URL_SETTING_KEYS / ARR_URL_ALLOWED_SCHEMES).',
                $key,
            );
        }

        $parts = parse_url($value);
        if ($parts === false) {
            return sprintf(
                '[arr_url_invalid] %s rejected: value does not parse as a URL (governed by'
                . ' ARR_URL_SETTING_KEYS / ARR_URL_ALLOWED_SCHEMES).',
                $key,
            );
        }

        if (!isset($parts['scheme'])) {
            return sprintf(
                '[arr_url_scheme_not_allowed] %s rejected: missing scheme — a bare'
                . ' "host:port" is not a URL; ARR_URL_ALLOWED_SCHEMES admits only'
                . ' http and https.',
                $key,
            );
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, self::ARR_URL_ALLOWED_SCHEMES, true)) {
            return sprintf(
                '[arr_url_scheme_not_allowed] %s rejected: scheme "%s" is not admitted;'
                . ' ARR_URL_ALLOWED_SCHEMES = http, https only.',
                $key,
                $scheme,
            );
        }

        $host = $parts['host'] ?? '';
        if ($host === '') {
            return sprintf(
                '[arr_url_invalid] %s rejected: URL must carry a non-empty host (schemes in'
                . ' ARR_URL_ALLOWED_SCHEMES address a server).',
                $key,
            );
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return sprintf(
                '[arr_url_invalid] %s rejected: userinfo in a base URL is not admitted;'
                . ' arr credentials live in the api_key setting'
                . ' (ARR_URL_SETTING_KEYS admits scheme/host/port/path only).',
                $key,
            );
        }

        if (isset($parts['fragment'])) {
            return sprintf(
                '[arr_url_invalid] %s rejected: a fragment is meaningless on a base URL'
                . ' (ARR_URL_SETTING_KEYS admission).',
                $key,
            );
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return sprintf(
                '[arr_url_invalid] %s rejected: port must be in 1..65535'
                . ' (ARR_URL_SETTING_KEYS admission).',
                $key,
            );
        }

        return null;
    }

    /** @var Connection Async MySQL connection used for all queries. */
    private Connection $db;

    /** @var string Absolute or relative directory holding `config/*.php`. */
    private string $configDir;

    /**
     * In-process cache of decoded config files, keyed by file segment.
     * Bounded by the (small, fixed) number of config files referenced by
     * the allow-list, so it is not an unbounded resident-memory leak.
     * Shared-default config (not request data), so caching on the
     * instance is safe — the repository is request-scoped via the
     * container.
     *
     * @var array<string, array<array-key, mixed>|null>
     */
    private array $configCache = [];

    /**
     * @param Connection  $db        Workerman MySQL connection.
     * @param string|null $configDir Directory containing `config/*.php`.
     *                               Defaults to `config` relative to the
     *                               project root. Injectable so tests can
     *                               point at fixtures.
     *
     * @since H.5a
     */
    public function __construct(Connection $db, ?string $configDir = null)
    {
        $this->db = $db;
        $this->configDir = $configDir ?? dirname(__DIR__, 2) . '/config';
    }

    /**
     * Read the raw override row for a single key.
     *
     * @param string $key Dotted setting key.
     *
     * @return array{value: mixed, value_type: string}|null Decoded override
     *         and its declared type, or null when no override exists.
     *
     * @since H.5a
     */
    public function getOverride(string $key): ?array
    {
        // Named :param dialect (finding phlix-hub-tunnel-005, hub-wide per
        // AGENTS.md): the vendored bindMore()/bindParam path cannot carry a
        // positional '?' list — it binds int keys that PDO rejects.
        $rows = $this->db->query(
            'SELECT setting_value, value_type FROM hub_settings WHERE setting_key = :setting_key',
            ['setting_key' => $key],
        );

        if (!is_array($rows) || $rows === []) {
            return null;
        }

        $row = $rows[0];
        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $type = RowMap::str($row, 'value_type', 'string');
        $raw  = RowMap::str($row, 'setting_value', '');

        return [
            'value'      => SettingsCodec::decode($raw, $type),
            'value_type' => $type,
        ];
    }

    /**
     * Read every override currently stored, keyed by setting key.
     *
     * @return array<string, mixed> Map of setting_key → decoded override.
     *
     * @since H.5a
     */
    public function getAllOverrides(): array
    {
        $rows = $this->db->query(
            'SELECT setting_key, setting_value, value_type FROM hub_settings',
        );

        /** @var array<string, mixed> $out */
        $out = [];
        if (!is_array($rows)) {
            return $out;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            /** @var array<string, mixed> $row */
            $settingKey = RowMap::nullableStr($row, 'setting_key');
            if ($settingKey === null) {
                continue;
            }
            $type = RowMap::str($row, 'value_type', 'string');
            $raw  = RowMap::str($row, 'setting_value', '');
            /** @psalm-suppress MixedAssignment */
            $out[$settingKey] = SettingsCodec::decode($raw, $type);
        }

        return $out;
    }

    /**
     * Persist (insert or update) an override.
     *
     * The caller is responsible for validating that `$key` is allowed and
     * that `$value` matches `$valueType` (the admin controller does this
     * against its typed allow-list). Beyond that, this method enforces the
     * key-scoped admission laws it owns — currently the *arr base-URL
     * policy for keys in {@see ARR_URL_SETTING_KEYS}: an invalid proposal
     * throws BEFORE any encode or query, so no writer (PUT path, console
     * command, or future caller) can persist one. Fail-loud at the store
     * choke is deliberate: the PUT controller does not catch it, so a bad
     * url surfaces as a loud 500 + error-log line carrying the rejection
     * code, never as a silently-stored value. (Batch wrinkle documented
     * honestly: the controller persists its validated map in submission
     * order, so a mixed multi-key PUT could leave earlier keys written
     * before the throw — tightening batch atomicity belongs to the
     * controller file, which this law deliberately does not touch.)
     *
     * @param string $key       Dotted setting key (must be unique).
     * @param mixed  $value     PHP value to persist.
     * @param string $valueType One of string|int|bool|float|json.
     *
     * @throws \InvalidArgumentException via the *arr URL admission policy when
     *                                   an ARR_URL_SETTING_KEYS value fails
     *                                   {@see arrUrlAdmissionError()}.
     * @throws \JsonException via the shared kernel when an unencodable json
     *                        value is handed in — never persists an empty
     *                        string for it (M-32 strict posture law).
     *
     * @since H.5a
     */
    public function set(string $key, mixed $value, string $valueType): void
    {
        if (in_array($key, self::ARR_URL_SETTING_KEYS, true)) {
            $admission = self::arrUrlAdmissionError($key, $value);
            if ($admission !== null) {
                throw new \InvalidArgumentException($admission);
            }
        }

        $id      = Ids::uuidV4();
        $encoded = SettingsCodec::encode($value, $valueType);

        // Upsert on the unique `setting_key` index. Same named :param dialect
        // as getOverride(); UpsertSyntax::adapt() rewrites only the
        // AS new_row / new_row.<col> tokens and passes :params through.
        $sql = UpsertSyntax::adapt('INSERT INTO hub_settings (id, setting_key, setting_value, value_type)'
            . ' VALUES (:id, :setting_key, :setting_value, :value_type)'
            . ' AS new_row ON DUPLICATE KEY UPDATE'
            . ' setting_value = new_row.setting_value,'
            . ' value_type = new_row.value_type');

        $this->db->query($sql, [
            'id'            => $id,
            'setting_key'   => $key,
            'setting_value' => $encoded,
            'value_type'    => $valueType,
        ]);
    }

    /**
     * Resolve the *default* (config-file) value for a dotted key.
     *
     * @param string $key Dotted setting key.
     *
     * @return mixed The config value, or null when the file/path is absent.
     *
     * @since H.5a
     */
    public function getDefault(string $key): mixed
    {
        $segments = explode('.', $key);
        $file     = array_shift($segments);
        if ($file === '') {
            return null;
        }

        $config = $this->loadConfig($file);
        if ($config === null) {
            return null;
        }

        $cursor = $config;
        foreach ($segments as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return null;
            }
            /** @var mixed $cursor */
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * Effective value for a single key: override when present, else default.
     *
     * @param string $key Dotted setting key.
     *
     * @return mixed The effective value.
     *
     * @since H.5a
     */
    public function getEffective(string $key): mixed
    {
        $override = $this->getOverride($key);
        if ($override !== null) {
            return $override['value'];
        }

        return $this->getDefault($key);
    }

    /**
     * Build the effective-value map for a known set of keys, plus the list
     * of keys that are currently overridden.
     *
     * The hub admin controller (H.5b) passes its typed allow-list here so
     * the response only ever exposes curated keys (never arbitrary config
     * internals).
     *
     * @param list<string> $keys Allow-listed dotted keys.
     *
     * @return array{values: array<string, mixed>, overridden: list<string>}
     *
     * @since H.5a
     */
    public function getEffectiveMany(array $keys): array
    {
        $overrides = $this->getAllOverrides();

        /** @var array<string, mixed> $values */
        $values     = [];
        $overridden = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $overrides)) {
                /** @psalm-suppress MixedAssignment */
                $values[$key] = $overrides[$key];
                $overridden[] = $key;
            } else {
                /** @psalm-suppress MixedAssignment */
                $values[$key] = $this->getDefault($key);
            }
        }

        return ['values' => $values, 'overridden' => $overridden];
    }

    /**
     * Load and cache a single `config/<file>.php`.
     *
     * @param string $file Config file segment (no extension), e.g. `server`.
     *
     * @return array<array-key, mixed>|null Decoded config, or null when
     *         missing / not an array. A file that EXISTS but whose include
     *         fails, or that returns a non-array, is announced at error
     *         level before the null fallback (finding phlix-hub-once-036);
     *         a genuinely missing file stays silent — it is the normal
     *         "unknown config file" answer, not a broken deploy.
     */
    private function loadConfig(string $file): ?array
    {
        if (array_key_exists($file, $this->configCache)) {
            return $this->configCache[$file];
        }

        // Jail the lookup to the config directory: reject any traversal in
        // the key's first segment so a crafted setting_key cannot include
        // arbitrary PHP files. Only simple file names are permitted.
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $file)) {
            return $this->configCache[$file] = null;
        }

        $path = $this->configDir . '/' . $file . '.php';
        if (!is_file($path)) {
            return $this->configCache[$file] = null;
        }

        /**
         * @psalm-suppress UnresolvableInclude $path is a jailed config file resolved at runtime
         * @var mixed $loaded
         */
        $loaded = @include $path;

        // Finding phlix-hub-once-036 (S-once-014): a config file that is
        // present but broken previously degraded exactly like an absent
        // one — a silent null default. That is the worst shape of the
        // degrade: the operator's override machinery reads as "no default
        // configured" while the file sits right there, unreadable or
        // mis-shaped. Announce it at error level, naming the file and the
        // fallback in effect. PHP cannot distinguish an include that
        // failed from one that returned false, so the false arm reports
        // both shapes. The per-file cache above keeps this to one line
        // per file per repository instead of one per getDefault() call.
        if ($loaded === false) {
            LoggerFactory::get(LogChannels::HUB)->error(
                sprintf(
                    'hub-settings config include failed for %s (unreadable or it returned false);'
                    . ' falling back to a null default for the "%s" config file',
                    $path,
                    $file,
                ),
                ['path' => $path, 'file' => $file, 'reason' => 'include-failed'],
            );

            return $this->configCache[$file] = null;
        }

        if (!is_array($loaded)) {
            LoggerFactory::get(LogChannels::HUB)->error(
                sprintf(
                    'hub-settings config %s returned %s instead of an array;'
                    . ' falling back to a null default for the "%s" config file',
                    $path,
                    gettype($loaded),
                    $file,
                ),
                ['path' => $path, 'file' => $file, 'reason' => 'non-array-return'],
            );

            return $this->configCache[$file] = null;
        }

        return $this->configCache[$file] = $loaded;
    }
}
