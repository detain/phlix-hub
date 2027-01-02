<?php

declare(strict_types=1);

use Phlix\Hub\Http\IdleConnectionGuard;

$envStr = static fn (string $k, string $d): string => ($v = getenv($k)) !== false && $v !== '' ? $v : $d;
$envInt = static fn (string $k, int $d): int => is_numeric($v = getenv($k)) ? (int) $v : $d;
$envFloat = static fn (string $k, float $d): float => is_numeric($v = getenv($k)) ? (float) $v : $d;

$hubPort = $envInt('HUB_PORT', 8800);

// Public-facing base URL of the hub. This is baked into the enrollment
// JWT and the JWKS URL handed to enrolled servers, so it MUST be reachable
// from those servers — not the in-process listen address. Precedence:
//   1. HUB_BASE_URL (explicit override, incl. scheme),
//   2. https://<HUB_PUBLIC_DOMAIN> when a public domain is configured,
//   3. http://localhost:<port> as the single-host / dev fallback.
$hubPublicDomain = $envStr('HUB_PUBLIC_DOMAIN', '');
$hubBaseUrl = ($v = getenv('HUB_BASE_URL')) !== false && $v !== ''
    ? $v
    : ($hubPublicDomain !== ''
        ? 'https://' . $hubPublicDomain
        : 'http://localhost:' . $hubPort);

// S-tunnel-044: the ORIGIN (scheme://host[:port]) of $hubBaseUrl — the
// shipped default entry of the relay Origin allowlist below, so a browser
// served from the hub's own public base keeps working with zero operator
// action. A malformed/unparseable HUB_BASE_URL degrades to the empty
// string (= refuse every PRESENT origin; absent origins still pass), never
// to a wildcard grant and never to a boot crash.
$hubOrigin = static function (string $url): string {
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return '';
    }

    return strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
        . (isset($parts['port']) ? ':' . $parts['port'] : '');
};

return [
    // S-hub-edge-34 (phlix-hub-edge-043): 'host' defaults to 0.0.0.0 — the hub
    // deliberately binds all interfaces so installers work out of the box.
    // Public reach is exactly what docs/operator-hardening.md exists to make
    // you decide ON PURPOSE: bind narrower (HUB_HOST / HUB_RELAY_BIND /
    // HUB_FEDERATION_BIND / HUB_WS_BIND), or front with TLS + the *_require_tls
    // mandates. Boot prints one consolidated [phlix-hub] BOOT-POSTURE line
    // while any of these knobs is still at its open default.
    'host'          => $envStr('HUB_HOST', '0.0.0.0'),
    'port'          => $hubPort,
    'workers'       => $envInt('HUB_WORKERS', 2),

    // S-hub-edge-15 (phlix-hub-edge-017): deadline (seconds) the HTTP front
    // door waits, per accepted connection, for a COMPLETE first request
    // after TCP-accept. The 1 MiB body cap (M-HUB-30) bounds size, not
    // time — a client that trickles request bytes or falls silent after
    // connect used to hold the connection + vendor reassembly buffer
    // indefinitely (slow-loris). Default 30 s carries the WS family's
    // HOST-3 math: healthy accept→complete-request lands <1 s, the worst
    // LEGITIMATE class (retransmit storm, ≈ 9-11 s, REVIEW-HUB-GUARD §5)
    // stays fully covered, while the defended stall class holds sockets for
    // MINUTES; `0` disables the deadline (the family's "`0` = off" law) and
    // a negative value is a typo, not a policy → parsed to the default.
    // The window runs accept → first dispatch only; idle time between two
    // complete requests on a healthy HAProxy keepalive connection is a
    // legitimate state and is deliberately NOT governed.
    // Consumer: \Phlix\Hub\Http\HeaderPhaseGuard via Application.
    'http_header_timeout_seconds' => $envFloat('HUB_HTTP_HEADER_TIMEOUT_SECONDS', 30.0),

    // S-hub-edge-36 (phlix-hub-edge-054): connection-level IDLE CEILING
    // (seconds) on the :8800 HTTP front door — the ceiling the HeaderPhaseGuard
    // above deliberately does NOT provide. That guard runs accept → FIRST
    // complete request and is cancelled by that dispatch; from then on nothing
    // bounded how long an established-but-silent connection was held (a worker
    // slot + a vendor reassembly buffer + an fd each, forever, for any peer
    // that keeps a socket open without ever speaking again). Vendored
    // Workerman 5.2.4 has no listener idle property to set — `maxIdleTime` /
    // `idleTimeout` appear zero times in its src/ and Worker is
    // #[AllowDynamicProperties], so the assignment that "looks like" the cure
    // enforces nothing; the ceiling is therefore repo-owned
    // (\Phlix\Hub\Http\IdleConnectionGuard: a periodic sweep of the owning
    // worker's live connections, aged on the vendor's READ+WRITTEN byte
    // counters, not on dispatched requests).
    // Default 90 s — the same window the relay side documents
    // (IdleReaper::DEFAULT_STALE_THRESHOLD_SECONDS), so "90 seconds of
    // silence" means one thing across the hub. `0` disables the sweep (the
    // family's "`0` = off" law); a negative value or non-numeric junk falls
    // back to the default. The reader is this file's numeric-gated `$envInt`
    // closure — the same shape the sibling `HUB_HTTP_HEADER_TIMEOUT_SECONDS`
    // knob above uses — NOT `EnvConfig::integer`, because at this vendored
    // HEAD that reader is a bare `(int)` cast, so a typo like `abc` collapses
    // to `0` and `0` is the off-sentinel: it would DISARM the ceiling on a
    // typo, the exact fail-open class this row exists to close. `$envInt`
    // refuses the non-numeric value to the default, so the guard stays ON.
    // ENFORCEMENT GRANULARITY, honestly: the ceiling acts ON THE SWEEP, so a
    // connection dies no earlier than `ceiling` and no later than
    // `ceiling + sweep interval` after its last byte. The interval is
    // min(15 s, half the ceiling) — an operator who shortens the ceiling gets
    // proportionately finer sweeps, never a coarser-than-half window.
    // INTERPLAY WITH HAProxy KEEPALIVE POOLS (what this ceiling does and does
    // NOT cut). Shipped managed shape, read from scripts/install.sh's fragment
    // (measured on the file, not dialled against a live proxy — no socket is
    // opened by this repo's tests): `timeout connect 5s`, `timeout client 1h`,
    // `timeout server 1h`, `timeout tunnel 1h`, and NO `timeout
    // http-keep-alive`, which per HAProxy's documented defaults falls back to
    // `timeout connect` (5 s). So on a managed install the PROXY retires its
    // own idle server-side keep-alive connection at ~5 s — two orders under
    // this ceiling — and the hub's sweep is structurally invisible to healthy
    // pool reuse: it never fires first on a connection HAProxy intends to
    // hand another request. What the ceiling DOES bound is the class the
    // proxy never tames for the hub: connections that reach :8800 directly
    // (dev/localhost, health probes, non-proxied installs, `HUB_HOST`-only
    // boxes) and any peer that holds a socket the proxy has already forgotten.
    // Two limits stated plainly: (1) a mid-response connection is never
    // reaped while it is moving bytes — but a stalled one whose peer stopped
    // reading IS reaped once its counters freeze, by design (back-pressure
    // death the hub has already agreed is a dead stream); (2) server-PUSHED
    // streams survive only while they write: the `GET /mcp` SSE session is
    // inbound-silent for its whole life and stays alive ONLY because
    // `mcp_sse_keepalive_seconds` (default 15 s) pushes a comment that moves
    // the counters — so a ceiling set BELOW that interval reaps live SSE
    // sessions, and the two knobs must be tuned together.
    // Consumer: \Phlix\Hub\Http\IdleConnectionGuard via Application.
    'http_idle_ceiling_seconds' => $envInt(
        'HUB_HTTP_IDLE_CEILING_SECONDS',
        IdleConnectionGuard::DEFAULT_CEILING_SECONDS,
    ),

    // R14-15 — auxiliary listener ports. Before this block these keys were
    // read at their call sites ONLY through `?? <default>` fallbacks that no
    // config ever set — configurability theater. Each is now wired through
    // the $envInt seam with the defaults byte-identical to the literals the
    // consumers fall back to, so behavior with the env unset is unchanged:
    //   8802 relay-ws worker (server tunnels)       — Application relay site
    //   8803 client relay    (remote client sockets) — ClientRelayWorker::DEFAULT_PORT
    //   8804 syncplay relay  (watch-party clients)   — SyncPlayRelayWorker::DEFAULT_PORT
    //   8805 federation link (hub-to-hub WS; wss:// opt-in) — FederationWorker::DEFAULT_PORT
    //   2206 channel broker  (cross-process RPC)     — RelayProxyProtocol::DEFAULT_CHANNEL_PORT
    'relay_port'        => $envInt('HUB_RELAY_PORT', 8802),
    'client_relay_port' => $envInt('HUB_CLIENT_RELAY_PORT', 8803),
    'syncplay_port'     => $envInt('HUB_SYNCPLAY_PORT', 8804),
    'federation_port'   => $envInt('HUB_FEDERATION_PORT', 8805),
    'channel_port'      => $envInt('HUB_CHANNEL_PORT', 2206),

    // Swoole coroutine runtime (R14-01/R16-01). Consumed by start.php's
    // master gate and by every worker's CoroutineHooks::apply through
    // src/Runtime/SwooleRuntime.php. The hub ports the server's curated hook
    // ALLOWLIST: SWOOLE_HOOK_ALL crashed workers with general-protection
    // faults inside swoole.so (exit status 139) on PHP 8.5 / Swoole 6.2.1 /
    // kernel-7 io_uring. Only socket/sleep/stream hooks stay enabled; the
    // per-worker behavioral probe (HookDelivery) is the delivery verdict.
    'coroutine' => [
        // Set false to disable the coroutine runtime hook entirely while keeping
        // Swoole as the event loop — the most conservative option.
        'enabled' => true,
        // Override the curated default with an explicit SWOOLE_HOOK_* bitmask if
        // a specific hook must be re-enabled, e.g.
        //   'hook_flags' => SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_FILE,
        // Leave unset to use SwooleRuntime::safeHookFlags().
        // 'hook_flags' => null,
    ],

    // Per-user server quota. `0` (default) = unlimited, preserving the
    // pre-setting behavior where claim codes inserted servers with no cap.
    // Load-bearing twin: `server.max_servers_per_user` in ALLOWED_KEYS; LIVE
    // consumer: ClaimRequestHandler::handleClaimCode() pre-INSERT count.
    'max_servers_per_user' => $envInt('HUB_MAX_SERVERS_PER_USER', 0),
    // Per-server collaborator quota (distinct active users shared into a
    // server's libraries). `0` (default) = unlimited. Load-bearing twin:
    // `server.max_users_per_server` in ALLOWED_KEYS; LIVE consumer:
    // LibrarySharingHandler::shareLibrary() INSERT-branch count.
    'max_users_per_server' => $envInt('HUB_MAX_USERS_PER_SERVER', 0),
    // Workerman daemon log. SINGLE SOURCE OF TRUTH: start.php assigns
    // `Worker::$logFile` FROM THIS VALUE (SH-059 — before that pin this key
    // had zero consumers and HUB_WORKERMAN_LOG was a documented dead knob).
    // Keep the default inside .logs/: the hardened systemd unit only lists
    // .logs/, var/ and config/ in ReadWritePaths, and the install.sh logrotate
    // drop-in rotates THIS default path — a custom value needs its own unit.
    'workerman_log' => $envStr('HUB_WORKERMAN_LOG', __DIR__ . '/../.logs/workerman.log'),

    // SH-050: the skill identity the /alexa/skill gate pins every verified
    // request to. The signature chain proves a request came from AMAZON; this
    // value is what proves it was addressed to THIS skill (any Echo developer
    // can point any skill at any endpoint, and their requests carry valid
    // Amazon signatures). Copy it from the Skills Console — it is printed in
    // JSON under "Skill Endpoint Information" as applicationId.
    // Nullable on purpose: unset on dev/test hubs means "identity gate
    // inactive" (PHPUnit posture, config/database.php's dev-detection family);
    // unset on a PRODUCTION boot is a fail-closed rejection of every request,
    // resolved by HubServicesProvider — the same "misconfiguration is loud,
    // not permissive" doctrine as the JWT secret.
    'alexa_application_id' => ($v = getenv('HUB_ALEXA_APPLICATION_ID')) !== false && $v !== '' ? $v : null,

    // PID file for graceful reload (SIGUSR2). SINGLE SOURCE OF TRUTH: start.php
    // assigns `Worker::$pidFile` FROM THIS VALUE, and the DI container hands the
    // same value to HubRestartController, so the writer and the reader can never
    // drift again. The default must stay inside the install's var/ directory:
    // the hardened systemd unit mounts the install root read-only and only lists
    // .logs/, var/ and config/ in ReadWritePaths, so a /var/run/... default is
    // both unwritable by Workerman and non-existent for the restart endpoint
    // (which then always 500s with pid_file_not_found).
    'pid_file'      => $envStr('HUB_PID_FILE', dirname(__DIR__) . '/var/hub.pid'),
    'status_file'   => $envStr('HUB_STATUS_FILE', dirname(__DIR__) . '/var/hub.status'),

    // S312 — the dedicated maintenance worker's own liveness record.
    //
    // The maintenance worker is a SEPARATE FORK from the HTTP workers that
    // answer /health, so it cannot be observed in-process: this file is how it
    // tells them it is still completing sweeps. Written by
    // `Phlix\Hub\Health\MaintenanceHeartbeat` from inside the guarded sweep
    // callback, read by `Phlix\Hub\Health\HealthController`.
    //
    // It lives in var/ for the same reason pid_file/status_file do: under the
    // hardened systemd unit the install root is read-only and only .logs/, var/
    // and config/ are ReadWritePaths. In the container image var/ is created and
    // chowned to `nobody` by the Dockerfile.
    //
    // ⚠ Do NOT move this onto a tmpfs that is not shared between the forks — the
    // whole point is that a DIFFERENT process reads what the maintenance worker
    // wrote.
    'maintenance_heartbeat_file' => $envStr(
        'HUB_MAINTENANCE_HEARTBEAT_FILE',
        dirname(__DIR__) . '/var/maintenance-heartbeat.json',
    ),

    // Seconds without a COMPLETED maintenance sweep before /health calls the
    // maintenance worker down (and the container stops reporting `healthy`).
    // Default 180 = 3 x config/process.php's `maintenance.poll_seconds`.
    'maintenance_stale_seconds' => $envInt('HUB_MAINTENANCE_STALE_SECONDS', 180),

    // Days of `audit_logs` history the maintenance reaper retains (R19-11).
    // REAL CONSUMER: Phlix\Hub\ServerReaper::sweepAuditLogs(), armed on the
    // existing reaper timer inside the count=1 maintenance worker (fork-safe:
    // no new timer). Deliberately an ENV knob, not a `hub_settings` key — the
    // settings allow-list lives in the phlix-shared schema and adding a key
    // there crosses repos for a dial only an operator (not the admin UI)
    // needs. Default 365 days; the table was previously INSERT-only and
    // unbounded. Literal 365 mirrors ServerReaper::DEFAULT_AUDIT_RETENTION_DAYS
    // (config files must stay loadable without class autoload).
    // SAFETY: this seam forwards ANY numeric verbatim (0, -5 included) — the
    // consumer clamps: ServerReaper normalizes non-positive/oversized windows
    // back to the default and logs a warning, so a mis-set 0 can never arm
    // the delete-everything sweep. See ServerReaper::normalizeRetentionDays().
    'audit_retention_days' => $envInt('HUB_AUDIT_RETENTION_DAYS', 365),

    // Days of CLOSED `relay_sessions` history rows the reap tick retains
    // before the bounded prune (S-hub-edge-29, finding phlix-hub-edge-036).
    // REAL CONSUMER: Phlix\Hub\Hub\RelaySessionManager::pruneClosedSessions(),
    // reached from the 'reap_stale_sessions' job of
    // Phlix\Hub\Relay\IdleReaper::dbMaintenanceJobs() on the count=1
    // maintenance worker (HubServicesProvider::startDbMaintenanceTimers) —
    // up to 1000 expired closed rows per ~60 s tick via the two-phase keyed
    // delete riding migration 057's idx_relay_sessions_closed_at. Rows with
    // closed_at IS NULL (live sessions) are structurally never touched.
    // Deliberately an ENV knob, not a `hub_settings` key — same posture as
    // audit_retention_days above: mass-delete policy stays an operator dial.
    // OWNER ROW: the WINDOW LENGTH is the owner's deferred call; this ships
    // the plan's conservative keep-90-days default so the owner's final window
    // is a config flip, and DELETE-vs-ARCHIVE stays with the owner too (rows
    // past the window are deleted; an archive dump, if wanted, is an external
    // job that must run inside the retained horizon). Literal 90 mirrors
    // RelaySessionManager::DEFAULT_RELAY_SESSION_RETENTION_DAYS (config files
    // must stay loadable without class autoload).
    // SAFETY: this seam forwards ANY numeric verbatim (0, -5 included) — the
    // consumer clamps: RelaySessionManager normalizes the window through the
    // shared ServerReaper::normalizeRetentionDays() at construction AND before
    // every prune — non-positive falls back to the default, oversized caps at
    // ServerReaper::RETENTION_DAYS_CAP — each with a warning, so a mis-set 0
    // can never arm the delete-everything sweep.
    'relay_session_retention_days' => $envInt('HUB_RELAY_SESSION_RETENTION_DAYS', 90),

    // Days a REVOKED or EXPIRED `invite_links` / `library_shares` row is kept
    // before the nightly retention sweep hard-deletes it (S-tunnel-029,
    // findings hub-tunnel-045 + hub-tunnel-046).
    // REAL CONSUMERS: Phlix\Hub\Hub\InviteLinkHandler::pruneRetiredLinks()
    // and Phlix\Hub\LibrarySharingHandler::pruneRetiredShares(), both armed on
    // the count=1 maintenance worker by
    // HubServicesProvider::startDbMaintenanceTimers() — one DUE-GATED nightly
    // pass riding the 60-second maintenance tick (a bare daily timer never
    // fires on a hub restarted more often than daily), 1000-row batch bound
    // each.
    // ONE dial for BOTH tables on purpose: the two sharing tables share one
    // retention law, and letting invites age out on a different clock from
    // grants would make "why is this row gone" unanswerable.
    // WHY 30 AND NOT 7: the window is what makes the delete safe. A revoked
    // `library_shares` row still OCCUPIES its server-scoped UNIQUE tuple
    // (migration 064) so a re-grant UPDATE-reactivates it; deleting the row
    // frees the slot and the next grant becomes a fresh INSERT. Inside the
    // window recent history keeps that reactivation law; past it a new grant
    // is honestly a new fact. 30 days also sits past the default invite
    // expiry (config/invite.php, 7 days), so a retired invite never has its
    // own lifecycle overlap its prune window — and every deleted row leaves a
    // durable `audit_logs` trail row, so the window is a lookup convenience,
    // never the only record.
    // Deliberately an ENV knob, not a `hub_settings` key — same posture as
    // audit_retention_days and relay_session_retention_days above: mass-delete
    // policy stays an operator dial. Literal 30 mirrors
    // InviteLinkHandler::DEFAULT_RETENTION_GRACE_DAYS and
    // LibrarySharingHandler::DEFAULT_RETENTION_GRACE_DAYS (config files must
    // stay loadable without class autoload).
    // SAFETY: this seam forwards ANY numeric verbatim (0, -5 included) — the
    // consumers clamp: both handlers normalize the window through the shared
    // ServerReaper::normalizeRetentionDays() at construction, so a mis-set 0
    // resolves to the 30-day default instead of arming the
    // delete-everything sweep.
    'sharing_retention_grace_days' => $envInt('HUB_SHARING_RETENTION_GRACE_DAYS', 30),

    // Public display domain for subdomain-allocated servers: the server detail
    // page renders `<subdomain>.<domain>`. TRUTH NOTES (S-hub-once-11): the
    // phlix.media ALLOCATION plane derives FQDNs from the frozen constant
    // Phlix\Hub\Hub\DnsAliasManager::DOMAIN, NOT from this key; the relay-URL
    // builder this key once fed was removed by the subdomain adjudication.
    // The live consumer (ServerDetailController) reads the same env var
    // directly via getenv; this entry documents the knob and keeps it in the
    // config surface (the deny-list name `server.public_domain` in
    // HubSettingsRepository refers to it). Posture: docs/phlix-media-subdomains.md.
    'public_domain' => $envStr('HUB_PUBLIC_DOMAIN', 'phlix.media'),

    // Directory holding the manually-maintained static DNS zone files.
    // REAL CONSUMER: Phlix\Hub\Hub\StaticZoneManager, wired by
    // HubServicesProvider; DnsAliasManager writes placeholder `0.0.0.0` A
    // records into its zones during subdomain allocation. The hub itself does
    // NOT serve subdomain traffic — publishing the zone is an operator action.
    'dns_zone_dir' => $envStr('HUB_DNS_ZONE_DIR', '/home/phlix/data/dns/zones'),

    // Directory holding operator-installed TLS certificates, one subdirectory
    // per subdomain (`{sub}.phlix.media/fullchain.pem` + `privkey.pem`).
    // REAL CONSUMER: Phlix\Hub\Hub\TlsCertificateManager read-side only
    // (tls_status on the server detail page + tls paths in allocation
    // responses). The hub never generates certificates — ACME provisioning
    // was removed by the subdomain adjudication (S-hub-once-11).
    'tls_certs_dir' => $envStr('HUB_TLS_CERTS_DIR', '/home/phlix/data/tls'),

    // DNS provider driver name for the allocation plane. REAL CONSUMER:
    // Phlix\Hub\Hub\DnsAliasManager ($providerType) — only 'static' (the
    // StaticZoneManager placeholder-record path) exists; the value rides in
    // allocation log context.
    'dns_provider' => $envStr('HUB_DNS_PROVIDER', 'static'),

    // Public base URL (scheme + host) the hub advertises to enrolled servers
    // for heartbeats and JWKS fetches. See $hubBaseUrl derivation above.
    'hub_base_url'  => $hubBaseUrl,

    // Enrollment-JWT lifetime (seconds). REAL CONSUMER:
    // Phlix\Hub\Hub\EnrollmentJwtService::createEnrollmentJwt() resolves the
    // *effective* value (hub_settings override → this default) on every mint,
    // so an admin override applies to the next enrolled/renewed server with no
    // restart. Exposed as the `server.enrollment_ttl` hub setting.
    'enrollment_ttl' => $envInt('HUB_ENROLLMENT_TTL', 604800),

    // ---- MCP (Model Context Protocol) -----------------------------------
    // The `playback_control` MCP tool (S63). DEFAULT OFF, and it must stay that
    // way unless an operator opts in: it is the only MCP tool that changes
    // server-side state, and the casting backends it drives (Chromecast / Roku /
    // AirPlay) are NOT production-functional, so a call can be accepted and have
    // no effect on any device. When this is false the tool is not registered at
    // all — it appears in no `tools/list` and a `tools/call` naming it is
    // `mcp.unknown_tool`. Read by
    // `Common\Container\Providers\HubServicesProvider::mcpPlaybackControlEnabled()`,
    // which compares with `=== true`, which is why this is resolved to a real
    // bool here rather than left as the raw env string.
    // A token ALSO needs the `mcp:playback:control` scope; the flag and the
    // scope are independent gates and neither substitutes for the other.
    //
    // 🚨 BEFORE YOU SET THIS TO true, READ THIS (S261).
    // Turning this on does not only publish a tool. It ALSO makes the
    // `mcp:playback:control` scope meaningful on every token that already holds
    // it — retroactively, with no mint, no notification and no audit event.
    // Until S261 that scope was granted BY DEFAULT: `McpTokenController::create()`
    // fell back to `McpScopes::all()` whenever the request omitted `scopes`, and
    // the `/app/mcp-tokens` create form pre-ticked every advertised scope. So a
    // token minted before 2026-08-07 very likely carries the write scope
    // whether or not its owner ever wanted it.
    // S261 DELIBERATELY DID NOT STRIP THOSE ROWS — the stored `scopes` column
    // cannot tell an explicit grant from a defaulted one, so a blanket UPDATE
    // would silently revoke a capability some owners did choose, trading one
    // silent change for another. The decision was to leave the data alone and
    // put the review here, at the moment the flag is flipped. Review first:
    //
    //   SELECT id, user_id, name, created_at, last_used_at
    //     FROM mcp_tokens
    //    WHERE revoked_at IS NULL
    //      AND expires_at > NOW()
    //      AND FIND_IN_SET('mcp:playback:control', REPLACE(scopes, ' ', ','));
    //
    // (`FIND_IN_SET` over the space-delimited column matches WHOLE scopes;
    // a `LIKE '%mcp:playback%'` would also match `mcp:playback:read`.)
    // Revoke anything on that list you did not intend to grant — the owner can
    // re-mint, and with this flag on the create form will offer the scope
    // explicitly.
    'mcp_playback_control_enabled' => filter_var(
        ($v = getenv('HUB_MCP_PLAYBACK_CONTROL')) !== false && $v !== '' ? $v : 'false',
        FILTER_VALIDATE_BOOLEAN,
    ),

    // `GET /mcp` SSE stream tuning (S63). The keep-alive comment interval and
    // the hard lifetime ceiling, both in seconds. The ceiling exists so an
    // abandoned stream is reclaimed inside a resident-memory worker; a
    // conformant client reconnects on the `retry:` hint, so it is invisible.
    'mcp_sse_keepalive_seconds' => $envInt('HUB_MCP_SSE_KEEPALIVE', 15),
    'mcp_sse_max_seconds'       => $envInt('HUB_MCP_SSE_MAX_SECONDS', 900),

    // S-identity-008 (finding hub-identity-008): how many live `GET /mcp` SSE
    // streams ONE token may hold open at once, PER WORKER (the gauge is
    // resident-memory; with N workers the estate-wide bound is cap x N, which
    // is the containment the finding asks for — see
    // McpSseConcurrencyGauge's class docblock). Four: an honest MCP client
    // opens one stream per session and the `retry:` hint means a reconnect can
    // briefly overlap the stream it replaces, so this allows a few sessions
    // plus overlap while a flood hits the wall after a handful of sockets.
    // `0` is a legitimate kill switch (refuses every new stream), which is why
    // the consumer clamps at 0 rather than treating non-positive as unlimited.
    'mcp_sse_max_streams_per_token' => $envInt('HUB_MCP_SSE_MAX_STREAMS_PER_TOKEN', 4),

    // Reverse-tunnel relay tuning.
    'relay' => [
        // Grace window (seconds) an incumbent tunnel keeps draining in-flight
        // requests after a VALIDATED server reconnect displaces it (H-R6), so a
        // deploy/network blip does not instantly kill active playback. `0`
        // disables the drain (immediate hard displacement).
        'reconnect_drain_grace_seconds' => $envFloat('HUB_RELAY_RECONNECT_DRAIN_GRACE', 5.0),
        // HOST-3 (H3-3): deadline (seconds) an inbound WebSocket listener of
        // the governed trio — :8802 relay, :8803 client-mount, :8804
        // SyncPlay — waits for the HTTP `Upgrade` request after TCP-accept
        // (TLS handshake included when the surface speaks wss://). A client
        // that completes transport then goes silent used to be held
        // ~indefinitely (10 min observed live); the hub now closes it and
        // logs `reason=handshake_timeout`. Default 30 s clears the worst
        // legitimate case (a TCP retransmit storm reaches ≈ 9-11 s before the
        // upgrade lands — REVIEW-HUB-GUARD §5), while the stall class this
        // defends against holds sockets for MINUTES (10 min observed live);
        // `0` disables the deadline
        // (same "`0` = off" law as the drain grace beside it); a negative
        // value is a typo, not a policy → parsed to the default. Federation
        // :8805 is governed too (HUB-S32): same deadline, same env knob.
        // Consumer: \Phlix\Hub\Relay\InboundHandshakeGuard via Application.
        'ws_handshake_timeout_seconds' => $envFloat('HUB_RELAY_WS_HANDSHAKE_TIMEOUT_SECONDS', 30.0),
        // S-tunnel-044 (hub-tunnel-034): comma-separated EXACT origins a
        // browser may open a relay WebSocket from. A PRESENT `Origin` header
        // must match one entry (normalized scheme://host[:port], case-folded)
        // or the upgrade is refused with a raw HTTP 403 BEFORE any auth
        // state exists; an ABSENT `Origin` (native/CLI/app clients — every
        // non-browser relay consumer in the estate, they never send one) is
        // unaffected. Default: the origin of `hub_base_url` above, so a
        // browser served from the hub's own public base keeps working with
        // zero operator action. Set HUB_RELAY_ALLOWED_ORIGINS to add other
        // web UIs (e.g. a dashboard on a second host); set it EMPTY to
        // refuse every browser origin while native tunnels keep running —
        // a present-but-unlisted (or malformed) Origin always fails CLOSED.
        // Consumer: \Phlix\Hub\Relay\RelayOriginGate via Application.
        //
        // Read with a DIRECT getenv() instead of this file's $envStr seam,
        // and that distinction IS the security posture (S-tunnel-044 r1
        // major). $envStr folds set-but-empty into unset, which would turn
        // the documented "set it EMPTY to refuse every browser origin"
        // fail-closed control into its opposite: an operator blanking the
        // var would silently get the hub-base default and same-origin
        // browsers would keep walking in. Here UNSET (getenv() === false)
        // → the hub-base default, SET-BUT-EMPTY ('') → an empty allowlist,
        // which the gate reads as refuse-every-present-origin. Other keys
        // in this file keep the shared empty-means-unset semantics on
        // purpose (e.g. HUB_SONARR_API_KEY, HUB_PUBLIC_DOMAIN default '' and
        // rely on ''-collapses-to-default); this is a deliberate per-key
        // exception, not a change to the helper.
        'allowed_origins' => ($v = getenv('HUB_RELAY_ALLOWED_ORIGINS')) !== false
            ? $v
            : $hubOrigin($hubBaseUrl),
        // S-tunnel-043 (hub-tunnel-033): per-listener max-connections cap for
        // the :8802 server-tunnel WS surface. The count of UPGRADED sockets
        // this listener holds at once; past it a new connect is refused with a
        // real WS close frame 1013 (try again later) and a loud RELAY-channel
        // warning, and the refused socket is never counted as active. Default
        // 256 is honest against the shipped shape: every media server holds ONE
        // tunnel and the 10/60s connect limiter already starves any flood, so
        // 256 is far above any real hub's server count while bounding the
        // per-socket memory (10 MiB inbound package + send queue) this listener
        // can pin at once. The worker is count=1, so this is a true global.
        // Consumer: \Phlix\Hub\Relay\RelayWorker via Application::boot().
        'max_connections' => $envInt('HUB_RELAY_MAX_CONNECTIONS', 256),
        // S-tunnel-043 (hub-tunnel-033): AGGREGATE in-flight byte budget across
        // ALL FOUR WS listeners (:8802/:8803/:8804/:8805) — one process-global
        // dial, read once and installed via InFlightByteBudget::setBudgetBytes()
        // by every listener's constructor (all four pass this same value). It
        // counts bytes QUEUED-BUT-UNFLUSHED on the outbound side
        // (TcpConnection::getSendBufferQueueSize summed over live sockets). At
        // budget the hub SHEDS: it closes the worst offender (largest send
        // queue) with a real 1013 close + a loud warning, and refuses new
        // connects until pressure clears. Default 64 MiB is honest against the
        // shipped per-socket bounds: ~6 full 10 MiB inbound packages plus
        // headroom, half of ONE tunnel's 32 MiB pending cap. A value <= 0
        // DISABLES the budget ("`0` = off" law, same as the handshake deadline
        // beside it). Consumer: \Phlix\Hub\Relay\InFlightByteBudget.
        'inflight_byte_budget' => $envInt('HUB_RELAY_INFLIGHT_BYTE_BUDGET', 67108864),
    ],

    // ── TLS posture family (S-hub-edge-34 / phlix-hub-edge-043; defaults
    //    flipped ON by S-tunnel-003 / hub-tunnel-003 + hub-tunnel-021) ─────
    // The four WS listeners below share one shape: an opt-in `*_tls` wss://
    // trio (flag + cert + key), plus a `*_require_tls` mandate that refuses a
    // plaintext bind outright. S-tunnel-003 flipped the four mandates to
    // default ON: a FRESH config carries no plaintext listener — without TLS
    // material the worker refuses the bind (loud, before any socket). The
    // conscious opt-out is pinning the mandate false (env `=0` or the key
    // false, which is what every pre-flip operator file already holds): bind
    // behavior returns to warn-only, and boot says so exactly once per boot on
    // one dated [phlix-hub] TLS-MANDATE-OPT-OUT line naming each disabled
    // setting and what it exposes (src/Runtime/BootPosture::mandateOptOut()).
    // docs/operator-hardening.md is the operator checklist AND the upgrade
    // runbook for this flip. While any knob sits at an open default, boot also
    // folds the whole set into one consolidated [phlix-hub] BOOT-POSTURE line
    // (advisory only, enforces nothing).
    // Relay worker TLS (wss://) settings.
    // Enable TLS on port 8802 for secure WebSocket connections.
    'relay_tls' => filter_var(($v = getenv('HUB_RELAY_TLS')) !== false && $v !== '' ? $v : 'false', FILTER_VALIDATE_BOOLEAN),
    'relay_tls_cert' => ($v = getenv('HUB_RELAY_TLS_CERT')) !== false && $v !== '' ? $v : null,
    'relay_tls_key' => ($v = getenv('HUB_RELAY_TLS_KEY')) !== false && $v !== '' ? $v : null,
    // M21: listener-side mirror of the server's fail-closed knob
    // (phlix-server config/relay.php `require_tls` / PHLIX_RELAY_REQUIRE_TLS,
    // R17-01). When true (the shipped default since S-tunnel-003), and also
    // when HUB_RELAY_REQUIRE_TLS=1 is set explicitly, RelayWorker::start()
    // REFUSES to bind :8802 plaintext — the tunnel carries each server's
    // Ed25519 enrollment JWT (a durable tunnel bearer) and all relayed HTTP
    // in the clear, and, unlike :8803, is not fronted by HAProxy.
    // S-tunnel-003 flipped the default false->true: a FRESH config never
    // stands up a credential-bearing cleartext :8802. The conscious opt-out
    // is HUB_RELAY_REQUIRE_TLS=0 (or the key false in an operator file, which
    // is what every pre-flip install already holds — existing files are
    // untouched); the opt-out path returns to warn-only (one loud per-listener
    // boot advisory) PLUS one dated [phlix-hub] TLS-MANDATE-OPT-OUT line per
    // boot naming the disabled mandate (BootPosture::mandateOptOut()).
    'relay_require_tls' => filter_var(($v = getenv('HUB_RELAY_REQUIRE_TLS')) !== false && $v !== '' ? $v : 'true', FILTER_VALIDATE_BOOLEAN),

    // Federation worker (hub-to-hub :8805) TLS (wss://) settings — M22, the
    // listen-side sibling of the relay block above (review hub__secnet M-3).
    // The listener historically bound plaintext ws:// with no native TLS path
    // at all, delegating link confidentiality to an upstream proxy nothing in
    // the repo verifies. These keys give it the same tri-state as :8802:
    // opt-in native wss:// (federation_tls + cert/key) and a fail-closed
    // mandate (federation_require_tls) that refuses a plaintext bind outright;
    // S-tunnel-003 flipped the default false->true: the hub-to-hub link rides
    // TLS by default on BOTH ends (the :8805 listener refuses the plaintext
    // bind without material, and the leaf's own dial of an http:// or ws://
    // master refuses before the socket opens — see the S-tunnel-08 note below,
    // one env both ends). The managed install's proxy-terminated :8805 is the
    // documented common production shape the flip disrupts: opt out with
    // HUB_FEDERATION_REQUIRE_TLS=0 (or the key false in an operator file,
    // which is what every pre-flip install already holds — existing files are
    // untouched, and the file pin reaches BOTH ends: Application::boot()
    // publishes this resolved key to the dial mirror pre-fork, so a
    // file-pinned false with no env line dials warn-only exactly as the
    // listener binds warn-only) and boot says so once, loudly, on the dated
    // [phlix-hub] TLS-MANDATE-OPT-OUT line. docs/operator-hardening.md carries
    // the upgrade runbook for the flip.
    // S-tunnel-08 (findings phlix-hub-tunnel-042/-028): HUB_FEDERATION_REQUIRE_TLS
    // is now that single both-ends mandate — the leaf's own dial of an
    // http:// or ws:// master refuses before the socket opens under it
    // (FederationPeerManager::outboundDialPosture), and without it each
    // cleartext dial posture logs a rate-limited relay-channel advisory. The
    // dial side reads the env FIRST (like PHLIX_FEDERATION_CA_BUNDLE — the
    // three dial escape sites carry no config array), mirroring this exact
    // truth table, so no new key: one env, both ends of every link. Since the
    // S-tunnel-003 fix wave the FILE value reaches the dial too:
    // Application::boot() publishes this resolved key to
    // FederationPeerManager::publishDialMandateFromConfig() in the master
    // pre-fork, so a key pinned false with no env line disarms BOTH ends
    // (the half-flip class this step exists to prevent); at the dial an
    // explicit env pin outranks the published file value in either direction.
    'federation_tls' => filter_var(($v = getenv('HUB_FEDERATION_TLS')) !== false && $v !== '' ? $v : 'false', FILTER_VALIDATE_BOOLEAN),
    'federation_tls_cert' => ($v = getenv('HUB_FEDERATION_TLS_CERT')) !== false && $v !== '' ? $v : null,
    'federation_tls_key' => ($v = getenv('HUB_FEDERATION_TLS_KEY')) !== false && $v !== '' ? $v : null,
    'federation_require_tls' => filter_var(($v = getenv('HUB_FEDERATION_REQUIRE_TLS')) !== false && $v !== '' ? $v : 'true', FILTER_VALIDATE_BOOLEAN),

    // SH-064 (review hub__secnet#1): the M21/M22 posture family extended to the
    // two CLIENT-facing WS surfaces that never got it — :8803 (client relay;
    // browsers present their relay bearer token on it) and :8804 (SyncPlay
    // relay; join frames carry member auth tokens). Same tri-state as :8802/
    // :8805: opt-in native wss:// (+ cert/key), fail-closed mandate.
    // S-tunnel-003 flipped the two mandates' defaults false->true: a fresh
    // config refuses both plaintext binds without TLS material. The conscious
    // opt-out is HUB_CLIENT_RELAY_REQUIRE_TLS=0 / HUB_SYNCPLAY_REQUIRE_TLS=0
    // (or the keys false in an operator file — pre-flip installs keep working
    // untouched); the opt-out path returns to warn-only plus the one dated
    // [phlix-hub] TLS-MANDATE-OPT-OUT boot line naming each disabled setting.
    'client_relay_tls' => filter_var(
        ($v = getenv('HUB_CLIENT_RELAY_TLS')) !== false && $v !== '' ? $v : 'false',
        FILTER_VALIDATE_BOOLEAN,
    ),
    'client_relay_tls_cert' => ($v = getenv('HUB_CLIENT_RELAY_TLS_CERT')) !== false && $v !== '' ? $v : null,
    'client_relay_tls_key' => ($v = getenv('HUB_CLIENT_RELAY_TLS_KEY')) !== false && $v !== '' ? $v : null,
    'client_relay_require_tls' => filter_var(
        ($v = getenv('HUB_CLIENT_RELAY_REQUIRE_TLS')) !== false && $v !== '' ? $v : 'true',
        FILTER_VALIDATE_BOOLEAN,
    ),
    'syncplay_tls' => filter_var(
        ($v = getenv('HUB_SYNCPLAY_TLS')) !== false && $v !== '' ? $v : 'false',
        FILTER_VALIDATE_BOOLEAN,
    ),
    'syncplay_tls_cert' => ($v = getenv('HUB_SYNCPLAY_TLS_CERT')) !== false && $v !== '' ? $v : null,
    'syncplay_tls_key' => ($v = getenv('HUB_SYNCPLAY_TLS_KEY')) !== false && $v !== '' ? $v : null,
    'syncplay_require_tls' => filter_var(
        ($v = getenv('HUB_SYNCPLAY_REQUIRE_TLS')) !== false && $v !== '' ? $v : 'true',
        FILTER_VALIDATE_BOOLEAN,
    ),
    // Listen hosts for :8802 (relay) and :8805 (federation) — same shape and
    // default (0.0.0.0, no wire-behavior change) as ws_bind_host below.
    'relay_bind_host' => ($v = getenv('HUB_RELAY_BIND')) !== false && $v !== '' ? $v : '0.0.0.0',
    'federation_bind_host' => ($v = getenv('HUB_FEDERATION_BIND')) !== false && $v !== '' ? $v : '0.0.0.0',
    // S-tunnel-043 (hub-tunnel-033): per-listener max-connections caps for the
    // three listeners whose :8802 twin reads its cap from the nested `relay`
    // block above. Same law on each: past the cap a new upgrade is refused with
    // a real WS close frame 1013 + a loud RELAY-channel warning naming the
    // listener and the cap, and the refused socket is never counted as active.
    // Each worker is count=1, so each is a true per-process global. The three
    // defaults are honest against each surface's shipped shape:
    //   - client_relay (:8803) 512 — client-facing mounts, ~25 devices per
    //     server across :8802's 256 servers; the 30/60s mount limiter already
    //     starves any flood well below it.
    //   - syncplay (:8804) 512 — device-facing sync surface, same sizing as
    //     :8803 (every TV/phone in a watch-together household mounts here).
    //   - federation (:8805) 64 — hub-to-hub links only; a master pairs with
    //     dozens of leaves at most, and every accepted connect already pays a
    //     `federation_peers` SELECT + the HELLO signature ceremony, so this
    //     surface wants the TIGHTEST cap of the four.
    // Consumers: ClientRelayWorker / SyncPlayRelayWorker / FederationWorker
    // via Application::boot() and HubServicesProvider::register().
    'client_relay_max_connections' => $envInt('HUB_CLIENT_RELAY_MAX_CONNECTIONS', 512),
    'syncplay_max_connections' => $envInt('HUB_SYNCPLAY_MAX_CONNECTIONS', 512),
    'federation_max_connections' => $envInt('HUB_FEDERATION_MAX_CONNECTIONS', 64),
    // SH-064: listen host for the client-facing pair (:8803/:8804). Default
    // '0.0.0.0' is the historical hardcoded literal — NOT flipped (an estate-
    // wide bind default change is an owner call; this key makes the documented
    // "front it with a local proxy, pin the bind" escape REAL: set it to
    // 127.0.0.1/::1 when HAProxy is loopback-local). It governs ONLY these two
    // surfaces; :8802 (relay) and :8805 (federation) use the relay_bind_host /
    // federation_bind_host knobs above.
    'ws_bind_host' => ($v = getenv('HUB_WS_BIND')) !== false && $v !== '' ? $v : '0.0.0.0',

    // Sonarr/Radarr endpoints used by the request UI.
    // See \Phlix\Shared\Arr\ArrClientFactory for the expected shape.
    //
    // Operator note (phlix-hub-edge-040): admin-editable arr URLs may point
    // at loopback, link-local and RFC1918 hosts BY DESIGN — the scheme +
    // structural admission law deliberately has no host allowlist, and the
    // full rationale for why the blocking arm did not land is recorded on
    // \Phlix\Hub\Hub\HubSettingsRepository::arrUrlAdmissionError().
    //
    // S-hub-edge-37: root_folder / quality_profile_id are the EXPLICIT
    // add-target config (phlix-shared >= 0.55 takes the root folder as a path
    // string, never an index). Null means "not configured" and RequestManager
    // then falls back — with a logged NOTICE naming the fallback — to the
    // folder of the existing library, and only after that to its documented
    // defaults. These are hub-local boot knobs by design: promoting them to
    // admin settings keys (server.arr.*.root_folder / .quality_profile_id)
    // needs the phlix-shared schema registration duty first, so the live
    // settings leg is deliberately held.
    'arr' => [
        'sonarr' => [
            'url'     => $envStr('HUB_SONARR_URL', 'http://localhost:8989'),
            'api_key' => $envStr('HUB_SONARR_API_KEY', ''),
            'enabled' => filter_var($envStr('HUB_SONARR_ENABLED', '0'), FILTER_VALIDATE_BOOLEAN),
            'root_folder' => ($v = getenv('HUB_SONARR_ROOT_FOLDER')) !== false && $v !== '' ? $v : null,
            'quality_profile_id' => is_numeric($v = getenv('HUB_SONARR_PROFILE_ID')) ? (int) $v : null,
        ],
        'radarr' => [
            'url'     => $envStr('HUB_RADARR_URL', 'http://localhost:7878'),
            'api_key' => $envStr('HUB_RADARR_API_KEY', ''),
            'enabled' => filter_var($envStr('HUB_RADARR_ENABLED', '0'), FILTER_VALIDATE_BOOLEAN),
            'root_folder' => ($v = getenv('HUB_RADARR_ROOT_FOLDER')) !== false && $v !== '' ? $v : null,
            'quality_profile_id' => is_numeric($v = getenv('HUB_RADARR_PROFILE_ID')) ? (int) $v : null,
        ],
    ],

    // Metrics / live-traffic telemetry (S4). THE single source is
    // config/metrics.php — requiring it here (as that file's own header
    // documents) replaces a hand-copied twin whose two copies of seven env
    // knobs could only drift. The shape metrics.php returns is key-identical
    // to the former inline block. This value is threaded into the DI container
    // and also read directly by HubServicesProvider::boot() for the flush timer
    // interval; the metrics provider's own @include fallback now lands on the
    // same file this key comes from.
    'metrics' => require __DIR__ . '/metrics.php',

    // Per-surface rate limiting (HB-4.6). Each surface gets its OWN RateLimiter
    // (see Phlix\Hub\Common\RateLimit\RateLimitProfiles); a single login-grade
    // 5/900 limiter is wrong for everything but login. Thresholds are PER-WORKER
    // for fourteen surfaces: proxy/heartbeat/jwks/alexa/server_claims/
    // invite_redeem/client_relay_token/client_request_create/oauth_token run
    // across the HUB_WORKERS HTTP workers, so each keeps an independent
    // per-worker counter
    // and the soft-global limit is ~max × HUB_WORKERS (mirrors HB-3.4);
    // relay_connect (:8802), client_mount (:8803), syncplay_mount (:8804) and
    // the two federation surfaces (:8805, both roles) run on count=1 surfaces
    // (per-worker == global).
    // ✅ login, mcp and signup are the EXCEPTIONS — genuinely global: their
    // bindings are repointed to the shared DB-backed DbRateLimiter (table
    // login_rate_limit, migration 040_login_rate_limit), so ALL workers share
    // one counter per bucket and the budgets are ACTUAL, not
    // ~max×HUB_WORKERS as they were (HB-4.6 "Option B"). Every env-seamed
    // surface's `max`/`window` — and the shared `cap` (key-count
    // ceiling) — is env-overridable; only client_relay_token and
    // client_request_create are literal-only (no PHLIX_HUB_RATELIMIT_*
    // seam). Absent keys fall back to the
    // RateLimitProfiles defaults.
    'rate_limit' => (static function (): array {
        $envInt = static fn (string $k, int $d): int => is_numeric($v = getenv($k)) ? (int) $v : $d;

        return [
            'cap'           => $envInt('PHLIX_HUB_RATELIMIT_CAP', 10000),
            // Login: 5 attempts / 15 min — shared DB-backed (DbRateLimiter, table
            // login_rate_limit) so the budget is global across all HTTP workers.
            'login'         => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_LOGIN_MAX', 5),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_LOGIN_WINDOW', 900),
            ],
            // Proxy: generous (HLS segment bursts) — keyed by userId downstream.
            'proxy'         => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_PROXY_MAX', 600),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_PROXY_WINDOW', 60),
            ],
            // Heartbeat: ~one per server every 60s + slack.
            'heartbeat'     => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_HEARTBEAT_MAX', 30),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_HEARTBEAT_WINDOW', 60),
            ],
            // JWKS: keyed by client IP.
            'jwks'          => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_JWKS_MAX', 120),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_JWKS_WINDOW', 60),
            ],
            // :8802 server relay-connect (WS) — keyed by IP.
            'relay_connect' => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_RELAY_CONNECT_MAX', 10),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_RELAY_CONNECT_WINDOW', 60),
            ],
            // :8803 client-mount (WS) — keyed by IP only
            // (`client_mount:<ip>`, ClientRelayWorker::onWebSocketConnect).
            'client_mount'  => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_CLIENT_MOUNT_MAX', 30),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_CLIENT_MOUNT_WINDOW', 60),
            ],
            // MCP personal-access-token auth (S62): 10 FAILED presentations /
            // 15 min, keyed `mcp:auth:<ip>`. Shared DB-backed (DbRateLimiter, the
            // same store login uses) so the budget is global across HTTP workers
            // — guessing a PAT is a password guess by another name. Slightly
            // more generous than login's 5 because an agent retries on its own
            // schedule; a SUCCESSFUL call consumes nothing, so a working client
            // never approaches it.
            'mcp'           => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_MCP_MAX', 10),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_MCP_WINDOW', 900),
            ],
            // Alexa skill endpoint (S91): 60 requests / 60s, keyed
            // `alexa:<trusted client ip>` in AlexaSignatureMiddleware. PER-WORKER
            // (soft-global, ~max × HUB_WORKERS) like the other IP-keyed surfaces
            // — this is not a credential-guessing surface (Amazon's RSA signature
            // is the credential), so the limiter only exists to cap the cost of an
            // unauthenticated flood against a public endpoint: a cert-chain fetch
            // on a cache miss, plus one audit_logs row per rejection.
            'alexa'         => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_ALEXA_MAX', 60),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_ALEXA_WINDOW', 60),
            ],
            // Server-claim pairing surfaces (review hub__exploiter M1): 60
            // requests / 60s PER BUCKET, keyed `server_claims:{new,status,claim}:<trusted ip>`
            // in ServerClaimController. PER-WORKER (soft-global) — the alexa
            // posture, deliberately NOT the DB-backed login posture: the status
            // poll is UUID-bearer (2^122, unguessable; the bucket caps flood
            // cost only), the claim POST is authenticated (grinding ~2^40 codes
            // against a 600 s TTL at <=60xHUB_WORKERS/min is centuries), and a
            // DB-backed counter would add a row-write per 2 s poll to the very
            // hot path this endpoint serves. Full reasoning: RateLimitProfiles::SERVER_CLAIMS.
            'server_claims' => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_SERVER_CLAIMS_MAX', 60),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_SERVER_CLAIMS_WINDOW', 60),
            ],
            // Account signup (auth audit fix 3): 3 attempts / hour, keyed
            // `auth:signup:<ip>` in AuthManager. Shared DB-backed (DbRateLimiter,
            // same store as login) so the budget is global across HTTP workers —
            // this anonymous surface costs a 64 MiB Argon2id hash per ACCEPTED
            // attempt and creates persistent state, so unlike login it counts
            // every attempt, successes included: bounding account creation is
            // the point. Typos by a real human fit comfortably inside 3/hour;
            // an account farm does not.
            'signup'        => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_SIGNUP_MAX', 3),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_SIGNUP_WINDOW', 3600),
            ],
            // :8805 federation inbound connects, master role (review
            // hub__exploiter M3 leg 2): 10 / 60s keyed
            // `federation_connect:<trusted client ip>` in FederationWorker.
            // BEFORE the federation_peers DB read — a connect→HELLO→never-auth→
            // reconnect loop costs 3 session writes + a nonce mint + an ACK
            // signature per ceremony; a legit leaf reconnects ≤1/min (the dial
            // backoff ladder caps at 60 s), so 10/min/IP is order-of-magnitude
            // headroom that still starves the loop. Full reasoning:
            // RateLimitProfiles::FEDERATION_CONNECT.
            'federation_connect' => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_FEDERATION_CONNECT_MAX', 10),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_FEDERATION_CONNECT_WINDOW', 60),
            ],
            // :8805 federation frame budget, BOTH roles (review hub__exploiter
            // M3 legs 1+3): 120 / 60s keyed `federation_frame:<remote peer hub
            // id>` — one instance shared by the master-side listener and the
            // leaf-side outbound link (the count=1 federation worker process
            // owns both; keys are remote hub ids, no cross-role collision).
            // Bounds pre-verification DATA audit-amp and the unbounded
            // shares[] inline-INSERT fan-out at the choke point, before
            // dispatch; legit traffic is heartbeat-dominated (4/min/link)
            // with event-driven offer bursts. Full reasoning:
            // RateLimitProfiles::FEDERATION_FRAME.
            'federation_frame'   => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_FEDERATION_FRAME_MAX', 120),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_FEDERATION_FRAME_WINDOW', 60),
            ],
            // Invite-link redemption (minors campaign M-HUB-21): 20 / 60s PER
            // MEMBER, keyed `invite_redeem:<userId>` in InviteLinkController —
            // authenticated surface, server-claims posture (per-worker soft
            // global), NOT DB-backed: the bucket caps the SELECT + burn UPDATE
            // + share-write chain cost one attributable member can charge the
            // DB, and races against other members' last invite use. Full
            // reasoning: RateLimitProfiles::INVITE_REDEEM.
            'invite_redeem'      => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_INVITE_REDEEM_MAX', 20),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_INVITE_REDEEM_WINDOW', 60),
            ],
            // :8804 SyncPlay pre-auth connect budget (minors campaign M-HUB-37):
            // 30 / 60s keyed `syncplay_mount:<real client ip>` in
            // SyncPlayRelayWorker::onWebSocketConnect — the client_mount
            // posture on the sibling surface (this worker is count=1, so the
            // per-worker cap is a true global cap; the managed install fronts
            // it with HAProxy over loopback, hence the trusted-proxy resolve).
            // Before this leg the connect path had NO limiter: every
            // unauthenticated upgrade ran two SQL queries (token validate +
            // owner probe) before its close. Full reasoning:
            // RateLimitProfiles::SYNCPLAY_MOUNT.
            'syncplay_mount'     => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_SYNCPLAY_MOUNT_MAX', 30),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_SYNCPLAY_MOUNT_WINDOW', 60),
            ],
            // POST /oauth/token credential-exchange budget (S-hub-identity-11,
            // finding phlix-hub-identity-009): 10 / 60s PER-WORKER, keyed
            // `oauth:token:<trusted ip>` and, on the account leg,
            // `oauth:token:acct:<fingerprint of the submitted client_id>` in
            // OAuthController::token() — failures only (login/MCP law). The
            // pre-cure endpoint ran a registry SELECT + audit write per
            // anonymous attempt with NO budget: the syncplay_mount
            // write-amplifier class on the hub's credential surface. Full
            // reasoning: RateLimitProfiles::OAUTH_TOKEN.
            'oauth_token'        => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_OAUTH_TOKEN_MAX', 10),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_OAUTH_TOKEN_WINDOW', 60),
            ],
            // POST /api/v1/me/shares collaborator-probe budget (S-edge-010,
            // finding phlix-hub-edge-010): 10 / 60s keyed
            // `client_share_create:<userId>:<trusted client ip>` in
            // LibraryShareController::assertCreateBudget(). Shared DB-backed
            // (DbRateLimiter, the same store as login/mcp/signup) so the
            // budget is global across HTTP workers — the surface it bounds is
            // an email-enumeration oracle whose cost IS the probe count, so a
            // ×HUB_WORKERS multiplier would be a multiplier on the attack.
            // Every attempt is counted (the signup law): the hub pays for the
            // collaborator lookup whether the grant then lands or is refused.
            // Full reasoning: RateLimitProfiles::CLIENT_SHARE_CREATE.
            'client_share_create' => [
                'max'    => $envInt('PHLIX_HUB_RATELIMIT_CLIENT_SHARE_CREATE_MAX', 10),
                'window' => $envInt('PHLIX_HUB_RATELIMIT_CLIENT_SHARE_CREATE_WINDOW', 60),
            ],
        ];
    })(),
];
